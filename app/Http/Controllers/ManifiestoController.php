<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Facturacion\ResumenDelDia;
use App\Domain\Reportes\Membrete;
use App\Domain\Reportes\Sublista;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Las hojas de un manifiesto (MAN-COP-00012: las facturas de un día de una
 * bodega), para imprimir o guardar como PDF: la sublista de productos y la
 * de facturas (App\Domain\Reportes\Sublista; de todo, de una ruta o de un
 * vendedor) y el resumen para cuadrar (App\Domain\Facturacion\ResumenDelDia).
 * Con embebido=1 es la vista de impresión del modal (sin la barra).
 *
 *   /manifiestos/12/productos?filtro=ruta:3
 *   /manifiestos/12/facturas?filtro=vendedor:7
 *   /manifiestos/12/resumen
 *
 * @phpstan-import-type SublistaDatos from Sublista
 */
class ManifiestoController extends Controller
{
    public const HOJAS = [
        'productos' => 'Sublista de productos',
        'facturas'  => 'Sublista de facturas',
        'resumen'   => 'Resumen del manifiesto',
    ];

    public function __invoke(Request $request, Manifiesto $manifiesto, string $hoja): Response
    {
        $usuario = $request->user();
        abort_unless($usuario instanceof User && $usuario->can('viewAny', Factura::class), 403);
        abort_unless(array_key_exists($hoja, self::HOJAS), 404);
        abort_unless(Manifiesto::query()->visiblesPara($usuario)->whereKey($manifiesto->id)->exists(), 404);

        $filtro = $request->string('filtro')->toString();

        return response()->view('reportes.sublista', self::datos($usuario, $manifiesto, $hoja, $filtro === '' ? null : $filtro) + [
            'embebido' => $request->boolean('embebido'),
        ]);
    }

    /**
     * Lo que lleva la hoja (reportes.sublista), sin embebido.
     *
     * @return array<string, mixed>
     */
    public static function datos(User $usuario, Manifiesto $manifiesto, string $hoja, ?string $filtro): array
    {
        $manifiesto->loadMissing('bodega');
        $comunes = [
            'titulo'    => self::HOJAS[$hoja] ?? self::HOJAS['productos'],
            'membrete'  => Membrete::actual(),
            'documento' => ['etiqueta' => 'Manifiesto', 'numero' => $manifiesto->codigo],
            'usuario'   => $usuario->name,
        ];

        if ($hoja === 'resumen') {
            $d = ResumenDelDia::delManifiesto($usuario, $manifiesto);

            return $comunes + [
                'ficha' => [
                    ['Fecha', self::fecha($manifiesto)],
                    ['Bodega', $d['bodega']],
                    ['Números usados', $d['numeros'] ?? '—'],
                    ['Vigentes', number_format($d['vigentes']).' de '.number_format(count($d['facturas']))],
                ],
                'kpis' => [
                    ['etiqueta' => 'Vigentes', 'valor' => number_format($d['vigentes']), 'nota' => 'de '.number_format(count($d['facturas'])).' números usados'],
                    ['etiqueta' => 'Anuladas', 'valor' => number_format($d['anuladas']), 'nota' => 'no suman al total', 'tono' => $d['anuladas'] > 0 ? 'alerta' : null],
                    ['etiqueta' => 'Copias', 'valor' => number_format($d['copias']), 'nota' => 'reimpresiones'],
                    ['etiqueta' => 'ISV 15 %', 'valor' => 'L '.number_format($d['isv'], 2), 'nota' => 'de las vigentes'],
                    ['etiqueta' => 'Total facturado', 'valor' => 'L '.number_format($d['total'], 2), 'nota' => 'con ISV', 'tono' => 'total'],
                ],
                'parte'        => 'reportes.sublistas.resumen',
                'd'            => $d,
                'verificacion' => [
                    'Los números van seguidos, sin saltos',
                    'Las anuladas están marcadas y retiradas (original y copias)',
                    'El total cuadra con lo cobrado y lo liquidado de las cargas',
                    'Se reportaron diferencias al encargado (si aplica)',
                ],
                'firmas' => ['Elaboró · Nombre y firma', 'Revisó · Nombre y firma', 'Fecha de revisión'],
            ];
        }

        $d = Sublista::delManifiesto($usuario, $manifiesto, $filtro);

        return $comunes + [
            'ficha' => [
                ['Fecha', self::fecha($manifiesto)],
                ['Bodega', $d['bodega']],
                ['Ruta o vendedor', $d['filtroNombre']],
                ['Facturas', $d['numeros'] ?? '—'],
            ],
            'kpis'         => self::kpis($hoja, $d),
            'parte'        => 'reportes.sublistas.'.($hoja === 'facturas' ? 'facturas' : 'productos'),
            'd'            => $d,
            'verificacion' => $hoja === 'facturas' ? [
                'Todas las facturas de la lista van en el camión',
                'Los subtotales por ruta cuadran',
                'El total general cuadra con el resumen del manifiesto',
                'Se reportaron diferencias al encargado (si aplica)',
            ] : [
                'Se verificaron las cajas contra la sublista',
                'Se verificaron las unidades sueltas',
                'Las bonificaciones van aparte y completas',
                'No se encontraron productos dañados o en mal estado',
                'Se reportaron faltantes o dañados al encargado (si aplica)',
            ],
            'firmas' => ['Entregado por · Nombre y firma', 'Recibido por · Nombre y firma', 'Fecha de verificación'],
        ];
    }

    /**
     * "Miércoles 18/11/2026".
     */
    private static function fecha(Manifiesto $manifiesto): string
    {
        return mb_ucfirst($manifiesto->fecha->translatedFormat('l d/m/Y'));
    }

    /**
     * Los cuadros de arriba.
     *
     * @param SublistaDatos $d
     *
     * @return list<array{etiqueta: string, valor: string, nota?: string, tono?: string|null}>
     */
    private static function kpis(string $hoja, array $d): array
    {
        $total = ['etiqueta' => 'Total general', 'valor' => 'L '.number_format($d['total'], 2), 'nota' => 'con ISV, sin bonificaciones', 'tono' => 'total'];

        if ($hoja === 'facturas') {
            return [
                ['etiqueta' => 'Facturas', 'valor' => number_format($d['facturas']), 'nota' => $d['conRegalo'] > 0 ? number_format($d['conRegalo']).' con bonificación' : 'vigentes'],
                ['etiqueta' => 'Rutas', 'valor' => number_format(count($d['rutas'])), 'nota' => number_format($d['vendedores']).' '.($d['vendedores'] === 1 ? 'vendedor' : 'vendedores')],
                ['etiqueta' => 'Clientes', 'valor' => number_format($d['clientes']), 'nota' => 'a entregar'],
                $total,
            ];
        }

        $kpis = [
            ['etiqueta' => 'Productos', 'valor' => number_format(count($d['productos'])), 'nota' => 'en '.number_format($d['facturas']).' '.($d['facturas'] === 1 ? 'factura' : 'facturas')],
            ['etiqueta' => 'Total cajas', 'valor' => number_format($d['cajas']), 'nota' => 'cerradas'],
            ['etiqueta' => 'Total unidades', 'valor' => number_format($d['unidades']), 'nota' => 'sueltas'],
        ];

        if ($d['regalos'] !== []) {
            $kpis[] = ['etiqueta' => 'Bonificados', 'valor' => number_format(count($d['regalos'])), 'nota' => 'van aparte', 'tono' => 'regalo'];
        }

        $kpis[] = $total;

        return $kpis;
    }
}
