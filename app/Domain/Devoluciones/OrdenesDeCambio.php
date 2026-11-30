<?php

declare(strict_types=1);

namespace App\Domain\Devoluciones;

use App\Enums\AccionBitacora;
use App\Enums\EstadoReposicion;
use App\Models\Bitacora;
use App\Models\Reposicion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * La orden de cambio: lo que se le debe llevar a un cliente por un cambio
 * por cambio (Reposicion), como documento interno sin valor fiscal
 * (CAM-000001), para que se sepa que está pendiente de entregársele y que
 * él firme al recibir. Sigue el camino de las facturas:
 *
 *  - Por imprimir (Pedidos → Validado): se registró el cambio
 *    (RegistrarDevolucion) y todavía no se imprime su orden. Al registrarla
 *    desde el formulario de devolución ya sale impresa.
 *  - Por entregar (Pedidos → Impreso): impresa, ya salió de la bodega y va
 *    con el manifiesto abierto del día en que se imprimió
 *    (Reposiciones::apartar); al liquidarlo, entregada o pasa al siguiente.
 *
 * El control legal del cambio es la factura original (no cambia de valor);
 * la orden es el control interno, con la firma de quien recibe.
 */
final class OrdenesDeCambio
{
    public const POR_IMPRIMIR = 'por_imprimir';

    public const POR_ENTREGAR = 'por_entregar';

    public function __construct(
        private readonly Reposiciones $reposiciones,
    ) {}

    /**
     * Las órdenes que ve el usuario (las de su bodega; administración, todas)
     * en ese punto, de la más vieja a la más nueva.
     *
     * @return Builder<Reposicion>
     */
    public static function de(User $usuario, string $cuales): Builder
    {
        return self::visibles($usuario)
            ->when($cuales === self::POR_IMPRIMIR, fn (Builder $q): Builder => $q->where('estado', EstadoReposicion::PorEntregar->value)->whereNull('impresa_at'))
            ->when($cuales === self::POR_ENTREGAR, fn (Builder $q): Builder => $q
                ->whereIn('estado', [EstadoReposicion::PorEntregar->value, EstadoReposicion::EnRuta->value])
                ->whereNotNull('impresa_at'))
            ->orderBy('id');
    }

    /**
     * Las de la bodega del usuario (administración: todas).
     *
     * @return Builder<Reposicion>
     */
    public static function visibles(User $usuario): Builder
    {
        return Reposicion::query()
            ->when(! $usuario->veTodasLasBodegas(), fn (Builder $q): Builder => $q->where('bodega_id', $usuario->bodega_id));
    }

    /**
     * Las marca impresas: la primera vez, la fecha, y sale de la bodega con
     * el manifiesto abierto de hoy (Reposiciones::apartar); cada vez, una
     * impresión más (de la segunda en adelante es COPIA). Solo las que ve el
     * usuario.
     *
     * @param list<int> $ids
     *
     * @return list<int> las que se marcaron, en orden
     */
    public function imprimir(array $ids, User $usuario): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::transaction(function () use ($ids, $usuario): array {
            $ordenes = self::visibles($usuario)->whereKey($ids)->orderBy('id')->lockForUpdate()->get();

            foreach ($ordenes as $orden) {
                if ($orden->impresa_at === null && $orden->estado === EstadoReposicion::PorEntregar) {
                    $this->reposiciones->apartar($orden, $usuario);
                } else {
                    Bitacora::anotar($orden->manifiesto_id, AccionBitacora::CopiaOrden, "{$orden->numero} · {$orden->cliente->nombre}", $usuario, $orden->pedido_id);
                }

                $orden->forceFill([
                    'impresa_at'  => $orden->impresa_at ?? now(),
                    'impresiones' => $orden->impresiones + 1,
                ])->save();
            }

            return array_values(array_map(intval(...), $ordenes->modelKeys()));
        });
    }
}
