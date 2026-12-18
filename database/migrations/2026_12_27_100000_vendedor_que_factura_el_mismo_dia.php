<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Las preventas de hoy, bodega las ve hasta la noche (config
 * pedidos.bodega_ve_las_del_dia_desde), salvo las del vendedor que se
 * factura el mismo día (2026-12-18, pedido del cliente: Humberto).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('factura_el_mismo_dia')->default(false)->after('descuento_proveedor_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('factura_el_mismo_dia');
        });
    }
};
