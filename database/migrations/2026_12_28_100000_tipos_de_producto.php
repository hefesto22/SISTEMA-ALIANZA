<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tipo de producto (GALLETAS, MASCOTAS, JUGOS Y NÉCTARES…), sin importar el
 * proveedor: la sublista de productos va por tipo (2026-12-19, pedido del
 * cliente: más fácil de sacar y de leer). El producto sin tipo va con su
 * proveedor y su categoría, como antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tipos_producto', function (Blueprint $table): void {
            $table->id();
            $table->string('nombre', 80)->unique();
            $table->timestamps();
        });

        Schema::table('productos', function (Blueprint $table): void {
            $table->foreignId('tipo_producto_id')->nullable()->after('categoria_id')->constrained('tipos_producto')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('productos', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('tipo_producto_id');
        });

        Schema::dropIfExists('tipos_producto');
    }
};
