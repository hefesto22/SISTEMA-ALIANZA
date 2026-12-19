<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Producto;
use App\Models\TipoProducto;
use App\Support\Texto;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * El tipo de cada producto de alianza (database/seeders/data/alianza/tipos.json;
 * 2026-12-19, pedido del cliente: la sublista de productos por tipo, sin
 * importar el proveedor, como en la de Jaremar). Es el de entrada: después
 * se cambia en Productos y precios. El de hosana es TiposDeProductoHosanaSeeder
 * (el mismo, con su archivo).
 *
 *  - Crea los tipos que falten (ABARROTES Y SALSAS, GALLETAS, MASCOTAS…).
 *  - A cada producto le pone el suyo, por su código y su descripción: si la
 *    descripción ya no es esa (otro producto con el mismo código, como los
 *    SB-… de hosana), no lo toca y lo dice.
 *  - Al que ya tiene tipo no se lo cambia: así no se pierde lo que se puso
 *    a mano. Se puede volver a correr.
 *
 * Uso: php artisan db:seed --class=TiposDeProductoAlianzaSeeder --force
 */
class TiposDeProductoAlianzaSeeder extends Seeder
{
    protected string $archivo = 'seeders/data/alianza/tipos.json';

    public function run(): void
    {
        /** @var array{tipos: array<string, list<array{0: string, 1: string}>>} $datos */
        $datos = json_decode(File::get(database_path($this->archivo)), true, flags: JSON_THROW_ON_ERROR);

        DB::transaction(function () use ($datos): void {
            $puestos = 0;
            $yaTenian = 0;
            $otros = [];
            $noEstan = [];

            foreach ($datos['tipos'] as $nombre => $productos) {
                $tipo = TipoProducto::llamado($nombre);

                foreach ($productos as [$codigo, $descripcion]) {
                    $producto = Producto::query()->where('codigo', $codigo)->get()
                        ->first(fn (Producto $p): bool => Texto::clave($p->descripcion) === Texto::clave($descripcion));

                    if ($producto === null) {
                        if (Producto::query()->where('codigo', $codigo)->exists()) {
                            $otros[] = $codigo;
                        } else {
                            $noEstan[] = $codigo;
                        }

                        continue;
                    }

                    if ($producto->tipo_producto_id !== null) {
                        $yaTenian++;

                        continue;
                    }

                    $producto->forceFill(['tipo_producto_id' => $tipo->id])->save();
                    $puestos++;
                }
            }

            $this->command?->info('✓ Tipos de producto: '.count($datos['tipos']).'. Con tipo nuevo: '.$puestos.' productos; ya tenían tipo: '.$yaTenian.'.');

            if ($otros !== []) {
                $this->command?->warn('Con otra descripción (no se tocaron): '.implode(', ', $otros));
            }

            if ($noEstan !== []) {
                $this->command?->warn('No están en este sistema: '.count($noEstan).' ('.implode(', ', array_slice($noEstan, 0, 12)).(count($noEstan) > 12 ? '…' : '').')');
            }
        });
    }
}
