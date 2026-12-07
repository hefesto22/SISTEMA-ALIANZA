<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Stock infinito de un producto solo en una bodega (Inventario →
     * Productos y existencias): ahí se vende sin límite y sus ventas no
     * mueven la existencia; en las demás bodegas sigue igual
     * (App\Domain\Inventario\ModoInventario). Queda desde cuándo, quién lo
     * puso y por qué. Todo sigue como estaba (apagado).
     */
    public function up(): void
    {
        Schema::table('producto_bodega', function (Blueprint $table): void {
            $table->boolean('stock_infinito')->default(false)->after('se_vende');
            $table->timestamp('stock_infinito_desde')->nullable()->after('stock_infinito');
            $table->foreignId('stock_infinito_por')->nullable()->after('stock_infinito_desde')->constrained('users')->nullOnDelete();
            $table->string('stock_infinito_motivo', 200)->nullable()->after('stock_infinito_por');
        });
    }

    public function down(): void
    {
        Schema::table('producto_bodega', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('stock_infinito_por');
            $table->dropColumn(['stock_infinito', 'stock_infinito_desde', 'stock_infinito_motivo']);
        });
    }
};
