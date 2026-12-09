<?php

declare(strict_types=1);

namespace App\Domain\Pedidos;

use App\Domain\Precios\CalculadoraPrecio;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Presentacion;
use Closure;

/**
 * Lo que cambió de cada producto de un pedido, para la bitácora del
 * manifiesto (App\Models\Bitacora::$cambios): al cambiar la preventa (lo
 * que pide), al validar (de lo que pidió a lo que sale) y al corregir (lo
 * que sale). Va por presentación, el producto en su medida (CJ12, UN…);
 * los regalos no cuentan: se vuelven a calcular solos.
 *
 * Se anota desde el 2026-12-08. Lo lee App\Domain\Reportes\DetalleDePedidos
 * (Ver liquidación → Ver detalle y la hoja Bitácora del manifiesto).
 *
 * @phpstan-type Cantidades array<int, array{cantidad: int, unitario: float}>
 * @phpstan-type CambioDeLinea array{presentacion_id: int, producto: string, sigla: string, antes: int, despues: int, unitario: float}
 */
final class CambiosDeLineas
{
    /**
     * Lo que pide de cada presentación (sin los regalos).
     *
     * @return Cantidades
     */
    public static function pide(Pedido $pedido): array
    {
        return self::contar($pedido, fn (PedidoItem $item): int => $item->cantidad);
    }

    /**
     * Lo que sale de cada presentación (sin los regalos).
     *
     * @return Cantidades
     */
    public static function sale(Pedido $pedido): array
    {
        return self::contar($pedido, fn (PedidoItem $item): int => $item->cantidadFacturable());
    }

    /**
     * De $antes a $despues, solo lo que cambió, en el orden de las líneas
     * (las que se quitaron, al final).
     *
     * @param Cantidades $antes
     * @param Cantidades $despues
     *
     * @return list<CambioDeLinea>
     */
    public static function entre(array $antes, array $despues): array
    {
        $ids = array_values(array_unique([...array_keys($despues), ...array_keys($antes)]));
        $cambiaron = array_values(array_filter($ids, fn (int $id): bool => ($antes[$id]['cantidad'] ?? 0) !== ($despues[$id]['cantidad'] ?? 0)));

        if ($cambiaron === []) {
            return [];
        }

        $presentaciones = Presentacion::query()
            ->with(['producto:id,descripcion', 'unidadMedida:id,codigo'])
            ->whereKey($cambiaron)
            ->get()
            ->keyBy('id');
        $cambios = [];

        foreach ($cambiaron as $id) {
            $presentacion = $presentaciones->get($id);

            $cambios[] = [
                'presentacion_id' => $id,
                'producto'        => $presentacion instanceof Presentacion ? $presentacion->producto->descripcion : "PRODUCTO #{$id}",
                'sigla'           => $presentacion instanceof Presentacion ? $presentacion->sigla() : '',
                'antes'           => $antes[$id]['cantidad'] ?? 0,
                'despues'         => $despues[$id]['cantidad'] ?? 0,
                'unitario'        => $despues[$id]['unitario'] ?? $antes[$id]['unitario'] ?? 0.0,
            ];
        }

        return $cambios;
    }

    /**
     * El precio de una con ISV y descuento (lo que cuesta en el pedido); si
     * no sale ninguna, el de la línea con ISV.
     */
    public static function unitario(PedidoItem $item): float
    {
        $sale = $item->cantidadFacturable();

        if ($sale > 0 && $item->total > 0) {
            return round($item->total / $sale, 4);
        }

        return round($item->precio * ($item->gravado ? 1 + CalculadoraPrecio::tasaIsv() : 1), 4);
    }

    /**
     * @param Closure(PedidoItem): int $cuanto
     *
     * @return Cantidades
     */
    private static function contar(Pedido $pedido, Closure $cuanto): array
    {
        $cuentas = [];
        $items = PedidoItem::query()
            ->where('pedido_id', $pedido->id)
            ->where('bonificacion', false)
            ->orderBy('id')
            ->get();

        foreach ($items as $item) {
            $cuentas[$item->presentacion_id] ??= ['cantidad' => 0, 'unitario' => self::unitario($item)];
            $cuentas[$item->presentacion_id]['cantidad'] += $cuanto($item);
        }

        return $cuentas;
    }
}
