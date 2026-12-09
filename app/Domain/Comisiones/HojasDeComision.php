<?php

declare(strict_types=1);

namespace App\Domain\Comisiones;

use App\Models\ComisionFactura;
use App\Models\Devolucion;
use App\Models\Factura;

/**
 * Las hojas de comisiones para pagarle a cada vendedor (PDF): lo de su
 * tarjeta en Comisiones (por grupo) más las facturas que entran, las
 * devoluciones con crédito que se le descuentan y las facturas ya pagadas
 * que se anularon, cada una con lo de cada grupo.
 *
 * Abierto, lo que entraría al cerrar (ComisionesDelPeriodo::detalle());
 * cerrado, lo que se guardó al cerrarlo (comision_facturas).
 * La hoja: resources/views/reportes/partes/comisiones.blade.php.
 */
final class HojasDeComision
{
    /**
     * Una hoja por vendedor con algo que pagarle o descontarle; con
     * $vendedorId, solo la suya (aunque esté en cero).
     *
     * @return list<HojaDeComision>
     */
    public static function de(ComisionesDelPeriodo $calculo, ?int $vendedorId = null): array
    {
        $vendedores = array_values(array_filter(
            $calculo->vendedores(),
            fn (ResumenVendedor $v): bool => $vendedorId === null || $v->id === $vendedorId,
        ));

        if ($vendedores === []) {
            return [];
        }

        $movimientos = self::movimientos($calculo, array_map(fn (ResumenVendedor $v): int => $v->id, $vendedores));
        $facturas = Factura::query()
            ->whereIn('id', array_values(array_unique(array_column($movimientos, 'factura_id'))))
            ->get(['id', 'numero', 'fecha_emision', 'cliente_nombre'])
            ->keyBy('id');
        $devoluciones = Devolucion::query()
            ->whereIn('id', array_values(array_unique(array_filter(array_column($movimientos, 'devolucion_id')))))
            ->get(['id', 'numero', 'fecha'])
            ->keyBy('id');
        $hojas = [];

        foreach ($vendedores as $vendedor) {
            $grupos = [];

            foreach ($vendedor->filas as $fila) {
                $grupos[$fila->grupoId] = $fila->grupo;
            }

            /** @var array<string, array<string, RenglonDeComision>> $renglones [tipo][factura o devolución] */
            $renglones = [];

            foreach ($movimientos as $m) {
                $factura = $m['vendedor_id'] === $vendedor->id ? $facturas->get($m['factura_id']) : null;

                if (! $factura instanceof Factura) {
                    continue;
                }

                $devolucion = $m['devolucion_id'] === null ? null : $devoluciones->get($m['devolucion_id']);

                if ($devolucion instanceof Devolucion) {
                    $renglon = $renglones[$m['tipo']]['d'.$devolucion->id] ??= new RenglonDeComision(
                        $devolucion->fecha,
                        $devolucion->numero ?? 'Devolución #'.$devolucion->id,
                        $factura->numero,
                        $factura->cliente_nombre,
                    );
                } else {
                    $renglon = $renglones[$m['tipo']]['f'.$factura->id] ??= new RenglonDeComision(
                        $factura->fecha_emision,
                        $factura->numero,
                        null,
                        $factura->cliente_nombre,
                        $m['tipo'] === ComisionFactura::VENTA && $factura->fecha_emision->lt($calculo->periodo->desde),
                    );
                }

                $renglon->sumar($m['grupo_id'] !== null && isset($grupos[$m['grupo_id']]) ? $m['grupo_id'] : null, $m['neta']);
            }

            $ventas = self::lista($renglones, ComisionFactura::VENTA);
            $devueltas = self::lista($renglones, ComisionFactura::DEVOLUCION);
            $anuladas = self::lista($renglones, ComisionFactura::ANULADA);
            $todos = [...$ventas, ...$devueltas, ...$anuladas];

            if ($vendedorId === null && $todos === [] && $vendedor->comision() == 0.0) {
                continue;
            }

            $columnas = [];
            $conOtros = false;

            foreach ($todos as $renglon) {
                $conOtros = $conOtros || $renglon->otros != 0.0;
            }

            foreach ($grupos as $id => $nombre) {
                foreach ($todos as $renglon) {
                    if (($renglon->grupos[$id] ?? 0.0) != 0.0) {
                        $columnas[$id] = $nombre;

                        break;
                    }
                }
            }

            $hojas[] = new HojaDeComision($vendedor, $columnas, $conOtros, $ventas, $devueltas, $anuladas);
        }

        return $hojas;
    }

    /**
     * Lo que entra, por factura (o devolución) y grupo, todo en positivo.
     *
     * @param list<int> $vendedores
     *
     * @return list<array{tipo: string, factura_id: int, devolucion_id: int|null, vendedor_id: int, grupo_id: int|null, neta: float}>
     */
    private static function movimientos(ComisionesDelPeriodo $calculo, array $vendedores): array
    {
        $cierre = $calculo->cierre();
        $movimientos = [];

        if ($cierre !== null) {
            $filas = ComisionFactura::query()
                ->where('comision_periodo_id', $cierre->id)
                ->whereIn('vendedor_id', $vendedores)
                ->orderBy('id')
                ->get();

            foreach ($filas as $f) {
                $movimientos[] = [
                    'tipo'          => $f->tipo,
                    'factura_id'    => $f->factura_id,
                    'devolucion_id' => $f->devolucion_id,
                    'vendedor_id'   => $f->vendedor_id,
                    'grupo_id'      => $f->comision_grupo_id,
                    // Al cerrar, lo anulado y lo devuelto se guarda en negativo.
                    'neta' => $f->tipo === ComisionFactura::VENTA ? $f->neta : -$f->neta,
                ];
            }

            return $movimientos;
        }

        $detalle = $calculo->detalle();
        $suyo = array_fill_keys($vendedores, true);

        foreach ($detalle['ventas'] as $f) {
            if (isset($suyo[$f['vendedor_id']])) {
                $movimientos[] = ['tipo' => ComisionFactura::VENTA, 'factura_id' => $f['factura_id'], 'devolucion_id' => null, 'vendedor_id' => $f['vendedor_id'], 'grupo_id' => $f['grupo_id'], 'neta' => $f['neta']];
            }
        }

        foreach ($detalle['devoluciones'] as $f) {
            if (isset($suyo[$f['vendedor_id']])) {
                $movimientos[] = ['tipo' => ComisionFactura::DEVOLUCION, 'factura_id' => $f['factura_id'], 'devolucion_id' => $f['devolucion_id'], 'vendedor_id' => $f['vendedor_id'], 'grupo_id' => $f['grupo_id'], 'neta' => $f['neta']];
            }
        }

        foreach ($detalle['anuladas'] as $f) {
            if (isset($suyo[$f['vendedor_id']])) {
                $movimientos[] = ['tipo' => ComisionFactura::ANULADA, 'factura_id' => $f['factura_id'], 'devolucion_id' => null, 'vendedor_id' => $f['vendedor_id'], 'grupo_id' => $f['activo'] ? $f['grupo_id'] : null, 'neta' => $f['neta']];
            }
        }

        return $movimientos;
    }

    /**
     * Los renglones de un tipo, por fecha y número.
     *
     * @param array<string, array<string, RenglonDeComision>> $renglones
     *
     * @return list<RenglonDeComision>
     */
    private static function lista(array $renglones, string $tipo): array
    {
        $lista = array_values($renglones[$tipo] ?? []);

        usort($lista, fn (RenglonDeComision $a, RenglonDeComision $b): int => [$a->fecha->getTimestamp(), $a->numero] <=> [$b->fecha->getTimestamp(), $b->numero]);

        return $lista;
    }
}
