<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * Lo que se vende en Santa Bárbara (SB) en alianza, de la lista de conteo
 * del 01/12/2026 que mandó el cliente, armada en
 * database/seeders/data/alianza/santa-barbara.json: 60 productos (21 de EDT
 * que ya existían y 39 nuevos, de SB-0001 a SB-0039), con los proveedores
 * nuevos DIA, INVERSIONES 4A y DILIMPORT. Lo demás, en ListaDeBodegaSeeder.
 *
 * Uso: php artisan db:seed --class=SantaBarbaraAlianzaSeeder --force
 */
class SantaBarbaraAlianzaSeeder extends ListaDeBodegaSeeder
{
    protected string $archivo = 'seeders/data/alianza/santa-barbara.json';
}
