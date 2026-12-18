<?php

declare(strict_types=1);

namespace App\Domain\Pedidos;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\ModoInventario;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\AccionBitacora;
use App\Enums\EstadoPedido;
use App\Models\Bitacora;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\PlanPromocion;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\PromocionCondicion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pone al día las preventas (pedidos pendientes) mientras se arranca con
 * stock infinito, para cuadrar (pedido del cliente, 18/12/2026):
 *
 *  - precios(): al cambiar el precio o el costo de un producto (Productos
 *    y precios → Actualizar, o el % de su categoría), sus líneas en las
 *    preventas de las bodegas donde ese producto va con stock infinito
 *    toman el precio de hoy de esa bodega. Las demás líneas no se tocan.
 *  - delPlan(): al guardar un plan del proveedor, las preventas que traen
 *    sus productos con stock infinito se vuelven a calcular: si cumplen
 *    una línea, se les agrega la bonificación, del más viejo al más nuevo
 *    y hasta el tope de su bodega (RecalcularPedido; UsoDePromociones).
 *
 * "Con stock infinito" es cualquiera de los tres interruptores
 * (ModoInventario): la bodega entera, el producto en todas o el producto en
 * esa bodega. Solo pendientes: lo validado ya no se toca (para eso está
 * Corregir). Cada preventa que cambia queda en la bitácora del manifiesto
 * ("Cambió la preventa", con el total de antes y el de ahora). Si una no se
 * puede recalcular, se queda como estaba y siguen las demás.
 */
final class PreventasConStockInfinito
{
    /** @var array<int, list<int>> [bodega => productos que ahí van con stock infinito] */
    private array $sinLimite = [];

    public function __construct(private readonly RecalcularPedido $recalcular) {}

    /**
     * Las líneas de esos productos, al precio de hoy (en $bodegaId o, sin
     * bodega, en todas).
     *
     * @param list<int> $productoIds
     *
     * @return list<string> los números de las preventas que cambiaron
     */
    public function precios(array $productoIds, ?int $bodegaId, ?User $usuario, string $porQue): array
    {
        $this->sinLimite = [];
        $cambiaron = [];

        foreach ($this->pendientes($productoIds, $bodegaId) as $pedido) {
            $suyos = $this->sinLimiteEn($productoIds, $pedido->bodega_id);

            if ($suyos === []) {
                continue;
            }

            $antes = $pedido->total;

            try {
                $cambio = DB::transaction(function () use ($pedido, $suyos): bool {
                    $items = $pedido->items()->where('bonificacion', false)->whereIn('producto_id', $suyos)->with(['producto', 'presentacion'])->get();
                    // El precio de hoy en la bodega del pedido (o el de base si no tiene el suyo).
                    PreciosDeBodega::aplicar($items->map(fn (PedidoItem $item): Presentacion => $item->presentacion), $pedido->bodega_id);
                    $alguno = false;

                    foreach ($items as $item) {
                        $precio = round($item->presentacion->precio, 4);

                        if (abs($item->precio - $precio) < 0.00005 && $item->gravado === $item->producto->gravado) {
                            continue;
                        }

                        PedidoItem::query()->whereKey($item->id)->update(['precio' => $precio, 'gravado' => $item->producto->gravado]);
                        $alguno = true;
                    }

                    if ($alguno) {
                        $this->recalcular->ejecutar($pedido, preciosVigentes: false, respetarPromocionesDelPedido: true);
                    }

                    return $alguno;
                });
            } catch (ReglaNegocioException) {
                continue;
            }

            if ($cambio) {
                $cambiaron[] = $this->anotar($pedido, $antes, $porQue, $usuario);
            }
        }

        return $cambiaron;
    }

    /**
     * Las preventas con productos del plan (los que se compran en sus
     * líneas), vueltas a calcular para que lleven la bonificación que
     * cumplen.
     *
     * @return list<string> los números de las preventas que cambiaron
     */
    public function delPlan(PlanPromocion $plan, ?User $usuario): array
    {
        $productos = array_values(array_unique(array_map(intval(...), PromocionCondicion::query()
            ->whereIn('promocion_id', $plan->promociones()->select('id'))
            ->pluck('producto_id')
            ->all())));

        return $this->promociones($productos, $usuario, "Bonificación del plan {$plan->nombre} (stock infinito)");
    }

    /**
     * @param list<int> $productoIds
     *
     * @return list<string>
     */
    public function promociones(array $productoIds, ?User $usuario, string $porQue): array
    {
        $this->sinLimite = [];
        $cambiaron = [];

        foreach ($this->pendientes($productoIds, null) as $pedido) {
            if ($this->sinLimiteEn($productoIds, $pedido->bodega_id) === []) {
                continue;
            }

            $antes = $pedido->total;
            $regalosAntes = self::regalos($pedido);

            try {
                $this->recalcular->ejecutar($pedido, preciosVigentes: false, respetarPromocionesDelPedido: true);
            } catch (ReglaNegocioException) {
                continue;
            }

            $pedido->refresh();

            if (self::regalos($pedido) === $regalosAntes && abs($pedido->total - $antes) < 0.005) {
                continue;
            }

            $cambiaron[] = $this->anotar($pedido, $antes, $porQue, $usuario);
        }

        return $cambiaron;
    }

    /**
     * "A, B, C, D, E, F y 3 más".
     *
     * @param list<string> $numeros
     */
    public static function nombrar(array $numeros): string
    {
        $resto = count($numeros) - 6;

        return implode(', ', array_slice($numeros, 0, 6)).($resto > 0 ? " y {$resto} más" : '');
    }

    /**
     * Las preventas que traen esos productos (de lo que se cobra), del más
     * viejo al más nuevo.
     *
     * @param list<int> $productoIds
     *
     * @return Collection<int, Pedido>
     */
    private function pendientes(array $productoIds, ?int $bodegaId): Collection
    {
        if ($productoIds === []) {
            return new Collection;
        }

        $pedidos = Pedido::query()
            ->where('estado', EstadoPedido::Pendiente)
            ->whereHas('items', fn (Builder $items): Builder => $items->where('bonificacion', false)->whereIn('producto_id', $productoIds));

        if ($bodegaId !== null) {
            $pedidos->where('bodega_id', $bodegaId);
        }

        return $pedidos->orderBy('fecha')->orderBy('id')->get();
    }

    /**
     * De esos productos, los que van con stock infinito en la bodega (todos
     * si la bodega entera lo tiene).
     *
     * @param list<int> $productoIds
     *
     * @return list<int>
     */
    private function sinLimiteEn(array $productoIds, int $bodegaId): array
    {
        if (! array_key_exists($bodegaId, $this->sinLimite)) {
            $this->sinLimite[$bodegaId] = ModoInventario::stockInfinito($bodegaId)
                ? $productoIds
                : ModoInventario::sinLimite(Producto::query()->whereKey($productoIds)->get(), $bodegaId);
        }

        return $this->sinLimite[$bodegaId];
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

    private function anotar(Pedido $pedido, float $antes, string $porQue, ?User $usuario): string
    {
        $pedido->refresh();

        Bitacora::anotar($pedido->manifiesto_id, AccionBitacora::Cambio, Bitacora::delPedido($pedido).' · '.$porQue.' · '.lempiras($antes).' → '.lempiras($pedido->total), $usuario, $pedido->id);

        return $pedido->numero ?? '#'.$pedido->id;
    }
}
