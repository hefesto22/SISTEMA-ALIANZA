<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Qué se hace con el precio de venta de un producto al entrar la compra
 * (2026-12-29, pedido del cliente: «dejar precio de venta actual o ajustar
 * según porcentaje, para que de ahí decidan en cuánto lo seguirán
 * vendiendo»). Se escoge en la compra, por producto. Sin escoger, cada
 * presentación sigue como está: la de precio fijo se queda y la que va con
 * % sale del costo nuevo.
 */
enum PrecioEnCompra: string
{
    /** Se queda en el monto de hoy y queda fijo: las próximas compras no lo mueven. */
    case Dejar = 'dejar';

    /** Sale del costo nuevo con su % y sigue al costo en cada compra. */
    case Ajustar = 'ajustar';

    /**
     * Si la presentación queda con el precio que tiene. Sin precio todavía no
     * hay cuál dejar: sale del costo.
     */
    public static function seDeja(?self $decision, float $precio, bool $fijo): bool
    {
        return $precio > 0 && match ($decision) {
            self::Dejar   => true,
            self::Ajustar => false,
            null          => $fijo,
        };
    }
}
