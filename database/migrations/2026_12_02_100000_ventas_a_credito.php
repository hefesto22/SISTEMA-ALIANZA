<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Ventas a crédito (plazo de 30 días para todos los clientes) y sus abonos.
     *
     *  - pedidos.a_credito: lo marca el vendedor al tomar el pedido (bodega
     *    lo puede cambiar antes de imprimir). Sin marcar, es al contado.
     *  - facturas.a_credito y vence_el: la factura guarda la condición con
     *    que se emitió y cuándo vence (30 días después).
     *  - cargas.credito: en la liquidación, lo entregado a crédito (no se
     *    cobra en la ruta: queda en Cuentas por cobrar).
     *  - abonos: lo que el cliente paga de lo que debe (efectivo, cheque o
     *    transferencia). Se aplica a sus facturas a crédito de la más vieja a
     *    la más nueva. Un abono mal anotado se anula (no se borra).
     */
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table): void {
            $table->boolean('a_credito')->default(false)->after('se_lo_lleva');
        });

        Schema::table('facturas', function (Blueprint $table): void {
            $table->boolean('a_credito')->default(false)->after('total');
            $table->date('vence_el')->nullable()->after('a_credito');
        });

        Schema::table('cargas', function (Blueprint $table): void {
            $table->decimal('credito', 12, 2)->nullable()->after('no_entregado');
        });

        Schema::create('abonos', function (Blueprint $table): void {
            $table->id();
            $table->string('numero', 20)->nullable()->unique();
            $table->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $table->foreignId('bodega_id')->nullable()->constrained('bodegas')->nullOnDelete();
            $table->date('fecha');
            $table->decimal('monto', 12, 2);
            $table->string('forma', 20);
            $table->string('banco', 80)->nullable();
            $table->string('referencia', 80)->nullable();
            $table->string('nota', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('anulado_at')->nullable();
            $table->foreignId('anulado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_anulacion', 255)->nullable();
            $table->timestamps();

            $table->index(['cliente_id', 'anulado_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('abonos');

        Schema::table('cargas', function (Blueprint $table): void {
            $table->dropColumn('credito');
        });

        Schema::table('facturas', function (Blueprint $table): void {
            $table->dropColumn(['a_credito', 'vence_el']);
        });

        Schema::table('pedidos', function (Blueprint $table): void {
            $table->dropColumn('a_credito');
        });
    }
};
