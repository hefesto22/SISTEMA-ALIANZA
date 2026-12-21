<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * Los productos de Alfa y Omega de la factura 000-001-01-00114508
 * (17/12/2026) que no estaban en hosana, para Ocotepeque
 * (database/seeders/data/hosana/ocotepeque-alfa-omega-2026-12-21.json;
 * 21/12/2026, pedido del cliente): FAST CHICHAROS 230 GR, COLGATE PASTA
 * DENTAL TRIPLE ACCION 75ML y PALMOLIVE JABON SANDIA Y LYCHEE. Igual que
 * ProductosRosaValleOcotepequeHosanaSeeder: con el proveedor por su código
 * (500007, ALFA Y OMEGA), sin precio (en 0, sin fijo) y sin stock infinito;
 * entran con la compra, que les pone el costo y el precio con el % de su
 * categoría. Se venden solo en Ocotepeque.
 *
 * Uso (solo en hosana): php artisan db:seed --class=ProductosAlfaOmegaOcotepequeHosanaSeeder --force
 */
class ProductosAlfaOmegaOcotepequeHosanaSeeder extends ProductosNuevosSantaBarbaraAlianzaSeeder
{
    protected string $archivo = 'seeders/data/hosana/ocotepeque-alfa-omega-2026-12-21.json';
}
