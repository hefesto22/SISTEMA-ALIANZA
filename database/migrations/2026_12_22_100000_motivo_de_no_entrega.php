<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Desde el 2026-12-10, al liquidar: la factura que no se entregó (se
     * anula) lleva por qué (App\Enums\MotivoNoEntrega) y, si es "Otro", la
     * explicación. Las que se anularon antes quedan sin motivo.
     */
    public function up(): void
    {
        Schema::table('carga_factura', function (Blueprint $table): void {
            $table->string('motivo_no_entrega', 20)->nullable()->after('estado');
            $table->string('nota_no_entrega', 150)->nullable()->after('motivo_no_entrega');
        });
    }

    public function down(): void
    {
        Schema::table('carga_factura', function (Blueprint $table): void {
            $table->dropColumn(['motivo_no_entrega', 'nota_no_entrega']);
        });
    }
};
