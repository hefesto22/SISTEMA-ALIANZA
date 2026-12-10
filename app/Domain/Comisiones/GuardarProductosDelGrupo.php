<?php

declare(strict_types=1);

namespace App\Domain\Comisiones;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Models\Bodega;
use App\Models\ComisionGrupo;
use App\Models\ComisionGrupoProducto;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Los productos de un grupo de comisión en una bodega (2026-12-10, pedido
 * del cliente: cada bodega escoge los suyos, porque no todas trabajan
 * igual). Administración lo hace en cualquier bodega; el encargado, solo en
 * la suya.
 *
 * Un producto va en un solo grupo de la bodega: si ya está en otro, no se
 * mete en este hasta quitarlo de aquel. Los que se quitan quedan sin grupo
 * (no pagan comisión). El periodo abierto toma el cambio enseguida (lo ya
 * facturado de esos productos en esa bodega cuenta en su grupo nuevo); los
 * periodos cerrados no cambian.
 */
final class GuardarProductosDelGrupo
{
    /**
     * Deja en el grupo, en esa bodega, exactamente esos productos.
     *
     * @param array<mixed> $productoIds los marcados (del formulario: pueden venir como texto)
     *
     * @return array{agregados: int, quitados: int, total: int}
     */
    public function ejecutar(ComisionGrupo $grupo, Bodega $bodega, array $productoIds, User $usuario): array
    {
        if (! $usuario->veTodasLasBodegas() && $usuario->bodega_id !== $bodega->id) {
            throw new ReglaNegocioException('Solo puede escoger los productos de los grupos en su bodega.');
        }

        $ids = array_values(array_unique(array_map(intval(...), array_filter($productoIds, is_numeric(...)))));

        return DB::transaction(function () use ($grupo, $bodega, $ids): array {
            $enOtro = ComisionGrupoProducto::query()
                ->where('bodega_id', $bodega->id)
                ->where('comision_grupo_id', '!=', $grupo->id)
                ->whereIn('producto_id', $ids)
                ->with(['producto', 'grupo'])
                ->get();

            if ($enOtro->isNotEmpty()) {
                $nombres = $enOtro->take(3)->map(fn (ComisionGrupoProducto $r): string => $r->producto->descripcion.' (en '.$r->grupo->nombre.')')->implode(', ');

                throw new ReglaNegocioException($enOtro->count() === 1
                    ? "{$nombres} ya está en otro grupo de {$bodega->nombre}: quítelo de ese grupo primero."
                    : "{$enOtro->count()} productos ya están en otro grupo de {$bodega->nombre} ({$nombres}".($enOtro->count() > 3 ? '…' : '').'): quítelos de ese grupo primero.');
            }

            /** @var list<int> $validos */
            $validos = array_values(array_map(intval(...), Producto::query()->whereKey($ids)->pluck('id')->all()));
            /** @var list<int> $actuales */
            $actuales = array_values(array_map(intval(...), ComisionGrupoProducto::query()
                ->where('comision_grupo_id', $grupo->id)
                ->where('bodega_id', $bodega->id)
                ->pluck('producto_id')
                ->all()));

            $quitar = array_values(array_diff($actuales, $validos));
            $agregar = array_values(array_diff($validos, $actuales));

            if ($quitar !== []) {
                ComisionGrupoProducto::query()
                    ->where('comision_grupo_id', $grupo->id)
                    ->where('bodega_id', $bodega->id)
                    ->whereIn('producto_id', $quitar)
                    ->delete();
            }

            self::insertar($grupo->id, $bodega->id, $agregar);

            return ['agregados' => count($agregar), 'quitados' => count($quitar), 'total' => count($validos)];
        });
    }

    /**
     * Mete en el grupo, en esa bodega, los que no están en ningún grupo de
     * ella; los que ya están en uno no se mueven. Para los seeders.
     *
     * @param list<int> $productoIds
     *
     * @return int cuántos se metieron
     */
    public static function agregarLibres(ComisionGrupo $grupo, int $bodegaId, array $productoIds): int
    {
        $ocupados = array_map(intval(...), ComisionGrupoProducto::query()
            ->where('bodega_id', $bodegaId)
            ->whereIn('producto_id', $productoIds)
            ->pluck('producto_id')
            ->all());

        $libres = array_values(array_diff(array_unique($productoIds), $ocupados));

        self::insertar($grupo->id, $bodegaId, $libres);

        return count($libres);
    }

    /**
     * @param list<int> $productoIds
     */
    private static function insertar(int $grupoId, int $bodegaId, array $productoIds): void
    {
        $ahora = now();

        foreach (array_chunk($productoIds, 500) as $lote) {
            ComisionGrupoProducto::query()->insert(array_map(fn (int $productoId): array => [
                'comision_grupo_id' => $grupoId,
                'bodega_id'         => $bodegaId,
                'producto_id'       => $productoId,
                'created_at'        => $ahora,
                'updated_at'        => $ahora,
            ], $lote));
        }
    }
}
