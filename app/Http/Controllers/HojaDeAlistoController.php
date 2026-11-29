<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Pedidos\HojaDeAlisto;
use App\Domain\Reportes\Sublista;
use App\Models\DatosFiscales;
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
        $visibles = $pedidos === [] ? collect() : Pedido::query()->visiblePara($usuario)->whereKey($pedidos)->with(['cliente', 'vendedor:id,name,codigo'])->get();
        $filtro = $request->string('filtro')->toString();
        $opciones = Sublista::opcionesDePedidos($visibles);
        $nombreFiltro = $opciones['rutas'][$filtro] ?? $opciones['vendedores'][$filtro] ?? null;
        $ids = [];

        foreach ($visibles as $pedido) {
            if ($nombreFiltro === null || $opciones['de'][$pedido->id] === $filtro || 'vendedor:'.$pedido->vendedor_id === $filtro) {
                $ids[] = $pedido->id;
            }
        }

        $hoja = HojaDeAlisto::datos($ids);
        $fiscales = DatosFiscales::actual();

        return response()->view('reportes.sublista', [
            'titulo'       => 'Hoja de alisto',
            'empresa'      => filled($fiscales->razon_social) ? (string) $fiscales->razon_social : $fiscales->nombreParaMostrar(),
            'meta'         => self::subtitulo($hoja),
            'insignia'     => self::dias($hoja),
            'insigniaSub'  => $nombreFiltro ?? 'Todas las rutas',
            'kpis'         => self::kpis($hoja),
            'parte'        => 'reportes.partes.alisto',
            'd'            => ['bodegas' => $hoja],
            'verificacion' => $hoja === [] ? [] : [
                'Se apartó todo lo marcado en «Apartado»',
                'Lo que no se encontró quedó anotado en «Faltó»',
                'Los regalos de promoción van aparte, cada uno con su pedido',
                'Se entregó la hoja a quien valida los pedidos',
            ],
            'firmas'   => $hoja === [] ? [] : ['Alistó · Nombre y firma', 'Revisó · Nombre y firma', 'Fecha'],
            'usuario'  => $usuario->name,
            'embebido' => $request->boolean('embebido'),
        ]);
    }

    /**
     * Los cuadros de arriba: pedidos, productos, cajas, unidades (sin los
     * regalos) y el total de los pedidos.
     *
     * @param list<HojaBodega> $hoja
     *
     * @return list<array{0: string, 1: string, 2?: string}>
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
            ['Pedidos', number_format(array_sum(array_map(fn (array $bodega): int => count($bodega['pedidos']), $hoja)))],
            ['Productos', number_format($productos)],
            ['Cajas', number_format($cajas)],
            ['Unidades', number_format($unidades)],
        ];

        if ($regalos > 0) {
            $kpis[] = ['Regalos', number_format($regalos), 'regalo'];
        }

        $kpis[] = ['Total pedidos', 'L '.number_format(array_sum(array_column($hoja, 'total')), 2), 'total'];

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

    /**
     * "12 pedidos del 19/11/2026 · SANTA ROSA DE COPÁN" (o "del 18/11/2026 al
     * 19/11/2026"; con varias bodegas, sin el nombre).
     *
     * @param list<HojaBodega> $hoja
     */
    private static function subtitulo(array $hoja): string
    {
        if ($hoja === []) {
            return 'Sin pedidos pendientes';
        }

        $cuantos = array_sum(array_map(fn (array $bodega): int => count($bodega['pedidos']), $hoja));
        $desde = Carbon::parse(min(array_column($hoja, 'desde')))->format('d/m/Y');
        $hasta = Carbon::parse(max(array_column($hoja, 'hasta')))->format('d/m/Y');

        return ($cuantos === 1 ? '1 pedido' : "{$cuantos} pedidos")
            .($desde === $hasta ? " del {$desde}" : " del {$desde} al {$hasta}")
            .(count($hoja) === 1 ? ' · '.$hoja[0]['bodega'] : '');
    }
}
