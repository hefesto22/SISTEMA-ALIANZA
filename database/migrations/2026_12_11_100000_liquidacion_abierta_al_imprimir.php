<?php

declare(strict_types=1);

use App\Domain\Cargas\LiquidacionDelManifiesto;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Desde el 2026-11-30 (pedido del cliente: «desde que se imprime, el
     * manifiesto aparece en Liquidaciones») la liquidación de un manifiesto
     * se abre sola al imprimir sus facturas
     * (LiquidacionDelManifiesto::abrirAlImprimir).
     *
     *  - cargas.empezada_at: cuándo alguien empezó a liquidarla («Liquidar»
     *    o la pantalla de liquidar). Abierta sola, va vacía. Las que ya
     *    había las empezó alguien: llevan su fecha de creación.
     *  - Los manifiestos que ya tenían facturas impresas sin liquidar abren
     *    aquí su liquidación (las facturas que iban en una carga de antes
     *    pasan a ella; la carga de antes que se queda vacía se borra).
     */
    public function up(): void
    {
        Schema::table('cargas', function (Blueprint $table): void {
            $table->timestamp('empezada_at')->nullable()->after('estado');
        });

        DB::table('cargas')->update(['empezada_at' => DB::raw('created_at')]);

        $manifiestos = LiquidacionDelManifiesto::porLiquidar()
            ->whereNotNull('facturas.manifiesto_id')
            ->distinct()
            ->orderBy('facturas.manifiesto_id')
            ->pluck('facturas.manifiesto_id');

        foreach ($manifiestos as $manifiesto) {
            app(LiquidacionDelManifiesto::class)->abrirAlImprimir((int) $manifiesto);
        }
    }

    public function down(): void
    {
        Schema::table('cargas', function (Blueprint $table): void {
            $table->dropColumn('empezada_at');
        });
    }
};
