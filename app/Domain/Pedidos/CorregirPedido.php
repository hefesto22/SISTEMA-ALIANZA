<?php

declare(strict_types=1);

namespace App\Domain\Pedidos;

use App\Domain\Creditos\CambiarCondicion;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Facturacion\AnularFactura;
use App\Domain\Inventario\SalidaDePedido;
use App\Enums\AccionBitacora;
use App\Enums\EstadoPedido;
use App\Enums\TipoMovimiento;
use App\Models\Bitacora;
use App\Models\Devolucion;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Corrige lo que sale de un pedido ya validado (por imprimir o impreso):
 * se quitan productos o se cambian cantidades. Los precios se quedan como
 * al validar; las promociones se recalculan con lo que sale.
 *
 * Queda Por imprimir. Si ya se había impreso, su factura queda ANULADA
 * (con el motivo) y al reimprimir se emite una nueva que la sustituye.
 * Un impreso se corrige solo el día en que se imprimió su factura: después,
 * lo que regrese va como devolución y lo que pidan de más, en otro pedido.
 * Si no cambió ninguna cantidad no se corrige: no se gasta un número;
 * salvo que cambie la bonificación (2026-12-19: una promoción que ahora sí
 * cumple, como un producto que se agregó a la línea): entra el regalo.
 * Si solo cambió de contado a crédito o al revés ($aCredito, antes de
 * imprimir), se cambia eso y nada más (CambiarCondicion).
 *
 * La existencia de la bodega se ajusta con la diferencia, por
 * presentación: lo que deja de salir regresa y lo que sale de más se
 * descuenta (si las sueltas no alcanzan, se abre sola una caja).
 */
final class CorregirPedido
{
    public function __construct(
        private readonly RecalcularPedido $recalcular,
        private readonly AnularFactura $anular,
        private readonly CambiarCondicion $condicion,
        private readonly SalidaDePedido $salida,
    ) {}

    /**
     * @param array<int, int|string|null> $sale [id de línea => cantidad que sale]; si falta una línea se queda como estaba
     * @param list<array{presentacion_id: int, cantidad: int}> $nuevas líneas nuevas: un producto del pedido en otra presentación o uno que no venía (ver AjustarLineas)
     * @param array<int, int> $abrir [presentacion_id de la caja => cuántas se abren] para tener unidades sueltas (si no viene, se abre sola la que haga falta)
     * @param bool|null $aCredito contado (false) o crédito (true) como quedó en el modal; null, como estaba
     */
    public function ejecutar(Pedido $pedido, array $sale, User $usuario, ?string $motivo = null, array $nuevas = [], array $abrir = [], ?bool $aCredito = null): Pedido
    {
        return DB::transaction(function () use ($pedido, $sale, $usuario, $motivo, $nuevas, $abrir, $aCredito): Pedido {
            $pedido = Pedido::query()->lockForUpdate()->findOrFail($pedido->id);

            if (! $pedido->estaValidado()) {
                throw new ReglaNegocioException("El pedido {$pedido->numero} está {$pedido->estado->getLabel()}: solo se corrigen pedidos ya validados.");
            }

            if (Devolucion::query()->where('pedido_id', $pedido->id)->exists()) {
                throw new ReglaNegocioException("El pedido {$pedido->numero} ya tiene devoluciones: ya no se corrige. Lo que regrese, regístrelo como otra devolución.");
            }

            $impresa = $pedido->factura;

            if ($impresa !== null && ! $pedido->seCorrigeTodavia()) {
                throw new ReglaNegocioException("La factura {$impresa->numero} del pedido {$pedido->numero} se imprimió el {$impresa->fecha_emision->format('d/m/Y')}: ya no se corrige. Si el cliente devolvió producto, regístrelo como devolución (nota de crédito o cambio); si pidió más, haga un pedido nuevo.");
            }

            // Ya impreso no se cambia: CambiarCondicion no lo deja.
            $cambiaCondicion = false;

            if ($aCredito !== null && $aCredito !== $pedido->a_credito) {
                $pedido = $this->condicion->ejecutar($pedido, $aCredito);
                $cambiaCondicion = true;
            }

            $antes = self::cantidades($pedido);
            // Lo que salía, para anotar en la bitácora qué cambió de cada producto.
            $salia = CambiosDeLineas::sale($pedido);

            AjustarLineas::aplicar($pedido, $sale, faltaSaleCompleta: false, nuevas: $nuevas);

            $sinCambios = self::cantidades($pedido) === $antes;

            if ($sinCambios && $cambiaCondicion) {
                return $pedido;
            }

            $this->recalcular->ejecutar($pedido, preciosVigentes: false, respetarPromocionesDelPedido: true);

            // Sin cambiar cantidades solo se corrige si cambió la bonificación.
            if ($sinCambios && self::cantidades($pedido->load('items')) === $antes) {
                throw new ReglaNegocioException("No cambió ninguna cantidad del pedido {$pedido->numero}: no hay nada que corregir.");
            }

            // Lo que ya salió se toma del kárdex. Los validados antes de que
            // hubiera inventario no sacaron nada: a esos no se les devuelve.
            if (SalidaDePedido::yaSalio($pedido)) {
                $this->salida->ejecutar($pedido, TipoMovimiento::Correccion, $usuario, SalidaDePedido::yaSalido($pedido), $abrir);
            }

            $factura = $pedido->factura()->first();

            if ($factura !== null) {
                $this->anular->ejecutar($factura, $usuario, 'PEDIDO CORREGIDO'.(filled($motivo) ? ': '.trim((string) $motivo) : ''));
            }

            $pedido->forceFill([
                'estado'        => EstadoPedido::PorImprimir,
                'corregido_por' => $usuario->id,
                'corregido_at'  => now(),
            ])->save();

            Bitacora::anotar($pedido->manifiesto_id, AccionBitacora::Corrigio, Bitacora::delPedido($pedido).' · quedó en '.lempiras($pedido->total).(filled($motivo) ? ' · '.mb_strtoupper(trim((string) $motivo)) : ''), $usuario, $pedido->id, CambiosDeLineas::entre($salia, CambiosDeLineas::sale($pedido)));

            return $pedido;
        });
    }

    /**
     * @return array<int, int>
     */
    private static function cantidades(Pedido $pedido): array
    {
        $cantidades = [];

        /** @var PedidoItem $item */
        foreach ($pedido->items as $item) {
            $cantidades[$item->id] = $item->cantidadFacturable();
        }

        return $cantidades;
    }
}
