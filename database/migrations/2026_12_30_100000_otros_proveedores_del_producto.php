<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Otros proveedores que también venden un producto (2026-12-19, pedido del
 * cliente: "a veces un producto lo puede vender más de una importadora, así
 * que debe poderse y que eso quede registrado"). El producto sigue con su
 * proveedor principal (productos.proveedor_id: su categoría, su % y sus
 * planes); estos son los demás a los que se les compra. La compra lo anota
 * sola la primera vez que se le compra a otro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('producto_proveedor', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $table->foreignId('proveedor_id')->constrained('proveedores')->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['producto_id', 'proveedor_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('producto_proveedor');
    }
};
