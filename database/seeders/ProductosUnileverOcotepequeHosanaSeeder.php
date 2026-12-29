<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * Los productos de Unilever que mandó el cliente en una foto y no estaban
 * en hosana, para Ocotepeque
 * (database/seeders/data/hosana/ocotepeque-unilever-2026-12-29.json;
 * 29/12/2026): el EGO GL ATTRAC 450, seis REXONA y dos DOVE de leche
 * de coco. Con el proveedor por su código (1, UNILEVER HONDURAS),
 * costo y precio en 0 (sin fijo) y con stock infinito; se venden solo en
 * Ocotepeque. En la preventa no se pueden agregar hasta que les pongan
 * precio en Productos y precios. El HELLMANNS SANDWICH SPREAD de la lista
 * ya estaba: no se toca.
 *
 * Uso (solo en hosana): php artisan db:seed --class=ProductosUnileverOcotepequeHosanaSeeder --force
 */
class ProductosUnileverOcotepequeHosanaSeeder extends ProductosNuevosSantaBarbaraAlianzaSeeder
{
    protected string $archivo = 'seeders/data/hosana/ocotepeque-unilever-2026-12-29.json';
}
