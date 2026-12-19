<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Salidas (2026-12-19, pedido del cliente): en Pedidos → Impreso se escogen
 * las facturas impresas que van en el camión (de uno o varios manifiestos,
 * por ruta, por vendedor o una por una) y eso se liquida aparte, con su
 * propio cuadre. Una salida es una liquidación (cargas) sin manifiesto con
 * su número en la bodega: cargas.salida (SAL-COP-0003).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cargas', function (Blueprint $table): void {
            $table->unsignedInteger('salida')->nullable()->after('vendedor_id');
            $table->unique(['bodega_id', 'salida'], 'cargas_salida_por_bodega');
        });
    }

    public function down(): void
    {
        Schema::table('cargas', function (Blueprint $table): void {
            $table->dropUnique('cargas_salida_por_bodega');
            $table->dropColumn('salida');
        });
    }
};
