<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * ENERGETICOS RAPTOR TORN 473 (28002958) en alianza
 * (database/seeders/data/alianza/raptor-torn-2026-12-28.json; 28/12/2026,
 * pedido del cliente: estaba en el sistema viejo y no aquí). De EDT HONDURAS
 * (500016), categoría Raptor, CJ24 y exenta, como sus hermanas de lata 473.
 * Igual que ProductosNuevosSantaBarbaraAlianzaSeeder, pero para todas las
 * bodegas activas: sin precio ni costo (en 0, sin fijo) y con stock
 * infinito. No sale en la preventa hasta que le pongan el precio.
 *
 * Uso (solo en alianza): php artisan db:seed --class=ProductoRaptorTornAlianzaSeeder --force
 */
class ProductoRaptorTornAlianzaSeeder extends ProductosNuevosSantaBarbaraAlianzaSeeder
{
    protected string $archivo = 'seeders/data/alianza/raptor-torn-2026-12-28.json';
}
