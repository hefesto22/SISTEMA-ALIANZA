<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Models\Bodega;
use App\Models\Configuracion;
use App\Models\Producto;

/**
 * Cómo se lleva el inventario:
 *
 *  - Stock infinito (para facturar aunque no se haya cargado el inventario):
 *    se vende y se despacha sin límite, y lo de las ventas no mueve la
 *    existencia (despachar, corregir, devolver, órdenes de cambio, abrir
 *    cajas para despachar). Las compras, las entradas, las bajas y los
 *    conteos sí la mueven: así se carga el inventario antes de apagarlo.
 *    Puede ser de:
 *     - la bodega entera (Administración → Bodegas: todos sus productos);
 *     - un producto en todas las bodegas (Productos y precios,
 *       Producto::$stock_infinito);
 *     - un producto solo en una bodega (Inventario → Productos y
 *       existencias, producto_bodega; StockInfinitoEnBodega).
 *    Vale con cualquiera. Lo del producto se ve con sinLimite().
 *  - Sin stock infinito: se descuenta todo; con "No despachar más de lo que
 *    hay" (Configuración) no se despacha más de lo que hay; sin eso, la
 *    existencia puede quedar en negativo.
 */
final class ModoInventario
{
    /**
     * La bodega entera está con stock infinito.
     */
    public static function stockInfinito(int $bodegaId): bool
    {
        return (bool) Bodega::query()->whereKey($bodegaId)->value('stock_infinito');
    }

    /**
     * Las bodegas con stock infinito (para el teléfono, que cambia de bodega sin preguntar).
     *
     * @return list<int>
     */
    public static function bodegas(): array
    {
        return array_values(array_map(intval(...), Bodega::query()->where('stock_infinito', true)->pluck('id')->all()));
    }

    /**
     * Si en esa bodega no se deja despachar más de lo que hay (los productos
     * con stock infinito nunca tienen límite: eso se ve producto por producto).
     */
    public static function controla(int $bodegaId): bool
    {
        return Configuracion::actual()->controlar_existencias && ! self::stockInfinito($bodegaId);
    }

    /**
     * De esos productos, los que se venden sin límite en la bodega: con stock
     * infinito en todas las bodegas o solo en esa. A cada uno le deja puesto
     * si lo tiene en la bodega (Producto::$sinLimiteEnBodega), para leerlo
     * después con $producto->sinLimite(). Sin bodega, solo el de todas.
     *
     * @param iterable<Producto> $productos
     *
     * @return list<int>
     */
    public static function sinLimite(iterable $productos, ?int $bodegaId): array
    {
        $productos = iterator_to_array($productos, false);
        $ids = array_values(array_unique(array_map(fn (Producto $producto): int => $producto->id, $productos)));

        $enLaBodega = $bodegaId === null ? [] : StockInfinitoEnBodega::de($bodegaId, $ids);

        $sinLimite = [];

        foreach ($productos as $producto) {
            $producto->sinLimiteEnBodega = in_array($producto->id, $enLaBodega, true);

            if ($producto->sinLimite()) {
                $sinLimite[$producto->id] = $producto->id;
            }
        }

        return array_values($sinLimite);
    }

    /**
     * Para ordenar en SQL los productos (la tabla o una subconsulta que se
     * llame "productos"): si se venden sin límite en la bodega.
     *
     * @return array{0: literal-string, 1: list<int>} el SQL y sus valores
     */
    public static function sqlSinLimite(?int $bodegaId): array
    {
        if ($bodegaId === null) {
            return ['productos.stock_infinito', []];
        }

        return [
            '(productos.stock_infinito OR EXISTS (SELECT 1 FROM producto_bodega sl WHERE sl.producto_id = productos.id AND sl.bodega_id = ? AND sl.stock_infinito))',
            [$bodegaId],
        ];
    }
}
