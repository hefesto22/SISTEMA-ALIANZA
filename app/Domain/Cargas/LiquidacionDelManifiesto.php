<?php

declare(strict_types=1);

namespace App\Domain\Cargas;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\AccionBitacora;
use App\Enums\EntregaFactura;
use App\Enums\EstadoCarga;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Enums\EstadoReposicion;
use App\Models\Bitacora;
use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\CargaReposicion;
use App\Models\Devolucion;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\Reposicion;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Liquidar un manifiesto completo, con un solo cuadre (2026-11-30: ya no se
 * carga el camión en el sistema). La liquidación es una Carga con el
 * manifiesto (manifiesto_id); la pantalla y el cuadre son los de siempre
 * (Liquidacion, CuentaCarga, LiquidarCarga).
 *
 *  - preparar(): "Liquidar" del manifiesto en Pedidos → Impreso. Pide que
 *    todos sus pedidos estén impresos (o anulados): los que falten de
 *    validar o de imprimir se terminan antes. Abre (o retoma) su
 *    liquidación.
 *  - sincronizar(): lo que entra en el cuadre. Todas las facturas del
 *    manifiesto que van en camión (no las ventas en bodega que el cliente
 *    se llevó) y que no se liquidaron ya; si alguna iba en una carga de
 *    antes sin liquidar, pasa a esta. Las órdenes de cambio que van con el
 *    manifiesto (quedan en ruta). Las devoluciones de esas facturas que se
 *    registraron mientras tanto (las de crédito se descuentan).
 *
 * porLiquidar(): las facturas que faltan de liquidar (Pedidos → Impreso);
 * las demás impresas ya se entregaron (Liquidado).
 */
final class LiquidacionDelManifiesto
{
    public function preparar(Manifiesto $manifiesto, User $usuario): Carga
    {
        if (! $usuario->veTodasLasBodegas() && $usuario->bodega_id !== $manifiesto->bodega_id) {
            throw new ReglaNegocioException('Ese manifiesto no es de su bodega.');
        }

        return DB::transaction(function () use ($manifiesto, $usuario): Carga {
            $manifiesto = Manifiesto::query()->lockForUpdate()->findOrFail($manifiesto->id);

            if ($manifiesto->estaLiquidado()) {
                throw new ReglaNegocioException("El manifiesto {$manifiesto->codigo} ya se liquidó.");
            }

            self::exigirImpresos($manifiesto);

            $carga = Carga::query()->where('manifiesto_id', $manifiesto->id)->first() ?? Carga::query()->create([
                'bodega_id'     => $manifiesto->bodega_id,
                'manifiesto_id' => $manifiesto->id,
                'fecha'         => today()->toDateString(),
                'estado'        => EstadoCarga::EnRuta,
                'created_by'    => $usuario->id,
            ]);

            $this->sincronizar($carga);

            if (! $carga->renglones()->exists() && ! $carga->cambios()->exists()) {
                throw new ReglaNegocioException("El manifiesto {$manifiesto->codigo} no tiene facturas que liquidar.");
            }

            if ($carga->wasRecentlyCreated) {
                $facturas = $carga->renglones()->count();
                Bitacora::anotar($manifiesto->id, AccionBitacora::AbrioLiquidacion, $facturas === 1 ? 'Con 1 factura' : "Con {$facturas} facturas", $usuario);
            }

            return $carga;
        });
    }

    /**
     * Pone al día lo que entra en la liquidación de un manifiesto (la que
     * está por liquidar; las cargas de antes y las liquidadas no cambian).
     */
    public function sincronizar(Carga $carga): void
    {
        $manifiesto = $carga->manifiesto_id;

        if ($manifiesto === null || ! $carga->enRuta()) {
            return;
        }

        DB::transaction(function () use ($carga, $manifiesto): void {
            /** @var list<int> $ids */
            $ids = array_map(intval(...), self::facturasDe($manifiesto)->orderBy('facturas.id')->pluck('facturas.id')->all());

            // Las que iban en una carga de antes, sin liquidar, pasan a esta.
            $deOtras = CargaFactura::query()
                ->whereIn('factura_id', $ids)
                ->where('carga_id', '!=', $carga->id)
                ->where('estado', EntregaFactura::EnRuta->value)
                ->with('carga')
                ->get();

            foreach ($deOtras as $renglon) {
                $otra = $renglon->carga;
                $renglon->delete();
                self::conTotal($otra);
            }

            $ya = array_map(intval(...), $carga->renglones()->pluck('factura_id')->all());

            foreach (array_diff($ids, $ya) as $id) {
                $carga->renglones()->create(['factura_id' => $id, 'estado' => EntregaFactura::EnRuta]);
            }

            // Las órdenes de cambio que van con el manifiesto.
            $ordenes = Reposicion::query()
                ->where('manifiesto_id', $manifiesto)
                ->where('estado', EstadoReposicion::PorEntregar->value)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($ordenes as $orden) {
                CargaReposicion::query()->updateOrCreate(
                    ['carga_id' => $carga->id, 'reposicion_id' => $orden->id],
                    ['estado' => EntregaFactura::EnRuta],
                );
                $orden->forceFill(['estado' => EstadoReposicion::EnRuta])->save();
            }

            // Las devoluciones de sus facturas registradas mientras tanto entran al cuadre.
            Devolucion::query()
                ->whereNull('carga_id')
                ->whereIn('factura_id', CargaFactura::query()->where('carga_id', $carga->id)->select('factura_id'))
                ->update(['carga_id' => $carga->id]);

            self::conTotal($carga);
        });
    }

    /**
     * Al liquidar: el manifiesto no puede tener pedidos sin imprimir ni
     * facturas que no estén en la liquidación (se imprimieron después de
     * abrirla).
     */
    public static function revisarAntesDeLiquidar(Carga $carga): void
    {
        $manifiesto = $carga->manifiesto;

        if ($manifiesto === null) {
            return;
        }

        self::exigirImpresos($manifiesto);

        $nuevas = self::facturasDe($manifiesto->id)
            ->where('facturas.estado', EstadoFactura::Vigente)
            ->whereNotIn('facturas.id', CargaFactura::query()->where('carga_id', $carga->id)->select('factura_id'))
            ->count();

        if ($nuevas > 0) {
            throw new ReglaNegocioException(($nuevas === 1 ? 'Se imprimió 1 factura' : "Se imprimieron {$nuevas} facturas")." del manifiesto {$manifiesto->codigo} después de abrir la liquidación: vuelva a abrirla para que entren.");
        }
    }

    /**
     * Cuántos pedidos del manifiesto faltan de validar o de imprimir.
     */
    public static function sinImprimir(Manifiesto $manifiesto): int
    {
        return Pedido::query()
            ->where('manifiesto_id', $manifiesto->id)
            ->whereIn('estado', [EstadoPedido::Pendiente->value, EstadoPedido::PorImprimir->value])
            ->count();
    }

    /**
     * Las facturas que faltan de liquidar: vigentes, de pedidos impresos que
     * van en camión (no las ventas en bodega que el cliente se llevó) y que
     * no se han liquidado como entregadas (en su manifiesto o en una carga
     * de antes). Pedidos → Impreso; las demás impresas, Liquidado.
     *
     * @return Builder<Factura>
     */
    public static function porLiquidar(?int $bodegaId = null): Builder
    {
        return Factura::query()
            ->when($bodegaId !== null, fn (Builder $q): Builder => $q->where('facturas.bodega_id', $bodegaId))
            ->where('facturas.estado', EstadoFactura::Vigente)
            ->whereHas('pedido', fn (Builder $q): Builder => $q->where('estado', EstadoPedido::Impreso)->where('se_lo_lleva', false))
            ->whereNotExists(fn (QueryBuilder $q): QueryBuilder => self::entregada($q));
    }

    /**
     * La factura que sustituye a una anulada al corregir el pedido entra en
     * la misma liquidación (o carga de antes) si la anulada iba por liquidar.
     */
    public static function subirSustituta(Factura $nueva): void
    {
        if ($nueva->reemplaza_a_id === null) {
            return;
        }

        $renglon = CargaFactura::query()
            ->where('factura_id', $nueva->reemplaza_a_id)
            ->where('estado', EntregaFactura::EnRuta->value)
            ->first();

        if (! $renglon instanceof CargaFactura) {
            return;
        }

        CargaFactura::query()->firstOrCreate(
            ['carga_id' => $renglon->carga_id, 'factura_id' => $nueva->id],
            ['estado' => EntregaFactura::EnRuta],
        );

        self::conTotal($renglon->carga);
    }

    /**
     * El total de la liquidación: lo que lleva de facturas vigentes.
     */
    public static function conTotal(Carga $carga): Carga
    {
        $total = Factura::query()
            ->whereIn('id', CargaFactura::query()->where('carga_id', $carga->id)->select('factura_id'))
            ->where('estado', EstadoFactura::Vigente)
            ->sum('total');

        $carga->forceFill(['total_carga' => round((float) $total, 2)])->save();

        return $carga;
    }

    /**
     * Las del manifiesto que van en camión (vigentes y anuladas) y que no se
     * han liquidado como entregadas.
     *
     * @return Builder<Factura>
     */
    private static function facturasDe(int $manifiestoId): Builder
    {
        return Factura::query()
            ->where('facturas.manifiesto_id', $manifiestoId)
            ->whereHas('pedido', fn (Builder $q): Builder => $q->where('se_lo_lleva', false))
            ->whereNotExists(fn (QueryBuilder $q): QueryBuilder => self::entregada($q));
    }

    private static function entregada(QueryBuilder $q): QueryBuilder
    {
        return $q->selectRaw('1')
            ->from('carga_factura')
            ->whereColumn('carga_factura.factura_id', 'facturas.id')
            ->where('carga_factura.estado', EntregaFactura::Entregada->value);
    }

    private static function exigirImpresos(Manifiesto $manifiesto): void
    {
        $faltan = self::sinImprimir($manifiesto);

        if ($faltan > 0) {
            throw new ReglaNegocioException(($faltan === 1 ? 'Falta 1 pedido' : "Faltan {$faltan} pedidos")." del manifiesto {$manifiesto->codigo} por validar o imprimir: termínelos (o anúlelos) antes de liquidar.");
        }
    }
}
