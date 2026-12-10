<?php

declare(strict_types=1);

namespace App\Domain\Comisiones;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Models\ComisionGrupo;
use Illuminate\Support\Facades\DB;

/**
 * Crea o cambia un grupo de comisión con su escala (la de todas las
 * bodegas). Sus productos los escoge cada bodega (GuardarProductosDelGrupo).
 * Cambiar la escala no toca lo ya pagado (cada cierre guardó la suya).
 */
final class GuardarGrupoComision
{
    /**
     * @param array<string, mixed> $datos nombre, descripcion, activo y escalones (filas del formulario)
     */
    public function ejecutar(?ComisionGrupo $grupo, array $datos): ComisionGrupo
    {
        $error = Escala::error($datos['escalones'] ?? []);

        if ($error !== null) {
            throw new ReglaNegocioException($error);
        }

        $nombre = trim(is_string($datos['nombre'] ?? null) ? $datos['nombre'] : '');

        if ($nombre === '') {
            throw new ReglaNegocioException('Escriba el nombre del grupo.');
        }

        return DB::transaction(function () use ($grupo, $datos, $nombre): ComisionGrupo {
            $grupo ??= new ComisionGrupo;
            $descripcion = $datos['descripcion'] ?? null;

            $grupo->fill([
                'nombre'      => $nombre,
                'descripcion' => is_string($descripcion) && trim($descripcion) !== '' ? trim($descripcion) : null,
                'activo'      => (bool) ($datos['activo'] ?? true),
                'escalones'   => Escala::de($datos['escalones'] ?? [])->paraGuardar(),
            ])->save();

            return $grupo;
        });
    }
}
