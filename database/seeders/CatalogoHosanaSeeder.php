<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * Los proveedores, categorías, productos y precios de Hosana (2026-12-01),
 * de sus Excel "Cálculo de precios" ya normalizados en
 * database/seeders/data/hosana/ (proveedores.json y catalogo.json), con el
 * precio más nuevo de cada producto:
 *
 *  - Unilever y DCASA: los productos de sus Excel; el precio, del Excel más
 *    nuevo que lo trae (el de septiembre de Unilever, el de agosto de DCASA).
 *  - MERHONSA: el del 24 de noviembre; los que solo están en el del 3 de
 *    noviembre van con su costo y el % de hoy de su categoría.
 *  - Surtidora: los códigos nuevos de SABA (E103…) en lugar de los viejos.
 *  - Rosa Valle: sin las filas de SABA que traía de la plantilla.
 *
 * Igual que CatalogoSeeder, solo CREA lo que no existe (los proveedores sí
 * se ponen al día por código).
 *
 * Uso: php artisan db:seed --class=CatalogoHosanaSeeder --force
 */
class CatalogoHosanaSeeder extends CatalogoSeeder
{
    protected string $archivo = 'seeders/data/hosana/catalogo.json';

    public function run(): void
    {
        $cuantos = ProveedorSeeder::desde('seeders/data/hosana/proveedores.json');
        $this->command?->info('✓ Proveedores: '.$cuantos);

        parent::run();
    }
}
