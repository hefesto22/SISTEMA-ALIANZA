<?php

declare(strict_types=1);

namespace App\Domain\Precios;

use App\Domain\Pedidos\PreciosNuevosEnPedidos;
use App\Enums\MotivoCambioPrecio;
use App\Models\PrecioBodega;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\User;

/**
 * El % de utilidad que se cambia en la ficha del producto (Editar) llega a
 * las bodegas (2026-12-30, pedido del cliente: al producto que creó la
 * bodega la compra le ponía 0 % aunque su ficha ya decía 16 %).
 *
 * Cada bodega guarda su propio % de cada presentación (precios_bodega) y
 * antes se quedaba con el que tenía el producto cuando se le copió. Ahora
 * toma el nuevo la que todavía llevaba el de antes de la ficha:
 *  - la bodega del encargado que lo cambió, siempre (si va «Con %» y ya
 *    tiene costo, su precio sale con el nuevo);
 *  - las demás, solo si ahí todavía no tiene precio de venta. La que ya
 *    vende es responsable de los suyos: los cambia en "Actualizar precio".
 * El % que una bodega puso a mano (otro que el de la ficha) no se toca.
 */
final class MargenEnBodegas
{
    public function __construct(
        private readonly ActualizarPrecioProducto $precios,
        private readonly PreciosNuevosEnPedidos $pedidos,
    ) {}

    /**
     * El % que aplica al producto (el suyo o el de su categoría), recién leído.
     */
    public static function deLaFicha(int $productoId): float
    {
        return Producto::query()->with('categoria')->findOrFail($productoId)->margenAplicado();
    }

    /**
     * @param float $antes el de la ficha antes de guardarla (deLaFicha())
     * @param int|null $suBodega la del encargado que lo cambió; null, administración
     */
    public function seguir(Producto $producto, float $antes, ?int $suBodega, ?User $usuario): void
    {
        $ahora = self::deLaFicha($producto->id);

        if (abs($ahora - $antes) < 0.00005) {
            return;
        }

        $filas = PrecioBodega::query()
            ->whereIn('presentacion_id', Presentacion::query()->select('id')->where('producto_id', $producto->id)->whereNull('margen'))
            ->orderBy('bodega_id')
            ->orderBy('presentacion_id')
            ->get()
            ->filter(fn (PrecioBodega $fila): bool => abs($fila->margen - $antes) < 0.00005 && ($fila->bodega_id === $suBodega || $fila->precio <= 0));

        foreach ($filas->groupBy('bodega_id') as $bodegaId => $suyas) {
            $cambios = $this->precios->ejecutar(
                Producto::query()->findOrFail($producto->id),
                MotivoCambioPrecio::Margen,
                $usuario,
                array_fill_keys(array_map(intval(...), $suyas->pluck('presentacion_id')->all()), ['margen' => null]),
                '% DE LA FICHA DEL PRODUCTO',
                bodegaId: (int) $bodegaId,
            );

            if ($cambios !== []) {
                $this->pedidos->aplicar([$producto->id], (int) $bodegaId, $usuario, "Precio nuevo de {$producto->descripcion}");
            }
        }
    }
}
