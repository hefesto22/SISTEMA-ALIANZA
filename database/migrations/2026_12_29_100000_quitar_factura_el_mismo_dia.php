<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Se quita "Se factura el mismo día" de los vendedores (2026-12-19, pedido
 * del cliente): ya no depende del vendedor. El encargado de bodega escoge
 * en Pedidos → «Salen hoy» lo que sale hoy, de cualquier vendedor (lo
 * levantado hoy y lo atrasado), y eso se liquida junto.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('factura_el_mismo_dia');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('factura_el_mismo_dia')->default(false)->after('descuento_proveedor_id');
        });
    }
};
