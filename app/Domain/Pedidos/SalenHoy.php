<?php

declare(strict_types=1);

namespace App\Domain\Pedidos;

use App\Enums\AccionBitacora;
use App\Enums\EstadoPedido;
use App\Models\Bitacora;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «Salen hoy» de Pedidos (2026-12-19, pedido del cliente: "que el encargado
 * de bodega seleccione los pedidos que salen hoy, así ellos son
 * responsables de todo"): el encargado escoge lo que sale hoy en el camión,
 * de cualquier vendedor, y se liquida junto cuando regresa. Antes salía el
 * mismo día solo lo del vendedor con "Se factura el mismo día" (Humberto).
 *
 *  - Lo que puede escoger (pedidos()): lo de su bodega sin imprimir (por
 *    validar o validado; no las ventas en bodega) que no va en el
 *    manifiesto que sale hoy (Manifiesto::queSaleHoy: normalmente el de
 *    ayer). Es lo atrasado de días anteriores que no salió y lo levantado
 *    hoy, que bodega todavía no ve (Pedido::bodegaTodaviaNoLoVe). Si el que
 *    sale hoy es el mismo de hoy, lo levantado hoy que ya va en él y bodega
 *    todavía no ve.
 *  - Al escogerlos (mandar()) pasan a ese manifiesto y se anota en la
 *    bitácora de los dos: PasoPedido en el que deja y SaleHoy en el que
 *    sale. Lo que ya iba en él solo se anota (SaleHoy). Desde ahí bodega lo
 *    ve, lo valida e imprime con lo demás.
 *
 * Lo que al final no salga (no se imprima) no detiene la liquidación: al
 * liquidar, pasa solo al manifiesto siguiente
 * (LiquidacionDelManifiesto::pasarLoQueNoSeImprimio).
 */
final class SalenHoy
{
    /**
     * Lo que el usuario puede escoger (de su bodega; administración, de
     * todas o de $bodegaId), del más viejo al más nuevo.
     *
     * @return Collection<int, Pedido>
     */
    public static function pedidos(User $usuario, ?int $bodegaId = null): Collection
    {
        return self::queSePuedenEscoger(
            self::sinImprimir($usuario, $bodegaId)
                ->with(['cliente:id,nombre', 'vendedor:id,name,codigo', 'manifiesto:id,codigo,fecha', 'bodega:id,codigo'])
                ->get(),
        );
    }

    /**
     * Pasa los escogidos ($ids) al manifiesto que sale hoy de su bodega. Los
     * que ya no se pueden escoger (otro los imprimió, ya salen hoy, no son
     * de su bodega) se saltan.
     *
     * @param list<int> $ids
     *
     * @return array{pedidos: int, manifiestos: list<string>} cuántos y a cuáles ("MAN-SB-00012")
     */
    public function mandar(array $ids, User $usuario): array
    {
        if ($ids === []) {
            return ['pedidos' => 0, 'manifiestos' => []];
        }

        return DB::transaction(function () use ($ids, $usuario): array {
            $pedidos = self::queSePuedenEscoger(
                self::sinImprimir($usuario)->whereKey($ids)->with(['cliente:id,nombre', 'manifiesto:id,codigo'])->lockForUpdate()->get(),
            );

            $manifiestos = [];

            foreach ($pedidos->groupBy('bodega_id') as $bodegaId => $deLaBodega) {
                $salida = Manifiesto::queSaleHoy((int) $bodegaId);
                $manifiestos[$salida->id] = $salida->codigo;

                foreach ($deLaBodega as $pedido) {
                    $this->mandarUno($pedido, $salida, $usuario);
                }
            }

            return ['pedidos' => $pedidos->count(), 'manifiestos' => array_values($manifiestos)];
        });
    }

    private function mandarUno(Pedido $pedido, Manifiesto $salida, User $usuario): void
    {
        $cual = Bitacora::delPedido($pedido);
        $antes = $pedido->manifiesto;

        if ($antes === null || $antes->id === $salida->id) {
            Bitacora::anotar($salida->id, AccionBitacora::SaleHoy, $cual, $usuario, $pedido->id);

            return;
        }

        $pedido->forceFill(['manifiesto_id' => $salida->id])->save();

        Bitacora::anotar($antes->id, AccionBitacora::PasoPedido, "{$cual} · sale hoy con el {$salida->codigo}", $usuario, $pedido->id);
        Bitacora::anotar($salida->id, AccionBitacora::SaleHoy, "{$cual} · venía del {$antes->codigo}", $usuario, $pedido->id);
    }

    /**
     * Lo que le toca al usuario sin imprimir: por validar o validado, con
     * manifiesto, que no es venta en bodega.
     *
     * @return Builder<Pedido>
     */
    private static function sinImprimir(User $usuario, ?int $bodegaId = null): Builder
    {
        return Pedido::query()
            ->delAlcanceDe($usuario)
            ->when($bodegaId !== null, fn (Builder $q): Builder => $q->where('pedidos.bodega_id', $bodegaId))
            ->whereIn('pedidos.estado', [EstadoPedido::Pendiente->value, EstadoPedido::PorImprimir->value])
            ->where('pedidos.en_bodega', false)
            ->whereNotNull('pedidos.manifiesto_id')
            ->orderBy('pedidos.fecha')
            ->orderBy('pedidos.id');
    }

    /**
     * De esos, los que no van ya en el que sale hoy de su bodega; de los que
     * van en él, los levantados hoy que bodega todavía no ve (no se han
     * escogido).
     *
     * @param Collection<int, Pedido> $pedidos
     *
     * @return Collection<int, Pedido>
     */
    private static function queSePuedenEscoger(Collection $pedidos): Collection
    {
        $salida = [];

        foreach ($pedidos->pluck('bodega_id')->unique() as $bodegaId) {
            $salida[(int) $bodegaId] = Manifiesto::queSaleHoySinAbrir((int) $bodegaId)?->id;
        }

        $escogidos = Bitacora::query()
            ->where('accion', AccionBitacora::SaleHoy)
            ->whereIn('pedido_id', $pedidos->modelKeys())
            ->pluck('pedido_id')
            ->flip();

        $bodegaEspera = Pedido::bodegaEsperaLasDeHoy();

        return $pedidos
            ->filter(fn (Pedido $pedido): bool => $pedido->manifiesto_id !== ($salida[$pedido->bodega_id] ?? null)
                || ($bodegaEspera
                    && $pedido->estaPendiente()
                    && ! $pedido->fecha->lt(today())
                    && ! $escogidos->has($pedido->id)))
            ->values();
    }
}
