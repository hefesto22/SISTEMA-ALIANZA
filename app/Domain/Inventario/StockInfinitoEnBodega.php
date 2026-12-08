<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Models\Producto;
use App\Models\ProductoBodega;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Stock infinito de productos solo en una bodega (Inventario → Productos y
 * existencias; ModoInventario):
 *
 *  - poner(): desde ahora se venden sin límite en esa bodega y sus ventas no
 *    mueven la existencia; lo que hay se queda igual. Queda desde cuándo,
 *    quién lo puso y por qué.
 *  - quitar(): desde ahora se descuenta otra vez.
 *  - quitarYContar(): lo quita y deja cada presentación en lo que hay de
 *    verdad, como conteo interno ("Conteo interno · al quitar el stock
 *    infinito"). Todo o nada. Lo usan Productos y existencias y la compra
 *    (RegistrarCompra: lo que había antes de que entre).
 *
 * En las demás bodegas no cambia nada. El de todas las bodegas (Productos y
 * precios) y el de la bodega entera (Administración → Bodegas) no se tocan
 * aquí.
 */
final class StockInfinitoEnBodega
{
    /** El detalle del conteo interno al quitarlo. */
    public const AL_QUITAR = 'Al quitar el stock infinito';

    public function __construct(private readonly EntradaOBaja $entradaOBaja) {}

    /**
     * Les pone el stock infinito en la bodega. Devuelve cuántos cambiaron
     * (los que ya lo tenían se quedan con su fecha y su motivo).
     *
     * @param list<int> $productoIds
     */
    public function poner(int $bodegaId, array $productoIds, ?string $motivo, User $usuario): int
    {
        $ids = self::ids($productoIds);
        $cambian = array_values(array_diff($ids, self::de($bodegaId, $ids)));

        if ($cambian === []) {
            return 0;
        }

        $motivo = mb_strtoupper(mb_substr(trim((string) $motivo), 0, 200));
        $ahora = now();

        ProductoBodega::query()->upsert(
            array_map(fn (int $id): array => [
                'bodega_id'   => $bodegaId,
                'producto_id' => $id,
                // Sin renglón se vendía: el renglón nuevo también.
                'se_vende'              => true,
                'stock_infinito'        => true,
                'stock_infinito_desde'  => $ahora,
                'stock_infinito_por'    => $usuario->id,
                'stock_infinito_motivo' => $motivo === '' ? null : $motivo,
                'created_at'            => $ahora,
                'updated_at'            => $ahora,
            ], $cambian),
            ['bodega_id', 'producto_id'],
            ['stock_infinito', 'stock_infinito_desde', 'stock_infinito_por', 'stock_infinito_motivo', 'updated_at'],
        );

        return count($cambian);
    }

    /**
     * Les quita el stock infinito en la bodega. Devuelve cuántos cambiaron.
     *
     * @param list<int> $productoIds
     */
    public function quitar(int $bodegaId, array $productoIds): int
    {
        $ids = self::ids($productoIds);

        if ($ids === []) {
            return 0;
        }

        return ProductoBodega::query()
            ->where('bodega_id', $bodegaId)
            ->whereIn('producto_id', $ids)
            ->where('stock_infinito', true)
            ->update([
                'stock_infinito'        => false,
                'stock_infinito_desde'  => null,
                'stock_infinito_por'    => null,
                'stock_infinito_motivo' => null,
                'updated_at'            => now(),
            ]);
    }

    /**
     * Le quita el stock infinito y deja cada presentación en lo que hay
     * ahora (las que no vienen no se tocan). Devuelve cuántas presentaciones
     * cambiaron. El detalle del conteo interno es AL_QUITAR, o el que se dé
     * (la compra le agrega su número).
     *
     * @param array<int, int> $quedan [presentacion_id => cuánto hay ahora]
     *
     * @throws ReglaNegocioException
     */
    public function quitarYContar(int $bodegaId, Producto $producto, array $quedan, User $usuario, ?string $detalle = null): int
    {
        return DB::transaction(function () use ($bodegaId, $producto, $quedan, $usuario, $detalle): int {
            if ($this->quitar($bodegaId, [$producto->id]) === 0) {
                throw new ReglaNegocioException("{$producto->descripcion} no tiene stock infinito en esta bodega.");
            }

            return $quedan === [] ? 0 : $this->entradaOBaja->conteoInterno($bodegaId, $producto, $quedan, $detalle ?? self::AL_QUITAR, $usuario);
        });
    }

    /**
     * De esos productos, los que tienen stock infinito en la bodega.
     *
     * @param list<int> $productoIds
     *
     * @return list<int>
     */
    public static function de(int $bodegaId, array $productoIds): array
    {
        if ($productoIds === []) {
            return [];
        }

        return array_values(array_map(intval(...), ProductoBodega::query()
            ->where('bodega_id', $bodegaId)
            ->whereIn('producto_id', $productoIds)
            ->where('stock_infinito', true)
            ->pluck('producto_id')
            ->all()));
    }

    /**
     * El renglón del producto en la bodega si tiene stock infinito ahí (con
     * desde cuándo, quién y por qué).
     */
    public static function renglon(int $bodegaId, int $productoId): ?ProductoBodega
    {
        return ProductoBodega::query()
            ->with('puestoPor')
            ->where('bodega_id', $bodegaId)
            ->where('producto_id', $productoId)
            ->where('stock_infinito', true)
            ->first();
    }

    /**
     * @param list<int> $productoIds
     *
     * @return list<int>
     */
    private static function ids(array $productoIds): array
    {
        return array_values(array_unique(array_filter($productoIds, fn (int $id): bool => $id > 0)));
    }
}
