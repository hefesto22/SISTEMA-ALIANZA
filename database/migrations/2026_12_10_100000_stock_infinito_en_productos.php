<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stock infinito por producto (Productos y precios): ese producto se vende
     * sin límite en todas las bodegas y sus ventas no mueven la existencia
     * (App\Domain\Inventario\ModoInventario). Los productos siguen como estaban.
     */
    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table): void {
            $table->boolean('stock_infinito')->default(false)->after('activo');
        });
    }

    public function down(): void
    {
        Schema::table('productos', function (Blueprint $table): void {
            $table->dropColumn('stock_infinito');
        });
    }
};
