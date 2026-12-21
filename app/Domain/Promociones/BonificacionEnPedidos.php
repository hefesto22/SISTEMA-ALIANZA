<?php

declare(strict_types=1);

namespace App\Domain\Promociones;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\CorregirPedido;
use App\Domain\Pedidos\RecalcularPedido;
use App\Enums\AccionBitacora;
use App\Enums\EstadoPedido;
use App\Models\Bitacora;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Le pone la bonificación de una promoción nueva (o de una línea que ganó un
 * producto) a lo que ya se levantó con esos productos, del más viejo al más
 * nuevo y hasta el tope de cada bodega (2026-12-21, pedido del cliente: «que
 * se aplique a validado y pendiente»):
 *
 *  - validados sin imprimir: se corrigen sin cambiar cantidades
 *    (CorregirPedido: entra el regalo y sale de la bodega); si la
 *    bonificación no cambia, no queda nada;
 *  - preventas pendientes, con stock infinito o sin él: se vuelven a
 *    calcular como al validarlas (queda en la bitácora del manifiesto);
 *  - impresos: no se tocan (corregirlos anula su factura); solo se dicen
 *    los que cambiarían.
 */
final class BonificacionEnPedidos
{
    public function __construct(
        private readonly CorregirPedido $corregir,
        private readonly RecalcularPedido $recalcular,
    ) {}

    /**
     * @param list<int> $productoIds los productos que compra el cliente en la promoción
     *
     * @return array{validados: list<string>, pendientes: list<string>, impresos: Collection<int, Pedido>}
     */
    public function aplicar(array $productoIds, User $usuario, string $motivo): array
    {
        $validados = [];

        foreach ($this->conLosProductos(EstadoPedido::PorImprimir, $productoIds) as $pedido) {
            try {
                $this->corregir->ejecutar($pedido, [], $usuario, $motivo);
                $validados[] = (string) $pedido->numero;
            } catch (ReglaNegocioException) {
                continue;
            }
        }

        $pendientes = [];

        foreach ($this->conLosProductos(EstadoPedido::Pendiente, $productoIds) as $pedido) {
            $antes = $pedido->total;
            $regalosAntes = self::regalos($pedido);

            try {
                $this->recalcular->ejecutar($pedido, preciosVigentes: false, respetarPromocionesDelPedido: true);
            } catch (ReglaNegocioException) {
                continue;
            }

            $pedido->refresh();

            if (self::regalos($pedido) === $regalosAntes) {
                continue;
            }

            Bitacora::anotar($pedido->manifiesto_id, AccionBitacora::Cambio, Bitacora::delPedido($pedido).' · '.$motivo.' · '.lempiras($antes).' → '.lempiras($pedido->total), $usuario, $pedido->id);
            $pendientes[] = $pedido->numero ?? '#'.$pedido->id;
        }

        $impresos = $this->conLosProductos(EstadoPedido::Impreso, $productoIds)
            ->filter(fn (Pedido $pedido): bool => $this->cambiariaElRegalo($pedido))
            ->values();

        return ['validados' => $validados, 'pendientes' => $pendientes, 'impresos' => $impresos];
    }

    /**
     * Las unidades de esos productos que lleva el pedido (de lo que se cobra).
     *
     * @param list<int> $productoIds
     */
    public static function unidades(Pedido $pedido, array $productoIds): int
    {
        return (int) PedidoItem::query()
            ->where('pedido_id', $pedido->id)
            ->where('bonificacion', false)
            ->whereIn('producto_id', $productoIds)
            ->get()
            ->sum(fn (PedidoItem $item): int => $item->unidades());
    }

    /**
     * Los pedidos en ese estado que llevan alguno de esos productos (de lo
     * que se cobra), del más viejo al más nuevo.
     *
     * @param list<int> $productoIds
     *
     * @return Collection<int, Pedido>
     */
    private function conLosProductos(EstadoPedido $estado, array $productoIds): Collection
    {
        if ($productoIds === []) {
            return new Collection;
        }

        return Pedido::query()
            ->where('estado', $estado)
            ->whereHas('items', fn (Builder $q): Builder => $q->where('bonificacion', false)->whereIn('producto_id', $productoIds))
            ->with('cliente:id,nombre')
            ->orderBy('fecha')
            ->orderBy('id')
            ->get();
    }

    /**
     * Si al volver a calcular el pedido cambiaría lo que se regala (se
     * calcula y se deshace: el pedido queda como estaba).
     */
    private function cambiariaElRegalo(Pedido $pedido): bool
    {
        $antes = self::regalos($pedido);

        DB::beginTransaction();

        try {
            $this->recalcular->ejecutar($pedido, preciosVigentes: false, respetarPromocionesDelPedido: true);

            return self::regalos($pedido) !== $antes;
        } catch (ReglaNegocioException) {
            return false;
        } finally {
            DB::rollBack();
        }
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
