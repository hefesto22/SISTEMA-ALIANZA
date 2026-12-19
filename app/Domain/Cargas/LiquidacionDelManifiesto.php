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
 *  - abrirAlImprimir(): al imprimir sus facturas la liquidación se abre
 *    sola y lleva las facturas (2026-11-30, el cliente: «desde que se
 *    imprime, el manifiesto aparece en Liquidaciones»). Así sale en
 *    Liquidaciones → Por liquidar. No la cuenta como empezada.
 *  - preparar(): "Liquidar" del manifiesto en Pedidos → Impreso. Abre (o
 *    retoma) su liquidación. Desde el 2026-12-19 (pedido del cliente: el
 *    encargado escoge lo que sale hoy, «Salen hoy», y eso se liquida) no
 *    pide que todos sus pedidos estén impresos: los que no se imprimieron
 *    no salieron, y al liquidarlo pasan solos al manifiesto que sigue
 *    (pasarLoQueNoSeImprimio(), desde LiquidarCarga). Antes había que
 *    terminarlos (o anularlos) primero.
 *  - sincronizar(): lo que entra en el cuadre. Todas las facturas del
 *    manifiesto que van en camión (no las ventas en bodega que el cliente
 *    se llevó) y que no se liquidaron ya; si alguna iba en una carga de
 *    antes sin liquidar, pasa a esta (y la carga de antes que se queda
 *    vacía se borra). Las órdenes de cambio que van con el manifiesto
 *    (quedan en ruta). Las devoluciones de esas facturas que se
 *    registraron mientras tanto (las de crédito se descuentan). La primera
 *    vez la marca empezada (Carga::empezada(): desde ahí las órdenes de
 *    cambio que se impriman van con el manifiesto siguiente) y lo anota en
 *    la bitácora.
 *
 * porLiquidar(): las facturas que faltan de liquidar (Pedidos → Impreso);
 * las demás impresas ya se entregaron (Liquidado).
 *
 * Solo las de un vendedor (2026-12-18, pedido del cliente: el vendedor que
 * factura el mismo día va liquidando lo suyo; desde el 19/12 lo que sale el
 * mismo día lo escoge bodega en «Salen hoy» y se liquida con el manifiesto,
 * pero esta sigue para quien la use): preparar() con $vendedorId
 * abre una liquidación aparte (Carga con vendedor_id) con solo las facturas
 * de ese vendedor. Pide que estén impresos solo sus pedidos; los de los
 * demás pueden seguir pendientes. No lleva órdenes de cambio y no cierra el
 * manifiesto: lo cierra la general (vendedor_id vacío), que ya no lleva
 * esas facturas. Puede haber varias del mismo vendedor (en la mañana y en
 * la tarde), pero solo una por liquidar a la vez.
 */
final class LiquidacionDelManifiesto
{
    /**
     * "Liquidar" del manifiesto (o, con $vendedorId, solo las facturas de ese
     * vendedor): abre o retoma su liquidación y la pone al día.
     */
    public function preparar(Manifiesto $manifiesto, User $usuario, ?int $vendedorId = null): Carga
    {
        if (! $usuario->veTodasLasBodegas() && $usuario->bodega_id !== $manifiesto->bodega_id) {
            throw new ReglaNegocioException('Ese manifiesto no es de su bodega.');
        }

        return DB::transaction(function () use ($manifiesto, $usuario, $vendedorId): Carga {
            $manifiesto = Manifiesto::query()->lockForUpdate()->findOrFail($manifiesto->id);

            if ($manifiesto->estaLiquidado()) {
                throw new ReglaNegocioException("El manifiesto {$manifiesto->codigo} ya se liquidó.");
            }

            if ($vendedorId === null) {
                self::exigirSinAparte($manifiesto);
            } else {
                self::exigirImpresos($manifiesto, $vendedorId);
            }

            $carga = $vendedorId === null ? self::liquidacionDe($manifiesto, $usuario) : self::liquidacionDelVendedor($manifiesto, $vendedorId, $usuario);

            if (! $carga->enRuta()) {
                throw new ReglaNegocioException("El manifiesto {$manifiesto->codigo} ya se liquidó.");
            }

            $this->sincronizar($carga, $usuario);

            if (! $carga->renglones()->exists() && ! $carga->cambios()->exists()) {
                throw new ReglaNegocioException($vendedorId === null
                    ? "El manifiesto {$manifiesto->codigo} no tiene facturas que liquidar."
                    : "El manifiesto {$manifiesto->codigo} no tiene facturas de ese vendedor que liquidar.");
            }

            return $carga;
        });
    }

    /**
     * Al imprimir facturas de un manifiesto (ImprimirFacturas): su
     * liquidación se abre sola, si no estaba, y lleva las facturas que van
     * en camión. Así sale en Liquidaciones → Por liquidar desde que se
     * imprime. No la marca empezada ni le sube las órdenes de cambio ni las
     * devoluciones (eso, al liquidar: sincronizar()). Nada si el manifiesto
     * ya se liquidó o no tiene facturas que vayan en camión (solo ventas en
     * bodega). Si un vendedor se está liquidando aparte, sus facturas nuevas
     * van a esa liquidación.
     */
    public function abrirAlImprimir(int $manifiestoId, ?User $usuario = null): ?Carga
    {
        return DB::transaction(function () use ($manifiestoId, $usuario): ?Carga {
            $manifiesto = Manifiesto::query()->lockForUpdate()->find($manifiestoId);

            if ($manifiesto === null || $manifiesto->estaLiquidado() || ! self::sinLiquidacionAparte(self::facturasDe($manifiesto->id), $manifiesto->id)->exists()) {
                return null;
            }

            $carga = self::liquidacionDe($manifiesto, $usuario);

            if ($carga->enRuta()) {
                self::subirFacturas($carga);
                self::conTotal($carga);
            }

            // La de un vendedor que se está liquidando aparte se lleva las suyas nuevas.
            $aparte = Carga::query()
                ->where('manifiesto_id', $manifiesto->id)
                ->whereNotNull('vendedor_id')
                ->where('estado', EstadoCarga::EnRuta->value)
                ->get();

            foreach ($aparte as $delVendedor) {
                self::subirFacturas($delVendedor);
                self::conTotal($delVendedor);
            }

            return $carga;
        });
    }

    /**
     * Pone al día lo que entra en la liquidación de un manifiesto (la que
     * está por liquidar; las cargas de antes y las liquidadas no cambian) y,
     * la primera vez, la marca empezada (lo anota en la bitácora, a nombre
     * de $usuario o de quien está en el sistema).
     */
    public function sincronizar(Carga $carga, ?User $usuario = null): void
    {
        // Una salida (facturas de varios manifiestos) se pone al día aparte.
        if ($carga->esSalida()) {
            if ($carga->enRuta()) {
                Salidas::sincronizar($carga, $usuario);
            }

            return;
        }

        $manifiesto = $carga->manifiesto_id;

        if ($manifiesto === null || ! $carga->enRuta()) {
            return;
        }

        DB::transaction(function () use ($carga, $manifiesto, $usuario): void {
            self::subirFacturas($carga);

            // Las órdenes de cambio que van con el manifiesto (solo en la general).
            $ordenes = Reposicion::query()
                ->where('manifiesto_id', $manifiesto)
                ->where('estado', EstadoReposicion::PorEntregar->value)
                ->when($carga->esDeUnVendedor(), fn (Builder $q): Builder => $q->whereRaw('1 = 0'))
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

            if (! $carga->empezada()) {
                $carga->forceFill(['empezada_at' => now()])->save();
                $facturas = $carga->renglones()->count();
                Bitacora::anotar(
                    $manifiesto,
                    AccionBitacora::AbrioLiquidacion,
                    ($carga->esDeUnVendedor() ? 'Solo las de '.$carga->nombreDelVendedor().' · ' : '').($facturas === 1 ? 'Con 1 factura' : "Con {$facturas} facturas"),
                    $usuario,
                );
            }
        });
    }

    /**
     * Al liquidar: el manifiesto no puede tener facturas que no estén en la
     * liquidación (se imprimieron después de abrirla). La de solo un
     * vendedor, además, pide impresos sus pedidos; en la general los que no
     * se imprimieron pasan al que sigue.
     */
    public static function revisarAntesDeLiquidar(Carga $carga): void
    {
        $manifiesto = $carga->manifiesto;

        if ($manifiesto === null) {
            return;
        }

        if ($carga->esDeUnVendedor()) {
            self::exigirImpresos($manifiesto, $carga->vendedor_id);
        } else {
            self::exigirSinAparte($manifiesto);
        }

        $nuevas = self::facturasPara($carga)
            ->where('facturas.estado', EstadoFactura::Vigente)
            ->whereNotIn('facturas.id', CargaFactura::query()->where('carga_id', $carga->id)->select('factura_id'))
            ->count();

        if ($nuevas > 0) {
            throw new ReglaNegocioException(($nuevas === 1 ? 'Se imprimió 1 factura' : "Se imprimieron {$nuevas} facturas")." del manifiesto {$manifiesto->codigo} después de abrir la liquidación: vuelva a abrirla para que entren.");
        }
    }

    /**
     * Cuántos pedidos del manifiesto (o, con $vendedorId, de ese vendedor)
     * faltan de validar o de imprimir.
     */
    public static function sinImprimir(Manifiesto $manifiesto, ?int $vendedorId = null): int
    {
        return self::pedidosSinImprimir($manifiesto, $vendedorId)->count();
    }

    /**
     * Los pedidos del manifiesto (o, con $vendedorId, de ese vendedor) que
     * faltan de validar o de imprimir.
     *
     * @return Builder<Pedido>
     */
    public static function pedidosSinImprimir(Manifiesto $manifiesto, ?int $vendedorId = null): Builder
    {
        return Pedido::query()
            ->where('manifiesto_id', $manifiesto->id)
            ->when($vendedorId !== null, fn (Builder $q): Builder => $q->where('vendedor_id', $vendedorId))
            ->whereIn('estado', [EstadoPedido::Pendiente->value, EstadoPedido::PorImprimir->value]);
    }

    /**
     * Al liquidar el manifiesto (LiquidarCarga, la general, ya con el
     * manifiesto liquidado): sus pedidos que no se imprimieron no salieron.
     * Pasan al que sigue (Manifiesto::paraLoQueSigue: el abierto de hoy, o
     * el de mañana si ese ya se está liquidando), igual que la orden de
     * cambio que no se entregó, con la bitácora en los dos. Siguen como
     * estaban (por validar o validados).
     *
     * @return array{pedidos: int, a: string|null} cuántos pasaron y a cuál ("MAN-COP-00013")
     */
    public static function pasarLoQueNoSeImprimio(Manifiesto $manifiesto, User $usuario): array
    {
        $pedidos = self::pedidosSinImprimir($manifiesto)->with('cliente:id,nombre')->orderBy('id')->lockForUpdate()->get();

        if ($pedidos->isEmpty()) {
            return ['pedidos' => 0, 'a' => null];
        }

        $siguiente = Manifiesto::paraLoQueSigue($manifiesto->bodega_id, "Con pedidos que no se imprimieron en el {$manifiesto->codigo}");

        foreach ($pedidos as $pedido) {
            $cual = Bitacora::delPedido($pedido);
            $pedido->forceFill(['manifiesto_id' => $siguiente->id])->save();

            Bitacora::anotar($manifiesto->id, AccionBitacora::PasoPedido, "{$cual} · no se imprimió: pasa al {$siguiente->codigo}", $usuario, $pedido->id);
            Bitacora::anotar($siguiente->id, AccionBitacora::LlegoPedido, "{$cual} · no se imprimió en el {$manifiesto->codigo}", $usuario, $pedido->id);
        }

        return ['pedidos' => $pedidos->count(), 'a' => $siguiente->codigo];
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
     * La liquidación general del manifiesto (la crea si todavía no tiene).
     * Se crea sin empezar: la empieza sincronizar().
     */
    private static function liquidacionDe(Manifiesto $manifiesto, ?User $usuario): Carga
    {
        return Carga::query()->where('manifiesto_id', $manifiesto->id)->whereNull('vendedor_id')->first() ?? Carga::query()->create([
            'bodega_id'     => $manifiesto->bodega_id,
            'manifiesto_id' => $manifiesto->id,
            'fecha'         => today()->toDateString(),
            'estado'        => EstadoCarga::EnRuta,
            'created_by'    => $usuario?->id,
        ]);
    }

    /**
     * La liquidación de solo las facturas de un vendedor que está por
     * liquidar (la crea si no hay). Las ya liquidadas se quedan como están.
     */
    private static function liquidacionDelVendedor(Manifiesto $manifiesto, int $vendedorId, ?User $usuario): Carga
    {
        $vendedor = User::withTrashed()->find($vendedorId);

        if ($vendedor === null) {
            throw new ReglaNegocioException('No se encontró el vendedor.');
        }

        return Carga::query()
            ->where('manifiesto_id', $manifiesto->id)
            ->where('vendedor_id', $vendedorId)
            ->where('estado', EstadoCarga::EnRuta->value)
            ->first() ?? Carga::query()->create([
                'bodega_id'     => $manifiesto->bodega_id,
                'manifiesto_id' => $manifiesto->id,
                'vendedor_id'   => $vendedorId,
                'fecha'         => today()->toDateString(),
                'estado'        => EstadoCarga::EnRuta,
                'created_by'    => $usuario?->id,
            ]);
    }

    /**
     * Sube a la liquidación las facturas que le tocan (facturasPara). Las que
     * iban en otra sin liquidar pasan a esta: de una carga de antes, o de la
     * general a la de un vendedor. La carga de antes, o la general que nadie
     * empezó, que se queda sin nada se borra (la general se vuelve a abrir
     * sola al imprimir).
     */
    private static function subirFacturas(Carga $carga): void
    {
        /** @var list<int> $ids */
        $ids = array_map(intval(...), self::facturasPara($carga)->orderBy('facturas.id')->pluck('facturas.id')->all());

        $deOtras = CargaFactura::query()
            ->whereIn('factura_id', $ids)
            ->where('carga_id', '!=', $carga->id)
            ->where('estado', EntregaFactura::EnRuta->value)
            ->with('carga')
            ->get();

        foreach ($deOtras as $renglon) {
            $otra = $renglon->carga;
            $renglon->delete();

            $seBorra = $otra->manifiesto_id === null || (! $otra->esDeUnVendedor() && ! $otra->empezada());

            if ($seBorra && $otra->enRuta() && ! $otra->renglones()->exists() && ! $otra->cambios()->exists() && ! $otra->devoluciones()->exists()) {
                $otra->delete();

                continue;
            }

            self::conTotal($otra);
        }

        $ya = array_map(intval(...), $carga->renglones()->pluck('factura_id')->all());

        foreach (array_diff($ids, $ya) as $id) {
            $carga->renglones()->create(['factura_id' => $id, 'estado' => EntregaFactura::EnRuta]);
        }
    }

    /**
     * Las que le tocan a una liquidación del manifiesto (facturasDe): a la de
     * un vendedor, solo las suyas que no estén en otra de vendedor; a la
     * general, las que no estén en una de vendedor.
     *
     * @return Builder<Factura>
     */
    private static function facturasPara(Carga $carga): Builder
    {
        $manifiesto = (int) $carga->manifiesto_id;

        return self::sinLiquidacionAparte(self::facturasDe($manifiesto), $manifiesto, $carga->id)
            ->when($carga->vendedor_id !== null, fn (Builder $q): Builder => $q->whereHas('pedido', fn (Builder $p): Builder => $p->where('vendedor_id', $carga->vendedor_id)));
    }

    /**
     * Sin las que van (o fueron) en una liquidación de vendedor del
     * manifiesto, salvo la de $menos, ni las que van (o fueron) en una
     * salida (Salidas: esas se liquidan en la salida).
     *
     * @param Builder<Factura> $query
     *
     * @return Builder<Factura>
     */
    private static function sinLiquidacionAparte(Builder $query, int $manifiestoId, ?int $menos = null): Builder
    {
        return $query->whereNotIn('facturas.id', CargaFactura::query()
            ->join('cargas', 'cargas.id', '=', 'carga_factura.carga_id')
            ->where(fn (Builder $q): Builder => $q
                ->whereNotNull('cargas.salida')
                ->orWhere(fn (Builder $deVendedor): Builder => $deVendedor
                    ->where('cargas.manifiesto_id', $manifiestoId)
                    ->whereNotNull('cargas.vendedor_id')
                    ->when($menos !== null, fn (Builder $otra): Builder => $otra->where('cargas.id', '!=', $menos))))
            ->select('carga_factura.factura_id'));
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

    /**
     * La general cierra el manifiesto: antes se terminan las de vendedor que
     * están por liquidar (sus facturas no van en la general) y las salidas en
     * ruta que llevan facturas suyas (2026-12-19), para que el manifiesto no
     * quede cerrado con facturas afuera.
     */
    private static function exigirSinAparte(Manifiesto $manifiesto): void
    {
        $salida = Carga::query()
            ->whereNotNull('salida')
            ->where('estado', EstadoCarga::EnRuta->value)
            ->whereHas('renglones', fn (Builder $q): Builder => $q
                ->where('carga_factura.estado', EntregaFactura::EnRuta->value)
                ->whereHas('factura', fn (Builder $f): Builder => $f->where('manifiesto_id', $manifiesto->id)->where('estado', EstadoFactura::Vigente)))
            ->with('bodega:id,codigo')
            ->orderBy('id')
            ->first();

        if ($salida instanceof Carga) {
            throw new ReglaNegocioException("Unas facturas del manifiesto {$manifiesto->codigo} van en la salida {$salida->nombre()}: liquide esa salida antes de liquidar el manifiesto.");
        }

        $aparte = Carga::query()
            ->where('manifiesto_id', $manifiesto->id)
            ->whereNotNull('vendedor_id')
            ->where('estado', EstadoCarga::EnRuta->value)
            ->whereHas('renglones')
            ->with('vendedor')
            ->first();

        if ($aparte instanceof Carga) {
            throw new ReglaNegocioException("Las facturas de {$aparte->nombreDelVendedor()} del manifiesto {$manifiesto->codigo} se están liquidando aparte: termine esa liquidación antes de liquidar el manifiesto.");
        }
    }

    private static function exigirImpresos(Manifiesto $manifiesto, ?int $vendedorId = null): void
    {
        $faltan = self::sinImprimir($manifiesto, $vendedorId);

        if ($faltan > 0) {
            throw new ReglaNegocioException(($faltan === 1 ? 'Falta 1 pedido' : "Faltan {$faltan} pedidos")
                .($vendedorId === null ? '' : ' de ese vendedor')
                ." del manifiesto {$manifiesto->codigo} por validar o imprimir: termínelos (o anúlelos) antes de liquidar.");
        }
    }
}
