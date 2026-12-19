<?php

declare(strict_types=1);

namespace App\Domain\Pedidos;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * «Bonificación extra»: lo que se regala aparte de las promociones. Se
 * levanta como una preventa (Pedidos → «Bonificación extra»), a nombre del
 * vendedor marcado en Usuarios («Vendedor de bonificaciones extra»), y todo
 * sale en L 0.00: cada línea con 100 % de descuento (RecalcularPedido). Sí
 * sale de la bodega al validar. No cuenta para comisiones.
 */
final class BonificacionExtra
{
    /**
     * Los vendedores de bonificaciones: activos y marcados en Usuarios.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $query
     *
     * @return Builder<TModel>
     */
    public static function vendedores(Builder $query): Builder
    {
        return $query->where('bonificaciones_extra', true)->where('is_active', true);
    }

    /**
     * El vendedor de la bonificación: el escogido si está marcado; si no, el
     * primero marcado. Null si no hay ninguno marcado.
     */
    public static function vendedor(mixed $id = null): ?User
    {
        $marcados = self::vendedores(User::query())->orderBy('name');

        if (is_numeric($id)) {
            $escogido = (clone $marcados)->whereKey((int) $id)->first();

            if ($escogido !== null) {
                return $escogido;
            }
        }

        return $marcados->first();
    }
}
