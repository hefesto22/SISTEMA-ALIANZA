<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * En hosana el vendedor de Pedidos → «Bonificación extra» es DISTRIBUIDORA
 * HOSANA, no LENIN AQUINO, que es solo de alianza (2026-12-29, pedido del
 * cliente). Igual que VendedorBonificacionesExtraSeeder: si ya está el de
 * código BONIF (el LENIN AQUINO que quedó en hosana), se le cambia el nombre
 * y sigue siendo el mismo usuario, con sus bonificaciones.
 *
 * Uso (solo en hosana): php artisan db:seed --class=VendedorBonificacionesExtraHosanaSeeder --force
 */
class VendedorBonificacionesExtraHosanaSeeder extends VendedorBonificacionesExtraSeeder
{
    public const NOMBRE_HOSANA = 'DISTRIBUIDORA HOSANA';

    protected string $nombre = self::NOMBRE_HOSANA;
}
