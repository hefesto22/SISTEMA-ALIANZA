<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * El manifiesto se abre con la primera preventa del día de cada bodega
     * (ya no con la primera factura) y se liquida completo, con un solo
     * cuadre: ya no se carga el camión en el sistema (2026-11-30).
     *
     *  - pedidos.manifiesto_id: el manifiesto del día del pedido; su factura
     *    va en el mismo.
     *  - manifiestos.liquidado_at: cuándo se liquidó. Mientras no, es el
     *    abierto del día (uno por bodega y día); si se liquida, la siguiente
     *    preventa de ese día abre otro.
     *  - cargas.manifiesto_id: la liquidación de ese manifiesto (las cargas
     *    de antes no tienen); ya no hay quién sale (repartidor_id vacío).
     *  - reposiciones.manifiesto_id: el manifiesto con el que va la orden de
     *    cambio (se le pone al imprimirla).
     *
     * Los manifiestos que ya existían (por el día de la impresión) se vuelven
     * a abrir por el día del pedido, por bodega, del más viejo al más nuevo:
     * el 1, el 2… Las órdenes de cambio impresas que esperaban carga vuelven
     * a Por imprimir: al imprimirlas otra vez salen de la bodega y toman su
     * manifiesto.
     */
    public function up(): void
    {
        Schema::table('manifiestos', function (Blueprint $table): void {
            $table->timestamp('liquidado_at')->nullable()->after('codigo');
            $table->dropUnique(['bodega_id', 'fecha']);
            $table->index(['bodega_id', 'fecha']);
        });

        // Uno abierto por bodega y día.
        DB::statement('CREATE UNIQUE INDEX manifiestos_abierto_del_dia ON manifiestos (bodega_id, fecha) WHERE liquidado_at IS NULL');

        Schema::table('pedidos', function (Blueprint $table): void {
            $table->foreignId('manifiesto_id')->nullable()->after('bodega_id')->constrained('manifiestos')->nullOnDelete();
            $table->index('manifiesto_id');
        });

        Schema::table('cargas', function (Blueprint $table): void {
            $table->foreignId('manifiesto_id')->nullable()->unique()->after('bodega_id')->constrained('manifiestos')->nullOnDelete();
            $table->unsignedBigInteger('repartidor_id')->nullable()->change();
        });

        Schema::table('reposiciones', function (Blueprint $table): void {
            $table->foreignId('manifiesto_id')->nullable()->after('bodega_id')->constrained('manifiestos')->nullOnDelete();
            $table->index('manifiesto_id');
        });

        $this->rehacerManifiestos();

        DB::table('reposiciones')
            ->where('estado', 'por_entregar')
            ->whereNotNull('impresa_at')
            ->update(['impresa_at' => null]);
    }

    public function down(): void
    {
        Schema::table('reposiciones', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('manifiesto_id');
        });

        Schema::table('cargas', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('manifiesto_id');
        });

        Schema::table('pedidos', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('manifiesto_id');
        });

        DB::statement('DROP INDEX IF EXISTS manifiestos_abierto_del_dia');

        Schema::table('manifiestos', function (Blueprint $table): void {
            $table->dropIndex(['bodega_id', 'fecha']);
            $table->dropColumn('liquidado_at');
            $table->unique(['bodega_id', 'fecha']);
        });
    }

    /**
     * Uno por bodega y día de los pedidos, numerados de nuevo; cada factura
     * va en el de su pedido.
     */
    private function rehacerManifiestos(): void
    {
        DB::table('facturas')->whereNotNull('manifiesto_id')->update(['manifiesto_id' => null]);
        DB::table('manifiestos')->delete();

        $codigos = DB::table('bodegas')->pluck('codigo', 'id');
        $dias = DB::table('pedidos')
            ->selectRaw('bodega_id, fecha')
            ->groupBy('bodega_id', 'fecha')
            ->orderBy('bodega_id')
            ->orderBy('fecha')
            ->get();
        $numeros = [];
        $ahora = now();

        foreach ($dias as $fila) {
            $bodega = (int) $fila->bodega_id;
            $numero = $numeros[$bodega] = ($numeros[$bodega] ?? 0) + 1;
            $dia = substr((string) $fila->fecha, 0, 10);

            $id = DB::table('manifiestos')->insertGetId([
                'bodega_id'  => $bodega,
                'fecha'      => $dia,
                'numero'     => $numero,
                'codigo'     => 'MAN-'.($codigos[$bodega] ?? $bodega).'-'.str_pad((string) $numero, 5, '0', STR_PAD_LEFT),
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);

            DB::table('pedidos')->where('bodega_id', $bodega)->whereDate('fecha', $dia)->update(['manifiesto_id' => $id]);
        }

        DB::statement('UPDATE facturas SET manifiesto_id = pedidos.manifiesto_id FROM pedidos WHERE pedidos.id = facturas.pedido_id');
    }
};
