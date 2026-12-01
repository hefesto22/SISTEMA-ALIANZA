<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * El proveedor, las categorías, los productos y los precios de Alianza
 * (2026-12-01): EDT Honduras, de su Excel "Cálculo de precios" (la hoja
 * "Pedido EDTH") ya normalizado en database/seeders/data/alianza/
 * (proveedores.json y catalogo.json). Por unidad y sin ISV: el precio es el
 * PVD de EDT y el costo, el PVD menos 15 % (cada categoría con 15 %). Si un
 * código se repite en la hoja, va el de más abajo (el más nuevo).
 *
 * Igual que CatalogoSeeder, solo CREA lo que no existe (el proveedor sí se
 * pone al día por código). Para dejar alianza solo con esto, antes:
 * php artisan datos:empezar-de-cero.
 *
 * Uso: php artisan db:seed --class=CatalogoAlianzaSeeder --force
 */
class CatalogoAlianzaSeeder extends CatalogoSeeder
{
    protected string $archivo = 'seeders/data/alianza/catalogo.json';

    public function run(): void
    {
        $cuantos = ProveedorSeeder::desde('seeders/data/alianza/proveedores.json');
        $this->command?->info('✓ Proveedores: '.$cuantos);

        parent::run();
    }
}
