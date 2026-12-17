<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Models\Bodega;
use App\Models\Producto;
use App\Models\ProductoBodega;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Para arrancar, en cada bodega los productos activos que se venden ahí
 * quedan con stock infinito en esa bodega (2026-12-17, pedido del cliente:
 * "en cada bodega los productos que sí están activos, que tengan stock
 * infinito, en las tres bodegas"):
 *
 *  - es el stock infinito de un producto en una bodega (StockInfinitoEnBodega),
 *    así el encargado se lo va quitando a cada uno al cargar su inventario;
 *  - la bodega que lo tenía entera (Santa Bárbara) se lo pasa a cada producto
 *    (StockInfinitoEnBodega::porProducto) y deja de tenerlo entera;
 *  - los que ya lo tenían se quedan con su fecha y su motivo; los que no se
 *    venden en la bodega o están inactivos no se tocan;
 *  - lo que hay de existencia se queda igual.
 *
 * Lo corre `inventario:stock-infinito-activos`.
 *
 * @phpstan-type PlanStockInfinito list<array{bodega: Bodega, activos: int, yaTienen: int, ponen: int}>
 */
final class StockInfinitoActivos
{
    public const MOTIVO = 'Arranque del sistema: los productos activos se venden con stock infinito';

    /**
     * Qué pasaría en cada bodega activa, sin cambiar nada.
     *
     * @return PlanStockInfinito
     */
    public static function revisar(): array
    {
        $plan = [];

        foreach (Bodega::query()->where('activa', true)->orderBy('nombre')->get() as $bodega) {
            $ids = self::activos($bodega->id);
            $yaTienen = ProductoBodega::query()
                ->where('bodega_id', $bodega->id)
                ->whereIn('producto_id', $ids)
                ->where('stock_infinito', true)
                ->count();

            $plan[] = ['bodega' => $bodega, 'activos' => count($ids), 'yaTienen' => $yaTienen, 'ponen' => count($ids) - $yaTienen];
        }

        return $plan;
    }

    /**
     * Lo hace en todas, todo o nada. Devuelve a cuántos productos se les puso
     * (sumando las bodegas).
     *
     * @param PlanStockInfinito $plan
     */
    public static function aplicar(array $plan, User $usuario): int
    {
        $stock = app(StockInfinitoEnBodega::class);

        return DB::transaction(function () use ($plan, $usuario, $stock): int {
            $puestos = 0;

            foreach ($plan as ['bodega' => $bodega]) {
                $puestos += $stock->porProducto($bodega->id, $usuario);
                $puestos += $stock->poner($bodega->id, self::activos($bodega->id), self::MOTIVO, $usuario);
            }

            return $puestos;
        });
    }

    /**
     * Los productos activos que se venden en la bodega.
     *
     * @return list<int>
     */
    private static function activos(int $bodegaId): array
    {
        return array_values(array_map(intval(...), Producto::query()->activos()->seVendeEn($bodegaId)->pluck('id')->all()));
    }
}
