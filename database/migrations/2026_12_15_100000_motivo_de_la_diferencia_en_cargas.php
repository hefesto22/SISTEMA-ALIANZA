<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Desde el 2026-12-07, al liquidar: si falta o sobra L 1.00 o más se
     * escoge por qué (App\Enums\MotivoDiferencia) y se explica en la nota;
     * las diferencias de centavos se liquidan sin motivo (redondeo). Las
     * liquidaciones de antes quedan sin motivo (solo con su nota).
     */
    public function up(): void
    {
        Schema::table('cargas', function (Blueprint $table): void {
            $table->string('motivo_diferencia', 20)->nullable()->after('diferencia');
        });
    }

    public function down(): void
    {
        Schema::table('cargas', function (Blueprint $table): void {
            $table->dropColumn('motivo_diferencia');
        });
    }
};
