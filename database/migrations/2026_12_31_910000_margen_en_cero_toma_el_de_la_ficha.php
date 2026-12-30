<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Productos que quedaron con 0 % de utilidad en la bodega aunque su
     * ficha o su categoría digan otro (2026-12-30): al crearlos se escribió
     * 0 y al corregir la ficha la copia de la bodega no cambiaba (ahora sí:
     * App\Domain\Precios\MargenEnBodegas). Toman el suyo.
     *
     * No mueve ningún precio: solo donde es fijo o todavía no hay costo.
     */
    public function up(): void
    {
        // El 0 de la ficha es «sin uno propio»: vale el de la categoría.
        DB::update(<<<'SQL'
            UPDATE productos p SET margen = NULL
            WHERE p.margen = 0
              AND NOT EXISTS (SELECT 1 FROM presentaciones ps WHERE ps.producto_id = p.id AND ps.costo > 0)
              AND NOT EXISTS (
                  SELECT 1 FROM precios_bodega pb JOIN presentaciones ps ON ps.id = pb.presentacion_id
                  WHERE ps.producto_id = p.id AND pb.costo > 0
              )
            SQL);

        DB::update(<<<'SQL'
            UPDATE precios_bodega pb SET margen = COALESCE(ps.margen, p.margen, c.margen), updated_at = NOW()
            FROM presentaciones ps
            JOIN productos p ON p.id = ps.producto_id
            JOIN categorias c ON c.id = p.categoria_id
            WHERE ps.id = pb.presentacion_id
              AND pb.margen = 0
              AND (pb.precio_fijo OR pb.costo = 0)
              AND COALESCE(ps.margen, p.margen, c.margen) > 0
            SQL);
    }

    public function down(): void
    {
        // Cuáles estaban en 0 no se guarda.
    }
};
