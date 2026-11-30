<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Models\Bodega;
use App\Models\Configuracion;

/**
 * Cómo lleva el inventario cada bodega:
 *
 *  - Stock infinito (Administración → Bodegas; para facturar aunque no se
 *    haya cargado su inventario): se vende y se despacha sin límite, y lo
 *    de las ventas no mueve la existencia (despachar, corregir, devolver,
 *    órdenes de cambio, abrir cajas para despachar). Las compras y los
 *    conteos (Inventario → Kárdex) sí la mueven: así se carga el inventario
 *    antes de apagarlo.
 *  - Sin stock infinito: se descuenta todo; con "No despachar más de lo que
 *    hay" (Configuración) no se despacha más de lo que hay; sin eso, la
 *    existencia puede quedar en negativo.
 */
final class ModoInventario
{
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
     * Si en esa bodega no se deja despachar más de lo que hay.
     */
    public static function controla(int $bodegaId): bool
    {
        return Configuracion::actual()->controlar_existencias && ! self::stockInfinito($bodegaId);
    }
}
