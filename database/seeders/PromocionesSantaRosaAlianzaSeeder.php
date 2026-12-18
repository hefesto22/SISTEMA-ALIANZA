<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * Las promociones de EDT que tiene Santa Rosa de Copán en el sistema
 * anterior, en alianza (pedido del cliente, 18/12/2026: "son las mismas,
 * solo que con estas cantidades", con el bono disponible):
 * database/seeders/data/alianza/promociones-santa-rosa.json.
 *
 * Igual que PromocionesOcotepequeAlianzaSeeder: un plan de EDT HONDURAS
 * aparte (diciembre), cada línea solo para Santa Rosa (las otras bodegas
 * en 0), y la bonificación a las preventas pendientes que ya cumplen.
 *
 * Uso: php artisan db:seed --class=PromocionesSantaRosaAlianzaSeeder --force
 */
class PromocionesSantaRosaAlianzaSeeder extends PromocionesOcotepequeAlianzaSeeder
{
    protected string $archivo = 'seeders/data/alianza/promociones-santa-rosa.json';
}
