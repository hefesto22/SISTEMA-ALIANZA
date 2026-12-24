<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «La promoción se valida aparte» (2026-12-23, pedido del cliente: «a veces
 * la promoción se la facturan aparte con Denis»). Al validar, bodega lo
 * prende y el pedido sale sin la promoción: sin regalos ni descuento de
 * promoción. La promoción se registra aparte, a mano (RecalcularPedido).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table): void {
            $table->boolean('promocion_aparte')->default(false)->after('bonificacion_extra');
        });
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table): void {
            $table->dropColumn('promocion_aparte');
        });
    }
};
