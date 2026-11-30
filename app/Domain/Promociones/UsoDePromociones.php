<?php

declare(strict_types=1);

namespace App\Domain\Promociones;

use App\Enums\EstadoPedido;
use App\Models\PedidoItem;
use App\Models\Promocion;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Cuánto se ha regalado de cada promoción con tope (las del plan del
 * proveedor): las unidades de sus bonificaciones en pedidos que no están
 * anulados, en la presentación del regalo.
 *
 *  - Entregadas: en pedidos ya impresos (facturados).
 *  - Comprometidas: en pedidos pendientes o por imprimir: se apartan desde
 *    que se guarda la preventa, para que dos vendedores no ofrezcan las
 *    mismas. Si el pedido se anula o se corrige, regresan.
 *  - Quedan: el tope menos las dos (nunca menos de 0).
 *
 * Con el tope repartido por bodega (Promocion::topes), en una bodega cuenta
 * lo suyo: su parte del tope y lo regalado en pedidos de esa bodega. Sin
 * bodega (o sin reparto), el total.
 *
 * Validado, cuenta lo que sale (cantidad_despachada); si no, lo pedido.
 */
final class UsoDePromociones
{
    /**
     * Unidades de regalo que ya tomó cada promoción, sin contar las de
     * $sinPedido (el que se está calculando); con $bodegaId, solo en pedidos
     * de esa bodega. [promocion_id => unidades]
     *
     * @param array<int> $promociones
     *
     * @return array<int, int>
     */
    public static function usadas(array $promociones, ?int $sinPedido = null, ?int $bodegaId = null): array
    {
        if ($promociones === []) {
            return [];
        }

        $usadas = [];
        $filas = self::consulta($promociones, $sinPedido)
            ->when($bodegaId !== null, fn (QueryBuilder $query): QueryBuilder => $query->where('pedidos.bodega_id', $bodegaId))
            ->selectRaw('pedido_items.promocion_id, SUM(COALESCE(pedido_items.cantidad_despachada, pedido_items.cantidad)) AS unidades')
            ->groupBy('pedido_items.promocion_id')
            ->get();

        foreach ($filas as $fila) {
            $usadas[(int) $fila->promocion_id] = (int) $fila->unidades;
        }

        return $usadas;
    }

    /**
     * Entregadas y comprometidas de cada promoción en cada bodega.
     * [promocion_id => [bodega_id => uso]]
     *
     * @param array<int> $promociones
     *
     * @return array<int, array<int, array{entregadas: int, comprometidas: int}>>
     */
    public static function detallePorBodega(array $promociones): array
    {
        if ($promociones === []) {
            return [];
        }

        $detalle = [];
        $impreso = EstadoPedido::Impreso->value;

        $filas = self::consulta($promociones)
            ->selectRaw(
                'pedido_items.promocion_id, pedidos.bodega_id, '
                .'SUM(CASE WHEN pedidos.estado = ? THEN COALESCE(pedido_items.cantidad_despachada, pedido_items.cantidad) ELSE 0 END) AS entregadas, '
                .'SUM(CASE WHEN pedidos.estado = ? THEN 0 ELSE COALESCE(pedido_items.cantidad_despachada, pedido_items.cantidad) END) AS comprometidas',
                [$impreso, $impreso],
            )
            ->groupBy('pedido_items.promocion_id', 'pedidos.bodega_id')
            ->get();

        foreach ($filas as $fila) {
            $detalle[(int) $fila->promocion_id][(int) $fila->bodega_id] = ['entregadas' => (int) $fila->entregadas, 'comprometidas' => (int) $fila->comprometidas];
        }

        return $detalle;
    }

    /**
     * Lo que queda de regalo en cada promoción con tope, sin contar lo de
     * $sinPedido. Con $bodegaId y el tope repartido, lo que le queda a esa
     * bodega. Las que no tienen tope no salen. [promocion_id => quedan]
     *
     * @param iterable<Promocion> $promociones
     *
     * @return array<int, int>
     */
    public static function disponibles(iterable $promociones, ?int $sinPedido = null, ?int $bodegaId = null): array
    {
        $todas = [];
        $deLaBodega = [];

        foreach ($promociones as $promocion) {
            if (! $promocion->tieneTope()) {
                continue;
            }

            if ($bodegaId !== null && $promocion->repartidoPorBodega()) {
                $deLaBodega[$promocion->id] = $promocion->topeEn($bodegaId);
            } else {
                $todas[$promocion->id] = (int) $promocion->tope_unidades;
            }
        }

        $usadas = self::usadas(array_keys($todas), $sinPedido) + self::usadas(array_keys($deLaBodega), $sinPedido, $bodegaId);
        $disponibles = [];

        foreach ($todas + $deLaBodega as $id => $tope) {
            $disponibles[$id] = max(0, $tope - ($usadas[$id] ?? 0));
        }

        return $disponibles;
    }

    /**
     * Las bonificaciones de esas promociones en pedidos que no están anulados.
     *
     * @param array<int> $promociones
     */
    private static function consulta(array $promociones, ?int $sinPedido = null): QueryBuilder
    {
        return PedidoItem::query()
            ->toBase()
            ->join('pedidos', 'pedidos.id', '=', 'pedido_items.pedido_id')
            ->whereIn('pedido_items.promocion_id', $promociones)
            ->where('pedido_items.bonificacion', true)
            ->where('pedidos.estado', '!=', EstadoPedido::Anulado->value)
            ->when($sinPedido !== null, fn (QueryBuilder $query): QueryBuilder => $query->where('pedido_items.pedido_id', '!=', $sinPedido));
    }
}
