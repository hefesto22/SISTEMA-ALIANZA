<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Domain\Cargas\LiquidacionDelManifiesto;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\MoverExistencia;
use App\Domain\Inventario\SalidaDePedido;
use App\Domain\Pedidos\RecalcularPedido;
use App\Enums\EntregaFactura;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Enums\TipoMovimiento;
use App\Models\Abono;
use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\ComisionFactura;
use App\Models\Devolucion;
use App\Models\Factura;
use App\Models\Pedido;
use App\Models\Presentacion;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Bodega anula una factura impresa sin esperar a liquidar (2026-12-21,
 * pedido del cliente: «que los encargados puedan anular esa factura sin
 * necesidad de liquidar, en caso de que no hayan revisado bien»). Desde
 * Facturas, con el motivo:
 *
 *  - la factura queda ANULADA (la hoja se retira y se guarda marcada, con
 *    sus copias; su número no se vuelve a usar);
 *  - lo que salió regresa a la bodega (kárdex «Corrección»);
 *  - sale de su liquidación o salida (la que se queda vacía y nadie empezó
 *    se borra);
 *  - el pedido, a escoger: vuelve a Pendiente (se corrige, se valida y se
 *    imprime otra vez; la nueva factura dice que sustituye a esta) o se
 *    anula (no se entrega).
 *
 * No se puede si el pedido no está Impreso, si ya se liquidó, si tiene
 * devoluciones, si está en comisiones cerradas o si es a crédito y el
 * cliente ya abonó después.
 */
final class AnularFacturaEnBodega
{
    /** Así empieza el motivo de la factura anulada. */
    public const MOTIVO = 'ANULADA EN BODEGA';

    public function __construct(
        private readonly AnularFactura $anular,
        private readonly MoverExistencia $mover,
        private readonly RecalcularPedido $recalcular,
    ) {}

    /**
     * @param bool $vuelvePendiente true: el pedido vuelve a Pendiente; false: se anula
     *
     * @throws ReglaNegocioException
     */
    public function ejecutar(Factura $factura, User $usuario, string $motivo, bool $vuelvePendiente): Pedido
    {
        $motivo = trim($motivo);

        if ($motivo === '') {
            throw new ReglaNegocioException('Escriba por qué se anula la factura.');
        }

        return DB::transaction(function () use ($factura, $usuario, $motivo, $vuelvePendiente): Pedido {
            $factura = Factura::query()->lockForUpdate()->findOrFail($factura->id);
            $pedido = Pedido::query()->lockForUpdate()->findOrFail($factura->pedido_id);

            $impedimento = match (true) {
                $factura->estado !== EstadoFactura::Vigente                                                                                                                        => 'ya está anulada',
                $pedido->estado !== EstadoPedido::Impreso                                                                                                                          => "el pedido {$pedido->numero} está {$pedido->estado->getLabel()}",
                CargaFactura::query()->where('factura_id', $factura->id)->where('estado', '!=', EntregaFactura::EnRuta->value)->exists()                                           => 'ya se liquidó',
                Devolucion::query()->where('pedido_id', $pedido->id)->exists()                                                                                                     => 'tiene devoluciones',
                ComisionFactura::query()->where('factura_id', $factura->id)->exists()                                                                                              => 'está en un periodo de comisiones cerrado',
                $pedido->a_credito && Abono::query()->where('cliente_id', $pedido->cliente_id)->whereNull('anulado_at')->where('created_at', '>=', $factura->created_at)->exists() => 'es a crédito y el cliente ya abonó después',
                default                                                                                                                                                            => null,
            };

            if ($impedimento !== null) {
                throw new ReglaNegocioException("La factura {$factura->numero} no se puede anular: {$impedimento}.");
            }

            // Sale de su liquidación (o salida); la que se queda vacía y nadie empezó se borra.
            $cargas = CargaFactura::query()->where('factura_id', $factura->id)->pluck('carga_id')->all();
            CargaFactura::query()->where('factura_id', $factura->id)->delete();

            foreach (Carga::query()->whereKey($cargas)->get() as $carga) {
                if (! $carga->renglones()->exists() && ! $carga->cambios()->exists() && ! $carga->devoluciones()->exists() && ! $carga->empezada()) {
                    $carga->delete();
                } else {
                    LiquidacionDelManifiesto::conTotal($carga);
                }
            }

            // Lo que salió de la bodega regresa, presentación por presentación.
            foreach (SalidaDePedido::yaSalido($pedido) as $presentacionId => $salio) {
                $presentacion = Presentacion::query()->with(['producto', 'unidadMedida'])->find($presentacionId);

                if ($salio <= 0 || ! $presentacion instanceof Presentacion) {
                    continue;
                }

                $this->mover->ejecutar($pedido->bodega_id, $presentacion, $salio, TipoMovimiento::Correccion, $usuario, pedidoId: $pedido->id, nota: "FACTURA {$factura->numero} ANULADA · PEDIDO {$pedido->numero}");
            }

            $this->anular->ejecutar($factura, $usuario, self::MOTIVO.': '.$motivo);

            if (! $vuelvePendiente) {
                $pedido->forceFill([
                    'estado' => EstadoPedido::Anulado,
                    'notas'  => trim(($pedido->notas ?? '')."\nAnulado: se anuló su factura {$factura->numero}. {$motivo}"),
                ])->save();

                return $pedido;
            }

            // Vuelve a Pendiente: fuera las líneas que agregó bodega ("pidió 0"), y lo que sale vuelve a ser lo pedido.
            $pedido->items()->where('bonificacion', false)->where('cantidad', 0)->delete();
            $pedido->items()->update(['cantidad_despachada' => null]);
            $pedido->forceFill([
                'estado'       => EstadoPedido::Pendiente,
                'validado_por' => null,
                'validado_at'  => null,
                'impreso_por'  => null,
                'impreso_at'   => null,
                'impresiones'  => 0,
                'notas'        => trim(($pedido->notas ?? '')."\nSe anuló su factura {$factura->numero} y volvió a pendiente: {$motivo}"),
            ])->save();

            return $this->recalcular->ejecutar($pedido->fresh() ?? $pedido, preciosVigentes: false, respetarPromocionesDelPedido: true);
        });
    }
}
