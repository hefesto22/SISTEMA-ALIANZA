<?php

declare(strict_types=1);

namespace App\Domain\Pedidos;

use App\Domain\Precios\CalculadoraPrecio;
use App\Domain\Precios\PreciosDeBodega;
use App\Domain\Promociones\LineaPromocion;
use App\Domain\Promociones\MotorPromociones;
use App\Domain\Promociones\RegaloPromocion;
use App\Domain\Promociones\UsoDePromociones;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Presentacion;
use App\Models\Promocion;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Recalcula líneas y totales de un pedido.
 *
 * Con $preciosVigentes = true toma el precio que tiene HOY la presentación
 * de cada línea (al levantar la preventa y al validar en bodega). Las
 * cantidades que se cobran son las despachadas si bodega ya validó; si no,
 * las pedidas.
 *
 * Con $sinPerdida (al despachar cobrando el precio del pedido) la línea
 * cuyo precio ya quedó por debajo del costo de hoy pasa al precio de hoy:
 * no se vende a pérdida.
 *
 * Promociones: se aplican las vigentes hoy en la bodega del pedido. Con $respetarPromocionesDelPedido
 * (al despachar) también cuentan las que ya tenía el pedido aunque se hayan
 * desactivado después: al cliente se le respeta lo que le ofrecieron.
 *
 * Bonificaciones (promociones gratis): el regalo va en su propia línea
 * (`bonificacion`), con 100 % de descuento, y se acomoda solo con lo que
 * se cobra: en la preventa es lo que pide; al validar o corregir es lo que
 * sale (si ya no se cumple, sale 0 o se quita). Las condiciones solo
 * cuentan las líneas que se cobran.
 *
 * Tope (promociones del plan del proveedor): el regalo no pasa de lo que
 * queda autorizado sin contar este pedido (UsoDePromociones). Esas
 * promociones se bloquean mientras se calcula, para que dos pedidos al mismo
 * tiempo no tomen las mismas unidades; si ya no queda, no hay regalo.
 *
 * Descuento del pedido (venta en bodega, o el vendedor de ruta con descuento
 * a un cliente mayorista): el % (`descuento_mayoreo_porcentaje`, ya revisado
 * contra el tope del usuario: VentaEnBodega::datos) se le quita a cada
 * línea que se cobra y no tiene promoción, sin bajar del costo de hoy de su
 * presentación: si el % lo dejaría por debajo, se rebaja solo hasta el costo
 * (y si ya está en el costo o abajo, nada). Va en `descuento` y, aparte, en
 * `descuento_mayoreo`. Si el pedido trae `descuento_proveedor_id`, solo a los
 * productos de ese proveedor. Al cliente mayorista (2026-12-22) va el %
 * completo a todo lo que se cobra, gravado o exento, también a las líneas
 * con promoción (sobre lo que queda después de la promoción), sin el freno
 * del costo: el cliente lo quiere así.
 *
 * Bonificación extra (`bonificacion_extra`, Pedidos → «Bonificación extra»):
 * no lleva promociones ni descuento del pedido; cada línea va con 100 % de
 * descuento, así que todo sale en L 0.00 (el precio queda a la vista).
 *
 * Promoción aparte (`promocion_aparte`, «La promoción se valida aparte» en
 * Validar; 2026-12-23): no lleva promociones (ni regalos ni descuento de
 * promoción) porque la promoción se registra aparte, a mano. El regalo que
 * ya traía queda en 0. Los demás descuentos (mayorista) siguen igual.
 *
 * Por línea: subtotal (bruto) − descuento = neto; el ISV va sobre el neto.
 */
final class RecalcularPedido
{
    public function __construct(private readonly MotorPromociones $motor) {}

    public function ejecutar(Pedido $pedido, bool $preciosVigentes = true, bool $respetarPromocionesDelPedido = false, bool $sinPerdida = false): Pedido
    {
        return DB::transaction(fn (): Pedido => $this->recalcular($pedido, $preciosVigentes, $respetarPromocionesDelPedido, $sinPerdida));
    }

    private function recalcular(Pedido $pedido, bool $preciosVigentes, bool $respetarPromocionesDelPedido, bool $sinPerdida): Pedido
    {
        $tasaIsv = CalculadoraPrecio::tasaIsv();
        $pedido->load(['items.producto', 'items.presentacion']);

        /** @var Collection<int, PedidoItem> $items */
        $items = $pedido->items;

        // Con el costo y el precio de la bodega del pedido (o los de base si no tiene los suyos).
        PreciosDeBodega::aplicar($items->map(fn (PedidoItem $item): Presentacion => $item->presentacion), $pedido->bodega_id);

        foreach ($items as $item) {
            $costo = round($item->presentacion->costo, 4);
            $quedaBajoCosto = $sinPerdida && round($item->precio, 4) < $costo;

            if ($preciosVigentes || $quedaBajoCosto) {
                $item->precio = $item->presentacion->precio;
                $item->gravado = $item->producto->gravado;
            }
        }

        $lineas = [];

        foreach ($items as $item) {
            if ($item->bonificacion) {
                continue;
            }

            $lineas[] = new LineaPromocion(
                clave: $item->id,
                productoId: $item->producto_id,
                presentacionId: $item->presentacion_id,
                contenido: $item->contenido,
                cantidad: $item->cantidadFacturable(),
                precio: $item->precio,
            );
        }

        /** @var Collection<int, Promocion> $promociones */
        $promociones = $pedido->bonificacion_extra || $pedido->promocion_aparte ? new Collection : $this->promociones($pedido, $items, $respetarPromocionesDelPedido);
        $resultado = $this->motor->calcular($lineas, $promociones, $this->disponibles($pedido, $promociones));
        $items = $this->bonificaciones($pedido, $items, $resultado->regalos);

        $subtotal = 0.0;
        $descuento = 0.0;
        $mayoreo = 0.0;
        $isv = 0.0;
        // Al mayorista, siempre el 3 % (venda quien venda) y a todo lo que se cobra, también con
        // promoción; se pone aquí para que cualquier recálculo lo lleve (2026-12-23). Si no es
        // mayorista, el % del pedido y la promoción queda sola.
        $mayorista = ! $pedido->bonificacion_extra && VentaEnBodega::esMayorista($pedido->cliente_id);
        $porcentaje = $mayorista ? VentaEnBodega::descuentoMayorista() : max(0.0, min(100.0, $pedido->descuento_mayoreo_porcentaje));
        $soloProveedor = $mayorista ? null : $pedido->descuento_proveedor_id;
        $aTodo = $mayorista && $porcentaje > 0;

        foreach ($items as $item) {
            $item->subtotal = round($item->precio * $item->cantidadFacturable(), 2);
            $item->descuento_mayoreo = 0.0;

            if ($item->bonificacion) {
                $item->descuento = $item->subtotal;
            } elseif ($pedido->bonificacion_extra) {
                $item->descuento = $item->subtotal;
                $item->promocion_id = null;
            } else {
                $aplicado = $resultado->descuentoDe($item->id);
                $item->descuento = min($item->subtotal, $aplicado->monto ?? 0.0);
                $item->promocion_id = $aplicado?->promocion->id;

                // El descuento del pedido (si es solo de un proveedor, a sus productos): sin
                // promoción y sin bajar del costo; al mayorista, el % completo a todo, también
                // con promoción (sobre lo que queda), gravado o exento (2026-12-22).
                if ($porcentaje > 0 && ($aTodo || $item->descuento <= 0) && ($soloProveedor === null || $item->producto->proveedor_id === $soloProveedor)) {
                    $item->descuento_mayoreo = $aTodo
                        ? round(($item->subtotal - $item->descuento) * $porcentaje / 100, 2)
                        : self::descuentoHastaElCosto($item->subtotal - $item->descuento, $item->presentacion->costo * $item->cantidadFacturable(), $porcentaje);
                    $item->descuento = round($item->descuento + $item->descuento_mayoreo, 2);
                }
            }

            $neto = round($item->subtotal - $item->descuento, 2);
            $item->isv = $item->gravado ? round($neto * $tasaIsv, 2) : 0.0;
            $item->total = round($neto + $item->isv, 2);
            $item->save();

            $subtotal += $item->subtotal;
            $descuento += $item->descuento;
            $mayoreo += $item->descuento_mayoreo;
            $isv += $item->isv;
        }

        if ($mayorista) {
            $pedido->forceFill(['descuento_mayoreo_porcentaje' => $porcentaje, 'descuento_proveedor_id' => null]);
        }

        $pedido->forceFill([
            'subtotal'          => round($subtotal, 2),
            'descuento'         => round($descuento, 2),
            'descuento_mayoreo' => round($mayoreo, 2),
            'isv'               => round($isv, 2),
            'total'             => round($subtotal - $descuento + $isv, 2),
        ])->save();

        $pedido->setRelation('items', $items->sortBy('id')->values());

        return $pedido;
    }

    /**
     * El descuento de venta en bodega de una línea: el % de lo que se cobra,
     * sin que el precio quede por debajo del costo de hoy de la presentación.
     */
    public static function descuentoMayoreo(PedidoItem $item, float $porcentaje): float
    {
        return self::descuentoHastaElCosto($item->subtotal, $item->presentacion->costo * $item->cantidadFacturable(), $porcentaje);
    }

    /**
     * El $porcentaje de $bruto, sin pasar de lo que deja el bruto en el costo
     * (nunca negativo). También lo usa la preventa para mostrar el total.
     */
    public static function descuentoHastaElCosto(float $bruto, float $costo, float $porcentaje): float
    {
        $hastaElCosto = max(0.0, round($bruto - round($costo, 2), 2));

        return min(round($bruto * $porcentaje / 100, 2), $hastaElCosto);
    }

    /**
     * Deja una línea de bonificación por cada regalo (promoción y
     * presentación). Sin validar, su cantidad es el regalo; validado (o
     * corrigiendo), lo que sale es el regalo y lo que "pidió" se queda. La
     * que ya no toca se quita; si ya se había ofrecido al validar, queda en 0.
     *
     * @param Collection<int, PedidoItem> $items
     * @param list<RegaloPromocion> $regalos
     *
     * @return Collection<int, PedidoItem> las líneas que quedan (se guardan al sacar los totales)
     */
    private function bonificaciones(Pedido $pedido, Collection $items, array $regalos): Collection
    {
        $validado = $items->contains(fn (PedidoItem $item): bool => ! $item->bonificacion && $item->cantidad_despachada !== null);
        $actuales = $items->filter(fn (PedidoItem $item): bool => $item->bonificacion)->keyBy(fn (PedidoItem $item): string => "{$item->promocion_id}-{$item->presentacion_id}");
        $quedan = $items->reject(fn (PedidoItem $item): bool => $item->bonificacion)->values();
        $tocan = [];

        foreach ($regalos as $regalo) {
            $clave = "{$regalo->promocion->id}-{$regalo->presentacion->id}";
            $item = $actuales->get($clave);

            if (! $item instanceof PedidoItem) {
                PreciosDeBodega::aplicar([$regalo->presentacion], $pedido->bodega_id);
                $item = new PedidoItem(['producto_id' => $regalo->presentacion->producto_id, 'presentacion_id' => $regalo->presentacion->id, 'cantidad' => 0]);
                $item->pedido_id = $pedido->id;
                $item->promocion_id = $regalo->promocion->id;
                $item->bonificacion = true;
                $item->precio = $regalo->presentacion->precio;
                $item->gravado = $regalo->presentacion->producto->gravado;
                $item->setRelation('presentacion', $regalo->presentacion);
            }

            if ($validado) {
                $item->cantidad_despachada = $regalo->cantidad;
            } else {
                $item->cantidad = $regalo->cantidad;
            }

            $tocan[$clave] = true;
            $quedan->push($item);
        }

        foreach ($actuales as $clave => $item) {
            if (isset($tocan[$clave])) {
                continue;
            }

            if ($validado && $item->cantidad > 0) {
                $item->cantidad_despachada = 0;
                $quedan->push($item);
            } else {
                $item->delete();
            }
        }

        return $quedan;
    }

    /**
     * Lo que le queda de regalo a cada promoción con tope, sin contar este
     * pedido. Bloquea esas promociones hasta que termina la transacción.
     *
     * @param Collection<int, Promocion> $promociones
     *
     * @return array<int, int>
     */
    private function disponibles(Pedido $pedido, Collection $promociones): array
    {
        $conTope = $promociones->filter(fn (Promocion $promocion): bool => $promocion->tieneTope());

        if ($conTope->isEmpty()) {
            return [];
        }

        // El tope de ahora mismo, con la promoción bloqueada.
        $topes = Promocion::query()->whereKey($conTope->modelKeys())->lockForUpdate()->pluck('tope_unidades', 'id');

        foreach ($conTope as $promocion) {
            $tope = $topes->get($promocion->id);
            $promocion->tope_unidades = is_numeric($tope) ? (int) $tope : null;
        }

        // Con el tope repartido, lo que le queda a la bodega del pedido.
        return UsoDePromociones::disponibles($conTope, $pedido->id, $pedido->bodega_id);
    }

    /**
     * Vigentes hoy en la bodega del pedido y, si se pide, también las que ya
     * traía el pedido.
     *
     * @param Collection<int, PedidoItem> $items
     *
     * @return Collection<int, Promocion>
     */
    private function promociones(Pedido $pedido, Collection $items, bool $respetarPromocionesDelPedido): Collection
    {
        $promociones = Promocion::query()->vigentes()->paraBodega($pedido->bodega_id)->with(Promocion::PARA_CALCULAR)->get();

        $delPedido = $items->pluck('promocion_id')->filter()->unique()->values()->all();

        if ($respetarPromocionesDelPedido && $delPedido !== []) {
            $promociones = $promociones->merge(Promocion::query()->with(Promocion::PARA_CALCULAR)->whereKey($delPedido)->get());
        }

        return $promociones->sortBy('id')->values();
    }
}
