<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «Bonificación extra» (2026-12-19, pedido del cliente): a veces se dan
 * bonificaciones aparte de las promociones. Se levantan como una preventa,
 * a nombre del vendedor marcado en Usuarios (users.bonificaciones_extra) y
 * todo sale en L 0.00 (pedidos.bonificacion_extra: 100 % de descuento).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->boolean('bonificaciones_extra')->default(false)->after('descuento_proveedor_id');
        });

        Schema::table('pedidos', function (Blueprint $table): void {
            $table->boolean('bonificacion_extra')->default(false)->after('a_credito');
        });
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table): void {
            $table->dropColumn('bonificacion_extra');
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn('bonificaciones_extra');
        });
    }
};
