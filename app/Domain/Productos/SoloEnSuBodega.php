<?php

declare(strict_types=1);

namespace App\Domain\Productos;

use App\Domain\Inventario\StockInfinitoEnBodega;
use App\Domain\Precios\PreciosDeBodega;
use App\Models\Bodega;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * El producto que crea el encargado de una bodega (2026-12-29, pedido del
 * cliente): se vende en su bodega, con los costos y precios que le puso y,
 * si lo pidió, con stock infinito solo ahí; en las demás queda como "no se
 * vende", para que cada una lo encienda cuando lo trabaje. El que crea
 * administración se vende en todas, como siempre.
 */
final class SoloEnSuBodega
{
    /** El motivo del stock infinito con que nace. */
    public const MOTIVO = 'Producto nuevo';

    public function __construct(private readonly StockInfinitoEnBodega $stock) {}

    /**
     * Con el producto ya creado, con sus presentaciones y sus precios.
     */
    public function dejar(Producto $producto, int $bodegaId, bool $stockInfinito, User $usuario): void
    {
        DB::transaction(function () use ($producto, $bodegaId, $stockInfinito, $usuario): void {
            PreciosDeBodega::copiarBase($bodegaId, [$producto->id]);
            PreciosDeBodega::marcar($bodegaId, [$producto->id], true);

            if ($stockInfinito) {
                $this->stock->poner($bodegaId, [$producto->id], self::MOTIVO, $usuario);
            }

            foreach (array_map(intval(...), Bodega::query()->whereKeyNot($bodegaId)->pluck('id')->all()) as $otra) {
                PreciosDeBodega::marcar($otra, [$producto->id], false);
            }
        });
    }
}
