<?php

declare(strict_types=1);

namespace Database\Seeders;

/**
 * Grupos de comisión de Alianza (2026-12-09, pedido del cliente: las metas
 * de los vendedores no subían porque las categorías de EDT no estaban en
 * ningún grupo, y lo que no está en un grupo no paga comisión). Las nueve
 * categorías de EDT HONDURAS (proveedor 500016, data/alianza/catalogo.json)
 * en dos grupos, con la escala de ALIMENTOS Y DULCES (se cambia en Grupos de
 * comisión):
 *
 *  - ALIMENTOS: Alimentos, Naturas, Del Monte y Otros.
 *  - BEBIDAS: BNC, Refrescos, Energizante, Raptor y Cerveza.
 *
 * Igual que ComisionGruposSeeder: solo crea lo que falta, mete en el grupo
 * los productos de esas categorías en cada bodega donde se venden, y un
 * producto que ya está en un grupo de la bodega no se mueve.
 *
 *   php artisan db:seed --class=ComisionGruposAlianzaSeeder --force
 */
class ComisionGruposAlianzaSeeder extends ComisionGruposSeeder
{
    /**
     * 0.5 % · 1 % desde 40,000 · 1.5 % desde 60,000, del mes por vendedor, sin ISV.
     */
    private const ESCALA = [['desde' => 0, 'porcentaje' => 0.5], ['desde' => 40000, 'porcentaje' => 1.0], ['desde' => 60000, 'porcentaje' => 1.5]];

    /**
     * @return array<string, array{0: string, 1: list<array{desde: int, porcentaje: float}>, 2: array<int, list<string>>}>
     */
    protected function grupos(): array
    {
        return [
            'ALIMENTOS' => [
                'Alimentos de EDT: cereales, atoles, Naturas, Del Monte y otros.',
                self::ESCALA,
                [500016 => ['ALIMENTOS', 'NATURAS', 'DEL MONTE', 'OTROS']],
            ],
            'BEBIDAS' => [
                'Bebidas de EDT: jugos (BNC), refrescos, energizantes, Raptor y cerveza.',
                self::ESCALA,
                [500016 => ['BNC', 'REFRESCOS', 'ENERGIZANTE', 'RAPTOR', 'CERVEZA']],
            ],
        ];
    }
}
