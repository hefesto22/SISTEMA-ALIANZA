<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Las bodegas le dicen SQ al saco y FB al fardo (2026-12-06, pedido del
 * cliente): los códigos que venían (SC y FD, migración 2026_11_12_100000)
 * pasan a SQ y FB. Las siglas de las presentaciones salen del código
 * ("FB6") y así salen en la factura, la nota de crédito y las hojas.
 *
 * Si alguien ya creó SQ o FB a mano, esa no se toca (no se duplica el
 * código) y la vieja se queda como está.
 */
return new class extends Migration
{
    /** @var array<string, string> [código de antes => código nuevo] */
    private const CODIGOS = ['SC' => 'SQ', 'FD' => 'FB'];

    public function up(): void
    {
        $this->cambiar(self::CODIGOS);
    }

    public function down(): void
    {
        $this->cambiar(array_flip(self::CODIGOS));
    }

    /**
     * @param array<string, string> $codigos
     */
    private function cambiar(array $codigos): void
    {
        foreach ($codigos as $antes => $nuevo) {
            if (DB::table('unidades_medida')->where('codigo', $nuevo)->exists()) {
                continue;
            }

            DB::table('unidades_medida')->where('codigo', $antes)->update(['codigo' => $nuevo, 'updated_at' => now()]);
        }
    }
};
