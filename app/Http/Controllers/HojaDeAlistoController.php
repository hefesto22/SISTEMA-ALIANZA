<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Pedidos\HojaDeAlisto;
use App\Domain\Reportes\Membrete;
use App\Domain\Reportes\Sublista;
use App\Models\Pedido;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * Hoja de alisto de unos pedidos pendientes ("Hoja de alisto" de un día de
 * la pestaña Pendiente o de los marcados), para sacar y apartar lo que
 * llevan antes de validarlos, con el diseño de las sublistas
 * (reportes.sublista). Se puede sacar de todos o de una ruta (la que van a
 * llevar al facturar) o un vendedor (&filtro=ruta:3 | vendedor:7). Con
 * embebido=1 es la vista de impresión del modal (sin la barra de arriba).
 * Solo van los pendientes que el usuario ve.
 *
 * Uso: /alisto/pedidos?ids=1,2,3 (no va en pedidos/..., que es del panel)
 *
 * @phpstan-import-type HojaBodega from HojaDeAlisto
 */
class HojaDeAlistoController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $usuario = $request->user();
        abort_unless($usuario instanceof User && $usuario->can('Validar:Pedido'), 403);

        $pedidos = array_values(array_filter(array_map(intval(...), explode(',', $request->string('ids')->toString()))));

        return response()->view('reportes.sublista', self::datos($usuario, $pedidos, $request->string('filtro')->toString()) + [
            'embebido' => $request->boolean('embebido'),
        ]);
    }

    /**
     * Lo que lleva la hoja (reportes.sublista), sin embebido: de los
     * pendientes que el usuario ve, los del filtro (si es uno de los que hay).
     *
     * @param list<int> $pedidos
     *
     * @return array<string, mixed>
     */
    public static function datos(User $usuario, array $pedidos, string $filtro): array
    {
        $visibles = $pedidos === [] ? collect() : Pedido::query()->visiblePara($usuario)->whereKey($pedidos)->with(['cliente', 'vendedor:id,name,codigo'])->get();
        $opciones = Sublista::opcionesDePedidos($visibles);
        $nombreFiltro = $opciones['rutas'][$filtro] ?? $opciones['vendedores'][$filtro] ?? null;
        $ids = [];

        foreach ($visibles as $pedido) {
            if ($nombreFiltro === null || $opciones['de'][$pedido->id] === $filtro || 'vendedor:'.$pedido->vendedor_id === $filtro) {
                $ids[] = $pedido->id;
            }
        }

        $hoja = HojaDeAlisto::datos($ids);
        $cuantos = array_sum(array_map(fn (array $bodega): int => count($bodega['pedidos']), $hoja));

        return [
            'titulo'    => 'Hoja de alisto',
            'membrete'  => Membrete::actual(),
            'documento' => ['etiqueta' => 'Pendientes', 'numero' => self::dias($hoja)],
            'ficha'     => [
                ['Pedidos del', self::dias($hoja)],
                ['Bodega', count($hoja) === 1 ? $hoja[0]['bodega'] : ($hoja === [] ? '—' : 'Varias')],
                ['Ruta o vendedor', $nombreFiltro ?? 'Todas las rutas'],
                ['Pedidos', $cuantos === 1 ? '1 por validar' : number_format($cuantos).' por validar'],
            ],
            'kpis'         => self::kpis($hoja),
            'parte'        => 'reportes.partes.alisto',
            'd'            => ['bodegas' => $hoja],
            'verificacion' => $hoja === [] ? [] : [
                'Se apartó todo lo marcado en «Apartado»',
                'Lo que no se encontró quedó anotado en «Faltó»',
                'Los regalos de promoción van aparte, cada uno con su pedido',
                'Se entregó la hoja a quien valida los pedidos',
            ],
            'firmas'  => $hoja === [] ? [] : ['Alistó · Nombre y firma', 'Revisó · Nombre y firma', 'Fecha'],
            'usuario' => $usuario->name,
        ];
    }

    /**
     * Los cuadros de arriba: pedidos, productos, cajas, unidades (sin los
     * regalos) y el total de los pedidos.
     *
     * @param list<HojaBodega> $hoja
     *
     * @return list<array{etiqueta: string, valor: string, nota?: string, tono?: string}>
     */
    private static function kpis(array $hoja): array
    {
        if ($hoja === []) {
            return [];
        }

        $productos = 0;
        $cajas = 0;
        $unidades = 0;
        $regalos = 0;

        foreach ($hoja as $bodega) {
            $productos += count($bodega['productos']);
            $regalos += count($bodega['regalos']);

            foreach ($bodega['productos'] as $renglon) {
                foreach ($renglon['sale'] as $sale) {
                    if ($sale['base']) {
                        $unidades += $sale['cantidad'];
                    } else {
                        $cajas += $sale['cantidad'];
                    }
                }
            }
        }

        $kpis = [
            ['etiqueta' => 'Pedidos', 'valor' => number_format(array_sum(array_map(fn (array $bodega): int => count($bodega['pedidos']), $hoja))), 'nota' => 'por validar'],
            ['etiqueta' => 'Productos', 'valor' => number_format($productos), 'nota' => 'distintos'],
            ['etiqueta' => 'Cajas', 'valor' => number_format($cajas), 'nota' => 'cerradas'],
            ['etiqueta' => 'Unidades', 'valor' => number_format($unidades), 'nota' => 'sueltas'],
        ];

        if ($regalos > 0) {
            $kpis[] = ['etiqueta' => 'Regalos', 'valor' => number_format($regalos), 'nota' => 'van aparte', 'tono' => 'regalo'];
        }

        $kpis[] = ['etiqueta' => 'Total pedidos', 'valor' => 'L '.number_format(array_sum(array_column($hoja, 'total')), 2), 'nota' => 'con ISV', 'tono' => 'total'];

        return $kpis;
    }

    /**
     * "19/11/2026" o "18/11 al 19/11/2026".
     *
     * @param list<HojaBodega> $hoja
     */
    private static function dias(array $hoja): string
    {
        if ($hoja === []) {
            return 'Sin pedidos';
        }

        $desde = Carbon::parse(min(array_column($hoja, 'desde')));
        $hasta = Carbon::parse(max(array_column($hoja, 'hasta')));

        return $desde->isSameDay($hasta) ? $desde->format('d/m/Y') : $desde->format('d/m').' al '.$hasta->format('d/m/Y');
    }
}
