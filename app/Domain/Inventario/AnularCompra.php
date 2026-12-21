<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Precios\ActualizarPrecioProducto;
use App\Enums\MotivoCambioPrecio;
use App\Enums\TipoMovimiento;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Anular una compra (2026-12-21, pedido del cliente), con el motivo:
 *
 *  - Por validar: solo queda anulada; no había tocado la bodega.
 *  - Validada: sale de la bodega lo que entró (en el kárdex, «ANULACIÓN
 *    COMPRA N», como compra en negativo) y, de cada producto al que después
 *    no se le hizo otra compra en esa bodega, el costo vuelve al de antes
 *    de esta (CompraItem::costo_anterior) y el precio sale de él con su %.
 *    Si en la bodega se controla la existencia y ya se vendió, no alcanza
 *    y no se anula. El conteo interno con que se le quitó el stock
 *    infinito se queda: era lo que había de verdad.
 *
 * Anulada no sale en el reporte de compras ni como la última compra.
 */
final class AnularCompra
{
    public function __construct(
        private readonly MoverExistencia $mover,
        private readonly ActualizarPrecioProducto $precios,
    ) {}

    /**
     * @throws ReglaNegocioException
     */
    public function ejecutar(Compra $compra, User $usuario, string $motivo): Compra
    {
        $motivo = trim($motivo);

        if ($motivo === '') {
            throw new ReglaNegocioException('Escriba por qué se anula la compra.');
        }

        return DB::transaction(function () use ($compra, $usuario, $motivo): Compra {
            $compra = Compra::query()->lockForUpdate()->findOrFail($compra->id);

            if ($compra->estaAnulada()) {
                throw new ReglaNegocioException("La compra {$compra->numero} ya está anulada.");
            }

            if ($compra->estaValidada()) {
                $this->sacar($compra, $usuario);
            }

            $compra->forceFill([
                'anulada_at'       => now(),
                'anulada_por'      => $usuario->id,
                'motivo_anulacion' => $motivo,
            ])->save();

            return $compra;
        });
    }

    private function sacar(Compra $compra, User $usuario): void
    {
        $nota = "ANULACIÓN COMPRA {$compra->numero}";
        $items = $compra->items()->with('presentacion.producto')->orderBy('producto_id')->orderBy('presentacion_id')->orderBy('id')->get();

        foreach ($items as $item) {
            $this->mover->ejecutar($compra->bodega_id, $item->presentacion, -$item->cantidad, TipoMovimiento::Compra, $usuario, compraId: $compra->id, costo: round($item->costo_unidad * max(1, $item->presentacion->contenido), 4), nota: $nota);
        }

        // El primer renglón de cada producto trae el costo de antes de la compra.
        foreach ($items->sortBy('id')->unique('producto_id') as $item) {
            if ($item->costo_anterior === null || $this->huboOtraDespues($compra, $item->producto_id)) {
                continue;
            }

            $producto = Producto::query()->with('categoria')->lockForUpdate()->findOrFail($item->producto_id);

            $this->precios->ejecutar($producto, MotivoCambioPrecio::Compra, $usuario, [], "{$nota} · vuelve al costo de antes", costos: [$item->presentacion_id => $item->costo_anterior], bodegaId: $compra->bodega_id);
        }
    }

    /**
     * Si después de esta compra entró otra del producto en esa bodega (validada y no anulada).
     */
    private function huboOtraDespues(Compra $compra, int $productoId): bool
    {
        return CompraItem::query()
            ->where('producto_id', $productoId)
            ->whereHas('compra', fn (Builder $q): Builder => $q->where('bodega_id', $compra->bodega_id)->where('id', '>', $compra->id)->whereNotNull('validada_at')->whereNull('anulada_at'))
            ->exists();
    }
}
