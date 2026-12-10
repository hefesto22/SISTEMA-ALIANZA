<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * Lo que se vende en Santa Bárbara (SB) en hosana, de la lista de conteo
 * del 01/12/2026 que mandó el cliente, armada en
 * database/seeders/data/hosana/santa-barbara.json: 159 productos (96 que ya
 * existían y 63 nuevos, de SB-0001 a SB-0063), con los proveedores nuevos
 * CORPORACION WALLYS, EMELY GLOBAL y DILIMPORT. VOLT no se subió (la lista
 * no dice el proveedor). Lo demás, en ListaDeBodegaSeeder.
 *
 * Uso: php artisan db:seed --class=SantaBarbaraHosanaSeeder --force
 */
class SantaBarbaraHosanaSeeder extends ListaDeBodegaSeeder
{
    protected string $archivo = 'seeders/data/hosana/santa-barbara.json';
}
