<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Municipio;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Cliente>
 */
class ClienteFactory extends Factory
{
    /**
     * Sin RTN, con su DNI y su nombre: se le factura cualquier monto (Receptor).
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'nombre'       => 'Pulpería '.fake()->lastName(),
            'propietario'  => fake()->firstName().' '.fake()->lastName(),
            'identidad'    => fake()->numerify('0401#########'),
            'telefono'     => fake()->numerify('9#######'),
            'direccion'    => fake()->streetAddress(),
            'municipio_id' => Municipio::factory(),
            'bodega_id'    => Bodega::factory(),
            'activo'       => true,
        ];
    }

    /**
     * Sin RTN ni DNI: al tomarle un pedido se le piden.
     */
    public function sinDatosParaFacturar(): static
    {
        return $this->state(fn (): array => ['rtn' => null, 'identidad' => null, 'propietario' => null]);
    }
}
