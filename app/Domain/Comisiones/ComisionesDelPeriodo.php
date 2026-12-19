<?php

declare(strict_types=1);

namespace App\Domain\Comisiones;

use App\Enums\EstadoFactura;
use App\Enums\Rol;
use App\Enums\TipoDevolucion;
use App\Models\ComisionFactura;
use App\Models\ComisionGrupo;
use App\Models\ComisionLiquidacion;
use App\Models\ComisionMeta;
use App\Models\ComisionPeriodo;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Las comisiones de un periodo: por vendedor y por grupo, la venta neta
 * facturada (sin ISV, ya con descuentos), el escalón que alcanzó y lo que
 * gana. De todos los vendedores, los de una bodega o uno solo.
 *
 * Es venta lo FACTURADO: las facturas vigentes con fecha del periodo. Un
 * pedido corregido después de impreso anula su factura y saca otra: cuenta
 * la nueva, en su fecha. Las ventas en bodega (mayoreo, Pedido::en_bodega)
 * y las bonificaciones extra (Pedido::bonificacion_extra, en L 0.00) no
 * cuentan. Lo que bodega mandó de menos no se factura, así que baja la
 * venta; lo que mandó de MÁS de lo que el vendedor pidió (cantidad
 * despachada > pedida, o un producto que bodega agregó) se le cobra al
 * cliente pero no cuenta para la comisión: de esa línea cuenta solo la
 * parte de lo pedido.
 *
 * Abierto, se calcula al momento ("así va"). Cerrado (ComisionPeriodo), se
 * lee lo que se pagó y ya no cambia. Al cerrar el siguiente entran también:
 *  - las facturas con fecha de un periodo ya cerrado que se emitieron
 *    después de cerrarlo (rezagadas), y
 *  - descontadas, las facturas que ya se pagaron y después se anularon.
 * Así nada se paga dos veces ni se queda sin pagar.
 *
 * Las devoluciones con crédito (se le devolvió el dinero al cliente; un
 * cambio no baja la venta) se descuentan, sin ISV, en el grupo de cada
 * producto: las de las facturas del periodo, si se registran antes de
 * cerrarlo (por eso se paga del 1 al 5 del mes siguiente), y las de
 * facturas ya pagadas, en el siguiente cierre.
 *
 * La meta y los escalones son del MES. En la segunda quincena se suma lo de
 * la primera (anteriorDelMes): el escalón sale de lo vendido en el mes y se
 * paga lo que gana en el mes menos el adelanto de la primera quincena.
 */
final class ComisionesDelPeriodo
{
    /** La quincena anterior del mes ya se cerró: se suma lo que se pagó. */
    public const ANTERIOR_CERRADA = 'cerrada';

    /** Todavía no se cierra: se suma así como va y hay que cerrarla antes que esta. */
    public const ANTERIOR_POR_CERRAR = 'por cerrar';

    /** No se cerró y es de antes del primer cierre: no cuenta para el mes ni se paga. */
    public const ANTERIOR_FUERA = 'fuera';

    private bool $buscoCierre = false;

    private ?ComisionPeriodo $cierre = null;

    /** @var array{ventas: list<array{factura_id: int, vendedor_id: int, grupo_id: int|null, neta: float, rezagada: bool}>, anuladas: list<array{factura_id: int, vendedor_id: int, grupo_id: int|null, activo: bool, neta: float}>, devoluciones: list<array{devolucion_id: int, factura_id: int, vendedor_id: int, grupo_id: int|null, neta: float}>}|null */
    private ?array $detalle = null;

    /** @var list<ResumenVendedor>|null */
    private ?array $vendedores = null;

    /** @var array<int, array<int, array{base: float, pagado: float}>>|null [vendedor][grupo] */
    private ?array $antes = null;

    private bool $buscoAnterior = false;

    /** @var array{periodo: PeriodoComision, estado: string}|null */
    private ?array $anterior = null;

    public function __construct(
        public readonly PeriodoComision $periodo,
        public readonly ?int $bodegaId = null,
        public readonly ?int $vendedorId = null,
    ) {}

    /**
     * Si ya se cerró (pagó), el cierre.
     */
    public function cierre(): ?ComisionPeriodo
    {
        if (! $this->buscoCierre) {
            $this->cierre = ComisionPeriodo::de($this->periodo);
            $this->buscoCierre = true;
        }

        return $this->cierre;
    }

    /**
     * Cada vendedor con una fila por grupo activo (aunque no haya vendido:
     * así ve sus metas). Cerrado: lo que se le pagó.
     *
     * @return list<ResumenVendedor>
     */
    public function vendedores(): array
    {
        if ($this->vendedores !== null) {
            return $this->vendedores;
        }

        $cierre = $this->cierre();

        return $this->vendedores = $cierre === null ? $this->calcular() : $this->leer($cierre);
    }

    /**
     * @return array{venta: float, base: float, comision: float, facturas: int, vendedores: int}
     */
    public function totales(): array
    {
        $vendedores = $this->vendedores();

        return [
            'venta'      => round(array_sum(array_map(fn (ResumenVendedor $v): float => $v->ventaTotal, $vendedores)), 2),
            'base'       => round(array_sum(array_map(fn (ResumenVendedor $v): float => $v->ventaEnGrupos(), $vendedores)), 2),
            'comision'   => round(array_sum(array_map(fn (ResumenVendedor $v): float => $v->comision(), $vendedores)), 2),
            'facturas'   => array_sum(array_map(fn (ResumenVendedor $v): int => $v->facturas, $vendedores)),
            'vendedores' => count(array_filter($vendedores, fn (ResumenVendedor $v): bool => $v->ventaTotal != 0.0 || $v->comision() > 0)),
        ];
    }

    /**
     * Lo que ya se les adelantó en el mes (la primera quincena), de todos.
     */
    public function adelantos(): float
    {
        $total = 0.0;

        foreach ($this->vendedores() as $vendedor) {
            foreach ($vendedor->filas as $fila) {
                $total += $fila->pagadoAntes;
            }
        }

        return round($total, 2);
    }

    /**
     * La quincena anterior del mismo mes y cómo cuenta para la meta del mes
     * (ANTERIOR_CERRADA, ANTERIOR_POR_CERRAR o ANTERIOR_FUERA). Null si este
     * periodo empieza el día 1 (primera quincena o mes completo).
     *
     * @return array{periodo: PeriodoComision, estado: string}|null
     */
    public function anteriorDelMes(): ?array
    {
        if ($this->buscoAnterior) {
            return $this->anterior;
        }

        $this->buscoAnterior = true;

        if ($this->periodo->desde->day === 1) {
            return $this->anterior = null;
        }

        $inicio = $this->periodo->desde->startOfMonth();
        $estado = match (true) {
            ComisionPeriodo::query()->whereDate('desde', '>=', $inicio->toDateString())->whereDate('hasta', '<', $this->periodo->desde->toDateString())->exists() => self::ANTERIOR_CERRADA,
            // Ya se venían cerrando comisiones: esa quincena se tiene que cerrar (y pagar) antes que esta.
            ComisionPeriodo::query()->whereDate('hasta', '<', $inicio->toDateString())->exists() => self::ANTERIOR_POR_CERRAR,
            default                                                                              => self::ANTERIOR_FUERA,
        };

        return $this->anterior = [
            'periodo' => new PeriodoComision($inicio, $this->periodo->desde->subDay(), $this->periodo->frecuencia),
            'estado'  => $estado,
        ];
    }

    /**
     * Desde qué día cuenta la venta del mes (para "a este ritmo"): el 1, o
     * el inicio de este periodo si la quincena anterior no cuenta.
     */
    public function cuentaDesde(): CarbonImmutable
    {
        $anterior = $this->anteriorDelMes();

        return $anterior === null || $anterior['estado'] === self::ANTERIOR_FUERA ? $this->periodo->desde : $anterior['periodo']->desde;
    }

    /**
     * Facturas de periodos ya cerrados que entran en este (se emitieron después del cierre).
     */
    public function rezagadas(): int
    {
        $cierre = $this->cierre();

        if ($cierre !== null) {
            return (int) $this->conAlcance(
                DB::table('comision_facturas as cf')
                    ->join('facturas as fa', 'fa.id', '=', 'cf.factura_id')
                    ->where('cf.comision_periodo_id', $cierre->id)
                    ->where('cf.tipo', ComisionFactura::VENTA)
                    ->where('fa.fecha_emision', '<', $this->periodo->inicio()),
                'cf.vendedor_id',
            )->distinct()->count('cf.factura_id');
        }

        return count(array_unique(array_column(array_filter($this->detalle()['ventas'], fn (array $f): bool => $f['rezagada']), 'factura_id')));
    }

    /**
     * Facturas que ya se habían pagado y se anularon: se descuentan en este.
     */
    public function anuladas(): int
    {
        $cierre = $this->cierre();

        if ($cierre !== null) {
            return (int) $this->conAlcance(
                DB::table('comision_facturas as cf')
                    ->where('cf.comision_periodo_id', $cierre->id)
                    ->where('cf.tipo', ComisionFactura::ANULADA),
                'cf.vendedor_id',
            )->distinct()->count('cf.factura_id');
        }

        return count(array_unique(array_column($this->detalle()['anuladas'], 'factura_id')));
    }

    /**
     * Devoluciones con crédito que se descuentan en este periodo.
     */
    public function devoluciones(): int
    {
        $cierre = $this->cierre();

        if ($cierre !== null) {
            return (int) $this->conAlcance(
                DB::table('comision_facturas as cf')
                    ->where('cf.comision_periodo_id', $cierre->id)
                    ->where('cf.tipo', ComisionFactura::DEVOLUCION),
                'cf.vendedor_id',
            )->distinct()->count('cf.devolucion_id');
        }

        return count(array_unique(array_column($this->detalle()['devoluciones'], 'devolucion_id')));
    }

    /**
     * Lo que entraría al cerrar, factura por factura y por grupo (sin
     * grupo = no paga comisión). Solo para un periodo abierto.
     *
     * @return array{ventas: list<array{factura_id: int, vendedor_id: int, grupo_id: int|null, neta: float, rezagada: bool}>, anuladas: list<array{factura_id: int, vendedor_id: int, grupo_id: int|null, activo: bool, neta: float}>, devoluciones: list<array{devolucion_id: int, factura_id: int, vendedor_id: int, grupo_id: int|null, neta: float}>}
     */
    public function detalle(): array
    {
        if ($this->detalle !== null) {
            return $this->detalle;
        }

        [$alcance, $valores] = $this->alcanceSql('p.vendedor_id');

        /** @var list<stdClass> $ventas */
        $ventas = DB::select(<<<SQL
            SELECT fa.id AS factura_id, p.vendedor_id, CASE WHEN g.activo THEN g.id END AS grupo_id,
                fa.fecha_emision < ? AS rezagada,
                ROUND(SUM(CASE
                    WHEN i.cantidad_despachada > i.cantidad THEN (i.subtotal - i.descuento) * i.cantidad / i.cantidad_despachada
                    ELSE i.subtotal - i.descuento
                END), 2) AS neta
            FROM facturas fa
            JOIN pedidos p ON p.id = fa.pedido_id
            JOIN pedido_items i ON i.pedido_id = fa.pedido_id
            LEFT JOIN comision_grupo_productos gp ON gp.producto_id = i.producto_id AND gp.bodega_id = fa.bodega_id
            LEFT JOIN comision_grupos g ON g.id = gp.comision_grupo_id
            WHERE fa.estado = ?
                AND NOT p.en_bodega
                AND NOT p.bonificacion_extra
                AND fa.fecha_emision < ?
                AND (
                    fa.fecha_emision >= ?
                    OR EXISTS (SELECT 1 FROM comision_periodos cp WHERE cp.desde < ? AND fa.fecha_emision >= cp.desde AND fa.fecha_emision < cp.hasta + 1)
                )
                AND NOT EXISTS (SELECT 1 FROM comision_facturas cf WHERE cf.factura_id = fa.id AND cf.tipo = ?){$alcance}
            GROUP BY 1, 2, 3, 4
            ORDER BY 1
            SQL, [
            $this->periodo->inicio(),
            EstadoFactura::Vigente->value,
            $this->periodo->finExclusivo(),
            $this->periodo->inicio(),
            $this->periodo->desde->toDateString(),
            ComisionFactura::VENTA,
            ...$valores,
        ]);

        [$alcance, $valores] = $this->alcanceSql('cf.vendedor_id');

        // Con lo que ya se le descontó por devoluciones, para no restarlo dos veces.
        /** @var list<stdClass> $anuladas */
        $anuladas = DB::select(<<<SQL
            SELECT cf.factura_id, cf.vendedor_id, cf.comision_grupo_id AS grupo_id, COALESCE(g.activo, FALSE) AS activo, cf.neta
            FROM comision_facturas cf
            JOIN comision_periodos cp ON cp.id = cf.comision_periodo_id
            JOIN facturas fa ON fa.id = cf.factura_id
            LEFT JOIN comision_grupos g ON g.id = cf.comision_grupo_id
            WHERE cf.tipo IN (?, ?) AND fa.estado = ? AND fa.anulada_at < ? AND cp.desde < ?
                AND NOT EXISTS (SELECT 1 FROM comision_facturas x WHERE x.factura_id = cf.factura_id AND x.tipo = ?){$alcance}
            ORDER BY cf.factura_id, cf.id
            SQL, [
            ComisionFactura::VENTA,
            ComisionFactura::DEVOLUCION,
            EstadoFactura::Anulada->value,
            $this->periodo->finExclusivo(),
            $this->periodo->desde->toDateString(),
            ComisionFactura::ANULADA,
            ...$valores,
        ]);

        [$alcance, $valores] = $this->alcanceSql('p.vendedor_id');

        // Devoluciones con crédito que no se han descontado: de facturas vigentes que no son de venta en
        // bodega. Entran las de facturas de este periodo (abajo) y las de facturas pagadas en un cierre
        // anterior, registradas antes de que termine este.
        /** @var list<stdClass> $devoluciones */
        $devoluciones = DB::select(<<<SQL
            SELECT d.id AS devolucion_id, d.factura_id, p.vendedor_id, CASE WHEN g.activo THEN g.id END AS grupo_id,
                (d.created_at < ? AND EXISTS (
                    SELECT 1 FROM comision_facturas v JOIN comision_periodos vp ON vp.id = v.comision_periodo_id
                    WHERE v.factura_id = d.factura_id AND v.tipo = ? AND vp.desde < ?
                )) AS pagada,
                ROUND(SUM(di.subtotal), 2) AS neta
            FROM devoluciones d
            JOIN devolucion_items di ON di.devolucion_id = d.id
            JOIN pedidos p ON p.id = d.pedido_id
            JOIN facturas fa ON fa.id = d.factura_id
            LEFT JOIN comision_grupo_productos gp ON gp.producto_id = di.producto_id AND gp.bodega_id = fa.bodega_id
            LEFT JOIN comision_grupos g ON g.id = gp.comision_grupo_id
            WHERE d.tipo = ? AND fa.estado = ? AND NOT p.en_bodega AND NOT p.bonificacion_extra
                AND NOT EXISTS (SELECT 1 FROM comision_facturas x WHERE x.devolucion_id = d.id){$alcance}
            GROUP BY 1, 2, 3, 4, 5
            ORDER BY 1
            SQL, [
            $this->periodo->finExclusivo(),
            ComisionFactura::VENTA,
            $this->periodo->desde->toDateString(),
            TipoDevolucion::Credito->value,
            EstadoFactura::Vigente->value,
            ...$valores,
        ]);

        $deEste = array_fill_keys(array_map(fn (stdClass $f): int => self::entero($f->factura_id), $ventas), true);

        return $this->detalle = [
            'ventas' => array_map(fn (stdClass $f): array => [
                'factura_id'  => self::entero($f->factura_id),
                'vendedor_id' => self::entero($f->vendedor_id),
                'grupo_id'    => $f->grupo_id === null ? null : self::entero($f->grupo_id),
                'neta'        => self::numero($f->neta),
                'rezagada'    => (bool) $f->rezagada,
            ], $ventas),
            'anuladas' => array_map(fn (stdClass $f): array => [
                'factura_id'  => self::entero($f->factura_id),
                'vendedor_id' => self::entero($f->vendedor_id),
                'grupo_id'    => $f->grupo_id === null ? null : self::entero($f->grupo_id),
                'activo'      => (bool) $f->activo,
                'neta'        => self::numero($f->neta),
            ], $anuladas),
            'devoluciones' => array_values(array_map(fn (stdClass $f): array => [
                'devolucion_id' => self::entero($f->devolucion_id),
                'factura_id'    => self::entero($f->factura_id),
                'vendedor_id'   => self::entero($f->vendedor_id),
                'grupo_id'      => $f->grupo_id === null ? null : self::entero($f->grupo_id),
                'neta'          => self::numero($f->neta),
            ], array_filter($devoluciones, fn (stdClass $f): bool => (bool) $f->pagada || isset($deEste[self::entero($f->factura_id)])))),
        ];
    }

    /**
     * Periodo abierto: con las facturas y las escalas de hoy.
     *
     * @return list<ResumenVendedor>
     */
    private function calcular(): array
    {
        $detalle = $this->detalle();

        /** @var array<int, array<int, array{venta?: float, anulado?: float, devuelto?: float, facturas?: array<int, true>}>> $porGrupo [vendedor][grupo] */
        $porGrupo = [];
        /** @var array<int, float> $total */
        $total = [];
        /** @var array<int, array<int, true>> $facturas */
        $facturas = [];

        foreach ($detalle['ventas'] as $f) {
            $total[$f['vendedor_id']] = ($total[$f['vendedor_id']] ?? 0.0) + $f['neta'];
            $facturas[$f['vendedor_id']][$f['factura_id']] = true;

            if ($f['grupo_id'] !== null) {
                $porGrupo[$f['vendedor_id']][$f['grupo_id']]['venta'] = ($porGrupo[$f['vendedor_id']][$f['grupo_id']]['venta'] ?? 0.0) + $f['neta'];
                $porGrupo[$f['vendedor_id']][$f['grupo_id']]['facturas'][$f['factura_id']] = true;
            }
        }

        foreach ($detalle['anuladas'] as $f) {
            $total[$f['vendedor_id']] = ($total[$f['vendedor_id']] ?? 0.0) - $f['neta'];

            if ($f['grupo_id'] !== null && $f['activo']) {
                $porGrupo[$f['vendedor_id']][$f['grupo_id']]['anulado'] = ($porGrupo[$f['vendedor_id']][$f['grupo_id']]['anulado'] ?? 0.0) + $f['neta'];
            }
        }

        foreach ($detalle['devoluciones'] as $f) {
            $total[$f['vendedor_id']] = ($total[$f['vendedor_id']] ?? 0.0) - $f['neta'];

            if ($f['grupo_id'] !== null) {
                $porGrupo[$f['vendedor_id']][$f['grupo_id']]['devuelto'] = ($porGrupo[$f['vendedor_id']][$f['grupo_id']]['devuelto'] ?? 0.0) + $f['neta'];
            }
        }

        $antes = $this->antes();
        $grupos = ComisionGrupo::query()->activos()->with('escalasBodega')->orderBy('nombre')->get();
        $usuarios = $this->usuarios(array_values(array_unique([...array_keys($total), ...array_keys($antes)])));
        /** @var array<int, array<int, ComisionMeta>> $metas [vendedor][grupo] */
        $metas = [];

        foreach (ComisionMeta::query()->whereIn('vendedor_id', array_keys($usuarios))->get() as $meta) {
            $metas[$meta->vendedor_id][$meta->comision_grupo_id] = $meta;
        }

        $resumenes = [];

        foreach ($usuarios as $id => $usuario) {
            $filas = [];

            foreach ($grupos as $grupo) {
                $meta = $metas[$id][$grupo->id] ?? null;
                $propia = $meta !== null && ! $meta->escala()->vacia();
                // Sin meta propia: la escala de su bodega, si la puso; si no, la del grupo.
                $deBodega = ! $propia && $usuario->bodega_id !== null && $grupo->escalasBodega->contains('bodega_id', $usuario->bodega_id);
                $datos = $porGrupo[$id][$grupo->id] ?? [];
                $delMes = $antes[$id][$grupo->id] ?? null;

                $filas[] = FilaComision::calcular(
                    grupoId: $grupo->id,
                    grupo: $grupo->nombre,
                    venta: $datos['venta'] ?? 0.0,
                    anulado: $datos['anulado'] ?? 0.0,
                    facturas: count($datos['facturas'] ?? []),
                    escala: $meta !== null && $propia ? $meta->escala() : $grupo->escalaEn($usuario->bodega_id),
                    propia: $propia,
                    baseAntes: $delMes['base'] ?? 0.0,
                    pagadoAntes: $delMes['pagado'] ?? 0.0,
                    deBodega: $deBodega,
                    devuelto: $datos['devuelto'] ?? 0.0,
                );
            }

            $resumenes[] = new ResumenVendedor(
                id: $id,
                nombre: $usuario->name,
                codigo: $usuario->codigo,
                bodega: $usuario->bodega?->nombre,
                filas: $filas,
                ventaTotal: round($total[$id] ?? 0.0, 2),
                facturas: count($facturas[$id] ?? []),
            );
        }

        return $resumenes;
    }

    /**
     * Lo que ya llevaba el mes cada vendedor en cada grupo, de la quincena
     * anterior: lo que se pagó si se cerró, o así como va si falta cerrarla.
     *
     * @return array<int, array<int, array{base: float, pagado: float}>> [vendedor][grupo]
     */
    private function antes(): array
    {
        if ($this->antes !== null) {
            return $this->antes;
        }

        $anterior = $this->anteriorDelMes();
        $antes = [];

        if ($anterior === null || $anterior['estado'] === self::ANTERIOR_FUERA) {
            return $this->antes = [];
        }

        if ($anterior['estado'] === self::ANTERIOR_CERRADA) {
            /** @var list<stdClass> $filas */
            $filas = $this->conAlcance(
                DB::table('comision_liquidaciones as cl')
                    ->join('comision_periodos as cp', 'cp.id', '=', 'cl.comision_periodo_id')
                    ->where('cp.desde', '>=', $anterior['periodo']->desde->toDateString())
                    ->where('cp.hasta', '<', $this->periodo->desde->toDateString()),
                'cl.vendedor_id',
            )
                ->groupBy('cl.vendedor_id', 'cl.comision_grupo_id')
                ->selectRaw('cl.vendedor_id, cl.comision_grupo_id, SUM(cl.base) AS base, SUM(cl.comision) AS pagado')
                ->get()
                ->all();

            foreach ($filas as $f) {
                $antes[self::entero($f->vendedor_id)][self::entero($f->comision_grupo_id)] = ['base' => self::numero($f->base), 'pagado' => self::numero($f->pagado)];
            }

            return $this->antes = $antes;
        }

        foreach ((new self($anterior['periodo'], $this->bodegaId, $this->vendedorId))->vendedores() as $vendedor) {
            foreach ($vendedor->filas as $fila) {
                if ($fila->base != 0.0 || $fila->comision != 0.0) {
                    $antes[$vendedor->id][$fila->grupoId] = ['base' => $fila->base, 'pagado' => $fila->comision];
                }
            }
        }

        return $this->antes = $antes;
    }

    /**
     * Periodo cerrado: lo que se pagó.
     *
     * @return list<ResumenVendedor>
     */
    private function leer(ComisionPeriodo $cierre): array
    {
        $liquidaciones = $this->conAlcanceEloquent(ComisionLiquidacion::query()->where('comision_periodo_id', $cierre->id))
            ->orderBy('grupo')
            ->get()
            ->groupBy('vendedor_id');

        /** @var list<stdClass> $totales */
        $totales = $this->conAlcance(
            DB::table('comision_facturas as cf')->where('cf.comision_periodo_id', $cierre->id),
            'cf.vendedor_id',
        )
            ->groupBy('cf.vendedor_id')
            ->selectRaw('cf.vendedor_id, SUM(cf.neta) AS venta, COUNT(DISTINCT CASE WHEN cf.tipo = ? THEN cf.factura_id END) AS facturas', [ComisionFactura::VENTA])
            ->get()
            ->all();

        $venta = [];
        $facturas = [];

        foreach ($totales as $t) {
            $venta[self::entero($t->vendedor_id)] = self::numero($t->venta);
            $facturas[self::entero($t->vendedor_id)] = self::entero($t->facturas);
        }

        $ids = array_values(array_unique([...array_map('intval', $liquidaciones->keys()->all()), ...array_keys($venta)]));
        $usuarios = User::query()->with('bodega')->whereIn('id', $ids)->get()->keyBy('id');
        $resumenes = [];

        foreach (self::ordenar($usuarios->all()) as $id => $usuario) {
            $filas = array_values(($liquidaciones->get($id) ?? collect())->map(fn (ComisionLiquidacion $l): FilaComision => new FilaComision(
                grupoId: $l->comision_grupo_id,
                grupo: $l->grupo,
                venta: $l->venta,
                anulado: $l->anulado,
                facturas: $l->facturas,
                escala: $l->escala(),
                propia: $l->escala_propia,
                base: $l->base,
                porcentaje: $l->porcentaje,
                comision: $l->comision,
                meta: $l->meta,
                baseAntes: $l->base_antes,
                pagadoAntes: $l->pagado_antes,
                deBodega: $l->escala_bodega,
                devuelto: $l->devuelto,
            ))->all());

            $resumenes[] = new ResumenVendedor(
                id: $id,
                nombre: $usuario->name,
                codigo: $usuario->codigo,
                bodega: $usuario->bodega?->nombre,
                filas: $filas,
                ventaTotal: round($venta[$id] ?? 0.0, 2),
                facturas: $facturas[$id] ?? 0,
            );
        }

        return $resumenes;
    }

    /**
     * Los vendedores activos del alcance (aunque no hayan vendido) y los que
     * vendieron, en orden de código y nombre.
     *
     * @param list<int> $conVenta
     *
     * @return array<int, User>
     */
    private function usuarios(array $conVenta): array
    {
        $query = User::query()->with('bodega');

        if ($this->vendedorId !== null) {
            $query->whereKey($this->vendedorId);
        } else {
            $query->where(function (Builder $q) use ($conVenta): void {
                $q->whereIn('users.id', $conVenta)
                    ->orWhere(fn (Builder $activos): Builder => $activos
                        ->where('users.is_active', true)
                        ->whereIn('users.id', DB::table('model_has_roles as mr')
                            ->join('roles as r', 'r.id', '=', 'mr.role_id')
                            ->where('r.name', Rol::Vendedor->value)
                            ->where('mr.model_type', (new User)->getMorphClass())
                            ->select('mr.model_id')));
            });

            if ($this->bodegaId !== null) {
                $query->where('users.bodega_id', $this->bodegaId);
            }
        }

        return self::ordenar($query->get()->keyBy('id')->all());
    }

    /**
     * @param array<int|string, User> $usuarios
     *
     * @return array<int, User>
     */
    private static function ordenar(array $usuarios): array
    {
        uasort($usuarios, fn (User $a, User $b): int => [blank($a->codigo), (string) $a->codigo, $a->name] <=> [blank($b->codigo), (string) $b->codigo, $b->name]);

        $ordenados = [];

        foreach ($usuarios as $usuario) {
            $ordenados[$usuario->id] = $usuario;
        }

        return $ordenados;
    }

    /**
     * " AND p.vendedor_id IN (…)" según la bodega o el vendedor escogido.
     *
     * @return array{0: string, 1: list<int>}
     */
    private function alcanceSql(string $columna): array
    {
        if ($this->vendedorId !== null) {
            return [" AND {$columna} = ?", [$this->vendedorId]];
        }

        if ($this->bodegaId !== null) {
            return [" AND {$columna} IN (SELECT u.id FROM users u WHERE u.bodega_id = ?)", [$this->bodegaId]];
        }

        return ['', []];
    }

    private function conAlcance(QueryBuilder $query, string $columna): QueryBuilder
    {
        if ($this->vendedorId !== null) {
            $query->where($columna, $this->vendedorId);
        } elseif ($this->bodegaId !== null) {
            $query->whereIn($columna, DB::table('users')->where('bodega_id', $this->bodegaId)->select('id'));
        }

        return $query;
    }

    /**
     * @param Builder<ComisionLiquidacion> $query
     *
     * @return Builder<ComisionLiquidacion>
     */
    private function conAlcanceEloquent(Builder $query): Builder
    {
        $this->conAlcance($query->getQuery(), 'vendedor_id');

        return $query;
    }

    private static function numero(mixed $valor): float
    {
        return is_numeric($valor) ? (float) $valor : 0.0;
    }

    private static function entero(mixed $valor): int
    {
        return is_numeric($valor) ? (int) $valor : 0;
    }
}
