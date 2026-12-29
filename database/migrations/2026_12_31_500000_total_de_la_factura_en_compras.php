<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El total que viene impreso en la factura del proveedor (2026-12-29): se
 * escribe al registrar la compra para revisar que la suma de los productos
 * cuadre. Es opcional: las que ya había quedan sin él.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compras', function (Blueprint $table): void {
            $table->decimal('total_factura', 14, 2)->nullable()->after('total');
        });
    }

    public function down(): void
    {
        Schema::table('compras', function (Blueprint $table): void {
            $table->dropColumn('total_factura');
        });
    }
};
