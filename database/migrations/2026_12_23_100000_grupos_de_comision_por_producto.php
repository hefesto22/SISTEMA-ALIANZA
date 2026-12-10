<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Desde el 2026-12-10 (pedido del cliente: "no en todas las bodegas se
     * trabaja igual") cada bodega escoge qué productos van en cada grupo de
     * comisión; antes un grupo juntaba categorías para todas las bodegas.
     * Un producto va en un solo grupo de la bodega.
     *
     * Lo que estaba por categoría pasa a sus productos: en cada bodega, los
     * de esas categorías que se venden en ella (los marcados "no se vende"
     * no). Después se quita categorias.comision_grupo_id.
     */
    public function up(): void
    {
        Schema::create('comision_grupo_productos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('comision_grupo_id')->constrained('comision_grupos')->cascadeOnDelete();
            $table->foreignId('bodega_id')->constrained('bodegas')->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['bodega_id', 'producto_id']);
            $table->index(['comision_grupo_id', 'bodega_id']);
        });

        DB::statement(<<<'SQL'
            INSERT INTO comision_grupo_productos (comision_grupo_id, bodega_id, producto_id, created_at, updated_at)
            SELECT c.comision_grupo_id, b.id, p.id, NOW(), NOW()
            FROM productos p
            JOIN categorias c ON c.id = p.categoria_id
            CROSS JOIN bodegas b
            WHERE c.comision_grupo_id IS NOT NULL
                AND NOT EXISTS (
                    SELECT 1 FROM producto_bodega pb
                    WHERE pb.producto_id = p.id AND pb.bodega_id = b.id AND pb.se_vende = FALSE
                )
            ON CONFLICT (bodega_id, producto_id) DO NOTHING
            SQL);

        Schema::table('categorias', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('comision_grupo_id');
        });
    }

    /**
     * De vuelta a categorías: cada una al grupo en que están más de sus productos.
     */
    public function down(): void
    {
        Schema::table('categorias', function (Blueprint $table): void {
            $table->foreignId('comision_grupo_id')->nullable()->after('margen')->constrained('comision_grupos')->nullOnDelete();
        });

        DB::statement(<<<'SQL'
            UPDATE categorias c SET comision_grupo_id = (
                SELECT gp.comision_grupo_id
                FROM comision_grupo_productos gp
                JOIN productos p ON p.id = gp.producto_id
                WHERE p.categoria_id = c.id
                GROUP BY gp.comision_grupo_id
                ORDER BY COUNT(*) DESC, gp.comision_grupo_id
                LIMIT 1
            )
            SQL);

        Schema::dropIfExists('comision_grupo_productos');
    }
};
