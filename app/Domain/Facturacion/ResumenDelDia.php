<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Domain\Reportes\Sublista;
use App\Enums\EstadoPedido;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Resumen de las facturas de un manifiesto (los pedidos de un día de una
 * bodega), para cuadrar: todas sus facturas en el orden de su número, con
 * el total de las vigentes, lo exento, lo gravado y el ISV. Las anuladas
 * salen en la lista (su número se usó) pero no suman; cada una dice cuándo
 * se anuló y cuál la sustituye, y la que sustituye dice a cuál (con su
 * manifiesto, si es de otro). Solo lo que el usuario ve
 * (Factura::visiblesPara).
 *
 * En Pendiente y Validado, que todavía no tienen factura, el resumen es de
 * esos pedidos (dePedidos): cada uno con lo que va a llevar su factura.
 *
 * Hoja: App\Http\Controllers\ManifiestoController (?hoja=resumen).
 *
 * @phpstan-type ResumenPedido array{numero: string, cliente: string, ruta: string|null, vendedor: string, vendedorNombre: string, exento: float, gravado: float, isv: float, total: float, notas: list<string>}
 */
final class ResumenDelDia
{
    /**
     * @return array{
     *     manifiesto: string,
     *     dia: string,
     *     fecha: string,
     *     fechaCorta: string,
     *     bodega: string,
     *     facturas: list<Factura>,
     *     vigentes: int,
     *     anuladas: int,
     *     sustituciones: int,
     *     copias: int,
     *     exento: float,
     *     gravado: float,
     *     isv: float,
     *     total: float,
     *     numeros: string|null,
     * }
     */
    public static function delManifiesto(User $usuario, Manifiesto $manifiesto): array
    {
        $facturas = Factura::query()
            ->visiblesPara($usuario)
            ->where('facturas.manifiesto_id', $manifiesto->id)
            ->with([
                'pedido:id,numero,vendedor_id',
                'pedido.vendedor:id,name,codigo',
                'reemplazo:id,reemplaza_a_id,numero,fecha_emision,manifiesto_id',
                'reemplazo.manifiesto:id,codigo',
                'reemplazaA:id,numero,fecha_emision,manifiesto_id',
                'reemplazaA.manifiesto:id,codigo',
            ])
            ->orderBy('facturas.numero')
            ->get();

        $vigentes = $facturas->reject(fn (Factura $factura): bool => $factura->estaAnulada());
        $suma = fn (string $campo): float => round((float) $vigentes->sum($campo), 2);
        $dia = $manifiesto->fecha->toDateString();

        return [
            'manifiesto'    => $manifiesto->codigo,
            'dia'           => $dia,
            'fecha'         => self::fechaLarga($dia),
            'fechaCorta'    => $manifiesto->fecha->format('d/m/Y'),
            'bodega'        => $manifiesto->bodega->nombre,
            'facturas'      => array_values($facturas->all()),
            'vigentes'      => $vigentes->count(),
            'anuladas'      => $facturas->count() - $vigentes->count(),
            'sustituciones' => $vigentes->whereNotNull('reemplaza_a_id')->count(),
            'copias'        => (int) $facturas->sum(fn (Factura $factura): int => max(0, $factura->impresiones - 1)),
            'exento'        => $suma('importe_exento'),
            'gravado'       => $suma('importe_gravado'),
            'isv'           => $suma('isv'),
            'total'         => $suma('total'),
            'numeros'       => self::numeros($facturas->first()?->numero, $facturas->last()?->numero),
        ];
    }

    /**
     * Los pedidos del manifiesto que todavía no tienen factura (Pendiente o
     * Validado), del más viejo al más nuevo, cada uno con lo exento, lo
     * gravado, el ISV y el total que va a llevar su factura
     * (EmitirFactura::importes) y la ruta que va a llevar; y la suma.
     *
     * @return array{
     *     manifiesto: string,
     *     dia: string,
     *     fecha: string,
     *     fechaCorta: string,
     *     bodega: string,
     *     estado: EstadoPedido,
     *     pedidos: list<ResumenPedido>,
     *     credito: int,
     *     enBodega: int,
     *     exento: float,
     *     gravado: float,
     *     isv: float,
     *     total: float,
     * }
     */
    public static function dePedidos(User $usuario, Manifiesto $manifiesto, EstadoPedido $estado): array
    {
        $pedidos = [];
        $credito = 0;
        $enBodega = 0;

        foreach (Sublista::pedidosDe($usuario, $manifiesto, $estado, ['items']) as $pedido) {
            [$exento, $gravado] = EmitirFactura::importes($pedido);
            $credito += $pedido->a_credito ? 1 : 0;
            $enBodega += $pedido->se_lo_lleva ? 1 : 0;
            $vendedor = $pedido->vendedor;
            $pedidos[] = [
                'numero'         => (string) $pedido->numero,
                'cliente'        => $pedido->cliente->nombre,
                'ruta'           => $pedido->ruta?->codigo(),
                'vendedor'       => filled($vendedor->codigo) ? (string) $vendedor->codigo : Str::limit($vendedor->name, 14, '…'),
                'vendedorNombre' => $vendedor->name,
                'exento'         => $exento,
                'gravado'        => $gravado,
                'isv'            => $pedido->isv,
                'total'          => $pedido->total,
                'notas'          => array_values(array_filter([
                    $pedido->a_credito ? 'A crédito' : null,
                    $pedido->se_lo_lleva ? 'Venta en bodega: se lo llevó' : null,
                    $pedido->fuera_de_ruta ? 'Fuera de ruta' : null,
                ])),
            ];
        }

        $suma = fn (string $campo): float => round((float) array_sum(array_column($pedidos, $campo)), 2);
        $dia = $manifiesto->fecha->toDateString();

        return [
            'manifiesto' => $manifiesto->codigo,
            'dia'        => $dia,
            'fecha'      => self::fechaLarga($dia),
            'fechaCorta' => $manifiesto->fecha->format('d/m/Y'),
            'bodega'     => $manifiesto->bodega->nombre,
            'estado'     => $estado,
            'pedidos'    => $pedidos,
            'credito'    => $credito,
            'enBodega'   => $enBodega,
            'exento'     => $suma('exento'),
            'gravado'    => $suma('gravado'),
            'isv'        => $suma('isv'),
            'total'      => $suma('total'),
        ];
    }

    /**
     * "000-999-01 · del 4106 al 4142" (de CAI distintos, los números completos).
     */
    private static function numeros(?string $desde, ?string $hasta): ?string
    {
        if ($desde === null || $hasta === null) {
            return null;
        }

        $rango = DiaDeFacturacion::rango($desde, $hasta);

        return str_contains($rango, '-') ? "del {$rango}" : substr($desde, 0, 10)." · del {$rango}";
    }

    /**
     * "miércoles 18 de noviembre de 2026".
     */
    public static function fechaLarga(string $dia): string
    {
        $fecha = CarbonImmutable::parse($dia);
        $enEspanol = $fecha->locale('es');

        return $enEspanol instanceof CarbonImmutable
            ? $enEspanol->isoFormat('dddd D [de] MMMM [de] YYYY')
            : $fecha->format('d/m/Y');
    }
}
