<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Reportes\Periodo;
use App\Domain\Reportes\Sublista;
use App\Models\DatosFiscales;
use App\Models\Factura;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Sublistas de un día de facturas ("Hojas del día" de Impreso y Cargado en
 * Pedidos), para imprimir o guardar como PDF: la de productos y la de
 * facturas (App\Domain\Reportes\Sublista), de todo el día o de una ruta o un
 * vendedor. Con embebido=1 es la vista de impresión del modal (sin la barra).
 *
 *   ?hoja=productos  lo que se cobra de cada producto, en cajas y unidades
 *   ?hoja=facturas   las facturas por ruta, con subtotales
 *   &filtro=ruta:3 | vendedor:7
 *
 * Uso: /facturas/sublista?dia=2026-11-18&bodega=2&hoja=productos
 *
 * @phpstan-import-type SublistaDatos from Sublista
 */
class SublistaController extends Controller
{
    public const HOJAS = [
        'productos' => 'Sublista de productos',
        'facturas'  => 'Sublista de facturas',
    ];

    public function __invoke(Request $request): Response
    {
        $usuario = $request->user();
        abort_unless($usuario instanceof User && $usuario->can('viewAny', Factura::class), 403);

        $hoja = $request->string('hoja', 'productos')->toString();
        abort_unless(array_key_exists($hoja, self::HOJAS), 404);

        $dia = Periodo::dia($request->query('dia')) ?? abort(404);
        $bodega = $request->query('bodega');
        $filtro = $request->string('filtro')->toString();
        $d = Sublista::delDia($usuario, $dia, is_numeric($bodega) ? (int) $bodega : null, $filtro === '' ? null : $filtro);
        $fiscales = DatosFiscales::actual();

        return response()->view('reportes.sublista', [
            'titulo'       => self::HOJAS[$hoja],
            'empresa'      => filled($fiscales->razon_social) ? (string) $fiscales->razon_social : $fiscales->nombreParaMostrar(),
            'meta'         => 'Facturas del '.$d['fecha'].' · '.$d['bodega'],
            'insignia'     => $d['fechaCorta'],
            'insigniaSub'  => $d['filtroNombre'],
            'kpis'         => self::kpis($hoja, $d),
            'parte'        => 'reportes.sublistas.'.$hoja,
            'd'            => $d,
            'verificacion' => $hoja === 'productos' ? [
                'Se verificaron las cajas contra la sublista',
                'Se verificaron las unidades sueltas',
                'Las bonificaciones van aparte y completas',
                'No se encontraron productos dañados o en mal estado',
                'Se reportaron faltantes o dañados al encargado (si aplica)',
            ] : [
                'Todas las facturas de la lista van en el camión',
                'Los subtotales por ruta cuadran',
                'El total general cuadra con el resumen del día',
                'Se reportaron diferencias al encargado (si aplica)',
            ],
            'firmas'   => ['Entregado por · Nombre y firma', 'Recibido por · Nombre y firma', 'Fecha de verificación'],
            'usuario'  => $usuario->name,
            'embebido' => $request->boolean('embebido'),
        ]);
    }

    /**
     * Los cuadros de arriba.
     *
     * @param SublistaDatos $d
     *
     * @return list<array{0: string, 1: string, 2?: string}>
     */
    private static function kpis(string $hoja, array $d): array
    {
        $total = ['Total general', 'L '.number_format($d['total'], 2), 'total'];

        if ($hoja === 'facturas') {
            return [
                ['Facturas', number_format($d['facturas'])],
                ['Rutas', number_format(count($d['rutas']))],
                ['Clientes', number_format($d['clientes'])],
                $total,
            ];
        }

        $kpis = [
            ['Productos', number_format(count($d['productos']))],
            ['Total cajas', number_format($d['cajas'])],
            ['Total unidades', number_format($d['unidades'])],
        ];

        if ($d['regalos'] !== []) {
            $kpis[] = ['Bonificados', number_format(count($d['regalos'])), 'regalo'];
        }

        $kpis[] = $total;

        return $kpis;
    }
}
