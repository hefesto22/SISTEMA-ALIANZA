<?php

declare(strict_types=1);

namespace App\Domain\Reportes;

use App\Domain\Cargas\HojaDeCarga;
use App\Domain\Pedidos\AnularNoEntregado;
use App\Enums\EntregaFactura;
use App\Enums\MotivoNoEntrega;
use App\Models\Bodega;
use App\Models\Carga;
use App\Models\CargaFactura;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Las facturas que no se entregaron en un periodo (por el día en que se
 * liquidó su manifiesto), en una bodega o en todas. Se anularon al liquidar:
 * el cliente no recibió ni la factura ni el producto (el original regresó
 * con el camión y se guarda con las copias, marcado ANULADA) y lo que
 * llevaban regresó a la bodega. Por motivo (App\Enums\MotivoNoEntrega), por
 * vendedor y una por una, con lo que salió en los camiones para compararlo.
 * Las que se anularon antes de que se pidiera el motivo (2026-12-10) van
 * "Sin motivo".
 *
 * Es parte del reporte de devoluciones y pérdidas (Ver: No entregadas, o en
 * Todo): App\Domain\Reportes\DevolucionesDelPeriodo::noEntregadas().
 *
 * @phpstan-type NoEntregada array{fecha: string, manifiesto: string, factura: string, pedido: string|null, cliente: string, municipio: string|null, vendedor: string, ruta: string|null, motivo: string, nota: string|null, total: float}
 */
final class NoEntregadasDelPeriodo
{
    /** El motivo de las que se anularon antes de que se pidiera. */
    public const SIN_MOTIVO = 'Sin motivo (antes del 10/12/2026)';

    /** @var list<NoEntregada>|null */
    private ?array $facturas = null;

    public function __construct(
        public readonly Periodo $periodo,
        public readonly ?Bodega $bodega,
    ) {}

    /**
     * Una por una, en el orden en que se liquidaron.
     *
     * @return list<NoEntregada>
     */
    public function facturas(): array
    {
        if ($this->facturas !== null) {
            return $this->facturas;
        }

        $renglones = CargaFactura::query()
            ->where('estado', EntregaFactura::Anulada->value)
            ->whereHas('carga', fn (Builder $q): Builder => $this->liquidadas($q))
            // Las que no se entregaron, no las que se anularon al corregir el pedido.
            ->where(fn (Builder $q): Builder => $q->whereNotNull('motivo_no_entrega')
                ->orWhereHas('factura', fn (Builder $f): Builder => $f->where('motivo_anulacion', 'like', AnularNoEntregado::MOTIVO.'%')))
            ->with(['carga.manifiesto', 'factura.pedido.vendedor', 'factura.pedido.ruta.bodega', 'factura.pedido.cliente.municipio'])
            ->orderBy(Carga::query()->select('liquidada_at')->whereColumn('cargas.id', 'carga_factura.carga_id'))
            ->orderBy('carga_factura.factura_id')
            ->get();

        $facturas = [];

        /** @var CargaFactura $renglon */
        foreach ($renglones as $renglon) {
            $factura = $renglon->factura;
            $pedido = $factura->pedido;
            $motivo = $renglon->motivo_no_entrega;

            $facturas[] = [
                'fecha'      => $renglon->carga->liquidada_at?->format('d/m/Y') ?? '',
                'manifiesto' => $renglon->carga->nombre(),
                'factura'    => HojaDeCarga::corto($factura->numero),
                'pedido'     => $pedido->numero,
                'cliente'    => $factura->cliente_nombre,
                'municipio'  => $pedido->cliente->municipio?->nombre,
                'vendedor'   => $pedido->vendedor->name,
                'ruta'       => $pedido->ruta?->codigo(),
                'motivo'     => $motivo === null ? self::SIN_MOTIVO : $motivo->getLabel(),
                'nota'       => $motivo !== null && $motivo->pideNota() ? $renglon->nota_no_entrega : null,
                'total'      => round($factura->total, 2),
            ];
        }

        return $this->facturas = $facturas;
    }

    /**
     * Cuántas, cuánto y, para compararlo, lo que salió en los manifiestos
     * liquidados del periodo (y qué parte no se entregó, en %).
     *
     * @return array{facturas: int, total: float, salio: float, manifiestos: int, porcentaje: float|null}
     */
    public function totales(): array
    {
        $facturas = $this->facturas();
        $total = 0.0;

        foreach ($facturas as $factura) {
            $total += $factura['total'];
        }

        $total = round($total, 2);
        $salio = $this->liquidadas(Carga::query())->sum('total_carga');
        $salio = is_numeric($salio) ? round((float) $salio, 2) : 0.0;

        return [
            'facturas'    => count($facturas),
            'total'       => $total,
            'salio'       => $salio,
            'manifiestos' => $this->liquidadas(Carga::query())->count(),
            'porcentaje'  => $salio > 0 ? round($total / $salio * 100, 1) : null,
        ];
    }

    /**
     * Por motivo, todos los de la lista: primero los que tienen, del que más
     * se perdió de vender al que menos; después los que no, en su orden.
     *
     * @return list<array{motivo: string, facturas: int, total: float}>
     */
    public function porMotivo(): array
    {
        $grupos = [];

        foreach (MotivoNoEntrega::cases() as $motivo) {
            $grupos[$motivo->getLabel()] = ['motivo' => $motivo->getLabel(), 'facturas' => 0, 'total' => 0.0];
        }

        foreach ($this->facturas() as $factura) {
            $grupos[$factura['motivo']] ??= ['motivo' => $factura['motivo'], 'facturas' => 0, 'total' => 0.0];
            $grupos[$factura['motivo']]['facturas']++;
            $grupos[$factura['motivo']]['total'] = round($grupos[$factura['motivo']]['total'] + $factura['total'], 2);
        }

        $lista = array_values($grupos);

        // usort es estable: los que quedan en cero siguen en el orden de la lista.
        usort($lista, fn (array $a, array $b): int => [$b['facturas'] > 0, $b['total']] <=> [$a['facturas'] > 0, $a['total']]);

        return $lista;
    }

    /**
     * Por vendedor (con sus rutas), del que más al que menos.
     *
     * @return list<array{vendedor: string, rutas: string, facturas: int, total: float}>
     */
    public function porVendedor(): array
    {
        $grupos = [];

        foreach ($this->facturas() as $factura) {
            $grupos[$factura['vendedor']] ??= ['vendedor' => $factura['vendedor'], 'rutas' => [], 'facturas' => 0, 'total' => 0.0];
            $grupos[$factura['vendedor']]['facturas']++;
            $grupos[$factura['vendedor']]['total'] = round($grupos[$factura['vendedor']]['total'] + $factura['total'], 2);

            if ($factura['ruta'] !== null) {
                $grupos[$factura['vendedor']]['rutas'][$factura['ruta']] = true;
            }
        }

        $lista = [];

        foreach ($grupos as $grupo) {
            $rutas = array_map('strval', array_keys($grupo['rutas']));
            sort($rutas);

            $lista[] = ['vendedor' => $grupo['vendedor'], 'rutas' => implode(', ', $rutas), 'facturas' => $grupo['facturas'], 'total' => $grupo['total']];
        }

        usort($lista, fn (array $a, array $b): int => [$b['total'], $a['vendedor']] <=> [$a['total'], $b['vendedor']]);

        return $lista;
    }

    /**
     * Lo que va en pantalla y en el PDF.
     *
     * @return array{totales: array{facturas: int, total: float, salio: float, manifiestos: int, porcentaje: float|null}, motivos: list<array{motivo: string, facturas: int, total: float}>, vendedores: list<array{vendedor: string, rutas: string, facturas: int, total: float}>, facturas: list<NoEntregada>, cuantos: int, limite: int|null}
     */
    public function datos(?int $limite = null): array
    {
        $facturas = $this->facturas();

        return [
            'totales'    => $this->totales(),
            'motivos'    => $this->porMotivo(),
            'vendedores' => $this->porVendedor(),
            'facturas'   => $limite === null ? $facturas : array_slice($facturas, 0, $limite),
            'cuantos'    => count($facturas),
            'limite'     => $limite,
        ];
    }

    /**
     * Las liquidaciones del periodo (por el día en que se liquidaron), de la
     * bodega si se escogió una.
     *
     * @template TModelo of Model
     *
     * @param Builder<TModelo> $query
     *
     * @return Builder<TModelo>
     */
    private function liquidadas(Builder $query): Builder
    {
        $query->whereNotNull('liquidada_at')
            ->whereDate('liquidada_at', '>=', $this->periodo->desde->toDateString())
            ->whereDate('liquidada_at', '<=', $this->periodo->hasta->toDateString());

        if ($this->bodega !== null) {
            $query->where('bodega_id', $this->bodega->id);
        }

        return $query;
    }
}
