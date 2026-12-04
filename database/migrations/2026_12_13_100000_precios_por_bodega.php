<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Costo, precio y % de utilidad de cada presentación en cada bodega
     * (App\Domain\Precios\PreciosDeBodega). Lo de la presentación queda como
     * el precio base del catálogo: lo usa la bodega que todavía no tiene el
     * suyo. Una bodega tiene el suyo cuando sube su inventario completo, le
     * entra una compra o le cambian el precio.
     *
     * Y qué productos no se venden en cada bodega (sin renglón: sí se vende).
     */
    public function up(): void
    {
        Schema::create('precios_bodega', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bodega_id')->constrained('bodegas')->cascadeOnDelete();
            $table->foreignId('presentacion_id')->constrained('presentaciones')->cascadeOnDelete();
            $table->decimal('costo', 14, 4)->default(0);
            $table->decimal('precio', 14, 4)->default(0);
            $table->decimal('margen', 6, 4);
            $table->boolean('precio_fijo')->default(false);
            $table->timestamps();

            $table->unique(['bodega_id', 'presentacion_id']);
            $table->index('presentacion_id');
        });

        Schema::create('producto_bodega', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bodega_id')->constrained('bodegas')->cascadeOnDelete();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $table->boolean('se_vende')->default(true);
            $table->timestamps();

            $table->unique(['bodega_id', 'producto_id']);
            $table->index('producto_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('producto_bodega');
        Schema::dropIfExists('precios_bodega');
    }
};
