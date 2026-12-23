<?php

declare(strict_types=1);

namespace App\Domain\Cargas;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\AccionBitacora;
use App\Enums\EntregaFactura;
use App\Enums\EstadoCarga;
use App\Enums\EstadoFactura;
use App\Enums\EstadoReposicion;
use App\Models\Bitacora;
use App\Models\Bodega;
use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\CargaReposicion;
use App\Models\Devolucion;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\Reposicion;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Salidas (2026-12-19, pedido del cliente: «desde Impreso, que seleccionen
 * cuáles facturas salieron, de qué manifiesto, por ruta, por vendedor o una
 * por una, y así se crea una liquidación solo de las facturas que salieron;
 * se pueden mezclar manifiestos e ir agregando durante el día»).
 *
 * Una salida es una liquidación (Carga) sin manifiesto, con su número en la
 * bodega (cargas.salida: SAL-COP-0003). Lleva las facturas impresas que se
 * escogieron, de uno o varios manifiestos, y se liquida con su propio cuadre
 * en la pantalla de siempre (Liquidacion, LiquidarCarga).
 *
 *  - crear() y cambiar(): las facturas que entran salen de la liquidación
 *    donde iban (la general de su manifiesto, que se abre sola al imprimir:
 *    LiquidacionDelManifiesto), con sus devoluciones; van con ellas las
 *    órdenes de cambio de esos clientes que van con esos manifiestos. Las
 *    que se quitan regresan a la liquidación de su manifiesto.
 *  - La general del manifiesto ya no lleva las facturas que están (o
 *    estuvieron) en una salida (LiquidacionDelManifiesto::facturasPara).
 *  - Al liquidarla, el manifiesto que ya no tiene nada que liquidar se
 *    cierra solo (cerrarManifiestos()).
 *
 * Queda en la bitácora de cada manifiesto: salió, se quitó, se abrió la
 * liquidación y se liquidó.
 *
 * @phpstan-type FilaSalida array{id: int, numero: string, cliente: string, ruta: string, vendedor: string, vendedorNombre: string, zona: string, total: float, credito: bool, manifiestoId: int, manifiesto: string, dia: string, marcada: bool}
 */
final class Salidas
{
    /**
     * Las facturas que pueden salir de la bodega: impresas y por liquidar
     * (vigentes, que van en camión y no se han entregado) que no van en otra
     * salida ni en una liquidación de vendedor que está por liquidar. Las de
     * la liquidación general de su manifiesto sí (pasan a la salida). Con
     * $menos, sin contar esa salida (para cambiarla).
     *
     * @return Builder<Factura>
     */
    public static function candidatas(int $bodegaId, ?int $menos = null): Builder
    {
        return LiquidacionDelManifiesto::porLiquidar($bodegaId)
            ->whereNotNull('facturas.manifiesto_id')
            ->whereNotIn('facturas.id', CargaFactura::query()
                ->join('cargas', 'cargas.id', '=', 'carga_factura.carga_id')
                ->where('carga_factura.estado', EntregaFactura::EnRuta->value)
                ->where('cargas.estado', EstadoCarga::EnRuta->value)
                ->where(fn (Builder $q): Builder => $q->whereNotNull('cargas.salida')->orWhereNotNull('cargas.vendedor_id'))
                ->when($menos !== null, fn (Builder $q): Builder => $q->where('cargas.id', '!=', $menos))
                ->select('carga_factura.factura_id'));
    }

    /**
     * Para escoger (Nueva salida y Cambiar facturas): las que pueden salir de
     * la bodega y, al cambiar una salida, las suyas (marcadas). Del
     * manifiesto más viejo al más nuevo, y por número.
     *
     * @return list<FilaSalida>
     */
    public static function filas(int $bodegaId, ?Carga $salida = null): array
    {
        $deLaSalida = $salida === null ? [] : self::idsDe($salida);
        $ids = array_map(intval(...), self::candidatas($bodegaId, $salida?->id)->pluck('facturas.id')->all());

        $facturas = Factura::query()
            ->whereIn('id', array_values(array_unique([...$ids, ...$deLaSalida])))
            ->with(['pedido:id,cliente_id,vendedor_id,ruta_id', 'pedido.ruta.bodega', 'pedido.vendedor:id,name,codigo', 'pedido.cliente:id,municipio_id', 'pedido.cliente.municipio:id,nombre', 'manifiesto:id,codigo,fecha'])
            ->orderBy('manifiesto_id')
            ->orderBy('numero')
            ->get();

        $filas = [];

        foreach ($facturas as $factura) {
            $manifiesto = $factura->manifiesto;
            $vendedor = $factura->pedido->vendedor;

            if ($manifiesto === null) {
                continue;
            }

            $filas[] = [
                'id'             => $factura->id,
                'numero'         => HojaDeCarga::corto($factura->numero),
                'cliente'        => $factura->cliente_nombre,
                'ruta'           => $factura->pedido->ruta?->codigo() ?? 'Sin ruta',
                'vendedor'       => filled($vendedor->codigo) ? (string) $vendedor->codigo : $vendedor->name,
                'vendedorNombre' => $vendedor->name,
                // La zona: el municipio del cliente (2026-12-23).
                'zona'         => $factura->pedido->cliente->municipio->nombre ?? 'Sin zona',
                'total'        => round($factura->total, 2),
                'credito'      => $factura->a_credito,
                'manifiestoId' => $manifiesto->id,
                'manifiesto'   => $manifiesto->codigo,
                'dia'          => self::dia($manifiesto->fecha),
                'marcada'      => in_array($factura->id, $deLaSalida, true),
            ];
        }

        return $filas;
    }

    /**
     * Las salidas de la bodega que van en ruta (todavía sin liquidar), de la
     * más nueva a la más vieja. Administración, de todas (o de la bodega
     * escogida).
     *
     * @return Collection<int, Carga>
     */
    public static function enRuta(User $usuario, ?int $bodegaId = null): Collection
    {
        return Carga::query()
            ->visiblesPara($usuario)
            ->whereNotNull('salida')
            ->where('estado', EstadoCarga::EnRuta->value)
            ->when($bodegaId !== null, fn (Builder $q): Builder => $q->where('bodega_id', $bodegaId))
            ->with('bodega')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Lo que dice la tarjeta de la salida: cuántas facturas y por cuánto, de
     * qué manifiestos, las rutas, cuántos vendedores, a crédito y órdenes de
     * cambio.
     *
     * @return array{facturas: int, total: float, credito: int, manifiestos: array<string, int>, rutas: list<string>, vendedores: int, cambios: int}
     */
    public static function resumen(Carga $salida): array
    {
        $facturas = Factura::query()
            ->whereIn('id', self::idsDe($salida))
            ->with(['pedido:id,vendedor_id,ruta_id', 'pedido.ruta.bodega', 'manifiesto:id,codigo'])
            ->orderBy('manifiesto_id')
            ->get();

        $manifiestos = [];
        $rutas = [];

        foreach ($facturas as $factura) {
            $codigo = $factura->manifiesto->codigo ?? '';
            $manifiestos[$codigo] = ($manifiestos[$codigo] ?? 0) + 1;
            $ruta = $factura->pedido->ruta?->codigo();

            if ($ruta !== null && ! in_array($ruta, $rutas, true)) {
                $rutas[] = $ruta;
            }
        }

        sort($rutas);

        return [
            'facturas'    => $facturas->count(),
            'total'       => round((float) $facturas->sum('total'), 2),
            'credito'     => $facturas->where('a_credito', true)->count(),
            'manifiestos' => $manifiestos,
            'rutas'       => $rutas,
            'vendedores'  => $facturas->map(fn (Factura $factura): int => $factura->pedido->vendedor_id)->unique()->count(),
            'cambios'     => $salida->cambios()->where('estado', EntregaFactura::EnRuta->value)->count(),
        ];
    }

    /**
     * Nueva salida: con las facturas que se escogieron (todas de la bodega y
     * de las que pueden salir). Su número es el que sigue en la bodega.
     *
     * @param array<mixed> $facturas ids
     */
    public function crear(User $usuario, int $bodegaId, array $facturas): Carga
    {
        self::exigirBodega($usuario, $bodegaId);
        $ids = self::ids($facturas);

        if ($ids === []) {
            throw new ReglaNegocioException('Marque al menos una factura que sale.');
        }

        return DB::transaction(function () use ($usuario, $bodegaId, $ids): Carga {
            // Una a la vez por bodega: así no se repite el número.
            Bodega::query()->lockForUpdate()->findOrFail($bodegaId);
            $validas = self::validas($bodegaId, $ids);
            $numero = (int) Carga::query()->where('bodega_id', $bodegaId)->max('salida') + 1;

            $salida = Carga::query()->create([
                'bodega_id'  => $bodegaId,
                'salida'     => $numero,
                'fecha'      => today()->toDateString(),
                'estado'     => EstadoCarga::EnRuta,
                'created_by' => $usuario->id,
            ]);

            self::meter($salida, $validas, $usuario);

            return $salida;
        });
    }

    /**
     * «Cambiar facturas» de una salida en ruta: quedan las que se marcaron.
     * Las nuevas entran como al crearla; las que se desmarcan no salieron:
     * regresan a la liquidación de su manifiesto. No se quita una que ya
     * tiene una devolución en la salida. Si no le queda nada (ni órdenes de
     * cambio, devoluciones o pagos), la salida se borra.
     *
     * @param array<mixed> $facturas ids
     *
     * @return array{entran: int, salen: int, borrada: bool}
     */
    public function cambiar(Carga $salida, User $usuario, array $facturas): array
    {
        $ids = self::ids($facturas);

        return DB::transaction(function () use ($salida, $usuario, $ids): array {
            $salida = Carga::query()->lockForUpdate()->findOrFail($salida->id);

            if (! $salida->esSalida() || ! $salida->enRuta()) {
                throw new ReglaNegocioException("{$salida->nombre()} ya se liquidó: ya no se cambia.");
            }

            self::exigirBodega($usuario, $salida->bodega_id);

            $tenia = self::idsDe($salida);
            $entran = self::validas($salida->bodega_id, array_values(array_diff($ids, $tenia)), $salida->id);
            $salen = array_values(array_diff($tenia, $ids));

            if ($salen !== []) {
                self::sacar($salida, $salen, $usuario);
            }

            if ($entran !== []) {
                self::meter($salida, $entran, $usuario);
            }

            $vacia = ! $salida->renglones()->exists() && ! $salida->cambios()->exists() && ! $salida->devoluciones()->exists() && ! $salida->pagos()->exists();

            if ($vacia) {
                $salida->delete();
            } else {
                LiquidacionDelManifiesto::conTotal($salida);
            }

            return ['entran' => count($entran), 'salen' => count($salen), 'borrada' => $vacia];
        });
    }

    /**
     * Al abrir la pantalla de liquidar una salida
     * (LiquidacionDelManifiesto::sincronizar): las devoluciones de sus
     * facturas que se registraron sin liquidación entran al cuadre y, la
     * primera vez, queda empezada (en la bitácora de sus manifiestos).
     */
    public static function sincronizar(Carga $salida, ?User $usuario = null): void
    {
        DB::transaction(function () use ($salida, $usuario): void {
            Devolucion::query()
                ->whereNull('carga_id')
                ->whereIn('factura_id', CargaFactura::query()->where('carga_id', $salida->id)->select('factura_id'))
                ->update(['carga_id' => $salida->id]);

            LiquidacionDelManifiesto::conTotal($salida);

            if ($salida->empezada()) {
                return;
            }

            $salida->forceFill(['empezada_at' => now()])->save();

            foreach (self::manifiestosDe($salida) as $manifiestoId => $cuantas) {
                Bitacora::anotar($manifiestoId, AccionBitacora::AbrioLiquidacion, $salida->nombre().' · '.self::facturas($cuantas).' de este manifiesto', $usuario);
            }
        });
    }

    /**
     * De qué manifiestos son sus facturas y cuántas de cada uno
     * ([manifiesto_id => cuántas], del más viejo al más nuevo).
     *
     * @return array<int, int>
     */
    public static function manifiestosDe(Carga $salida): array
    {
        $filas = Factura::query()
            ->whereIn('id', CargaFactura::query()->where('carga_id', $salida->id)->select('factura_id'))
            ->whereNotNull('manifiesto_id')
            ->toBase()
            ->selectRaw('manifiesto_id, COUNT(*) AS cuantas')
            ->groupBy('manifiesto_id')
            ->orderBy('manifiesto_id')
            ->get();

        $manifiestos = [];

        foreach ($filas as $fila) {
            $manifiestos[(int) $fila->manifiesto_id] = (int) $fila->cuantas;
        }

        return $manifiestos;
    }

    /**
     * Al liquidar una salida (LiquidarCarga): el manifiesto que ya no tiene
     * nada que liquidar (todas sus facturas se liquidaron, en esta u otras
     * salidas), ni pedidos por validar o imprimir, ni órdenes de cambio por
     * entregar, ni una liquidación de vendedor por liquidar, se cierra solo.
     * Su liquidación general, si quedó vacía, se borra.
     *
     * @return list<string> los que se cerraron ("MAN-COP-00012")
     */
    public static function cerrarManifiestos(Carga $salida, User $usuario): array
    {
        $cerrados = [];

        foreach (array_keys(self::manifiestosDe($salida)) as $id) {
            $manifiesto = Manifiesto::query()->lockForUpdate()->find($id);

            if ($manifiesto === null || $manifiesto->estaLiquidado()) {
                continue;
            }

            $falta = LiquidacionDelManifiesto::porLiquidar()->where('facturas.manifiesto_id', $id)->exists()
                || LiquidacionDelManifiesto::sinImprimir($manifiesto) > 0
                || Reposicion::query()->where('manifiesto_id', $id)->whereIn('estado', [EstadoReposicion::PorEntregar->value, EstadoReposicion::EnRuta->value])->exists()
                || Carga::query()->where('manifiesto_id', $id)->whereNotNull('vendedor_id')->where('estado', EstadoCarga::EnRuta->value)->exists();

            if ($falta) {
                continue;
            }

            $general = Carga::query()->where('manifiesto_id', $id)->whereNull('vendedor_id')->where('estado', EstadoCarga::EnRuta->value)->first();

            if ($general !== null) {
                $conAlgo = $general->renglones()->whereHas('factura', fn (Builder $q): Builder => $q->where('estado', EstadoFactura::Vigente))->exists()
                    || $general->cambios()->exists()
                    || $general->devoluciones()->exists()
                    || $general->pagos()->exists();

                if ($conAlgo) {
                    continue;
                }

                $general->renglones()->delete();
                $general->delete();
            }

            $manifiesto->forceFill(['liquidado_at' => now()])->save();
            Bitacora::anotar($id, AccionBitacora::Liquido, 'Todas sus facturas se liquidaron en salidas: queda cerrado', $usuario);
            $cerrados[] = $manifiesto->codigo;
        }

        return $cerrados;
    }

    /**
     * Las facturas vigentes que van en la salida (en ruta).
     *
     * @return list<int>
     */
    public static function idsDe(Carga $salida): array
    {
        return array_values(array_map(intval(...), CargaFactura::query()
            ->join('facturas', 'facturas.id', '=', 'carga_factura.factura_id')
            ->where('carga_factura.carga_id', $salida->id)
            ->where('carga_factura.estado', EntregaFactura::EnRuta->value)
            ->where('facturas.estado', EstadoFactura::Vigente->value)
            ->orderBy('facturas.id')
            ->pluck('carga_factura.factura_id')
            ->all()));
    }

    /**
     * Mete facturas a la salida: salen de la liquidación donde iban (la
     * general de su manifiesto; la que se queda sin nada y nadie empezó se
     * borra), sus devoluciones pasan a la salida y van con ella las órdenes
     * de cambio de esos clientes que van con esos manifiestos (menos las que
     * ya van en otra salida). Queda en la bitácora de cada manifiesto.
     *
     * @param list<int> $ids
     */
    private static function meter(Carga $salida, array $ids, User $usuario): void
    {
        /** @var array<int, Carga> $otras */
        $otras = [];

        $renglones = CargaFactura::query()
            ->whereIn('factura_id', $ids)
            ->where('carga_id', '!=', $salida->id)
            ->where('estado', EntregaFactura::EnRuta->value)
            ->with('carga')
            ->get();

        foreach ($renglones as $renglon) {
            $otras[$renglon->carga_id] = $renglon->carga;
            $renglon->delete();
        }

        foreach ($ids as $id) {
            CargaFactura::query()->firstOrCreate(['carga_id' => $salida->id, 'factura_id' => $id], ['estado' => EntregaFactura::EnRuta]);
        }

        // Sus devoluciones (las que no iban en una liquidación ya liquidada) se descuentan en la salida.
        Devolucion::query()
            ->whereIn('factura_id', $ids)
            ->where(fn (Builder $q): Builder => $q
                ->whereNull('carga_id')
                ->orWhereIn('carga_id', Carga::query()->where('estado', EstadoCarga::EnRuta->value)->where('id', '!=', $salida->id)->select('id')))
            ->update(['carga_id' => $salida->id]);

        $facturas = Factura::query()->whereIn('id', $ids)->with('pedido:id,cliente_id')->get(['id', 'pedido_id', 'manifiesto_id']);

        // Las órdenes de cambio de esos clientes que van con esos manifiestos.
        $ordenes = Reposicion::query()
            ->whereIn('manifiesto_id', $facturas->pluck('manifiesto_id')->filter()->unique()->values()->all())
            ->whereIn('cliente_id', $facturas->map(fn (Factura $factura): int => $factura->pedido->cliente_id)->unique()->values()->all())
            ->whereIn('estado', [EstadoReposicion::PorEntregar->value, EstadoReposicion::EnRuta->value])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($ordenes as $orden) {
            $enOtra = CargaReposicion::query()
                ->where('reposicion_id', $orden->id)
                ->where('carga_id', '!=', $salida->id)
                ->where('estado', EntregaFactura::EnRuta->value)
                ->with('carga')
                ->get();

            if ($enOtra->contains(fn (CargaReposicion $renglon): bool => $renglon->carga->esSalida() || $renglon->carga->esDeUnVendedor())) {
                continue;
            }

            foreach ($enOtra as $renglon) {
                $otras[$renglon->carga_id] = $renglon->carga;
                $renglon->delete();
            }

            CargaReposicion::query()->updateOrCreate(
                ['carga_id' => $salida->id, 'reposicion_id' => $orden->id],
                ['estado' => EntregaFactura::EnRuta],
            );
            $orden->forceFill(['estado' => EstadoReposicion::EnRuta])->save();
        }

        foreach ($otras as $otra) {
            $vacia = ! $otra->renglones()->exists() && ! $otra->cambios()->exists() && ! $otra->devoluciones()->exists();

            if ($otra->enRuta() && $vacia && ! $otra->esSalida() && ($otra->manifiesto_id === null || ! $otra->empezada())) {
                $otra->delete();

                continue;
            }

            LiquidacionDelManifiesto::conTotal($otra);
        }

        foreach ($facturas->countBy('manifiesto_id') as $manifiestoId => $cuantas) {
            Bitacora::anotar((int) $manifiestoId, AccionBitacora::Salio, $salida->nombre().' · '.self::facturas((int) $cuantas), $usuario);
        }

        LiquidacionDelManifiesto::conTotal($salida);
    }

    /**
     * Las que se desmarcan no salieron: regresan a la liquidación de su
     * manifiesto (se abre sola si no estaba). No se quita una que ya tiene
     * una devolución en la salida. Las órdenes de cambio de un cliente que ya
     * no lleva factura en la salida regresan a su manifiesto.
     *
     * @param list<int> $ids
     */
    private static function sacar(Carga $salida, array $ids, User $usuario): void
    {
        $conDevolucion = Devolucion::query()->where('carga_id', $salida->id)->whereIn('factura_id', $ids)->with('factura:id,numero')->first();

        if ($conDevolucion !== null) {
            throw new ReglaNegocioException('La factura '.HojaDeCarga::corto((string) $conDevolucion->factura?->numero).' ya tiene una devolución en '.$salida->nombre().': no se puede quitar.');
        }

        $facturas = Factura::query()->whereIn('id', $ids)->get(['id', 'manifiesto_id']);
        CargaFactura::query()->where('carga_id', $salida->id)->whereIn('factura_id', $ids)->delete();

        $clientes = Factura::query()
            ->whereIn('id', self::idsDe($salida))
            ->with('pedido:id,cliente_id')
            ->get(['id', 'pedido_id'])
            ->map(fn (Factura $factura): int => $factura->pedido->cliente_id)
            ->unique()
            ->values()
            ->all();

        $cambios = $salida->cambios()->where('estado', EntregaFactura::EnRuta->value)->with('reposicion')->get();

        foreach ($cambios as $cambio) {
            if (in_array($cambio->reposicion->cliente_id, $clientes, true)) {
                continue;
            }

            $cambio->reposicion->forceFill(['estado' => EstadoReposicion::PorEntregar])->save();
            $cambio->delete();
        }

        $liquidaciones = app(LiquidacionDelManifiesto::class);

        foreach ($facturas->countBy('manifiesto_id') as $manifiestoId => $cuantas) {
            if ((int) $manifiestoId === 0) {
                continue;
            }

            $liquidaciones->abrirAlImprimir((int) $manifiestoId, $usuario);
            Bitacora::anotar((int) $manifiestoId, AccionBitacora::QuitoDeSalida, $salida->nombre().' · '.self::facturas((int) $cuantas).' · no salieron: siguen por liquidar', $usuario);
        }
    }

    /**
     * Las escogidas, si todas pueden salir de la bodega (si no, ninguna).
     *
     * @param list<int> $ids
     *
     * @return list<int>
     */
    private static function validas(int $bodegaId, array $ids, ?int $menos = null): array
    {
        if ($ids === []) {
            return [];
        }

        $validas = array_values(array_map(intval(...), self::candidatas($bodegaId, $menos)->whereIn('facturas.id', $ids)->orderBy('facturas.id')->pluck('facturas.id')->all()));
        $faltan = count($ids) - count($validas);

        if ($faltan > 0) {
            throw new ReglaNegocioException(($faltan === 1 ? '1 factura ya no puede salir' : "{$faltan} facturas ya no pueden salir").' (ya va en otra salida, ya se liquidó o se anuló): cierre la ventana y vuelva a escoger.');
        }

        return $validas;
    }

    private static function exigirBodega(User $usuario, int $bodegaId): void
    {
        if (! $usuario->veTodasLasBodegas() && $usuario->bodega_id !== $bodegaId) {
            throw new ReglaNegocioException('Esa bodega no es la suya.');
        }
    }

    /**
     * @param array<mixed> $facturas
     *
     * @return list<int>
     */
    private static function ids(array $facturas): array
    {
        $ids = array_map(fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $facturas);

        return array_values(array_unique(array_filter($ids, fn (int $id): bool => $id > 0)));
    }

    private static function facturas(int $cuantas): string
    {
        return $cuantas === 1 ? '1 factura' : "{$cuantas} facturas";
    }

    /**
     * "Hoy · 19/12/2026", "Ayer · 18/12/2026" o "Jueves · 17/12/2026".
     */
    private static function dia(CarbonInterface $fecha): string
    {
        $nombre = match (true) {
            $fecha->isToday()     => 'Hoy',
            $fecha->isYesterday() => 'Ayer',
            default               => mb_ucfirst($fecha->translatedFormat('l')),
        };

        return $nombre.' · '.$fecha->format('d/m/Y');
    }
}
