<?php

declare(strict_types=1);

namespace App\Domain\Pedidos;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\AccionBitacora;
use App\Enums\EstadoPedido;
use App\Models\Bitacora;
use App\Models\Pedido;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Regresa a Pendiente un pedido validado que todavía no se imprimió, tal
 * cual se validó (2026-12-28, pedido del cliente: en bodega se equivocan
 * seguido al validar, por ejemplo con «La promoción se valida aparte»).
 * Lo que sale de cada línea pasa a ser lo pedido: las que bodega bajó a 0
 * se quitan y las que agregó se quedan, con los mismos precios y la misma
 * marca de promoción aparte. La existencia que se descontó al validar
 * (ValidarDespacho la descuenta, aunque físicamente todavía no ha salido
 * nada) se devuelve. No cambia la fecha del pedido ni su manifiesto. Así
 * se sigue editando y se vuelve a validar.
 *
 * Solo Por imprimir y que nunca se haya impreso: lo impreso no se toca
 * (para eso está Corregir, o anular la factura). Queda en la bitácora del
 * manifiesto, y lo que se anotó al validar sigue ahí.
 */
final class RegresarAPendiente
{
    public function __construct(
        private readonly BorrarPedidos $borrar,
        private readonly RecalcularPedido $recalcular,
    ) {}

    public function ejecutar(Pedido $pedido, User $usuario): Pedido
    {
        return DB::transaction(function () use ($pedido, $usuario): Pedido {
            $pedido = Pedido::query()->lockForUpdate()->findOrFail($pedido->id);

            if ($pedido->estado !== EstadoPedido::PorImprimir) {
                throw new ReglaNegocioException("El pedido {$pedido->numero} está {$pedido->estado->getLabel()}: solo uno validado que no se ha impreso regresa a pendiente.");
            }

            if ($pedido->facturas()->exists()) {
                throw new ReglaNegocioException("El pedido {$pedido->numero} ya se había impreso: lo impreso no regresa a pendiente. Córrijalo.");
            }

            // La existencia que se descontó al validar se devuelve (en la bodega no se movió nada).
            $this->borrar->devolverExistencias([$pedido->id]);

            // Tal cual se validó: lo que sale es lo que pide.
            foreach ($pedido->items()->get() as $item) {
                if ($item->cantidad_despachada === null) {
                    continue;
                }

                if ($item->cantidad_despachada === 0) {
                    $item->delete();

                    continue;
                }

                $item->forceFill(['cantidad' => $item->cantidad_despachada, 'cantidad_despachada' => null])->save();
            }

            $pedido->forceFill([
                'estado'       => EstadoPedido::Pendiente,
                'validado_por' => null,
                'validado_at'  => null,
            ])->save();

            $pedido = $this->recalcular->ejecutar($pedido->fresh() ?? $pedido, preciosVigentes: false, respetarPromocionesDelPedido: true);

            Bitacora::anotar($pedido->manifiesto_id, AccionBitacora::RegresoAPendiente, Bitacora::delPedido($pedido).' · '.lempiras($pedido->total).($pedido->promocion_aparte ? ' · LA PROMOCIÓN SE VALIDA APARTE' : ''), $usuario, $pedido->id);

            return $pedido;
        });
    }
}
