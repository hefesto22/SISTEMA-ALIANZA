<?php

declare(strict_types=1);

namespace App\Domain\Comisiones;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Models\Bodega;
use App\Models\ComisionEscalaBodega;
use App\Models\ComisionGrupo;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Crea o cambia un grupo de comisión con su escala (la de todas las
 * bodegas). Sus productos los escoge cada bodega (GuardarProductosDelGrupo).
 * Cambiar la escala no toca lo ya pagado (cada cierre guardó la suya).
 *
 * Al cambiarlo, administración marca en qué bodegas se aplica la escala
 * (2026-12-17: "desde ahí, no hacer una por una"): las marcadas usan la del
 * grupo (se les quitan sus montos de «Por bodega») y las demás se quedan
 * como estaban: con sus montos o, si usaban la del grupo, con la de antes.
 */
final class GuardarGrupoComision
{
    /**
     * @param array<string, mixed> $datos nombre, descripcion, activo, escalones (filas del formulario) y, al cambiarlo, bodegas (las marcadas)
     */
    public function ejecutar(?ComisionGrupo $grupo, array $datos, ?User $usuario = null): ComisionGrupo
    {
        $error = Escala::error($datos['escalones'] ?? []);

        if ($error !== null) {
            throw new ReglaNegocioException($error);
        }

        $bodegas = $grupo === null ? null : ($datos['bodegas'] ?? null);
        $marcadas = is_array($bodegas) ? array_values(array_map(intval(...), array_filter($bodegas, is_numeric(...)))) : null;

        if ($marcadas !== null && ! ($usuario?->veTodasLasBodegas() ?? false)) {
            throw new ReglaNegocioException('Solo administración escoge en qué bodegas se aplica la escala.');
        }

        if ($marcadas === []) {
            throw new ReglaNegocioException('Marque al menos una bodega donde se aplica la escala.');
        }

        $nombre = trim(is_string($datos['nombre'] ?? null) ? $datos['nombre'] : '');

        if ($nombre === '') {
            throw new ReglaNegocioException('Escriba el nombre del grupo.');
        }

        return DB::transaction(function () use ($grupo, $datos, $nombre, $marcadas): ComisionGrupo {
            $antes = $grupo?->escala();
            $grupo ??= new ComisionGrupo;
            $descripcion = $datos['descripcion'] ?? null;

            $grupo->fill([
                'nombre'      => $nombre,
                'descripcion' => is_string($descripcion) && trim($descripcion) !== '' ? trim($descripcion) : null,
                'activo'      => (bool) ($datos['activo'] ?? true),
                'escalones'   => Escala::de($datos['escalones'] ?? [])->paraGuardar(),
            ])->save();

            if ($antes !== null && $marcadas !== null) {
                self::aplicarEn($grupo, $antes, $marcadas);
            }

            return $grupo;
        });
    }

    /**
     * Las bodegas activas marcadas usan la escala del grupo; las demás se
     * quedan con sus montos o, si usaban la del grupo, con la de antes.
     *
     * @param list<int> $marcadas
     */
    private static function aplicarEn(ComisionGrupo $grupo, Escala $antes, array $marcadas): void
    {
        $propias = ComisionEscalaBodega::query()->where('comision_grupo_id', $grupo->id)->get()->keyBy('bodega_id');

        foreach (array_map(intval(...), Bodega::query()->where('activa', true)->pluck('id')->all()) as $bodegaId) {
            $propia = $propias->get($bodegaId);

            if (in_array($bodegaId, $marcadas, true)) {
                $propia?->delete();
            } elseif (($propia === null || $propia->escala()->vacia()) && ! $antes->vacia()) {
                ComisionEscalaBodega::query()->updateOrCreate(
                    ['comision_grupo_id' => $grupo->id, 'bodega_id' => $bodegaId],
                    ['escalones' => $antes->paraGuardar()],
                );
            }
        }
    }
}
