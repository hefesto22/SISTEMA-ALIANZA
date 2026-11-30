<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * El plan del proveedor vale en todas las bodegas: lo que cambia por
     * bodega es cuánto se le autoriza (promocion_topes; con 0, ahí no hay
     * promoción). Se quita la tabla de las bodegas del plan, y las
     * promociones de los planes dejan de estar marcadas para unas bodegas.
     */
    public function up(): void
    {
        DB::table('promocion_bodega')
            ->whereIn('promocion_id', DB::table('promociones')->whereNotNull('plan_id')->select('id'))
            ->delete();

        Schema::dropIfExists('plan_promocion_bodega');
    }

    public function down(): void
    {
        Schema::create('plan_promocion_bodega', function (Blueprint $table): void {
            $table->foreignId('plan_promocion_id')->constrained('planes_promocion')->cascadeOnDelete();
            $table->foreignId('bodega_id')->constrained('bodegas')->cascadeOnDelete();
            $table->primary(['plan_promocion_id', 'bodega_id']);
            $table->index('bodega_id');
        });
    }
};
