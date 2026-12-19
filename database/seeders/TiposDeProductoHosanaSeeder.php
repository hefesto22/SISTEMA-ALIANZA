<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * El tipo de cada producto de hosana (database/seeders/data/hosana/tipos.json;
 * 2026-12-19, pedido del cliente: la sublista por tipo, sin el proveedor, en
 * los dos sistemas): 22 tipos para 934 productos (los de su catálogo, los
 * nuevos de Santa Bárbara y los del conteo de Ocotepeque). Igual que el de
 * alianza: por código y descripción, y no toca el que ya tiene tipo.
 *
 * Uso: php artisan db:seed --class=TiposDeProductoHosanaSeeder --force
 */
class TiposDeProductoHosanaSeeder extends TiposDeProductoAlianzaSeeder
{
    protected string $archivo = 'seeders/data/hosana/tipos.json';
}
