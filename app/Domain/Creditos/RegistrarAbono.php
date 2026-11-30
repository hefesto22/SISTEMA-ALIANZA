<?php

declare(strict_types=1);

namespace App\Domain\Creditos;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Reportes\Periodo;
use App\Enums\FormaDePago;
use App\Models\Abono;
use App\Models\Cliente;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Anota un abono de un cliente a su cuenta a crédito (Cuentas por cobrar).
 *
 *  - Más de cero y no más de lo que debe (no se le guarda saldo a favor).
 *  - El cheque y la transferencia llevan el número o la referencia.
 *  - La fecha es la de hoy o una de antes (no del futuro).
 *
 * Se toma el cliente mientras se anota, así dos abonos al mismo tiempo no
 * pasan de lo que debe. Cuando termina de pagar se le puede volver a vender.
 */
final class RegistrarAbono
{
    /**
     * @param array{fecha?: string|null, monto: float|int|string, forma: string|FormaDePago, banco?: string|null, referencia?: string|null, nota?: string|null} $datos
     */
    public function ejecutar(Cliente $cliente, array $datos, User $usuario): Abono
    {
        return DB::transaction(function () use ($cliente, $datos, $usuario): Abono {
            Cliente::query()->whereKey($cliente->id)->lock('for no key update')->first();

            $monto = round((float) $datos['monto'], 2);
            $forma = $datos['forma'] instanceof FormaDePago ? $datos['forma'] : FormaDePago::tryFrom($datos['forma']);
            $saldo = CuentaDelCliente::saldo($cliente->id);
            $fecha = Periodo::dia($datos['fecha'] ?? null) ?? today()->toDateString();
            $referencia = trim((string) ($datos['referencia'] ?? ''));

            if ($monto <= 0) {
                throw new ReglaNegocioException('El abono tiene que ser mayor que cero.');
            }

            if ($saldo <= 0.005) {
                throw new ReglaNegocioException("{$cliente->nombre} no debe nada.");
            }

            if ($monto > $saldo + 0.005) {
                throw new ReglaNegocioException('El abono ('.lempiras($monto).') es más de lo que debe ('.lempiras($saldo).').');
            }

            if ($forma === null) {
                throw new ReglaNegocioException('Escoja cómo pagó: efectivo, cheque o transferencia.');
            }

            if ($forma->llevaReferencia() && $referencia === '') {
                throw new ReglaNegocioException('Escriba el número del cheque o la referencia de la transferencia.');
            }

            if ($fecha > today()->toDateString()) {
                throw new ReglaNegocioException('La fecha del abono no puede ser de un día que no ha llegado.');
            }

            return Abono::query()->create([
                'cliente_id' => $cliente->id,
                'bodega_id'  => $cliente->bodega_id,
                'fecha'      => $fecha,
                'monto'      => $monto,
                'forma'      => $forma,
                'banco'      => $forma->llevaReferencia() ? self::texto($datos['banco'] ?? null) : null,
                'referencia' => $forma->llevaReferencia() ? mb_strtoupper($referencia) : null,
                'nota'       => self::texto($datos['nota'] ?? null),
                'user_id'    => $usuario->id,
            ]);
        });
    }

    private static function texto(?string $valor): ?string
    {
        $valor = trim((string) $valor);

        return $valor === '' ? null : mb_strtoupper($valor);
    }
}
