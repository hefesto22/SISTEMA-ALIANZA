<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Bodega;
use App\Models\Existencia;
use App\Models\Producto;
use Illuminate\Console\Command;

/**
 * Apaga el stock infinito en todas las bodegas y en todos los productos
 * (2026-12-01, pedido del cliente para alianza y hosana: todo con stock 0).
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

        $this->info($bodegas === [] && $productos === 0
            ? '✓ El stock infinito ya estaba apagado en todo.'
            : '✓ Stock infinito apagado'
                .($bodegas === [] ? '' : ' en las bodegas '.implode(', ', $bodegas))
                .($bodegas !== [] && $productos > 0 ? ' y' : '')
                .($productos === 0 ? '' : ' en '.($productos === 1 ? '1 producto' : number_format($productos).' productos'))
                .'.');

        $conExistencia = Existencia::query()->where('cantidad', '!=', 0)->count();
        $this->line($conExistencia === 0
            ? 'Todas las existencias están en 0.'
            : number_format($conExistencia).' existencias no están en 0 (se ajustan en Inventario → Kárdex).');

        return self::SUCCESS;
    }
}
