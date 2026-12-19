<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Domain\Cargas\LiquidacionDelManifiesto;
use App\Enums\EstadoCarga;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Enums\EstadoReposicion;
use App\Models\Bodega;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\Reposicion;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Las pestañas de Pedidos por manifiesto: un cuadro por manifiesto (los
 * pedidos de un día de una bodega, MAN-COP-00012; cada bodega imprime en su
 * impresora), del día más reciente al más viejo, solo con lo que el usuario
 * ve.
 *
 *  - pendientes() y porImprimir() (Validado): los pedidos en ese estado.
 *  - impresas(): las facturas del manifiesto; cuenta también las que se
 *    anularon después, porque sus números ya se usaron. Las de ventas en
 *    bodega que el cliente se llevó no cuentan: no van en camión. Impreso
 *    ($liquidadas = false): los manifiestos sin liquidar con facturas por
 *    liquidar (o con órdenes de cambio que van con ellos). Liquidado
 *    (true): los liquidados (o con facturas ya entregadas en una carga de
 *    antes).
 *  - idsPorImprimir() e idsPendientes(): los pedidos de un cuadro, para
 *    imprimirlos o validarlos de un solo; idsImpresos(), para reimprimir
 *    sus facturas.
 *
 * Con un FiltroDeCuadros (bodega, rutas o vendedores) los cuadros cuentan solo
 * lo que pasa.
 */
final class DiasDeFacturacion
{
    /**
     * Los validados (por imprimir).
     *
     * @return array{dias: list<DiaDeFacturacion>, hayMas: bool}
     */
    public static function porImprimir(User $usuario, int $limite, ?FiltroDeCuadros $filtro = null): array
    {
        return self::pedidosPorManifiesto($usuario, $limite, EstadoPedido::PorImprimir, $filtro ?? new FiltroDeCuadros);
    }

    /**
     * Los pendientes de validar.
     *
     * @return array{dias: list<DiaDeFacturacion>, hayMas: bool}
     */
    public static function pendientes(User $usuario, int $limite, ?FiltroDeCuadros $filtro = null): array
    {
        return self::pedidosPorManifiesto($usuario, $limite, EstadoPedido::Pendiente, $filtro ?? new FiltroDeCuadros);
    }

    /**
     * @return array{dias: list<DiaDeFacturacion>, hayMas: bool}
     */
    private static function pedidosPorManifiesto(User $usuario, int $limite, EstadoPedido $estado, FiltroDeCuadros $filtro): array
    {
        $grupos = $filtro->pedidos(Pedido::query()->visiblePara($usuario))
            ->where('pedidos.estado', $estado)
            ->whereNotNull('pedidos.manifiesto_id')
            ->toBase()
            ->selectRaw('pedidos.manifiesto_id, COUNT(*) AS cuantas, COALESCE(SUM(pedidos.total), 0) AS total, COUNT(DISTINCT pedidos.vendedor_id) AS vendedores, SUM(CASE WHEN pedidos.impresiones > 0 THEN 1 ELSE 0 END) AS reimpresiones')
            ->groupBy('pedidos.manifiesto_id');

        $filas = self::conManifiesto(DB::query()->fromSub($grupos, 'g'), 'g')
            ->limit($limite + 1)
            ->get();

        $bodegas = self::bodegas($filas);
        $dias = [];

        foreach ($filas->take($limite) as $fila) {
            $dias[] = new DiaDeFacturacion(
                dia: CarbonImmutable::parse((string) $fila->dia),
                bodegaId: (int) $fila->bodega_id,
                bodega: $bodegas[(int) $fila->bodega_id] ?? '',
                cuantas: (int) $fila->cuantas,
                total: round((float) $fila->total, 2),
                vendedores: (int) $fila->vendedores,
                reimpresiones: (int) $fila->reimpresiones,
                manifiestoId: (int) $fila->manifiesto_id,
                manifiesto: (string) $fila->codigo,
            );
        }

        return ['dias' => $dias, 'hayMas' => $filas->count() > $limite];
    }

    /**
     * Impreso ($liquidadas = false) o Liquidado (true).
     *
     * @return array{dias: list<DiaDeFacturacion>, hayMas: bool}
     */
    public static function impresas(User $usuario, int $limite, bool $liquidadas = false, ?FiltroDeCuadros $filtro = null): array
    {
        $vigente = EstadoFactura::Vigente->value;
        $filtro ??= new FiltroDeCuadros;
        $filtrado = $filtro->rutas !== [] || $filtro->vendedores !== [];

        // Las de ventas en bodega que el cliente se llevó no van en camión: no cuentan.
        $facturas = $filtro->facturas(Factura::query()->visiblesPara($usuario))
            ->whereNotNull('facturas.manifiesto_id')
            ->whereDoesntHave('pedido', fn (Builder $pedido): Builder => $pedido->where('se_lo_lleva', true))
            ->toBase()
            ->leftJoinSub(LiquidacionDelManifiesto::porLiquidar()->select('facturas.id AS id'), 'por_liquidar', 'por_liquidar.id', '=', 'facturas.id')
            ->selectRaw(
                'facturas.manifiesto_id, '
                .'SUM(CASE WHEN facturas.estado = ? THEN 1 ELSE 0 END) AS cuantas, '
                .'COALESCE(SUM(CASE WHEN facturas.estado = ? THEN facturas.total ELSE 0 END), 0) AS total, '
                .'SUM(CASE WHEN facturas.estado = ? THEN 0 ELSE 1 END) AS anuladas, '
                .'COALESCE(SUM(GREATEST(facturas.impresiones - 1, 0)), 0) AS copias, '
                .'MIN(facturas.numero) AS desde, MAX(facturas.numero) AS hasta, '
                .'SUM(CASE WHEN facturas.estado = ? AND facturas.reemplaza_a_id IS NOT NULL THEN 1 ELSE 0 END) AS sustituciones, '
                .'SUM(CASE WHEN por_liquidar.id IS NULL THEN 0 ELSE 1 END) AS por_liquidar',
                [$vigente, $vigente, $vigente, $vigente],
            )
            ->groupBy('facturas.manifiesto_id');

        // Las órdenes de cambio que van con cada manifiesto (todavía sin entregar).
        $cambios = Reposicion::query()
            ->toBase()
            ->whereNotNull('manifiesto_id')
            ->whereIn('estado', [EstadoReposicion::PorEntregar->value, EstadoReposicion::EnRuta->value])
            ->selectRaw('manifiesto_id, COUNT(*) AS cambios')
            ->groupBy('manifiesto_id');

        // Los pedidos que faltan de validar o de imprimir (al liquidar pasan al que sigue). Con un
        // solo vendedor escogido se liquidan aparte sus facturas: cuentan solo los suyos (así no se liquida).
        $vendedor = $liquidadas ? null : $filtro->vendedorParaLiquidar();
        $sinImprimir = Pedido::query()
            ->toBase()
            ->whereNotNull('manifiesto_id')
            ->when($vendedor !== null, fn (QueryBuilder $q): QueryBuilder => $q->where('vendedor_id', $vendedor))
            ->whereIn('estado', [EstadoPedido::Pendiente->value, EstadoPedido::PorImprimir->value])
            ->selectRaw('manifiesto_id, COUNT(*) AS sin_imprimir')
            ->groupBy('manifiesto_id');

        $consulta = Manifiesto::query()
            ->visiblesPara($usuario)
            ->when($filtro->bodega !== null, fn (Builder $q): Builder => $q->where('manifiestos.bodega_id', $filtro->bodega))
            ->toBase()
            ->leftJoinSub($facturas, 'f', 'f.manifiesto_id', '=', 'manifiestos.id')
            ->leftJoinSub($cambios, 'o', 'o.manifiesto_id', '=', 'manifiestos.id')
            ->leftJoinSub($sinImprimir, 'p', 'p.manifiesto_id', '=', 'manifiestos.id')
            // La liquidación general; con un solo vendedor escogido, la suya que está por liquidar.
            ->leftJoin('cargas', fn (JoinClause $j): JoinClause => $vendedor === null
                ? $j->on('cargas.manifiesto_id', '=', 'manifiestos.id')->whereNull('cargas.vendedor_id')
                : $j->on('cargas.manifiesto_id', '=', 'manifiestos.id')->where('cargas.vendedor_id', '=', $vendedor)->where('cargas.estado', '=', EstadoCarga::EnRuta->value))
            ->select([
                'manifiestos.id AS manifiesto_id', 'manifiestos.codigo', 'manifiestos.fecha AS dia', 'manifiestos.bodega_id', 'manifiestos.liquidado_at',
                'f.cuantas', 'f.total', 'f.anuladas', 'f.copias', 'f.desde', 'f.hasta', 'f.sustituciones', 'f.por_liquidar',
                'o.cambios', 'p.sin_imprimir', 'cargas.id AS carga_id', 'cargas.estado AS carga_estado', 'cargas.diferencia', 'cargas.empezada_at',
            ]);

        if ($liquidadas) {
            $consulta->where(fn (QueryBuilder $q): QueryBuilder => $q
                ->whereNotNull('manifiestos.liquidado_at')
                ->orWhereRaw('COALESCE(f.cuantas, 0) > COALESCE(f.por_liquidar, 0)'))
                ->when($filtrado, fn (QueryBuilder $q): QueryBuilder => $q->where('f.cuantas', '>', 0));
        } else {
            $consulta->whereNull('manifiestos.liquidado_at')
                ->where(fn (QueryBuilder $q): QueryBuilder => $q
                    ->where('f.por_liquidar', '>', 0)
                    ->when(! $filtrado, fn (QueryBuilder $o): QueryBuilder => $o->orWhere('o.cambios', '>', 0)));
        }

        $filas = $consulta
            ->orderByDesc('manifiestos.fecha')
            ->orderBy('manifiestos.bodega_id')
            ->orderByDesc('manifiestos.id')
            ->limit($limite + 1)
            ->get();

        $bodegas = self::bodegas($filas);
        $dias = [];

        foreach ($filas->take($limite) as $fila) {
            $dias[] = new DiaDeFacturacion(
                dia: CarbonImmutable::parse((string) $fila->dia),
                bodegaId: (int) $fila->bodega_id,
                bodega: $bodegas[(int) $fila->bodega_id] ?? '',
                cuantas: (int) $fila->cuantas,
                total: round((float) $fila->total, 2),
                anuladas: (int) $fila->anuladas,
                copias: (int) $fila->copias,
                desde: $fila->desde === null ? null : (string) $fila->desde,
                hasta: $fila->hasta === null ? null : (string) $fila->hasta,
                sustituciones: (int) $fila->sustituciones,
                porLiquidar: (int) $fila->por_liquidar,
                manifiestoId: (int) $fila->manifiesto_id,
                manifiesto: (string) $fila->codigo,
                sinImprimir: (int) $fila->sin_imprimir,
                cambios: (int) $fila->cambios,
                cargaId: $fila->carga_id === null ? null : (int) $fila->carga_id,
                // Abierta sola al imprimir no cuenta: alguien tiene que haberla empezado.
                liquidando: $fila->carga_id !== null && $fila->empezada_at !== null && $fila->liquidado_at === null,
                liquidado: $fila->liquidado_at !== null,
                diferencia: $fila->liquidado_at === null || $fila->diferencia === null ? null : (float) $fila->diferencia,
            );
        }

        return ['dias' => $dias, 'hayMas' => $filas->count() > $limite];
    }

    /**
     * Los pedidos validados (por imprimir) de un manifiesto, en el orden en
     * que se emiten (el número va de menor a mayor por id).
     *
     * @return list<int>
     */
    public static function idsPorImprimir(User $usuario, int $manifiestoId, ?FiltroDeCuadros $filtro = null): array
    {
        return self::ids($usuario, $manifiestoId, EstadoPedido::PorImprimir, $filtro ?? new FiltroDeCuadros);
    }

    /**
     * Los pendientes de un manifiesto, para validarlos de un solo
     * (ValidarVarios los toma del más viejo al más nuevo).
     *
     * @return list<int>
     */
    public static function idsPendientes(User $usuario, int $manifiestoId, ?FiltroDeCuadros $filtro = null): array
    {
        return self::ids($usuario, $manifiestoId, EstadoPedido::Pendiente, $filtro ?? new FiltroDeCuadros);
    }

    /**
     * Los impresos de un manifiesto, para reimprimir sus facturas
     * (ReimprimirAction). Como en el cuadro, sin las ventas en bodega que el
     * cliente se llevó.
     *
     * @return list<int>
     */
    public static function idsImpresos(User $usuario, int $manifiestoId, ?FiltroDeCuadros $filtro = null): array
    {
        return array_values(array_map(
            intval(...),
            ($filtro ?? new FiltroDeCuadros)->pedidos(Pedido::query()->visiblePara($usuario))
                ->where('pedidos.estado', EstadoPedido::Impreso)
                ->where('pedidos.se_lo_lleva', false)
                ->where('pedidos.manifiesto_id', $manifiestoId)
                ->orderBy('pedidos.id')
                ->pluck('pedidos.id')
                ->all(),
        ));
    }

    /**
     * @return list<int>
     */
    private static function ids(User $usuario, int $manifiestoId, EstadoPedido $estado, FiltroDeCuadros $filtro): array
    {
        return array_values(array_map(
            intval(...),
            $filtro->pedidos(Pedido::query()->visiblePara($usuario))
                ->where('pedidos.estado', $estado)
                ->where('pedidos.manifiesto_id', $manifiestoId)
                ->orderBy('pedidos.id')
                ->pluck('pedidos.id')
                ->all(),
        ));
    }

    /**
     * Con el día, el código y la bodega de cada manifiesto, del día más
     * reciente al más viejo.
     */
    private static function conManifiesto(QueryBuilder $query, string $alias): QueryBuilder
    {
        return $query
            ->join('manifiestos', 'manifiestos.id', '=', $alias.'.manifiesto_id')
            ->select([$alias.'.*', 'manifiestos.codigo', 'manifiestos.fecha AS dia', 'manifiestos.bodega_id'])
            ->orderByDesc('manifiestos.fecha')
            ->orderBy('manifiestos.bodega_id')
            ->orderByDesc('manifiestos.id');
    }

    /**
     * @param Collection<int, stdClass> $filas
     *
     * @return array<int, string>
     */
    private static function bodegas(Collection $filas): array
    {
        /** @var array<int, string> $nombres */
        $nombres = Bodega::query()
            ->whereKey($filas->pluck('bodega_id')->unique()->all())
            ->pluck('nombre', 'id')
            ->all();

        return $nombres;
    }
}
