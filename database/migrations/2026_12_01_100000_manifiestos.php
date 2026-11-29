<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Manifiestos: cada bodega tiene uno por día con facturas, con número
     * consecutivo propio (MAN-COP-00012). Lo abre solo la primera factura que
     * se imprime ese día en esa bodega (App\Models\Manifiesto::delDia) y
     * agrupa todas las de ese día: las sublistas, el resumen y Pedidos >
     * Impreso y Cargado van por manifiesto.
     *
     * A las facturas que ya existen se les abre el suyo: por bodega, del día
     * más viejo al más nuevo, el 1, el 2…
     */
    public function up(): void
    {
        Schema::create('manifiestos', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('bodega_id')->constrained('bodegas')->restrictOnDelete();
            $table->date('fecha');
            $table->unsignedInteger('numero');
            $table->string('codigo', 40)->unique();
            $table->timestamps();

            $table->unique(['bodega_id', 'fecha']);
            $table->unique(['bodega_id', 'numero']);
        });

        Schema::table('facturas', function (Blueprint $table): void {
            $table->foreignId('manifiesto_id')->nullable()->after('bodega_id')->constrained('manifiestos')->nullOnDelete();
            $table->index('manifiesto_id');
        });

        $codigos = DB::table('bodegas')->pluck('codigo', 'id');
        $dias = DB::table('facturas')
            ->selectRaw('bodega_id, CAST(fecha_emision AS DATE) AS dia')
            ->groupByRaw('bodega_id, CAST(fecha_emision AS DATE)')
            ->orderBy('bodega_id')
            ->orderBy('dia')
            ->get();
        $numeros = [];
        $ahora = now();

        foreach ($dias as $fila) {
            $bodega = (int) $fila->bodega_id;
            $numero = $numeros[$bodega] = ($numeros[$bodega] ?? 0) + 1;
            $dia = substr((string) $fila->dia, 0, 10);

            $id = DB::table('manifiestos')->insertGetId([
                'bodega_id'  => $bodega,
                'fecha'      => $dia,
                'numero'     => $numero,
                'codigo'     => 'MAN-'.($codigos[$bodega] ?? $bodega).'-'.str_pad((string) $numero, 5, '0', STR_PAD_LEFT),
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);

            DB::table('facturas')
                ->where('bodega_id', $bodega)
                ->whereRaw('CAST(fecha_emision AS DATE) = ?', [$dia])
                ->update(['manifiesto_id' => $id]);
        }
    }

    public function down(): void
    {
        Schema::table('facturas', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('manifiesto_id');
        });

        Schema::dropIfExists('manifiestos');
    }
};
