<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * El motivo va en cada producto devuelto (2026-12-07, pedido del cliente:
     * en una devolución puede haber varios motivos). La devolución conserva
     * el suyo solo cuando todos sus productos tienen el mismo. Lo registrado
     * con el motivo de la devolución (entre la 2026_12_16_100000 y esta) lo
     * pasa a sus productos.
     */
    public function up(): void
    {
        Schema::table('devolucion_items', function (Blueprint $table): void {
            $table->foreignId('motivo_devolucion_id')->nullable()->constrained('motivos_devolucion')->restrictOnDelete();
        });

        DB::statement(
            'UPDATE devolucion_items i SET motivo_devolucion_id = d.motivo_devolucion_id'
            .' FROM devoluciones d WHERE d.id = i.devolucion_id AND d.motivo_devolucion_id IS NOT NULL',
        );
    }

    public function down(): void
    {
        Schema::table('devolucion_items', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('motivo_devolucion_id');
        });
    }
};
