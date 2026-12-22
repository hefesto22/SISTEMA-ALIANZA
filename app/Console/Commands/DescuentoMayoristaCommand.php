<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\PreventasConStockInfinito;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\VentaEnBodega;
use App\Enums\AccionBitacora;
use App\Enums\EstadoPedido;
use App\Models\Bitacora;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * El descuento automático del mayorista (2026-12-22, VentaEnBodega::datos)
 * en lo que ya se levantó: a las preventas pendientes y a los pedidos
 * validados sin imprimir de clientes mayoristas se les pone el tope de
 * quien vende y se vuelven a calcular (va también a las líneas con
 * promoción). Lo impreso no se toca. Al validado no se le cambia el regalo
 * (ya salió de la bodega): si cambiaría, se queda como estaba. Cada pedido
 * que cambia queda en la bitácora del manifiesto.
 *
 *   sudo -u app_x php artisan pedidos:descuento-mayorista
 */
class DescuentoMayoristaCommand extends Command
{
    protected $signature = 'pedidos:descuento-mayorista';

    protected $description = 'Pone el descuento automático del mayorista a sus preventas pendientes y validados sin imprimir.';

    public function handle(RecalcularPedido $recalcular): int
    {
        $usuario = User::query()->where('is_active', true)->orderBy('id')->get()->first(fn (User $u): bool => $u->veTodasLasBodegas());

        $pedidos = Pedido::query()
            ->whereIn('estado', [EstadoPedido::Pendiente, EstadoPedido::PorImprimir])
            ->where('bonificacion_extra', false)
            ->whereHas('cliente', fn (Builder $cliente): Builder => $cliente->where('mayorista', true))
            ->orderBy('fecha')
            ->orderBy('id')
            ->get();

        $cambiaron = [];

        foreach ($pedidos as $pedido) {
            $antes = $pedido->total;
            $datos = VentaEnBodega::datos(['vendedor_id' => $pedido->vendedor_id, 'cliente_id' => $pedido->cliente_id, 'descuento_mayoreo_porcentaje' => $pedido->descuento_mayoreo_porcentaje]);
            $porcentaje = is_numeric($datos['descuento_mayoreo_porcentaje'] ?? null) ? (float) $datos['descuento_mayoreo_porcentaje'] : 0.0;

            try {
                DB::transaction(function () use ($pedido, $datos, $porcentaje, $recalcular): void {
                    $actual = Pedido::query()->lockForUpdate()->findOrFail($pedido->id);
                    $regalos = self::regalos($actual);

                    $actual->forceFill([
                        'descuento_mayoreo_porcentaje' => $porcentaje,
                        'descuento_proveedor_id'       => $datos['descuento_proveedor_id'] ?? null,
                    ])->save();

                    $recalcular->ejecutar($actual, preciosVigentes: false, respetarPromocionesDelPedido: true);

                    if ($actual->estado === EstadoPedido::PorImprimir && self::regalos($actual) !== $regalos) {
                        throw new ReglaNegocioException("Al pedido {$actual->numero} le cambiaría el regalo.");
                    }
                });
            } catch (ReglaNegocioException $e) {
                $this->warn("{$pedido->numero}: {$e->getMessage()} Se queda como estaba.");

                continue;
            }

            $pedido->refresh();

            if (abs($pedido->total - $antes) < 0.005) {
                continue;
            }

            Bitacora::anotar($pedido->manifiesto_id, AccionBitacora::Cambio, Bitacora::delPedido($pedido).' · DESCUENTO AL MAYORISTA ('.rtrim(rtrim(number_format($porcentaje, 2), '0'), '.').' %) · '.lempiras($antes).' → '.lempiras($pedido->total), $usuario, $pedido->id);
            $cambiaron[] = $pedido->numero ?? '#'.$pedido->id;
        }

        $this->info($cambiaron === []
            ? 'Ningún pedido de mayorista cambió.'
            : 'Se puso el descuento del mayorista en '.count($cambiaron).' pedido(s) pendiente(s) o validado(s): '.PreventasConStockInfinito::nombrar($cambiaron).'.');

        return self::SUCCESS;
    }

    /**
     * Lo que se regala en el pedido: [presentación => cuántas].
     *
     * @return array<int, int>
     */
    private static function regalos(Pedido $pedido): array
    {
        $regalos = [];

        foreach (PedidoItem::query()->where('pedido_id', $pedido->id)->where('bonificacion', true)->get() as $item) {
            $regalos[$item->presentacion_id] = ($regalos[$item->presentacion_id] ?? 0) + $item->cantidadFacturable();
        }

        ksort($regalos);

        return $regalos;
    }
}
