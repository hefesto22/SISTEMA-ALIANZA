<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * La compra se registra y se valida aparte (2026-12-21, pedido del cliente:
 * «se pueden equivocar, así que deben de corregirla»). Registrada queda por
 * validar: se puede editar y no toca la bodega; lo que trae va en
 * compras.borrador. Al validarla entra (RegistrarCompra::validar) y ya no
 * se cambia. Las que ya había entraron al registrarlas: quedan validadas.
 *
 * Se anulan (AnularCompra): la por validar solo queda anulada; a la
 * validada se le saca de la bodega lo que entró y, si después no hubo otra
 * compra del producto en esa bodega, el costo vuelve al de antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('compras', function (Blueprint $table): void {
            $table->json('borrador')->nullable()->after('notas');
            $table->timestamp('validada_at')->nullable()->after('borrador');
            $table->foreignId('validada_por')->nullable()->after('validada_at')->constrained('users')->nullOnDelete();
            $table->timestamp('anulada_at')->nullable()->after('validada_por');
            $table->foreignId('anulada_por')->nullable()->after('anulada_at')->constrained('users')->nullOnDelete();
            $table->string('motivo_anulacion', 500)->nullable()->after('anulada_por');
        });

        DB::table('compras')->update(['validada_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('compras', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('anulada_por');
            $table->dropConstrainedForeignId('validada_por');
            $table->dropColumn(['borrador', 'validada_at', 'anulada_at', 'motivo_anulacion']);
        });
    }
};
