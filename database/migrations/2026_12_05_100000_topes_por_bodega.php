<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * El tope de una línea del plan del proveedor repartido por bodega: el
     * plan es uno solo (lo arma administración) y de las unidades
     * autorizadas (promociones.tope_unidades, 500) dice cuántas van a cada
     * bodega (150, 150 y 200). Cada bodega regala hasta lo suyo.
     *
     * Las líneas sin filas aquí (las de antes) siguen con un tope para todas
     * las bodegas juntas.
     */
    public function up(): void
    {
        Schema::create('promocion_topes', function (Blueprint $table): void {
            $table->foreignId('promocion_id')->constrained('promociones')->cascadeOnDelete();
            $table->foreignId('bodega_id')->constrained('bodegas')->cascadeOnDelete();
            $table->unsignedInteger('unidades');

            $table->primary(['promocion_id', 'bodega_id']);
            $table->index('bodega_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('promocion_topes');
    }
};
