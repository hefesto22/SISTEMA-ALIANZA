<?php

declare(strict_types=1);

namespace App\Domain\Precios;

use App\Domain\Inventario\ModoInventario;
use App\Models\PrecioBodega;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\ProductoBodega;
use Illuminate\Support\Facades\DB;

/**
 * Los precios de cada bodega.
 *
 * Cada bodega tiene su costo, su precio y su % de utilidad de cada
 * presentación (precios_bodega): sus compras los mueven y su encargado los
 * cambia. Lo que guarda la presentación es el precio base del catálogo: lo
 * usa la bodega mientras no tenga el suyo (no ha subido su inventario
 * completo, no le ha entrado una compra de ese producto ni le han cambiado
 * el precio). Y cada bodega dice qué productos no vende (producto_bodega;
 * sin renglón, sí se vende).
 *
 * aplicar() pone en las presentaciones ya cargadas los valores de la
 * bodega, solo en memoria (Presentacion no deja guardarlos como base): así
 * todo lo que lee $presentacion->precio, ->costo, ->margen y ->precio_fijo
 * (pedido, kárdex, compra, pantallas) usa los de esa bodega. Con bodega null
 * vuelven a los de base.
 */
final class PreciosDeBodega
{
    /** Lo de la presentación que cambia en cada bodega. */
    public const CAMPOS = ['costo', 'precio', 'margen', 'precio_fijo'];

    /**
     * @param iterable<Presentacion> $presentaciones
     */
    public static function aplicar(iterable $presentaciones, ?int $bodegaId): void
    {
        /** @var array<int, list<Presentacion>> $porId */
        $porId = [];

        foreach ($presentaciones as $presentacion) {
            // Si traía los de otra bodega, primero vuelve a los de base.
            if ($presentacion->deBodega !== null && $presentacion->deBodega !== $bodegaId) {
                self::aBase($presentacion);
            }

            $porId[$presentacion->id][] = $presentacion;
        }

        if ($bodegaId === null || $porId === []) {
            return;
        }

        $filas = PrecioBodega::query()
            ->where('bodega_id', $bodegaId)
            ->whereIn('presentacion_id', array_keys($porId))
            ->get();

        foreach ($filas as $fila) {
            foreach ($porId[$fila->presentacion_id] ?? [] as $presentacion) {
                self::poner($presentacion, $fila->costo, $fila->precio, $fila->margen, $fila->precio_fijo);
            }
        }

        $productos = [];

        foreach ($porId as $suyas) {
            $productos[] = $suyas[0]->producto_id;
        }

        $noSeVenden = self::noSeVenden($bodegaId, $productos);

        foreach ($porId as $suyas) {
            foreach ($suyas as $presentacion) {
                $presentacion->deBodega = $bodegaId;
                $presentacion->seVendeEnBodega = ! in_array($presentacion->producto_id, $noSeVenden, true);
            }
        }
    }

    /**
     * Las presentaciones de esos productos con los valores de la bodega (las
     * carga si no venían), y en cada producto si tiene stock infinito en ella
     * (ModoInventario::sinLimite(): $producto->sinLimite()).
     *
     * @param iterable<Producto> $productos
     */
    public static function aProductos(iterable $productos, ?int $bodegaId): void
    {
        $lista = [];
        $presentaciones = [];

        foreach ($productos as $producto) {
            $lista[] = $producto;
            $producto->loadMissing('presentaciones');

            foreach ($producto->presentaciones as $presentacion) {
                $presentaciones[] = $presentacion;
            }
        }

        self::aplicar($presentaciones, $bodegaId);
        ModoInventario::sinLimite($lista, $bodegaId);
    }

    /**
     * Todas las presentaciones del producto (también las que ya no se
     * venden), recién leídas y con los valores de la bodega, por id.
     *
     * @return array<int, Presentacion>
     */
    public static function deProducto(int $productoId, ?int $bodegaId): array
    {
        $presentaciones = [];

        foreach (Presentacion::query()->where('producto_id', $productoId)->orderBy('id')->get() as $presentacion) {
            $presentaciones[$presentacion->id] = $presentacion;
        }

        self::aplicar($presentaciones, $bodegaId);

        return $presentaciones;
    }

    /**
     * El producto con los valores de la bodega en sus presentaciones.
     */
    public static function producto(Producto $producto, ?int $bodegaId): Producto
    {
        self::aProductos([$producto], $bodegaId);

        return $producto;
    }

    /**
     * Guarda el costo, el precio, el % y si es fijo de la presentación en la
     * bodega y los deja puestos en ella. Solo para ActualizarPrecioProducto
     * (deja el historial).
     */
    public static function guardar(Presentacion $presentacion, int $bodegaId, float $costo, float $precio, float $margen, bool $fijo): void
    {
        PrecioBodega::query()->updateOrCreate(
            ['bodega_id' => $bodegaId, 'presentacion_id' => $presentacion->id],
            ['costo' => round($costo, 4), 'precio' => round($precio, 4), 'margen' => round($margen, 4), 'precio_fijo' => $fijo],
        );

        if ($presentacion->deBodega !== null && $presentacion->deBodega !== $bodegaId) {
            self::aBase($presentacion);
        }

        self::poner($presentacion, round($costo, 4), round($precio, 4), round($margen, 4), $fijo);
        $presentacion->deBodega = $bodegaId;
    }

    /**
     * El costo de la presentación (completa, sin ISV) en la bodega: el suyo
     * ahí o, si no tiene, el de base. Sin cambiar la presentación.
     */
    public static function costo(Presentacion $presentacion, ?int $bodegaId): float
    {
        // De la base de datos: la presentación pudo venir con los de otra bodega o recién leída.
        if ($bodegaId !== null) {
            $suyo = PrecioBodega::query()->where('bodega_id', $bodegaId)->where('presentacion_id', $presentacion->id)->value('costo');

            if (is_numeric($suyo)) {
                return (float) $suyo;
            }
        }

        return (float) ($presentacion->valoresBase['costo'] ?? $presentacion->costo);
    }

    /**
     * Esos productos quedan en la bodega con sus propios costos y precios:
     * los que ya tenía ahí se quedan; los que no, con los de base de ahora
     * (el % escrito: el de la presentación o el del producto o su
     * categoría). Sin historial: el precio no cambia. Devuelve cuántas
     * presentaciones entraron.
     *
     * @param list<int> $productoIds
     */
    public static function copiarBase(int $bodegaId, array $productoIds): int
    {
        if ($productoIds === []) {
            return 0;
        }

        $base = DB::table('presentaciones as ps')
            ->join('productos as p', 'p.id', '=', 'ps.producto_id')
            ->join('categorias as c', 'c.id', '=', 'p.categoria_id')
            ->whereIn('ps.producto_id', array_values(array_unique($productoIds)))
            ->selectRaw('CAST(? AS BIGINT), ps.id, ps.costo, ps.precio, COALESCE(ps.margen, p.margen, c.margen), ps.precio_fijo, NOW(), NOW()', [$bodegaId]);

        return DB::table('precios_bodega')->insertOrIgnoreUsing(
            ['bodega_id', 'presentacion_id', 'costo', 'precio', 'margen', 'precio_fijo', 'created_at', 'updated_at'],
            $base,
        );
    }

    /**
     * Las bodegas que tienen sus propios precios de ese producto.
     *
     * @return list<int>
     */
    public static function bodegasConPropios(int $productoId): array
    {
        return array_values(array_map('intval', PrecioBodega::query()
            ->whereIn('presentacion_id', Presentacion::query()->select('id')->where('producto_id', $productoId))
            ->distinct()
            ->orderBy('bodega_id')
            ->pluck('bodega_id')
            ->all()));
    }

    /**
     * Si la bodega ya tiene sus propios precios de ese producto (si no, usa los de base).
     */
    public static function tienePropios(int $bodegaId, int $productoId): bool
    {
        return PrecioBodega::query()
            ->where('bodega_id', $bodegaId)
            ->whereIn('presentacion_id', Presentacion::query()->select('id')->where('producto_id', $productoId))
            ->exists();
    }

    /**
     * De esos productos, los que no se venden en la bodega.
     *
     * @param list<int> $productoIds
     *
     * @return list<int>
     */
    public static function noSeVenden(int $bodegaId, array $productoIds): array
    {
        if ($productoIds === []) {
            return [];
        }

        return array_values(array_map('intval', ProductoBodega::query()
            ->where('bodega_id', $bodegaId)
            ->whereIn('producto_id', array_values(array_unique($productoIds)))
            ->where('se_vende', false)
            ->pluck('producto_id')
            ->all()));
    }

    /**
     * Todos los productos que no se venden en la bodega.
     *
     * @return list<int>
     */
    public static function noSeVendenEn(int $bodegaId): array
    {
        return array_values(array_map('intval', ProductoBodega::query()
            ->where('bodega_id', $bodegaId)
            ->where('se_vende', false)
            ->pluck('producto_id')
            ->all()));
    }

    /**
     * Si el producto se vende en la bodega (sin bodega, sí).
     */
    public static function seVende(int $productoId, ?int $bodegaId): bool
    {
        return $bodegaId === null || self::noSeVenden($bodegaId, [$productoId]) === [];
    }

    /**
     * Marca si esos productos se venden en la bodega. Devuelve cuántos cambiaron.
     *
     * @param list<int> $productoIds
     */
    public static function marcar(int $bodegaId, array $productoIds, bool $seVende): int
    {
        $productoIds = array_values(array_unique($productoIds));

        if ($productoIds === []) {
            return 0;
        }

        $noSeVenden = self::noSeVenden($bodegaId, $productoIds);
        $cambian = $seVende ? $noSeVenden : array_values(array_diff($productoIds, $noSeVenden));

        if ($cambian === []) {
            return 0;
        }

        $ahora = now();

        ProductoBodega::query()->upsert(
            array_map(fn (int $id): array => [
                'bodega_id'   => $bodegaId,
                'producto_id' => $id,
                'se_vende'    => $seVende,
                'created_at'  => $ahora,
                'updated_at'  => $ahora,
            ], $cambian),
            ['bodega_id', 'producto_id'],
            ['se_vende', 'updated_at'],
        );

        return count($cambian);
    }

    private static function poner(Presentacion $presentacion, float $costo, float $precio, float $margen, bool $fijo): void
    {
        $presentacion->valoresBase ??= [
            'costo'       => $presentacion->costo,
            'precio'      => $presentacion->precio,
            'margen'      => $presentacion->margen,
            'precio_fijo' => $presentacion->precio_fijo,
        ];

        $presentacion->forceFill(['costo' => $costo, 'precio' => $precio, 'margen' => $margen, 'precio_fijo' => $fijo]);
        $presentacion->syncOriginalAttributes(self::CAMPOS);
    }

    private static function aBase(Presentacion $presentacion): void
    {
        if ($presentacion->valoresBase !== null) {
            $presentacion->forceFill($presentacion->valoresBase);
            $presentacion->syncOriginalAttributes(self::CAMPOS);
        }

        $presentacion->valoresBase = null;
        $presentacion->deBodega = null;
        $presentacion->seVendeEnBodega = true;
    }
}
