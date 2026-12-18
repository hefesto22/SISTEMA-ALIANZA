<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Domain\Cargas\LiquidacionDelManifiesto;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\BorrarPedidos;
use App\Domain\Pedidos\RecalcularPedido;
use App\Enums\AccionBitacora;
use App\Enums\EntregaFactura;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Models\Abono;
use App\Models\Bitacora;
use App\Models\Cai;
use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\ComisionFactura;
use App\Models\Devolucion;
use App\Models\Factura;
use App\Models\Pedido;
use Illuminate\Support\Facades\DB;

/**
 * Deshace una factura que no debió imprimirse, como si nada hubiera pasado
 * (2026-12-18, pedido del cliente: la 1555003 de hosana): se borra, su
 * número queda libre (el CAI vuelve a él) y el pedido vuelve a Pendiente
 * (sin validar: lo que salió regresa a la bodega y se quitan las líneas que
 * bodega había agregado). Lo normal es anular; esto es solo para la última
 * factura del CAI, cuyo papel no se entregó.
 *
 * No se puede si no es la última del CAI, si ya se liquidó, si tiene
 * devoluciones, si está en comisiones cerradas, si sustituye a otra o la
 * sustituyó otra, o si es a crédito y el cliente ya abonó después.
 */
final class DeshacerFactura
{
    public function __construct(
        private readonly BorrarPedidos $borrar,
        private readonly RecalcularPedido $recalcular,
    ) {}

    public function ejecutar(Factura $factura): Pedido
    {
        return DB::transaction(function () use ($factura): Pedido {
            $factura = Factura::query()->lockForUpdate()->findOrFail($factura->id);
            $cai = Cai::query()->lockForUpdate()->findOrFail($factura->cai_id);
            $pedido = Pedido::query()->lockForUpdate()->findOrFail($factura->pedido_id);

            $impedimento = match (true) {
                $factura->estado !== EstadoFactura::Vigente                                                                                                              => 'no está vigente',
                $cai->siguiente !== $factura->correlativo + 1 || Factura::query()->where('cai_id', $cai->id)->where('correlativo', '>', $factura->correlativo)->exists() => 'no es la última de su CAI (ya se imprimió otra después)',
                CargaFactura::query()->where('factura_id', $factura->id)->where('estado', '!=', EntregaFactura::EnRuta->value)->exists()                                 => 'ya se liquidó',
                Devolucion::query()->where('factura_id', $factura->id)->exists()                                                                                         => 'tiene devoluciones',
                ComisionFactura::query()->where('factura_id', $factura->id)->exists()                                                                                    => 'está en un periodo de comisiones cerrado',
                $factura->reemplaza_a_id !== null || Factura::query()->where('reemplaza_a_id', $factura->id)->exists()                                                   => 'sustituye a otra o la sustituyó otra',
                // A crédito sí, mientras el cliente no haya abonado después (el abono es de su cuenta, no de la factura).
                $pedido->a_credito && Abono::query()->where('cliente_id', $pedido->cliente_id)->whereNull('anulado_at')->where('created_at', '>=', $factura->created_at)->exists() => 'es a crédito y el cliente ya abonó después',
                default                                                                                                                                                            => null,
            };

            if ($impedimento !== null) {
                throw new ReglaNegocioException("La factura {$factura->numero} no se puede deshacer: {$impedimento}. Anúlela corrigiendo el pedido.");
            }

            // Sale de su liquidación; la que se queda vacía y nadie empezó se borra.
            $cargas = CargaFactura::query()->where('factura_id', $factura->id)->pluck('carga_id')->all();
            CargaFactura::query()->where('factura_id', $factura->id)->delete();

            foreach (Carga::query()->whereKey($cargas)->get() as $carga) {
                if (! $carga->renglones()->exists() && ! $carga->cambios()->exists() && ! $carga->devoluciones()->exists() && ! $carga->empezada()) {
                    $carga->delete();
                } else {
                    LiquidacionDelManifiesto::conTotal($carga);
                }
            }

            // Lo que salió regresa a la bodega.
            $this->borrar->devolverExistencias([$pedido->id]);

            $factura->delete();
            $cai->siguiente = $factura->correlativo;
            $cai->save();

            // Sin validar: fuera las líneas que agregó bodega ("pidió 0"), y lo que sale vuelve a ser lo pedido.
            $pedido->items()->where('bonificacion', false)->where('cantidad', 0)->delete();
            $pedido->items()->update(['cantidad_despachada' => null]);
            $pedido->forceFill([
                'estado'       => EstadoPedido::Pendiente,
                'validado_por' => null,
                'validado_at'  => null,
                'impreso_por'  => null,
                'impreso_at'   => null,
                'impresiones'  => 0,
            ])->save();

            Bitacora::query()
                ->where('pedido_id', $pedido->id)
                ->whereIn('accion', [AccionBitacora::Valido->value, AccionBitacora::Imprimio->value, AccionBitacora::Copia->value, AccionBitacora::NoSalio->value])
                ->delete();

            return $this->recalcular->ejecutar($pedido->fresh() ?? $pedido, preciosVigentes: false, respetarPromocionesDelPedido: true);
        });
    }
}
