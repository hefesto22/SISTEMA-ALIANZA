<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Las comisiones se pagan cada mes, del 1 al 5 del mes siguiente (ya con
     * las devoluciones de los manifiestos): pedido del cliente el 2026-12-10.
     * Ya no se escoge en Comisiones → Periodo de pago. Lo ya cerrado por
     * quincena no cambia.
     */
    public function up(): void
    {
        Schema::table('configuracion', function (Blueprint $table): void {
            $table->string('comision_frecuencia', 10)->default('mensual')->change();
        });

        DB::table('configuracion')->update(['comision_frecuencia' => 'mensual']);
    }

    public function down(): void
    {
        Schema::table('configuracion', function (Blueprint $table): void {
            $table->string('comision_frecuencia', 10)->default('quincenal')->change();
        });
    }
};
