<?php

declare(strict_types=1);

namespace App\Domain\Creditos;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\EstadoPedido;
use App\Models\Pedido;
use Illuminate\Support\Facades\DB;

/**
 * Pasa un pedido de contado a crédito o al revés (bodega o administración),
 * mientras no se ha impreso su factura: pendiente o por imprimir (también el
 * corregido que espera reimprimirse; la factura nueva sale con la condición
 * nueva). Para pasarlo a crédito, el cliente no puede deber otra venta a
 * crédito ni tener otro pedido a crédito sin facturar.
 */
final class CambiarCondicion
{
    public function ejecutar(Pedido $pedido, bool $aCredito): Pedido
    {
        return DB::transaction(function () use ($pedido, $aCredito): Pedido {
            $pedido = Pedido::query()->lockForUpdate()->findOrFail($pedido->id);

            if (! in_array($pedido->estado, [EstadoPedido::Pendiente, EstadoPedido::PorImprimir], true)) {
                throw new ReglaNegocioException("El pedido {$pedido->numero} ya está {$pedido->estado->getLabel()}: la condición de pago se cambia antes de imprimir la factura.");
            }

            if ($aCredito) {
                CuentaDelCliente::asegurarQuePuedeComprar($pedido->cliente_id, $pedido->id);
            }

            $pedido->forceFill(['a_credito' => $aCredito])->save();

            return $pedido;
        });
    }
}
