<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Cargas\CuentaCarga;
use App\Domain\Cargas\HojaDeCarga;
use App\Domain\Reportes\Membrete;
use App\Domain\Reportes\Sublista;
use App\Enums\EntregaFactura;
use App\Models\Carga;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Las hojas de la liquidación de un manifiesto (o de una carga de antes),
 * para imprimir o guardar como PDF (botón "Imprimir" de la liquidación).
 * Con embebido=1 es la vista de impresión del modal (sin la barra de arriba).
 * Van con el mismo diseño que las hojas del manifiesto (reportes.sublista:
 * membrete, folio, banda, ficha, cuadros, tablas, verificación y firmas;
 * 2026-11-30, pedido del cliente).
 *
 *   ?hoja=carga        lo que lleva, producto por producto (cargas de antes)
 *   ?hoja=productos    el tabulado: la sublista de productos de lo que va (salidas; con ?filtro=ruta:3)
 *   ?hoja=facturas     la sublista de facturas de lo que va, por ruta (salidas)
 *   ?hoja=cobro        las facturas, para anotar lo que se cobró en cada una
 *   ?hoja=liquidacion  el cuadre, para firmar (ya liquidada)
 *
 * Uso: /cargas/12/imprimir?hoja=cobro
 *
 * @phpstan-import-type SublistaDatos from Sublista
 */
class ImprimirCargaController extends Controller
{
    public const HOJAS = [
        'carga'       => 'Hoja de carga',
        'productos'   => 'Tabulado de productos',
        'facturas'    => 'Sublista de facturas',
        'cobro'       => 'Hoja de cobro',
        'liquidacion' => 'Liquidación',
    ];

    public function __invoke(Request $request, Carga $carga): Response
    {
        $usuario = $request->user();
        abort_unless($usuario instanceof User && $usuario->can('view', $carga), 403);

        $hoja = $request->string('hoja', 'carga')->toString();
        abort_unless(array_key_exists($hoja, self::HOJAS), 404);
        abort_if($hoja === 'liquidacion' && $carga->enRuta(), 404);
        abort_if(in_array($hoja, ['productos', 'facturas'], true) && ! $carga->esSalida(), 404);

        if (in_array($hoja, ['productos', 'facturas'], true)) {
            $filtro = $request->string('filtro')->toString();

            return response()->view('reportes.sublista', self::deSalida($carga, $hoja, $usuario, $filtro === '' ? null : $filtro) + [
                'embebido' => $request->boolean('embebido'),
            ]);
        }

        return response()->view('reportes.sublista', self::datos($carga, $hoja, $usuario) + [
            'embebido' => $request->boolean('embebido'),
        ]);
    }

    /**
     * El tabulado (sublista de productos) o la sublista de facturas de una
     * salida: lo que va en el camión, con el diseño de las del manifiesto
     * (de todo, de una ruta o de un vendedor).
     *
     * @return array<string, mixed>
     */
    private static function deSalida(Carga $salida, string $hoja, User $usuario, ?string $filtro): array
    {
        $d = Sublista::deSalida($salida, $filtro);
        $salio = $salida->created_at ?? $salida->fecha;

        return self::sublista($d, $hoja, $usuario, ['etiqueta' => 'Salida', 'numero' => $salida->nombre()], ['Salió', mb_ucfirst($salio->translatedFormat('l d/m/Y · g:i a'))]);
    }

    /**
     * El tabulado o la sublista de facturas (reportes.sublista) con esos datos: de una
     * salida o, en la vista previa (VistaPreviaSalidaController), de las que se escogen.
     *
     * @param SublistaDatos $d
     * @param array{etiqueta: string, numero: string} $documento
     * @param array{0: string, 1: string} $primero el primer dato de la ficha
     *
     * @return array<string, mixed>
     */
    public static function sublista(array $d, string $hoja, User $usuario, array $documento, array $primero): array
    {
        return [
            'titulo'    => self::HOJAS[$hoja],
            'membrete'  => Membrete::actual(),
            'documento' => $documento,
            'usuario'   => $usuario->name,
            'ficha'     => [
                $primero,
                ['Bodega', $d['bodega']],
                ['Ruta, vendedor o zona', $d['filtroNombre']],
                ['Facturas', $d['numeros'] ?? '—'],
            ],
            'kpis'         => ManifiestoController::kpis($hoja, $d),
            'parte'        => 'reportes.sublistas.'.$hoja,
            'd'            => $d,
            'verificacion' => $hoja === 'facturas' ? [
                'Todas las facturas de la lista van en el camión',
                'Los subtotales por ruta cuadran',
                'Se reportaron diferencias al encargado (si aplica)',
            ] : [
                'Se verificaron las cajas contra el tabulado',
                'Se verificaron las unidades sueltas',
                'Las bonificaciones van aparte y completas',
                'Se reportaron faltantes o dañados al encargado (si aplica)',
            ],
            'firmas' => ['Entregó la carga · Bodega', 'Recibió la carga · Nombre y firma', 'Fecha'],
        ];
    }

    /**
     * Lo que lleva la hoja (reportes.sublista): título, membrete, folio,
     * ficha, cuadros, el cuerpo, la verificación y las firmas.
     *
     * @return array<string, mixed>
     */
    private static function datos(Carga $carga, string $hoja, User $usuario): array
    {
        $d = HojaDeCarga::datos($carga);
        $fecha = $carga->manifiesto === null ? $carga->fecha : $carga->manifiesto->fecha;
        $lempiras = fn (float $monto): string => 'L '.number_format($monto, 2);
        $sale = $d['sale'] ?? 'Nombre y firma';

        $comun = [
            'titulo'    => self::HOJAS[$hoja],
            'membrete'  => Membrete::actual(),
            'documento' => ['etiqueta' => match (true) {
                $carga->esSalida()        => 'Salida',
                $d['manifiesto'] === null => 'Carga',
                default                   => 'Manifiesto',
            }, 'numero' => $d['numero']],
            'usuario' => $usuario->name,
            'ficha'   => array_values(array_filter([
                [$d['manifiesto'] === null ? 'Fecha' : 'Pedidos del', mb_ucfirst($fecha->translatedFormat('l d/m/Y'))],
                ['Bodega', $d['bodega']],
                $d['sale'] === null ? null : ['Salió', $d['sale']],
                ['Facturas', number_format($d['cuantas'])],
                ['Liquidación', $d['liquidada'] ? 'Liquidada el '.$d['liquidada_el'] : 'Por liquidar'],
            ])),
            'parte' => 'reportes.sublistas.liquidacion-'.$hoja,
            'd'     => $d,
        ];

        if ($hoja === 'carga') {
            $cajas = array_sum(array_map(fn (array $p): int => array_sum(array_column($p['cajas'], 'cantidad')), $d['productos']));
            $unidades = array_sum(array_column($d['productos'], 'unidades'));

            return $comun + [
                'kpis' => [
                    ['etiqueta' => 'Productos', 'valor' => number_format(count($d['productos'])), 'nota' => 'distintos'],
                    ['etiqueta' => 'Cajas', 'valor' => number_format($cajas), 'nota' => 'cerradas'],
                    ['etiqueta' => 'Unidades', 'valor' => number_format($unidades), 'nota' => 'sueltas'],
                    ['etiqueta' => 'Sale con', 'valor' => $lempiras($d['total']), 'nota' => 'de las facturas vigentes', 'tono' => 'total'],
                ],
                'verificacion' => [
                    'Lo cargado cuadra con esta hoja, producto por producto',
                    'Las cajas van cerradas y las unidades sueltas contadas',
                    'Van las facturas (original y copia) de cada cliente',
                    'Se reportaron diferencias al encargado (si aplica)',
                ],
                'firmas' => ['Entregó la carga · Bodega', 'Recibió la carga · '.$sale, 'Fecha'],
            ];
        }

        if ($hoja === 'cobro') {
            $cuenta = CuentaCarga::de($carga, [], 0.0, [], []);
            $aCredito = count(array_filter($d['facturas'], fn (array $f): bool => $f['salio'] && $f['credito']));

            return $comun + [
                'kpis' => array_values(array_filter([
                    ['etiqueta' => 'Facturas', 'valor' => number_format($d['cuantas']), 'nota' => $aCredito > 0 ? number_format($aCredito).' a crédito' : 'para cobrar'],
                    ['etiqueta' => 'Sale con', 'valor' => $lempiras($d['total']), 'nota' => 'de las facturas vigentes'],
                    $cuenta['credito'] > 0 ? ['etiqueta' => 'A crédito', 'valor' => $lempiras($cuenta['credito']), 'nota' => 'no se cobra'] : null,
                    $cuenta['devuelto'] > 0 ? ['etiqueta' => 'Devoluciones', 'valor' => $lempiras($cuenta['devuelto']), 'nota' => 'con crédito, se descuentan'] : null,
                    ['etiqueta' => 'Debe traer', 'valor' => $lempiras($cuenta['debe_traer']), 'nota' => 'si se entregan todas', 'tono' => 'total'],
                ])),
                'verificacion' => [
                    'El efectivo contado cuadra con lo anotado',
                    'Los cheques y transferencias traen banco y número',
                    'Las facturas que no se entregaron regresaron (original y copias)',
                    'Las devoluciones quedaron registradas en el sistema',
                ],
                'firmas' => ['Entregó el dinero · '.$sale, 'Recibió en bodega · Nombre y firma', 'Fecha'],
            ];
        }

        $c = $d['cuenta'];
        $entregadas = count(array_filter($d['facturas'], fn (array $f): bool => $f['estado'] === EntregaFactura::Entregada));

        return $comun + [
            'kpis' => $c === null ? [] : [
                ['etiqueta' => 'Debía traer', 'valor' => $lempiras($c['debe_traer']), 'nota' => 'salió con '.$lempiras($c['salio'])],
                ['etiqueta' => 'Trajo', 'valor' => $lempiras($c['trajo']), 'nota' => 'efectivo, cheques y transferencias'],
                ['etiqueta' => 'Diferencia', 'valor' => $c['texto'], 'nota' => $c['color'] === 'success' ? 'el dinero cuadra' : 'ver la nota', 'tono' => $c['color'] === 'success' ? 'total' : 'alerta'],
                ['etiqueta' => 'Entregadas', 'valor' => number_format($entregadas).' de '.number_format(count($d['facturas'])), 'nota' => 'facturas'],
            ],
            'verificacion' => [
                'El dinero se contó con quien lo entregó',
                'Los cheques y transferencias se revisaron',
                'Las facturas que no se entregaron están anuladas y retiradas',
                'Las diferencias se reportaron al encargado (si aplica)',
            ],
            'firmas' => ['Entregó el dinero · '.$sale, 'Recibió el dinero · '.($d['liquido'] ?? 'Bodega'), 'Revisó · Nombre y firma'],
        ];
    }
}
