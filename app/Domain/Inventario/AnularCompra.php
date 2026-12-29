<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Precios\ActualizarPrecioProducto;
use App\Domain\Precios\PreciosDeBodega;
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
 *    de esta (CompraItem::costo_anterior) y el precio de venta, a como
 *    estaba, fijo o con % (CompraItem::precios_venta, 2026-12-29: en la
 *    compra se escoge si se deja o se ajusta); si después lo cambiaron en
 *    Productos y precios, se respeta ese. Si en la bodega se controla la
 *    existencia y ya se vendió, no alcanza y no se anula. El conteo interno
 *    con que se le quitó el stock infinito se queda: era lo que había de
 *    verdad.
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
        foreach ($items->sortBy('id')->groupBy('producto_id') as $delProducto) {
            $item = $delProducto->firstOrFail();

            if ($item->costo_anterior === null || $this->huboOtraDespues($compra, $item->producto_id)) {
                continue;
            }

            $producto = Producto::query()->with('categoria')->lockForUpdate()->findOrFail($item->producto_id);

            $this->precios->ejecutar($producto, MotivoCambioPrecio::Compra, $usuario, self::preciosDeAntes($compra, $item, $delProducto->last() ?? $item), "{$nota} · vuelve al costo de antes", costos: [$item->presentacion_id => $item->costo_anterior], bodegaId: $compra->bodega_id);
        }
    }

    /**
     * Los precios de venta como estaban antes de la compra. El que después
     * cambiaron a mano (ya no está como lo dejó la compra) se respeta. Las
     * compras de antes del 2026-12-29 no los guardaron: ahí el fijo se queda
     * y el que va con % sale del costo, igual que el que no tenía precio.
     *
     * @param CompraItem $primero el primer renglón del producto: trae cómo estaban
     * @param CompraItem $ultimo el último: trae cómo los dejó la compra
     *
     * @return array<int, array{precio?: float, fijo: bool}>
     */
    private static function preciosDeAntes(Compra $compra, CompraItem $primero, CompraItem $ultimo): array
    {
        $dejo = array_column($ultimo->precios_venta ?? [], null, 'presentacion_id');
        $hoy = PreciosDeBodega::deProducto($primero->producto_id, $compra->bodega_id);
        $precios = [];

        foreach ($primero->precios_venta ?? [] as $estaba) {
            $id = $estaba['presentacion_id'];
            $actual = $hoy[$id] ?? null;

            if ($actual === null || ! isset($dejo[$id]) || abs($actual->precio - $dejo[$id]['despues']) >= 0.00005 || $actual->precio_fijo !== $dejo[$id]['despues_fijo']) {
                continue;
            }

            $precios[$id] = $estaba['antes'] > 0
                ? ['precio' => (float) $estaba['antes'], 'fijo' => $estaba['antes_fijo']]
                : ['fijo' => $estaba['antes_fijo']];
        }

        return $precios;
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
