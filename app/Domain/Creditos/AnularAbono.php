<?php

declare(strict_types=1);

namespace App\Domain\Creditos;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Models\Abono;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Anula un abono mal anotado (solo administración, desde Cuentas por
 * cobrar). No se borra: queda anulado, con quién, cuándo y por qué, y deja
 * de contar; lo que el cliente debe sube otra vez.
 */
final class AnularAbono
{
    public function ejecutar(Abono $abono, string $motivo, User $usuario): Abono
    {
        $motivo = trim($motivo);

        if ($motivo === '') {
            throw new ReglaNegocioException('Escriba por qué se anula el abono.');
        }

        return DB::transaction(function () use ($abono, $motivo, $usuario): Abono {
            $abono = Abono::query()->lockForUpdate()->findOrFail($abono->id);

            if ($abono->estaAnulado()) {
                throw new ReglaNegocioException("El abono {$abono->numero} ya está anulado.");
            }

            $abono->forceFill([
                'anulado_at'       => now(),
                'anulado_por'      => $usuario->id,
                'motivo_anulacion' => mb_strtoupper($motivo),
            ])->save();

            return $abono;
        });
    }
}
