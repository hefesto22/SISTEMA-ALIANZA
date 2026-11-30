<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stock infinito por bodega (Administración → Bodegas): para facturar
     * aunque no se haya cargado su inventario. Encendido, en esa bodega se
     * vende y se despacha sin límite y las ventas no mueven la existencia
     * (App\Domain\Inventario\ModoInventario). Las bodegas siguen como estaban.
     */
    public function up(): void
    {
        Schema::table('bodegas', function (Blueprint $table): void {
            $table->boolean('stock_infinito')->default(false)->after('formato_factura');
        });
    }

    public function down(): void
    {
        Schema::table('bodegas', function (Blueprint $table): void {
            $table->dropColumn('stock_infinito');
        });
    }
};
