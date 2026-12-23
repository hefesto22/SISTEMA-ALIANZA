<?php

declare(strict_types=1);

namespace App\Domain\Creditos;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Enums\TipoDevolucion;
use App\Models\Abono;
use App\Models\Cliente;
use App\Models\Devolucion;
use App\Models\Factura;
use App\Models\Pedido;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * La cuenta a crédito de un cliente. Las ventas a crédito tienen 30 días
 * de plazo (PLAZO) para todos los clientes; sin marcar, la venta es al
 * contado.
 *
 *   debe = sus facturas a crédito vigentes
 *          − lo devuelto con crédito de esas facturas (devoluciones)
 *          − sus abonos (no anulados)
 *
 * Los abonos se aplican de la factura más vieja a la más nueva. Mientras
 * debe algo, o tiene un pedido a crédito que todavía no se factura, se le
 * sigue vendiendo, pero solo al contado: otro a crédito no se le toma, ni se
 * le valida, ni se le pasa, hasta que termine de pagar (impedimento();
 * 2026-12-23, pedido del cliente; antes no se le vendía nada).
 *
 * @phpstan-type FacturaDeCuenta array{id: int, numero: string, fecha: string, vence: string|null, total: float, devuelto: float, abonado: float, saldo: float, diasVencida: int}
 * @phpstan-type EstadoDeCuenta array{facturas: list<FacturaDeCuenta>, abonos: list<Abono>, credito: float, devuelto: float, abonado: float, saldo: float, vencido: float, vence: string|null}
 */
final class CuentaDelCliente
{
    /** Días para pagar una venta a crédito (los mismos para todos los clientes). */
    public const PLAZO = 30;

    /**
     * Cuándo vence una venta a crédito emitida ese día.
     */
    public static function venceEl(?CarbonImmutable $emitida = null): CarbonImmutable
    {
        return ($emitida ?? now()->toImmutable())->startOfDay()->addDays(self::PLAZO);
    }

    /**
     * Lo que debe hoy (lo que pagó de más o le devolvieron de más no cuenta: 0).
     */
    public static function saldo(int $clienteId): float
    {
        $facturas = self::facturasACredito($clienteId);
        $credito = (float) (clone $facturas)->sum('facturas.total');
        $devuelto = (float) Devolucion::query()
            ->where('tipo', TipoDevolucion::Credito->value)
            ->whereIn('pedido_id', (clone $facturas)->select('facturas.pedido_id'))
            ->sum('total');
        $abonado = (float) Abono::query()->vigentes()->where('cliente_id', $clienteId)->sum('monto');

        return max(0.0, round($credito - $devuelto - $abonado, 2));
    }

    /**
     * Por qué no se le puede dar a crédito, o null si se puede. Al contado
     * ($aCredito false) siempre se le vende. A crédito no, si debe algo o
     * ($tambienPedidos) tiene otro pedido a crédito que todavía no se factura.
     */
    public static function impedimento(int $clienteId, ?int $exceptoPedido = null, bool $tambienPedidos = true, bool $aCredito = true): ?string
    {
        if (! $aCredito) {
            return null;
        }

        $nombre = (string) Cliente::query()->whereKey($clienteId)->value('nombre');
        $saldo = self::saldo($clienteId);

        if ($saldo > 0.005) {
            $primera = self::primeraPorPagar($clienteId);

            return "{$nombre} debe ".lempiras($saldo)
                .($primera === null ? '' : " (factura {$primera['numero']}".($primera['vence'] === null ? '' : ', vence el '.$primera['vence']).')')
                .'. A crédito no se le puede dar hasta que termine de pagar; al contado sí se le vende. Los abonos se anotan en Cuentas por cobrar.';
        }

        if (! $tambienPedidos) {
            return null;
        }

        $pendiente = Pedido::query()
            ->where('cliente_id', $clienteId)
            ->where('a_credito', true)
            ->whereIn('estado', [EstadoPedido::Pendiente, EstadoPedido::PorImprimir])
            ->when($exceptoPedido !== null, fn (Builder $q): Builder => $q->whereKeyNot($exceptoPedido))
            ->orderBy('id')
            ->value('numero');

        return $pendiente === null ? null : "{$nombre} tiene el pedido {$pendiente} a crédito sin facturar. Otro a crédito no se le puede dar hasta que pague ese; al contado sí se le vende.";
    }

    /**
     * @throws ReglaNegocioException si se pide a crédito y no se le puede dar (impedimento())
     */
    public static function asegurarQuePuedeComprar(int $clienteId, ?int $exceptoPedido = null, bool $tambienPedidos = true, bool $aCredito = true): void
    {
        $impedimento = self::impedimento($clienteId, $exceptoPedido, $tambienPedidos, $aCredito);

        if ($impedimento !== null) {
            throw new ReglaNegocioException($impedimento);
        }
    }

    /**
     * El estado de cuenta: cada factura a crédito (de la más vieja a la más
     * nueva) con lo devuelto, lo abonado y lo que le queda, cuándo vence y
     * cuántos días lleva vencida; sus abonos (también los anulados, de el
     * más nuevo al más viejo) y los totales.
     *
     * @return EstadoDeCuenta
     */
    public static function estado(Cliente $cliente): array
    {
        $facturas = self::facturasACredito($cliente->id)
            ->orderBy('facturas.fecha_emision')
            ->orderBy('facturas.id')
            ->get(['facturas.id', 'facturas.numero', 'facturas.pedido_id', 'facturas.fecha_emision', 'facturas.vence_el', 'facturas.total']);
        /** @var array<int, float> $devueltoPorPedido */
        $devueltoPorPedido = Devolucion::query()
            ->where('tipo', TipoDevolucion::Credito->value)
            ->whereIn('pedido_id', $facturas->pluck('pedido_id')->all())
            ->groupBy('pedido_id')
            ->selectRaw('pedido_id, SUM(total) AS devuelto')
            ->pluck('devuelto', 'pedido_id')
            ->map(fn (mixed $monto): float => (float) $monto)
            ->all();
        $abonos = Abono::query()->where('cliente_id', $cliente->id)->with(['usuario:id,name', 'anulador:id,name'])->orderByDesc('fecha')->orderByDesc('id')->get();
        $porAplicar = round((float) $abonos->reject(fn (Abono $abono): bool => $abono->estaAnulado())->sum('monto'), 2);
        $hoy = today()->toImmutable();
        $filas = [];
        $totales = ['credito' => 0.0, 'devuelto' => 0.0, 'abonado' => 0.0, 'saldo' => 0.0, 'vencido' => 0.0];
        $vence = null;

        foreach ($facturas as $factura) {
            $devuelto = round($devueltoPorPedido[$factura->pedido_id] ?? 0.0, 2);
            $neto = max(0.0, round($factura->total - $devuelto, 2));
            $abonado = min($neto, $porAplicar);
            $porAplicar = round($porAplicar - $abonado, 2);
            $saldo = round($neto - $abonado, 2);
            $vencida = $saldo > 0.005 && $factura->vence_el !== null && $factura->vence_el->lt($hoy);

            $filas[] = [
                'id'          => $factura->id,
                'numero'      => $factura->numero,
                'fecha'       => $factura->fecha_emision->format('d/m/Y'),
                'vence'       => $factura->vence_el?->format('d/m/Y'),
                'total'       => round($factura->total, 2),
                'devuelto'    => $devuelto,
                'abonado'     => round($abonado, 2),
                'saldo'       => $saldo,
                'diasVencida' => $vencida && $factura->vence_el !== null ? (int) $factura->vence_el->diffInDays($hoy) : 0,
            ];

            $totales['credito'] += $factura->total;
            $totales['devuelto'] += $devuelto;
            $totales['abonado'] += $abonado;
            $totales['saldo'] += $saldo;
            $totales['vencido'] += $vencida ? $saldo : 0.0;

            if ($saldo > 0.005 && $vence === null) {
                $vence = $factura->vence_el?->format('d/m/Y');
            }
        }

        return [
            'facturas' => $filas,
            'abonos'   => array_values($abonos->all()),
            'credito'  => round($totales['credito'], 2),
            'devuelto' => round($totales['devuelto'], 2),
            'abonado'  => round($totales['abonado'], 2),
            'saldo'    => round($totales['saldo'], 2),
            'vencido'  => round($totales['vencido'], 2),
            'vence'    => $vence,
        ];
    }

    /**
     * Los clientes con su cuenta, para la lista de Cuentas por cobrar: lo que
     * se le dio a crédito (credito), lo devuelto, lo abonado, lo que debe
     * (saldo) y cuándo vence la factura más vieja que todavía debe (vence).
     *
     * @param Builder<Cliente> $clientes
     *
     * @return Builder<Cliente>
     */
    public static function conSaldos(Builder $clientes): Builder
    {
        $vigente = EstadoFactura::Vigente->value;
        $credito = TipoDevolucion::Credito->value;
        $deCredito = "FROM facturas f JOIN pedidos p ON p.id = f.pedido_id WHERE p.cliente_id = clientes.id AND f.a_credito = true AND f.estado = '{$vigente}'";
        $devueltoDe = "COALESCE((SELECT SUM(d.total) FROM devoluciones d WHERE d.tipo = '{$credito}' AND d.pedido_id = f.pedido_id), 0)";
        $sqlCredito = "COALESCE((SELECT SUM(f.total) {$deCredito}), 0)";
        $sqlDevuelto = "COALESCE((SELECT SUM({$devueltoDe}) {$deCredito}), 0)";
        $sqlAbonado = 'COALESCE((SELECT SUM(a.monto) FROM abonos a WHERE a.cliente_id = clientes.id AND a.anulado_at IS NULL), 0)';
        // La primera factura cuyo acumulado (sin lo devuelto) pasa de lo abonado: la más vieja que todavía debe.
        $sqlVence = "(SELECT MIN(x.vence_el) FROM (SELECT f.vence_el, SUM(f.total - {$devueltoDe}) OVER (ORDER BY f.fecha_emision, f.id) AS acumulado {$deCredito}) x WHERE x.acumulado > {$sqlAbonado} + 0.005)";

        return $clientes
            ->select('clientes.*')
            ->selectRaw("{$sqlCredito} AS credito")
            ->selectRaw("{$sqlDevuelto} AS devuelto")
            ->selectRaw("{$sqlAbonado} AS abonado")
            ->selectRaw("ROUND({$sqlCredito} - {$sqlDevuelto} - {$sqlAbonado}, 2) AS saldo")
            ->selectRaw("{$sqlVence} AS vence");
    }

    /**
     * Las facturas a crédito vigentes del cliente.
     *
     * @return Builder<Factura>
     */
    private static function facturasACredito(int $clienteId): Builder
    {
        return Factura::query()
            ->where('facturas.a_credito', true)
            ->where('facturas.estado', EstadoFactura::Vigente)
            ->whereIn('facturas.pedido_id', Pedido::query()->where('cliente_id', $clienteId)->select('id'));
    }

    /**
     * La factura más vieja que todavía debe (para el aviso), o null.
     *
     * @return array{numero: string, vence: string|null}|null
     */
    private static function primeraPorPagar(int $clienteId): ?array
    {
        $cliente = Cliente::query()->find($clienteId);

        if ($cliente === null) {
            return null;
        }

        foreach (self::estado($cliente)['facturas'] as $factura) {
            if ($factura['saldo'] > 0.005) {
                return ['numero' => $factura['numero'], 'vence' => $factura['vence']];
            }
        }

        return null;
    }
}
