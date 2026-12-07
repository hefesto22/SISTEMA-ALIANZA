<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Bodega;
use App\Models\Existencia;
use App\Models\Producto;
use App\Models\ProductoBodega;
use Illuminate\Console\Command;

/**
 * Apaga el stock infinito en todas las bodegas y en todos los productos, en
 * todas las bodegas y en cada una (2026-12-01, pedido del cliente para
 * alianza y hosana: todo con stock 0).
 * Desde ahí se despacha con lo que hay en el inventario, que se carga con
 * las compras o en Inventario → Kárdex. No toca las existencias.
 *
 *   php artisan inventario:sin-stock-infinito
 */
class SinStockInfinito extends Command
{
    protected $signature = 'inventario:sin-stock-infinito';

    protected $description = 'Apaga el stock infinito en todas las bodegas y en todos los productos.';

    public function handle(): int
    {
        /** @var list<string> $bodegas */
        $bodegas = Bodega::query()->where('stock_infinito', true)->orderBy('codigo')->pluck('codigo')->all();
        $productos = Producto::query()->where('stock_infinito', true)->update(['stock_infinito' => false]);
        Bodega::query()->where('stock_infinito', true)->update(['stock_infinito' => false]);
        // El de un producto en una sola bodega (Productos y existencias).
        $deUnaBodega = ProductoBodega::query()->where('stock_infinito', true)->update([
            'stock_infinito'        => false,
            'stock_infinito_desde'  => null,
            'stock_infinito_por'    => null,
            'stock_infinito_motivo' => null,
        ]);

        $this->info($bodegas === [] && $productos === 0 && $deUnaBodega === 0
            ? '✓ El stock infinito ya estaba apagado en todo.'
            : '✓ Stock infinito apagado'
                .($bodegas === [] ? '' : ' en las bodegas '.implode(', ', $bodegas))
                .($bodegas !== [] && $productos > 0 ? ' y' : '')
                .($productos === 0 ? '' : ' en '.($productos === 1 ? '1 producto' : number_format($productos).' productos'))
                .($deUnaBodega === 0 ? '' : ($bodegas !== [] || $productos > 0 ? ' y' : '').' en '.($deUnaBodega === 1 ? '1 producto' : number_format($deUnaBodega).' productos').' de una sola bodega')
                .'.');

        $conExistencia = Existencia::query()->where('cantidad', '!=', 0)->count();
        $this->line($conExistencia === 0
            ? 'Todas las existencias están en 0.'
            : number_format($conExistencia).' existencias no están en 0 (se ajustan en Inventario → Kárdex).');

        return self::SUCCESS;
    }
}
