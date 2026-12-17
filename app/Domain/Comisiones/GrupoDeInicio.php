<?php

declare(strict_types=1);

namespace App\Domain\Comisiones;

use App\Models\Bodega;
use App\Models\ComisionGrupo;
use App\Models\ComisionGrupoProducto;
use App\Models\ComisionMeta;
use App\Models\Producto;
use App\Support\Texto;
use Illuminate\Support\Facades\DB;

/**
 * Deja un solo grupo de comisión para arrancar, en alianza y en hosana
 * (2026-12-17, pedido del cliente: "solo crea uno que sea comisión de inicio
 * de sistema, ya que hasta después crearán así por categoría"):
 *
 *  - COMISIÓN DE INICIO DEL SISTEMA, con 0.5 % · 1 % desde 40,000 · 1.5 %
 *    desde 60,000 (la escala que tenían Alimentos y Bebidas), y todos los
 *    productos en todas las bodegas: todo lo que se vende paga;
 *  - los demás grupos se borran, con sus productos, sus montos por bodega y
 *    las metas de sus vendedores. El que ya se pagó en un cierre no se puede
 *    borrar: se apaga y se queda sin productos.
 *
 * Para armar después un grupo por categoría, primero se le quitan a este los
 * productos que van a ir allá (un producto va en un solo grupo de la bodega).
 * Si ya existe, conserva la escala que le pusieron en el panel.
 *
 * Lo corre `comisiones:grupo-de-inicio`.
 *
 * @phpstan-type PlanGrupoDeInicio array{grupo: ComisionGrupo|null, escala: string, productos: int, bodegas: int, borrar: list<ComisionGrupo>, apagar: list<ComisionGrupo>, metas: int}
 */
final class GrupoDeInicio
{
    public const NOMBRE = 'COMISIÓN DE INICIO DEL SISTEMA';

    public const DESCRIPCION = 'Para arrancar: todos los productos de todas las bodegas. Después se arman los grupos por categoría.';

    /** @var list<array{desde: float, porcentaje: float}> */
    public const ESCALONES = [
        ['desde' => 0.0, 'porcentaje' => 0.5],
        ['desde' => 40000.0, 'porcentaje' => 1.0],
        ['desde' => 60000.0, 'porcentaje' => 1.5],
    ];

    /**
     * Qué se haría, sin cambiar nada.
     *
     * @return PlanGrupoDeInicio
     */
    public static function revisar(): array
    {
        $grupo = ComisionGrupo::query()->where('nombre', Texto::mayusculas(self::NOMBRE))->first();
        $borrar = [];
        $apagar = [];

        foreach (ComisionGrupo::query()->whereKeyNot($grupo?->id ?? 0)->orderBy('nombre')->get() as $otro) {
            if ($otro->seUso()) {
                $apagar[] = $otro;
            } else {
                $borrar[] = $otro;
            }
        }

        return [
            'grupo'     => $grupo,
            'escala'    => ($grupo?->escala() ?? Escala::de(self::ESCALONES))->texto(),
            'productos' => Producto::query()->count(),
            'bodegas'   => Bodega::query()->count(),
            'borrar'    => $borrar,
            'apagar'    => $apagar,
            'metas'     => ComisionMeta::query()->whereIn('comision_grupo_id', array_map(fn (ComisionGrupo $g): int => $g->id, $borrar))->count(),
        ];
    }

    /**
     * Hace lo revisado, todo o nada.
     *
     * @param PlanGrupoDeInicio $plan
     *
     * @return array{grupo: ComisionGrupo, productos: int, borrados: int, apagados: int}
     */
    public static function aplicar(array $plan): array
    {
        return DB::transaction(function () use ($plan): array {
            $grupo = $plan['grupo'] ?? ComisionGrupo::query()->create([
                'nombre'      => self::NOMBRE,
                'descripcion' => self::DESCRIPCION,
                'escalones'   => Escala::de(self::ESCALONES)->paraGuardar(),
                'activo'      => true,
            ]);

            if (! $grupo->activo) {
                $grupo->update(['activo' => true]);
            }

            foreach ($plan['apagar'] as $otro) {
                $otro->productos()->delete();
                $otro->update(['activo' => false]);
            }

            foreach ($plan['borrar'] as $otro) {
                $otro->delete();
            }

            $productos = array_values(array_map(intval(...), Producto::query()->pluck('id')->all()));

            foreach (Bodega::query()->pluck('id')->all() as $bodegaId) {
                GuardarProductosDelGrupo::agregarLibres($grupo, (int) $bodegaId, $productos);
            }

            return [
                'grupo'     => $grupo,
                'productos' => ComisionGrupoProducto::query()->where('comision_grupo_id', $grupo->id)->distinct()->count('producto_id'),
                'borrados'  => count($plan['borrar']),
                'apagados'  => count($plan['apagar']),
            ];
        });
    }
}
