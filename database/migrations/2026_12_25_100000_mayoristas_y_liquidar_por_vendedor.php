<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pedido del cliente (2026-12-18), el caso de un vendedor que factura el
 * mismo día lo que vende:
 *
 *  - clientes.mayorista: el cliente mayorista. Un vendedor de ruta con
 *    descuento en Usuarios (`users.descuento_maximo`) solo le da descuento a
 *    estos clientes.
 *  - cargas.vendedor_id: la liquidación de solo las facturas de un vendedor
 *    de un manifiesto, para ir liquidando lo suyo aunque el resto del
 *    manifiesto siga pendiente. Un manifiesto tiene una liquidación general
 *    (vendedor_id vacío; la que lo cierra) y las de vendedor que hagan
 *    falta, así que manifiesto_id deja de ser único: lo único es la general.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clientes', function (Blueprint $table): void {
            $table->boolean('mayorista')->default(false)->after('activo');
        });

        Schema::table('cargas', function (Blueprint $table): void {
            $table->foreignId('vendedor_id')->nullable()->after('manifiesto_id')->constrained('users')->nullOnDelete();
            $table->dropUnique(['manifiesto_id']);
            $table->index(['manifiesto_id', 'vendedor_id']);
        });

        DB::statement('CREATE UNIQUE INDEX cargas_una_general_por_manifiesto ON cargas (manifiesto_id) WHERE vendedor_id IS NULL AND manifiesto_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS cargas_una_general_por_manifiesto');

        // Las liquidaciones de un vendedor no caben en el índice único de antes: se quedan sin manifiesto.
        DB::table('cargas')->whereNotNull('vendedor_id')->update(['manifiesto_id' => null]);

        Schema::table('cargas', function (Blueprint $table): void {
            $table->dropIndex(['manifiesto_id', 'vendedor_id']);
            $table->dropConstrainedForeignId('vendedor_id');
            $table->unique('manifiesto_id');
        });

        Schema::table('clientes', function (Blueprint $table): void {
            $table->dropColumn('mayorista');
        });
    }
};
