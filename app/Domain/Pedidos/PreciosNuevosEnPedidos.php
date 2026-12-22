<?php

declare(strict_types=1);

namespace App\Domain\Pedidos;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\AccionBitacora;
use App\Enums\EstadoPedido;
use App\Models\Bitacora;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Presentacion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Al cambiar el precio de un producto (Productos y precios → Actualizar, o
 * el % de su categoría), sus líneas en las preventas pendientes y en los
 * pedidos validados sin imprimir toman el precio de hoy de la bodega del
 * pedido (2026-12-22, pedido del cliente; antes solo las pendientes con
 * stock infinito). Lo impreso no se toca: ya tiene factura.
 *
 * Cada pedido que cambia queda en la bitácora del manifiesto, con el total
 * de antes y el de ahora. Al validado no se le cambia el regalo (ya salió
 * de la bodega): si con el precio nuevo cambiaría, se queda como estaba.
 * La bonificación extra no se toca (va en 0).
 */
final class PreciosNuevosEnPedidos
{
    public function __construct(private readonly RecalcularPedido $recalcular) {}

    /**
     * @param list<int> $productoIds
     * @param int|null $bodegaId los de esa bodega; null, todas (los de base)
     *
     * @return list<string> los números de los pedidos que cambiaron
     */
    public function aplicar(array $productoIds, ?int $bodegaId, ?User $usuario, string $porQue): array
    {
        if ($productoIds === []) {
            return [];
        }

        $pedidos = Pedido::query()
            ->whereIn('estado', [EstadoPedido::Pendiente, EstadoPedido::PorImprimir])
            ->where('bonificacion_extra', false)
            ->whereHas('items', fn (Builder $items): Builder => $items->where('bonificacion', false)->whereIn('producto_id', $productoIds))
            ->when($bodegaId !== null, fn (Builder $query): Builder => $query->where('bodega_id', $bodegaId))
            ->orderBy('fecha')
            ->orderBy('id')
            ->get();

        $cambiaron = [];

        foreach ($pedidos as $pedido) {
            $antes = $pedido->total;

            try {
                $cambio = DB::transaction(fn (): bool => $this->ponerPrecios($pedido, $productoIds));
            } catch (ReglaNegocioException) {
                continue;
            }

            if (! $cambio) {
                continue;
            }

            $pedido->refresh();
            Bitacora::anotar($pedido->manifiesto_id, AccionBitacora::Cambio, Bitacora::delPedido($pedido).' · '.$porQue.' · '.lempiras($antes).' → '.lempiras($pedido->total), $usuario, $pedido->id);
            $cambiaron[] = $pedido->numero ?? '#'.$pedido->id;
        }

        return $cambiaron;
    }

    /**
     * @param list<int> $productoIds
     *
     * @throws ReglaNegocioException si al validado le cambiaría el regalo (se deshace)
     */
    private function ponerPrecios(Pedido $pedido, array $productoIds): bool
    {
        $actual = Pedido::query()->lockForUpdate()->findOrFail($pedido->id);

        if (! in_array($actual->estado, [EstadoPedido::Pendiente, EstadoPedido::PorImprimir], true)) {
            return false;
        }

        $regalos = self::regalos($actual);
        $items = $actual->items()->where('bonificacion', false)->whereIn('producto_id', $productoIds)->with(['producto', 'presentacion'])->get();
        // El precio de hoy en la bodega del pedido (o el de base si no tiene el suyo).
        PreciosDeBodega::aplicar($items->map(fn (PedidoItem $item): Presentacion => $item->presentacion), $actual->bodega_id);
        $alguno = false;

        foreach ($items as $item) {
            $precio = round($item->presentacion->precio, 4);

            if (abs($item->precio - $precio) < 0.00005 && $item->gravado === $item->producto->gravado) {
                continue;
            }

            PedidoItem::query()->whereKey($item->id)->update(['precio' => $precio, 'gravado' => $item->producto->gravado]);
            $alguno = true;
        }

        if (! $alguno) {
            return false;
        }

        $this->recalcular->ejecutar($actual, preciosVigentes: false, respetarPromocionesDelPedido: true);

        if ($actual->estado === EstadoPedido::PorImprimir && self::regalos($actual) !== $regalos) {
            throw new ReglaNegocioException("Al pedido {$actual->numero} le cambiaría el regalo: se queda como estaba.");
        }

        return true;
    }

    /**
     * Lo que se regala en el pedido: [presentación => cuántas].
     *
     * @return array<int, int>
     */
    private static function regalos(Pedido $pedido): array
    {
        $regalos = [];

        foreach (PedidoItem::query()->where('pedido_id', $pedido->id)->where('bonificacion', true)->get() as $item) {
            $regalos[$item->presentacion_id] = ($regalos[$item->presentacion_id] ?? 0) + $item->cantidadFacturable();
        }

        ksort($regalos);

        return $regalos;
    }
}
