<?php

declare(strict_types=1);

namespace App\Domain\Precios;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\MotivoCambioPrecio;
use App\Models\PrecioBodega;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Para arrancar (pedido del cliente, 18/12/2026): todos los productos con
 * costo 0 y solo su precio de venta, fijo (por monto). Así no sale "Pierde"
 * por costos de un catálogo que todavía no son de la bodega, y una compra
 * después pone el costo sin mover el precio.
 *
 * Por cada producto que tiene algo con costo o sin precio fijo, en los de
 * base y en los de cada bodega que tiene los suyos: costo 0 y el precio que
 * tiene, fijo. Va por ActualizarPrecioProducto (la única puerta): queda en
 * el historial ("Carga inicial", con la nota NOTA). El precio no cambia; el
 * que no tiene precio se queda sin precio. Se puede volver a correr: lo que
 * ya está en 0 y fijo no se toca.
 */
final class CostoCero
{
    public const NOTA = 'ARRANQUE: COSTO 0, SOLO EL PRECIO DE VENTA, FIJO';

    public function __construct(private readonly ActualizarPrecioProducto $actualizar) {}

    /**
     * Lo que falta: productos, presentaciones de base y precios de bodega con
     * costo o sin precio fijo.
     *
     * @return array{productos: int, base: int, bodegas: int}
     */
    public static function revisar(): array
    {
        return [
            'productos' => count(self::pendientes()),
            'base'      => Presentacion::query()->where(fn (Builder $q): Builder => self::conCosto($q))->count(),
            'bodegas'   => PrecioBodega::query()->where(fn (Builder $q): Builder => self::conCosto($q))->count(),
        ];
    }

    /**
     * @return array{cambiados: int, errores: array<string, string>}
     */
    public function aplicar(?User $usuario): array
    {
        $cambiados = 0;
        $errores = [];

        foreach (array_chunk(self::pendientes(), 200) as $ids) {
            foreach (Producto::query()->whereKey($ids)->orderBy('id')->get() as $producto) {
                try {
                    // Primero los de base y después los de cada bodega, cada vez recién leído
                    // (con los de una bodega puestos, una presentación no se guarda como base).
                    $this->unProducto($producto->id, null, $usuario);

                    foreach (PreciosDeBodega::bodegasConPropios($producto->id) as $bodegaId) {
                        $this->unProducto($producto->id, $bodegaId, $usuario);
                    }

                    $cambiados++;
                } catch (ReglaNegocioException $e) {
                    $errores[$producto->codigo] = $e->getMessage();
                }
            }
        }

        return ['cambiados' => $cambiados, 'errores' => $errores];
    }

    /**
     * Los productos que tienen algo con costo o sin precio fijo (en base o en una bodega).
     *
     * @return list<int>
     */
    private static function pendientes(): array
    {
        $deBase = Presentacion::query()->where(fn (Builder $q): Builder => self::conCosto($q))->pluck('producto_id')->all();
        $deBodegas = Presentacion::query()
            ->whereIn('id', PrecioBodega::query()->select('presentacion_id')->where(fn (Builder $q): Builder => self::conCosto($q)))
            ->pluck('producto_id')
            ->all();
        $ids = array_values(array_unique(array_map(intval(...), [...$deBase, ...$deBodegas])));
        sort($ids);

        return $ids;
    }

    /**
     * Con costo o sin precio fijo (presentaciones y precios_bodega tienen las dos columnas).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param Builder<TModel> $q
     *
     * @return Builder<TModel>
     */
    private static function conCosto(Builder $q): Builder
    {
        return $q->where('costo', '>', 0)->orWhere('precio_fijo', false);
    }

    private function unProducto(int $productoId, ?int $bodegaId, ?User $usuario): void
    {
        $producto = Producto::query()->findOrFail($productoId);
        $ids = array_map(intval(...), Presentacion::query()->where('producto_id', $productoId)->orderBy('id')->pluck('id')->all());

        if ($ids === []) {
            return;
        }

        $precios = array_fill_keys($ids, ['fijo' => true]);

        $this->actualizar->ejecutar($producto, MotivoCambioPrecio::CargaInicial, $usuario, $precios, self::NOTA, [$ids[0] => 0.0], $bodegaId);
    }
}
