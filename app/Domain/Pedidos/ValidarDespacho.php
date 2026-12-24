<?php

declare(strict_types=1);

namespace App\Domain\Pedidos;

use App\Domain\Creditos\CambiarCondicion;
use App\Domain\Creditos\CuentaDelCliente;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Facturacion\Receptor;
use App\Domain\Inventario\SalidaDePedido;
use App\Enums\AccionBitacora;
use App\Enums\EstadoPedido;
use App\Enums\PrecioAlDespachar;
use App\Enums\TipoMovimiento;
use App\Models\Bitacora;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\Pedido;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Bodega confirma qué sale de cada línea. Lo que no hay se baja (hasta 0)
 * y el pedido se recalcula: eso es lo que le llega al cliente. Después de
 * esto el pedido queda Por imprimir. Si el cliente debe una venta a
 * crédito, solo se le valida al contado: a crédito, hasta que termine de
 * pagar (CuentaDelCliente).
 *
 * Precio (Configuración): el del día del despacho, o el del pedido salvo que
 * ya quede por debajo del costo (ahí el de hoy, para no vender a pérdida).
 *
 * Lo que sale se descuenta de la existencia de la bodega del pedido, cada
 * presentación de la suya. Si las unidades sueltas no alcanzan, se abre
 * sola una caja del producto y lo que sobra queda suelto (SalidaDePedido;
 * $abrir es la que mostró el modal). Con "controlar
 * existencias" encendido no deja sacar más de lo que hay: no se valida
 * nada y se avisa qué producto no alcanza.
 *
 * Las promociones se vuelven a calcular con lo que de verdad sale: si ya no
 * se cumple la condición, el regalo se cobra. Se respetan las promociones con
 * que se levantó el pedido aunque se hayan desactivado después.
 *
 * Si lo que sale pasa de L 10,000 y el cliente no tiene RTN ni DNI con su
 * nombre, no se valida: esa factura no puede salir a consumidor final
 * (Receptor).
 *
 * Con $aCredito, bodega deja ahí mismo el pedido al contado o a crédito
 * (CambiarCondicion), en la misma operación: si no se valida, tampoco cambia.
 *
 * Con $promocionAparte («La promoción se valida aparte», 2026-12-23), el
 * pedido sale sin la promoción (sin regalos ni descuento de promoción): se
 * registra aparte, a mano (Pedido::promocion_aparte, RecalcularPedido).
 */
final class ValidarDespacho
{
    public function __construct(
        private readonly RecalcularPedido $recalcular,
        private readonly SalidaDePedido $salida,
        private readonly CambiarCondicion $condicion,
    ) {}

    /**
     * @param array<int, int|string|null> $despachado [id de línea => cantidad que sale]; si falta una línea sale completa
     * @param list<array{presentacion_id: int, cantidad: int}> $nuevas líneas nuevas: un producto del pedido en otra presentación o uno que no venía (ver AjustarLineas)
     * @param array<int, int> $abrir [presentacion_id de la caja => cuántas se abren] para tener unidades sueltas (si no viene, se abre sola la que haga falta)
     * @param bool|null $aCredito contado (false) o crédito (true) como quedó en el modal; null, como lo marcó el vendedor
     * @param bool|null $promocionAparte true: sale sin la promoción (se registra aparte); null, como estaba
     */
    public function ejecutar(Pedido $pedido, array $despachado, User $usuario, array $nuevas = [], array $abrir = [], ?bool $aCredito = null, ?bool $promocionAparte = null): Pedido
    {
        return DB::transaction(function () use ($pedido, $despachado, $usuario, $nuevas, $abrir, $aCredito, $promocionAparte): Pedido {
            $pedido = Pedido::query()->lockForUpdate()->findOrFail($pedido->id);

            if (! $pedido->estaPendiente()) {
                throw new ReglaNegocioException("El pedido {$pedido->numero} ya está {$pedido->estado->getLabel()}; no se puede validar otra vez.");
            }

            if ($aCredito !== null && $aCredito !== $pedido->a_credito) {
                $pedido = $this->condicion->ejecutar($pedido, $aCredito);
            }

            // Al cliente que debe una venta a crédito solo se le despacha al contado hasta que termine de pagar.
            CuentaDelCliente::asegurarQuePuedeComprar($pedido->cliente_id, $pedido->id, tambienPedidos: false, aCredito: $pedido->a_credito);

            if ($promocionAparte !== null && $promocionAparte !== $pedido->promocion_aparte) {
                $pedido->forceFill(['promocion_aparte' => $promocionAparte])->save();
            }

            // Lo que pidió, para anotar en la bitácora qué cambió de cada producto.
            $pide = CambiosDeLineas::pide($pedido);

            AjustarLineas::aplicar($pedido, $despachado, faltaSaleCompleta: true, nuevas: $nuevas);

            $precioDelPedido = Configuracion::actual()->precio_al_despachar === PrecioAlDespachar::Pedido;

            $this->recalcular->ejecutar(
                $pedido,
                preciosVigentes: ! $precioDelPedido,
                respetarPromocionesDelPedido: true,
                sinPerdida: $precioDelPedido,
            );

            // De más de L 10,000, sin RTN ni DNI con su nombre no se le puede facturar.
            Receptor::asegurar(Cliente::query()->findOrFail($pedido->cliente_id), $pedido->total, $pedido->numero);

            $this->salida->ejecutar($pedido, TipoMovimiento::Despacho, $usuario, abrir: $abrir);

            $pedido->forceFill([
                'estado'       => EstadoPedido::PorImprimir,
                'validado_por' => $usuario->id,
                'validado_at'  => now(),
            ])->save();

            Bitacora::anotar($pedido->manifiesto_id, AccionBitacora::Valido, Bitacora::delPedido($pedido).' · '.lempiras($pedido->total).($pedido->promocion_aparte ? ' · LA PROMOCIÓN SE VALIDA APARTE' : ''), $usuario, $pedido->id, CambiosDeLineas::entre($pide, CambiosDeLineas::sale($pedido)));

            return $pedido;
        });
    }
}
