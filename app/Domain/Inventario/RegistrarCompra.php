<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Precios\ActualizarPrecioProducto;
use App\Domain\Precios\CalculadoraPrecio;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\MetodoCosto;
use App\Enums\MotivoCambioPrecio;
use App\Enums\TipoMovimiento;
use App\Models\Bodega;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\Configuracion;
use App\Models\Existencia;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Entra una compra de un proveedor a una bodega. Cada línea es un producto
 * en una de sus presentaciones (CJ de 48, CJ de 32, UN…); un mismo
 * producto puede venir en varias en la misma compra. Por cada línea:
 *
 * 1. El costo de la factura (de la presentación completa, con ISV si el
 *    producto es gravado) se pasa a sin ISV, como se guarda.
 * 2. El costo es uno por unidad del producto (ActualizarPrecioProducto) y
 *    el nuevo sale según Configuración:
 *      - promedio: (las unidades que hay del producto en ESA bodega, en
 *        cualquier presentación, × su costo ahí + las que entran × lo que
 *        costó cada una) ÷ total. Si no había (o no tenía costo), el de compra.
 *      - último: el de compra.
 *    Todas las presentaciones quedan con ese costo por unidad × lo que
 *    traen: una CJ24 a 240 y una CJ18 a 189 dan el mismo jabón a 10.21.
 * 3. El precio de cada presentación se recalcula con su % de utilidad
 *    (ActualizarPrecioProducto, que deja el historial): siempre cubre su
 *    costo. El de precio fijo pasa a "Con %" con el % que tiene (el suyo o
 *    el del producto o su categoría): desde la compra sale del costo
 *    (2026-12-19, pedido del cliente; antes se quedaba fijo y solo cambiaba
 *    el costo).
 * 4. Suma a la existencia de esa presentación en ESA bodega y deja el
 *    renglón en el kárdex.
 *
 * Un producto lo puede vender más de un proveedor (2026-12-19): si se le
 * compra a uno que no es el suyo, queda anotado en sus otros proveedores
 * (Producto::otrosProveedores). La categoría y el % siguen siendo los del
 * principal.
 *
 * Costo, precio, existencia y compras son de cada bodega
 * (App\Domain\Precios\PreciosDeBodega): la que todavía no tiene los suyos
 * de ese producto parte de los de base y desde esta compra queda con los
 * suyos. Lo que se compra se vende en esa bodega.
 *
 * Un producto con stock infinito en esa bodega (2026-12-08): antes de que
 * entre la compra se le quita y cada presentación queda en lo que había de
 * verdad ($habia, que pide la compra), como conteo interno "AL QUITAR EL
 * STOCK INFINITO · COMPRA N". Sin eso no se registra: así la compra suma a
 * lo que hay contado. El de todas las bodegas (Productos y precios), desde
 * el 2026-12-19 igual: pasa a ser de cada bodega donde se vende (en las
 * demás se sigue vendiendo sin límite) y en la de la compra se quita así.
 */
final class RegistrarCompra
{
    public function __construct(
        private readonly ActualizarPrecioProducto $precios,
        private readonly MoverExistencia $mover,
        private readonly StockInfinitoEnBodega $stockInfinito,
    ) {}

    /**
     * @param list<array{producto_id: int, presentacion_id: int, cantidad: int, costo: float}> $lineas costo = lo que dice la factura por la presentación completa, con ISV si es gravado
     * @param array<int, array<int, int>> $habia [producto_id => [presentacion_id => lo que había antes de la compra]] de los que tienen stock infinito en la bodega
     */
    public function ejecutar(
        Bodega $bodega,
        Proveedor $proveedor,
        array $lineas,
        User $usuario,
        ?string $facturaProveedor = null,
        ?Carbon $fecha = null,
        ?string $notas = null,
        array $habia = [],
    ): Compra {
        if ($lineas === []) {
            throw new ReglaNegocioException('Agregue al menos un producto a la compra.');
        }

        return DB::transaction(function () use ($bodega, $proveedor, $lineas, $usuario, $facturaProveedor, $fecha, $notas, $habia): Compra {
            $compra = Compra::query()->create([
                'bodega_id'         => $bodega->id,
                'proveedor_id'      => $proveedor->id,
                'factura_proveedor' => filled($facturaProveedor) ? trim((string) $facturaProveedor) : null,
                'fecha'             => ($fecha ?? now())->toDateString(),
                'notas'             => filled($notas) ? trim((string) $notas) : null,
                'user_id'           => $usuario->id,
            ]);

            $this->quitarStockInfinito($compra, $bodega, $lineas, $habia, $usuario);

            $metodo = Configuracion::actual()->metodo_costo;
            $subtotal = 0.0;
            $isv = 0.0;

            // En orden de producto y presentación, como los despachos: así una
            // compra y un despacho al mismo tiempo bloquean en el mismo orden.
            usort($lineas, fn (array $a, array $b): int => [$a['producto_id'], $a['presentacion_id']] <=> [$b['producto_id'], $b['presentacion_id']]);

            foreach ($lineas as $linea) {
                $item = $this->linea($compra, $bodega, $proveedor, $linea, $metodo, $usuario);
                $subtotal += $item->subtotal;
                $isv += $item->isv;
            }

            $compra->forceFill([
                'subtotal' => round($subtotal, 2),
                'isv'      => round($isv, 2),
                'total'    => round($subtotal + $isv, 2),
            ])->save();

            return $compra;
        });
    }

    /**
     * Los productos de la compra con stock infinito en esta bodega (o en
     * todas: deTodasABodegas()): se les quita y cada presentación que se
     * vende queda en lo que había antes de la compra (conteo interno). Si
     * falta alguna, no se registra.
     *
     * @param list<array{producto_id: int, presentacion_id: int, cantidad: int, costo: float}> $lineas
     * @param array<int, array<int, int>> $habia
     *
     * @throws ReglaNegocioException
     */
    private function quitarStockInfinito(Compra $compra, Bodega $bodega, array $lineas, array $habia, User $usuario): void
    {
        $ids = array_values(array_unique(array_map(fn (array $linea): int => $linea['producto_id'], $lineas)));
        $this->deTodasABodegas($bodega, $ids, $usuario);
        $conStock = StockInfinitoEnBodega::de($bodega->id, $ids);

        if ($conStock === []) {
            return;
        }

        $productos = Producto::query()
            ->whereKey($conStock)
            ->with('presentaciones.unidadMedida')
            ->orderBy('id')
            ->get();

        foreach ($productos as $producto) {
            $cuanto = $habia[$producto->id] ?? [];
            $falta = $producto->presentacionesActivas()->first(fn (Presentacion $presentacion): bool => ! array_key_exists($presentacion->id, $cuanto));

            if ($cuanto === [] || $falta !== null) {
                throw new ReglaNegocioException("{$producto->descripcion} tiene stock infinito en esta bodega: escriba cuánto había antes de esta compra.");
            }

            $this->stockInfinito->quitarYContar($bodega->id, $producto, $cuanto, $usuario, StockInfinitoEnBodega::AL_QUITAR." · compra {$compra->numero}");
        }
    }

    /**
     * Los de la compra con stock infinito de todas las bodegas: pasa a ser de
     * cada bodega donde se venden (y de la de la compra, que se lo quita
     * después con lo que había). En las demás se siguen vendiendo igual.
     *
     * @param list<int> $productoIds
     */
    private function deTodasABodegas(Bodega $bodega, array $productoIds, User $usuario): void
    {
        $productos = Producto::query()->whereKey($productoIds)->where('stock_infinito', true)->lockForUpdate()->get();

        if ($productos->isEmpty()) {
            return;
        }

        $bodegas = array_values(array_map(intval(...), Bodega::query()->activas()->whereKeyNot($bodega->id)->pluck('id')->all()));

        foreach ($productos as $producto) {
            foreach ($bodegas as $otra) {
                if (PreciosDeBodega::seVende($producto->id, $otra)) {
                    $this->stockInfinito->poner($otra, [$producto->id], StockInfinitoEnBodega::ERA_DE_TODAS, $usuario);
                }
            }

            $this->stockInfinito->poner($bodega->id, [$producto->id], StockInfinitoEnBodega::ERA_DE_TODAS, $usuario);
            $producto->forceFill(['stock_infinito' => false])->save();
        }
    }

    /**
     * Costo (sin ISV) con que queda cuando entran $entran a $costoEntra y
     * había $existencia (en la bodega) a $costoActual. Las
     * cantidades pesan igual en cualquier medida: unidades con costos de la
     * presentación completa dan el costo de la presentación completa.
     */
    public static function costoNuevo(MetodoCosto $metodo, int $existencia, float $costoActual, int $entran, float $costoEntra): float
    {
        if ($metodo === MetodoCosto::Ultimo || $existencia <= 0 || $costoActual <= 0) {
            return round($costoEntra, 4);
        }

        return round(($existencia * $costoActual + $entran * $costoEntra) / ($existencia + $entran), 4);
    }

    /**
     * @param array{producto_id: int, presentacion_id: int, cantidad: int, costo: float} $linea
     */
    private function linea(Compra $compra, Bodega $bodega, Proveedor $proveedor, array $linea, MetodoCosto $metodo, User $usuario): CompraItem
    {
        $producto = Producto::query()->with('categoria')->lockForUpdate()->findOrFail($linea['producto_id']);

        // Se le compró a otro proveedor que el suyo: queda anotado que ese también lo vende.
        if (! $producto->loVende($proveedor->id)) {
            $producto->otrosProveedores()->syncWithoutDetaching([$proveedor->id]);
        }

        $presentacion = Presentacion::query()->with('unidadMedida')->whereKey($linea['presentacion_id'])->where('producto_id', $producto->id)->first();

        if (! $presentacion instanceof Presentacion || ! $presentacion->activo) {
            throw new ReglaNegocioException("Escoja en qué presentación viene {$producto->etiqueta()}.");
        }

        $cantidad = $linea['cantidad'];
        $costoIngresado = round($linea['costo'], 4);

        if ($cantidad < 1) {
            throw new ReglaNegocioException("La cantidad de {$producto->etiqueta()} debe ser de 1 en adelante.");
        }

        if ($costoIngresado <= 0) {
            throw new ReglaNegocioException("El costo de {$producto->etiqueta()} debe ser mayor que cero.");
        }

        $unidades = $cantidad * $presentacion->contenido;
        $costoCompra = CalculadoraPrecio::aUnidadSinIsv($costoIngresado, $producto->gravado);

        // Con el costo que tiene en esta bodega (o el de base si todavía no tiene el suyo).
        PreciosDeBodega::aplicar([$presentacion], $bodega->id);

        // Las unidades del producto en esta bodega, en todas sus
        // presentaciones, antes de esta línea (el costo por unidad es uno).
        $hay = (int) Existencia::query()
            ->join('presentaciones', 'presentaciones.id', '=', 'existencias.presentacion_id')
            ->where('existencias.producto_id', $producto->id)
            ->where('existencias.bodega_id', $bodega->id)
            ->sum(DB::raw('existencias.cantidad * presentaciones.contenido'));
        $costoAnterior = $producto->precio_actualizado_at === null ? null : $presentacion->costo;
        $costoNuevo = self::costoNuevo($metodo, $hay, $presentacion->costo, $unidades, $costoCompra);

        // El precio fijo pasa a "Con %": desde la compra sale del costo con el % que tiene.
        $conPorcentaje = array_fill_keys(array_map(intval(...), Presentacion::query()->where('producto_id', $producto->id)->pluck('id')->all()), ['fijo' => false]);

        $this->precios->ejecutar($producto, MotivoCambioPrecio::Compra, $usuario, $conPorcentaje, "COMPRA {$compra->numero} · {$bodega->nombre}", costos: [$presentacion->id => $costoNuevo], bodegaId: $bodega->id);
        $presentacion->refresh();
        PreciosDeBodega::aplicar([$presentacion], $bodega->id);
        $presentacion->setRelation('producto', $producto);
        PreciosDeBodega::marcar($bodega->id, [$producto->id], true);

        $this->mover->ejecutar($bodega->id, $presentacion, $cantidad, TipoMovimiento::Compra, $usuario, compraId: $compra->id, costo: $costoCompra, nota: "COMPRA {$compra->numero}");

        // El total de la línea es el de la factura; el ISV sale de ahí.
        $total = round($costoIngresado * $cantidad, 2);
        $subtotal = $producto->gravado ? round($total / (1 + CalculadoraPrecio::tasaIsv()), 2) : $total;

        return CompraItem::query()->create([
            'compra_id'       => $compra->id,
            'producto_id'     => $producto->id,
            'presentacion_id' => $presentacion->id,
            'cantidad'        => $cantidad,
            'unidades'        => $unidades,
            'costo_ingresado' => $costoIngresado,
            'costo_unidad'    => round($costoCompra / max(1, $presentacion->contenido), 4),
            'gravado'         => $producto->gravado,
            'subtotal'        => $subtotal,
            'isv'             => round($total - $subtotal, 2),
            'total'           => $total,
            'costo_anterior'  => $costoAnterior,
            'costo_nuevo'     => $presentacion->costo,
            'precio_nuevo'    => $presentacion->precio,
        ]);
    }
}
