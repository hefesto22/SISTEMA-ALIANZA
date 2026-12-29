<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cómo estaban los precios de venta del producto en la bodega antes de la
 * compra y cómo los dejó (2026-12-29): en la compra se escoge si se dejan o
 * se ajustan con el %, y al anularla vuelven a como estaban (AnularCompra).
 * Las que ya había quedan sin esto: al anularlas el que va con % sale del
 * costo, como hasta ahora.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compra_items', function (Blueprint $table): void {
            $table->json('precios_venta')->nullable()->after('precio_nuevo');
        });
    }

    public function down(): void
    {
        Schema::table('compra_items', function (Blueprint $table): void {
            $table->dropColumn('precios_venta');
        });
    }
};
