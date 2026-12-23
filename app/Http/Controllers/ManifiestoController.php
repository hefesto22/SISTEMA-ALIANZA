<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domain\Cargas\CuentaCarga;
use App\Domain\Facturacion\ResumenDelDia;
use App\Domain\Reportes\BitacoraDelManifiesto;
use App\Domain\Reportes\Membrete;
use App\Domain\Reportes\Sublista;
use App\Enums\EstadoPedido;
use App\Models\Carga;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Las hojas de un manifiesto (MAN-COP-00012: los pedidos de un día de una
 * bodega), para imprimir o guardar como PDF: la sublista de productos y la
 * de facturas (App\Domain\Reportes\Sublista; de todo, de una ruta o de un
 * vendedor), el resumen para cuadrar (App\Domain\Facturacion\ResumenDelDia)
 * y la bitácora (lo que se hizo en él y quién; solo administración y super
 * admin: App\Domain\Reportes\BitacoraDelManifiesto).
 * Salen de sus facturas; con ?de=pendiente o ?de=por_imprimir (Pendiente y
 * Validado de Pedidos), de esos pedidos, que todavía no tienen factura: el
 * título lo dice ("· Pedidos por validar"), van con su número de pedido y
 * la ruta que van a llevar. Con embebido=1 es la vista de impresión del
 * modal (sin la barra).
 *
 *   /manifiestos/12/productos?filtro=ruta:3
 *   /manifiestos/12/facturas?filtro=vendedor:7&de=por_imprimir
 *   /manifiestos/12/resumen
 *   /manifiestos/12/bitacora
 *
 * @phpstan-import-type SublistaDatos from Sublista
 */
class ManifiestoController extends Controller
{
    public const HOJAS = [
        'productos' => 'Sublista de productos',
        'facturas'  => 'Sublista de facturas',
        'resumen'   => 'Resumen del manifiesto',
        'bitacora'  => 'Bitácora',
    ];

    public function __invoke(Request $request, Manifiesto $manifiesto, string $hoja): Response
    {
        $usuario = $request->user();
        abort_unless($usuario instanceof User && $usuario->can('viewAny', Factura::class), 403);
        abort_unless(array_key_exists($hoja, self::HOJAS), 404);
        abort_unless($hoja !== 'bitacora' || self::veLaBitacora($usuario), 403);
        abort_unless(Manifiesto::query()->visiblesPara($usuario)->whereKey($manifiesto->id)->exists(), 404);

        $filtro = $request->string('filtro')->toString();

        return response()->view('reportes.sublista', self::datos($usuario, $manifiesto, $hoja, $filtro === '' ? null : $filtro, self::sinFacturar($request->string('de')->toString())) + [
            'embebido' => $request->boolean('embebido'),
        ]);
    }

    /**
     * La bitácora la ven solo administración y super admin.
     */
    public static function veLaBitacora(User $usuario): bool
    {
        return $usuario->veTodasLasBodegas();
    }

    /**
     * Pendiente o Validado ("pendiente", "por_imprimir"): las hojas salen de
     * esos pedidos. Cualquier otra cosa: null (de las facturas).
     */
    public static function sinFacturar(string $estado): ?EstadoPedido
    {
        $estado = EstadoPedido::tryFrom($estado);

        return in_array($estado, [EstadoPedido::Pendiente, EstadoPedido::PorImprimir], true) ? $estado : null;
    }

    /**
     * Lo que lleva la hoja (reportes.sublista), sin embebido: de las facturas
     * del manifiesto o, con $de (Pendiente o Validado), de esos pedidos.
     *
     * @return array<string, mixed>
     */
    public static function datos(User $usuario, Manifiesto $manifiesto, string $hoja, ?string $filtro, ?EstadoPedido $de = null): array
    {
        $manifiesto->loadMissing('bodega');

        if ($hoja === 'bitacora') {
            return self::bitacora($usuario, $manifiesto);
        }

        $comunes = [
            'titulo'    => (self::HOJAS[$hoja] ?? self::HOJAS['productos']).($de === null ? '' : ' · Pedidos '.Sublista::estado($de)),
            'membrete'  => Membrete::actual(),
            'documento' => ['etiqueta' => 'Manifiesto', 'numero' => $manifiesto->codigo],
            'usuario'   => $usuario->name,
        ];

        if ($hoja === 'resumen') {
            return $comunes + ($de === null ? self::resumen($usuario, $manifiesto) : self::resumenDePedidos($usuario, $manifiesto, $de));
        }

        $d = $de === null ? Sublista::delManifiesto($usuario, $manifiesto, $filtro) : Sublista::dePedidos($usuario, $manifiesto, $de, $filtro);

        return $comunes + [
            'ficha' => [
                ['Fecha', self::fecha($manifiesto)],
                ['Bodega', $d['bodega']],
                ['Ruta, vendedor o zona', $d['filtroNombre']],
                $de === null ? ['Facturas', $d['numeros'] ?? '—'] : ['Pedidos', Sublista::cuantos($d['facturas'], $de)],
            ],
            'kpis'         => self::kpis($hoja, $d),
            'parte'        => 'reportes.sublistas.'.($hoja === 'facturas' ? 'facturas' : 'productos'),
            'd'            => $d,
            'verificacion' => $hoja === 'facturas' ? [
                $de === null ? 'Todas las facturas de la lista van en el camión' : 'Todos los pedidos de la lista van en el camión',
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
     * La bitácora: cada pedido a detalle (lo que pidió, lo que salió, lo que
     * se entregó y quién lo cambió), todo lo que se hizo en el manifiesto y
     * quién, y por persona. Al final, observaciones y firmas.
     *
     * @return array<string, mixed>
     */
    private static function bitacora(User $usuario, Manifiesto $manifiesto): array
    {
        $d = BitacoraDelManifiesto::datos($manifiesto);
        $pedidos = $d['pedidos'];
        $cuantos = fn (string ...$estados): int => count(array_filter($pedidos, fn (array $p): bool => in_array($p['estado'], $estados, true)));
        $cambiados = array_sum(array_column($pedidos, 'cambiados'));
        $devoluciones = array_sum(array_map(fn (array $p): int => count($p['devoluciones']), $pedidos));
        // La general (la que cierra el manifiesto), no las de solo un vendedor.
        $liquidacion = Carga::query()->with('liquidador')->where('manifiesto_id', $manifiesto->id)->whereNull('vendedor_id')->whereNotNull('liquidada_at')->latest('liquidada_at')->first();

        $como = array_filter([
            $cuantos('entregada', 'se_lo_llevo') > 0 ? $cuantos('entregada', 'se_lo_llevo').' entregados' : null,
            $cuantos('no_entregada') > 0 ? $cuantos('no_entregada').' no se entregaron' : null,
            $cuantos('anulado') > 0 ? $cuantos('anulado').' anulados' : null,
            $cuantos('pendiente', 'validado', 'en_ruta') > 0 ? $cuantos('pendiente', 'validado', 'en_ruta').' sin liquidar' : null,
        ]);

        return [
            'titulo'    => 'Bitácora del manifiesto',
            'membrete'  => Membrete::actual(),
            'documento' => ['etiqueta' => 'Manifiesto', 'numero' => $manifiesto->codigo],
            'usuario'   => $usuario->name,
            'ficha'     => [
                ['Pedidos del', self::fecha($manifiesto)],
                ['Bodega', $manifiesto->bodega->nombre],
                ['Estado', $manifiesto->liquidado_at === null ? 'Abierto' : 'Liquidado el '.$manifiesto->liquidado_at->format('d/m/Y h:i a')],
                ['Liquidó', $liquidacion?->liquidador === null ? '—' : $liquidacion->liquidador->name],
            ],
            'kpis' => [
                ['etiqueta' => 'Pedidos', 'valor' => number_format(count($pedidos)), 'nota' => $como === [] ? 'ninguno' : implode(' · ', $como)],
                ['etiqueta' => 'Productos cambiados', 'valor' => number_format($cambiados), 'nota' => 'en la preventa, al validar o corregir', 'tono' => $cambiados > 0 ? 'cambio' : null],
                ['etiqueta' => 'Devoluciones', 'valor' => lempiras(array_sum(array_column($pedidos, 'devolvio'))), 'nota' => match ($devoluciones) {
                    0       => 'ninguna',
                    1       => '1 devolución',
                    default => "{$devoluciones} devoluciones",
                }, 'tono' => $devoluciones > 0 ? 'alerta' : null],
                ['etiqueta' => 'Personas', 'valor' => number_format(count($d['personas'])), 'nota' => number_format($d['movimientos']).' movimientos'],
                self::cuadre($liquidacion),
            ],
            'parte'        => 'reportes.sublistas.bitacora',
            'd'            => $d,
            'verificacion' => [],
            'firmas'       => ['Encargado de bodega · Nombre y firma', 'Revisó · Nombre y firma', 'Fecha de revisión'],
        ];
    }

    /**
     * El cuadro del cuadre en la bitácora: cuadra, falta o sobra (o sin liquidar).
     *
     * @return array{etiqueta: string, valor: string, nota: string, tono: string|null}
     */
    private static function cuadre(?Carga $liquidacion): array
    {
        if ($liquidacion === null) {
            return ['etiqueta' => 'Cuadre', 'valor' => 'Sin liquidar', 'nota' => 'todavía no se liquida', 'tono' => null];
        }

        $diferencia = round((float) $liquidacion->diferencia, 2);
        $nota = 'debía traer '.lempiras((float) $liquidacion->debe_traer);

        return match (true) {
            abs($diferencia) < CuentaCarga::REDONDEO => ['etiqueta' => 'Cuadre', 'valor' => 'Cuadra', 'nota' => $nota, 'tono' => 'total'],
            $diferencia < 0                          => ['etiqueta' => 'Cuadre', 'valor' => 'Falta '.lempiras(abs($diferencia)), 'nota' => $nota, 'tono' => 'alerta'],
            default                                  => ['etiqueta' => 'Cuadre', 'valor' => 'Sobra '.lempiras($diferencia), 'nota' => $nota, 'tono' => 'alerta'],
        };
    }

    /**
     * El resumen de las facturas del manifiesto.
     *
     * @return array<string, mixed>
     */
    private static function resumen(User $usuario, Manifiesto $manifiesto): array
    {
        $d = ResumenDelDia::delManifiesto($usuario, $manifiesto);

        return [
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

    /**
     * El resumen de los pedidos del manifiesto que todavía no tienen factura
     * (Pendiente o Validado): lo que va a llevar cada factura.
     *
     * @return array<string, mixed>
     */
    private static function resumenDePedidos(User $usuario, Manifiesto $manifiesto, EstadoPedido $de): array
    {
        $d = ResumenDelDia::dePedidos($usuario, $manifiesto, $de);
        $cuantos = count($d['pedidos']);

        return [
            'ficha' => [
                ['Fecha', self::fecha($manifiesto)],
                ['Bodega', $d['bodega']],
                ['Pedidos', Sublista::cuantos($cuantos, $de)],
                ['Facturas', 'Todavía sin imprimir'],
            ],
            'kpis' => [
                ['etiqueta' => 'Pedidos', 'valor' => number_format($cuantos), 'nota' => Sublista::estado($de, $cuantos)],
                ['etiqueta' => 'A crédito', 'valor' => number_format($d['credito']), 'nota' => $d['credito'] === 1 ? 'pedido' : 'pedidos'],
                ['etiqueta' => 'Exento', 'valor' => 'L '.number_format($d['exento'], 2), 'nota' => 'sin ISV'],
                ['etiqueta' => 'ISV 15 %', 'valor' => 'L '.number_format($d['isv'], 2), 'nota' => 'de lo gravado'],
                ['etiqueta' => 'Total por facturar', 'valor' => 'L '.number_format($d['total'], 2), 'nota' => 'con ISV', 'tono' => 'total'],
            ],
            'parte'        => 'reportes.sublistas.resumen-pedidos',
            'd'            => $d,
            'verificacion' => [
                'Están todos los pedidos del manifiesto',
                'Los pedidos a crédito están autorizados',
                'El total cuadra con la sublista de facturas',
                'Se reportaron diferencias al encargado (si aplica)',
            ],
            'firmas' => ['Elaboró · Nombre y firma', 'Revisó · Nombre y firma', 'Fecha de revisión'],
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
    public static function kpis(string $hoja, array $d): array
    {
        $estado = $d['estado'];
        $total = ['etiqueta' => 'Total general', 'valor' => 'L '.number_format($d['total'], 2), 'nota' => 'con ISV, sin bonificaciones', 'tono' => 'total'];

        if ($hoja === 'facturas') {
            $cuales = match (true) {
                $d['conRegalo'] > 0 => number_format($d['conRegalo']).' con bonificación',
                $estado === null    => 'vigentes',
                default             => Sublista::estado($estado, $d['facturas']),
            };

            return [
                ['etiqueta' => $estado === null ? 'Facturas' : 'Pedidos', 'valor' => number_format($d['facturas']), 'nota' => $cuales],
                ['etiqueta' => 'Rutas', 'valor' => number_format(count($d['rutas'])), 'nota' => number_format($d['vendedores']).' '.($d['vendedores'] === 1 ? 'vendedor' : 'vendedores')],
                ['etiqueta' => 'Clientes', 'valor' => number_format($d['clientes']), 'nota' => 'a entregar'],
                $total,
            ];
        }

        $kpis = [
            ['etiqueta' => 'Productos', 'valor' => number_format(count($d['productos'])), 'nota' => 'en '.number_format($d['facturas']).' '.($estado === null ? 'factura' : 'pedido').($d['facturas'] === 1 ? '' : 's')],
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
