<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Domain\Cargas\FacturasParaCargar;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Models\Bodega;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Las pestañas Pendiente, Por imprimir e Impresos de Pedidos, por día: un
 * cuadro por día y bodega (cada bodega imprime en su impresora), del más
 * reciente al más viejo, solo con lo que el usuario ve.
 *
 *  - porImprimir() y pendientes(): por la fecha del pedido.
 *  - impresas(): por la fecha de emisión de la factura (la que va impresa);
 *    cuenta también las que se anularon después, porque sus números ya se
 *    usaron ese día. La que sustituye a una anulada cuenta el día en que se
 *    imprimió (lleva esa fecha y el número que seguía), aunque la anulada
 *    sea de un día antes. Cada cuadro es el manifiesto de ese día y esa
 *    bodega (con su código). Dice cuántas quedan sin cargar en un camión y,
 *    para las pestañas Impreso y Cargado, solo trae los días que tienen
 *    facturas sin cargar ($cargadas = false) o ya cargadas (true). Las de
 *    ventas en bodega que el cliente se llevó no cuentan: no pasan por el
 *    camión.
 *  - idsPorImprimir() e idsPendientes(): los pedidos de un cuadro, para
 *    imprimirlos o validarlos de un solo.
 *
 * Con un FiltroDeCuadros (bodega, ruta, vendedor o conductor) los cuadros
 * cuentan solo lo que pasa.
 */
final class DiasDeFacturacion
{
    /**
     * @return array{dias: list<DiaDeFacturacion>, hayMas: bool}
     */
    public static function porImprimir(User $usuario, int $limite, ?FiltroDeCuadros $filtro = null): array
    {
        return self::pedidosPorDia($usuario, $limite, EstadoPedido::PorImprimir, $filtro ?? new FiltroDeCuadros);
    }

    /**
     * Los pendientes de validar, por la fecha del pedido.
     *
     * @return array{dias: list<DiaDeFacturacion>, hayMas: bool}
     */
    public static function pendientes(User $usuario, int $limite, ?FiltroDeCuadros $filtro = null): array
    {
        return self::pedidosPorDia($usuario, $limite, EstadoPedido::Pendiente, $filtro ?? new FiltroDeCuadros);
    }

    /**
     * @return array{dias: list<DiaDeFacturacion>, hayMas: bool}
     */
    private static function pedidosPorDia(User $usuario, int $limite, EstadoPedido $estado, FiltroDeCuadros $filtro): array
    {
        $filas = $filtro->pedidos(Pedido::query()->visiblePara($usuario))
            ->where('pedidos.estado', $estado)
            ->toBase()
            ->selectRaw('DATE(pedidos.fecha) AS dia, pedidos.bodega_id, COUNT(*) AS cuantas, COALESCE(SUM(pedidos.total), 0) AS total, COUNT(DISTINCT pedidos.vendedor_id) AS vendedores, SUM(CASE WHEN pedidos.impresiones > 0 THEN 1 ELSE 0 END) AS reimpresiones')
            ->groupByRaw('DATE(pedidos.fecha), pedidos.bodega_id')
            ->orderByDesc('dia')
            ->orderBy('pedidos.bodega_id')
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
            );
        }

        return ['dias' => $dias, 'hayMas' => $filas->count() > $limite];
    }

    /**
     * @return array{dias: list<DiaDeFacturacion>, hayMas: bool}
     */
    public static function impresas(User $usuario, int $limite, ?bool $cargadas = null, ?FiltroDeCuadros $filtro = null): array
    {
        $vigente = EstadoFactura::Vigente->value;
        $filtro ??= new FiltroDeCuadros;

        // Las que quedan para cargar se juntan una sola vez (no dependen de cada fila).
        // Las de ventas en bodega que el cliente se llevó no pasan por el camión: no cuentan.
        $dias = $filtro->facturas(Factura::query()->visiblesPara($usuario))
            ->whereDoesntHave('pedido', fn (Builder $pedido): Builder => $pedido->where('se_lo_lleva', true))
            ->toBase()
            ->leftJoinSub(FacturasParaCargar::paraCargar()->select('facturas.id AS id'), 'por_cargar', 'por_cargar.id', '=', 'facturas.id')
            ->selectRaw(
                'DATE(facturas.fecha_emision) AS dia, facturas.bodega_id, '
                .'SUM(CASE WHEN facturas.estado = ? THEN 1 ELSE 0 END) AS cuantas, '
                .'COALESCE(SUM(CASE WHEN facturas.estado = ? THEN facturas.total ELSE 0 END), 0) AS total, '
                .'SUM(CASE WHEN facturas.estado = ? THEN 0 ELSE 1 END) AS anuladas, '
                .'COALESCE(SUM(GREATEST(facturas.impresiones - 1, 0)), 0) AS copias, '
                .'MIN(facturas.numero) AS desde, MAX(facturas.numero) AS hasta, '
                .'SUM(CASE WHEN facturas.estado = ? AND facturas.reemplaza_a_id IS NOT NULL THEN 1 ELSE 0 END) AS sustituciones, '
                .'SUM(CASE WHEN por_cargar.id IS NULL THEN 0 ELSE 1 END) AS sin_cargar, '
                .'MAX(facturas.manifiesto_id) AS manifiesto_id',
                [$vigente, $vigente, $vigente, $vigente],
            )
            ->groupByRaw('DATE(facturas.fecha_emision), facturas.bodega_id');

        $filas = DB::query()
            ->fromSub($dias, 'd')
            ->when($cargadas === false, fn (QueryBuilder $q): QueryBuilder => $q->where('d.sin_cargar', '>', 0))
            ->when($cargadas === true, fn (QueryBuilder $q): QueryBuilder => $q->whereColumn('d.cuantas', '>', 'd.sin_cargar'))
            ->orderByDesc('d.dia')
            ->orderBy('d.bodega_id')
            ->limit($limite + 1)
            ->get();

        $bodegas = self::bodegas($filas);
        /** @var array<int, string> $manifiestos */
        $manifiestos = Manifiesto::query()->whereKey($filas->pluck('manifiesto_id')->filter()->all())->pluck('codigo', 'id')->all();
        $dias = [];

        foreach ($filas->take($limite) as $fila) {
            $manifiesto = $fila->manifiesto_id === null ? null : (int) $fila->manifiesto_id;
            $dias[] = new DiaDeFacturacion(
                dia: CarbonImmutable::parse((string) $fila->dia),
                bodegaId: (int) $fila->bodega_id,
                bodega: $bodegas[(int) $fila->bodega_id] ?? '',
                cuantas: (int) $fila->cuantas,
                total: round((float) $fila->total, 2),
                manifiestoId: $manifiesto,
                manifiesto: $manifiesto === null ? null : ($manifiestos[$manifiesto] ?? null),
                anuladas: (int) $fila->anuladas,
                copias: (int) $fila->copias,
                desde: (string) $fila->desde,
                hasta: (string) $fila->hasta,
                sustituciones: (int) $fila->sustituciones,
                sinCargar: (int) $fila->sin_cargar,
            );
        }

        return ['dias' => $dias, 'hayMas' => $filas->count() > $limite];
    }

    /**
     * Los pedidos Por imprimir de un día y una bodega, en el orden en que se
     * emiten (el número va de menor a mayor por id).
     *
     * @return list<int>
     */
    public static function idsPorImprimir(User $usuario, string $dia, int $bodegaId, ?FiltroDeCuadros $filtro = null): array
    {
        return self::ids($usuario, $dia, $bodegaId, EstadoPedido::PorImprimir, $filtro ?? new FiltroDeCuadros);
    }

    /**
     * Los pendientes de un día y una bodega, para validarlos de un solo
     * (ValidarVarios los toma del más viejo al más nuevo).
     *
     * @return list<int>
     */
    public static function idsPendientes(User $usuario, string $dia, int $bodegaId, ?FiltroDeCuadros $filtro = null): array
    {
        return self::ids($usuario, $dia, $bodegaId, EstadoPedido::Pendiente, $filtro ?? new FiltroDeCuadros);
    }

    /**
     * @return list<int>
     */
    private static function ids(User $usuario, string $dia, int $bodegaId, EstadoPedido $estado, FiltroDeCuadros $filtro): array
    {
        return array_values(array_map(
            intval(...),
            $filtro->pedidos(Pedido::query()->visiblePara($usuario))
                ->where('pedidos.estado', $estado)
                ->whereDate('pedidos.fecha', $dia)
                ->where('pedidos.bodega_id', $bodegaId)
                ->orderBy('pedidos.id')
                ->pluck('pedidos.id')
                ->all(),
        ));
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
