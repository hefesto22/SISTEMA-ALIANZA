<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * Escoba, Bebida Volt y Alka Ice manzana y uva para Santa Bárbara en
 * alianza (database/seeders/data/alianza/santa-barbara-nuevos-2026-12-19.json;
 * 19/12/2026: Ana Ivett confirmó que son de INVERSIONES 4A). Igual que
 * ProductosNuevosSantaBarbaraAlianzaSeeder, pero sin precio: quedan en 0
 * hasta que ella se los ponga en el panel, cada uno con su tipo de producto.
 *
 * Uso: php artisan db:seed --class=Productos4ASantaBarbaraAlianzaSeeder --force
 */
class Productos4ASantaBarbaraAlianzaSeeder extends ProductosNuevosSantaBarbaraAlianzaSeeder
{
    protected string $archivo = 'seeders/data/alianza/santa-barbara-nuevos-2026-12-19.json';
}
