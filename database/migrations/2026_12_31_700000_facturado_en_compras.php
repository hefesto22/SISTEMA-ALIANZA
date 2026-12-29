<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lo que suman los productos como los trae la factura, aunque algo no haya
 * llegado (2026-12-29, pedido del cliente: «si no vino algo de esa
 * factura»). El total de la compra es lo que entra a la bodega; esto es lo
 * que se compara con el total impreso, y la diferencia es lo que no llegó.
 * En las que ya había es igual al total: quedan vacías.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compras', function (Blueprint $table): void {
            $table->decimal('facturado', 14, 2)->nullable()->after('total');
        });
    }

    public function down(): void
    {
        Schema::table('compras', function (Blueprint $table): void {
            $table->dropColumn('facturado');
        });
    }
};
