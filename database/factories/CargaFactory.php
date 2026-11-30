<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Bodega;
use App\Models\Carga;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Carga de antes (con quién salió), por liquidar, de hoy y sin facturas.
 * Las liquidaciones de los manifiestos las abre
 * App\Domain\Cargas\LiquidacionDelManifiesto.
 *
 * @extends Factory<Carga>
 */
class CargaFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'bodega_id'     => Bodega::factory(),
            'fecha'         => today()->toDateString(),
            'repartidor_id' => User::factory(),
            'estado'        => 'en_ruta',
            'total_carga'   => 0,
        ];
    }
}
