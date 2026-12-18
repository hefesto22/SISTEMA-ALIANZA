<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * El descuento del vendedor puede ser solo en los productos de un proveedor
 * (2026-12-18, pedido del cliente: Humberto da descuento solo en lo de EDT).
 *
 *  - users.descuento_proveedor_id: vacío, en todo; si no, solo en los de ese proveedor.
 *  - pedidos.descuento_proveedor_id: lo que valía al tomar el pedido, para
 *    que al validar o corregir se calcule igual (RecalcularPedido).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('descuento_proveedor_id')->nullable()->after('descuento_maximo')->constrained('proveedores')->nullOnDelete();
        });

        Schema::table('pedidos', function (Blueprint $table): void {
            $table->foreignId('descuento_proveedor_id')->nullable()->after('descuento_mayoreo_porcentaje')->constrained('proveedores')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('descuento_proveedor_id');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('descuento_proveedor_id');
        });
    }
};
