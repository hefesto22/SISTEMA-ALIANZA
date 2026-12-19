<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * Los productos de Rosa Valle de la factura 000-002-01-00639686 (17/12/2026)
 * que no estaban en hosana, para Ocotepeque
 * (database/seeders/data/hosana/ocotepeque-rosa-valle-2026-12-19.json;
 * 19/12/2026, pedido del cliente; el Andys sí estaba). Igual que
 * ProductosNuevosSantaBarbaraAlianzaSeeder, con el proveedor por su código
 * (500015, ROSA VALLE), sin precio (en 0, sin fijo) y sin stock infinito:
 * entran con la compra, que les pone el costo y el precio con el % de su
 * categoría. Se venden solo en Ocotepeque.
 *
 * Uso (solo en hosana): php artisan db:seed --class=ProductosRosaValleOcotepequeHosanaSeeder --force
 */
class ProductosRosaValleOcotepequeHosanaSeeder extends ProductosNuevosSantaBarbaraAlianzaSeeder
{
    protected string $archivo = 'seeders/data/hosana/ocotepeque-rosa-valle-2026-12-19.json';
}
