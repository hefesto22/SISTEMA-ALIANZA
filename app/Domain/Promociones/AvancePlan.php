<?php

declare(strict_types=1);

namespace App\Domain\Promociones;

use App\Models\PlanPromocion;
use App\Models\Presentacion;
use App\Models\Promocion;
use App\Models\PromocionCondicion;
use App\Models\PromocionTope;

/**
 * Cómo va un plan del proveedor, línea por línea: cuánto regalo autorizó,
 * cuánto ya se entregó (pedidos impresos), cuánto está comprometido
 * (pedidos sin imprimir) y cuánto queda; y lo mismo en lempiras, al costo de
 * hoy del regalo (lo que el proveedor le reconoce a la distribuidora). Si
 * cada producto regala del mismo, el costo promedio de los de la línea.
 *
 * Con el tope repartido por bodega: administración ve el total y, debajo,
 * cómo va cada bodega; con $bodegaId (el encargado), lo de su bodega (su
 * parte del tope y lo regalado en sus pedidos). Las líneas sin reparto
 * tienen un tope para todas juntas.
 */
final class AvancePlan
{
    /**
     * @return array{
     *     lineas: list<array{id: int, codigo: string, mecanica: string, productos: list<string>, mezclan: bool, regalo: string, sigla: string, activa: bool, tope: int, entregadas: int, comprometidas: int, quedan: int, usado: float, costo: float, autorizado: float, invertido: float, porcentaje: float|null, bodegas: list<array{codigo: string, nombre: string, tope: int, entregadas: int, comprometidas: int, quedan: int}>}>,
     *     totales: array{tope: int, entregadas: int, comprometidas: int, quedan: int, usado: float, autorizado: float, invertido: float, comprometido: float}
     * }
     */
    public static function de(PlanPromocion $plan, ?int $bodegaId = null): array
    {
        $promociones = $plan->promociones()
            ->with(['condiciones.producto', 'condiciones.presentacion', 'productoBeneficio', 'beneficioPresentacion.unidadMedida', 'topes.bodega'])
            ->get();

        $porBodega = UsoDePromociones::detallePorBodega($promociones->modelKeys());
        $lineas = [];
        $totales = ['tope' => 0, 'entregadas' => 0, 'comprometidas' => 0, 'quedan' => 0, 'usado' => 0.0, 'autorizado' => 0.0, 'invertido' => 0.0, 'comprometido' => 0.0];

        foreach ($promociones as $promocion) {
            $linea = self::linea($promocion, $porBodega[$promocion->id] ?? [], $bodegaId);
            $lineas[] = $linea;

            $totales['tope'] += $linea['tope'];
            $totales['entregadas'] += $linea['entregadas'];
            $totales['comprometidas'] += $linea['comprometidas'];
            $totales['quedan'] += $linea['quedan'];
            $totales['autorizado'] += $linea['autorizado'];
            $totales['invertido'] += $linea['invertido'];
            $totales['comprometido'] += round($linea['comprometidas'] * $linea['costo'], 2);
        }

        $totales['autorizado'] = round($totales['autorizado'], 2);
        $totales['invertido'] = round($totales['invertido'], 2);
        $totales['comprometido'] = round($totales['comprometido'], 2);
        $totales['usado'] = self::porcentajeUsado($totales['tope'], $totales['entregadas'] + $totales['comprometidas']);

        return ['lineas' => $lineas, 'totales' => $totales];
    }

    /**
     * @param array<int, array{entregadas: int, comprometidas: int}> $porBodega [bodega_id => uso]
     *
     * @return array{id: int, codigo: string, mecanica: string, productos: list<string>, mezclan: bool, regalo: string, sigla: string, activa: bool, tope: int, entregadas: int, comprometidas: int, quedan: int, usado: float, costo: float, autorizado: float, invertido: float, porcentaje: float|null, bodegas: list<array{codigo: string, nombre: string, tope: int, entregadas: int, comprometidas: int, quedan: int}>}
     */
    private static function linea(Promocion $promocion, array $porBodega, ?int $bodegaId): array
    {
        // Lo de su bodega si el tope está repartido; si no, el de todas juntas.
        $soloSuya = $bodegaId !== null && $promocion->repartidoPorBodega();
        $tope = $promocion->topeEn($soloSuya ? $bodegaId : null);
        $uso = $soloSuya && $bodegaId !== null ? ($porBodega[$bodegaId] ?? ['entregadas' => 0, 'comprometidas' => 0]) : self::sumar($porBodega);

        $elMismo = $promocion->regala_el_mismo;
        // Si cada producto regala del mismo, al costo promedio de sus unidades.
        $costo = GuardarPlanPromocion::costoDelRegalo($elMismo
            ? $promocion->condiciones->map(fn (PromocionCondicion $c): Presentacion => $c->presentacion)
            : [$promocion->beneficioPresentacion]) ?? 0.0;
        $primera = $promocion->condiciones->first()?->presentacion;
        $productos = array_values($promocion->condiciones->map(fn (PromocionCondicion $c): string => $c->producto->descripcion)->unique()->all());

        return [
            'id'            => $promocion->id,
            'codigo'        => (string) $promocion->codigo,
            'mecanica'      => $promocion->mecanica(),
            'productos'     => $productos,
            'mezclan'       => $promocion->se_mezclan,
            'regalo'        => $elMismo && count($productos) > 1 ? 'El mismo producto que compra' : $promocion->productoBeneficio->descripcion,
            'sigla'         => $promocion->beneficioPresentacion->sigla(),
            'activa'        => $promocion->activa,
            'tope'          => $tope,
            'entregadas'    => $uso['entregadas'],
            'comprometidas' => $uso['comprometidas'],
            'quedan'        => max(0, $tope - $uso['entregadas'] - $uso['comprometidas']),
            'usado'         => self::porcentajeUsado($tope, $uso['entregadas'] + $uso['comprometidas']),
            'costo'         => $costo,
            'autorizado'    => round($tope * $costo, 2),
            'invertido'     => round($uso['entregadas'] * $costo, 2),
            'porcentaje'    => GuardarPlanPromocion::porcentaje((int) $promocion->compra_unidades, $promocion->cantidad_beneficio, $primera, $elMismo ? $primera : $promocion->beneficioPresentacion),
            'bodegas'       => $bodegaId === null ? self::bodegas($promocion, $porBodega) : [],
        ];
    }

    /**
     * Cómo va cada bodega del reparto (vacío si el tope no está repartido).
     *
     * @param array<int, array{entregadas: int, comprometidas: int}> $porBodega
     *
     * @return list<array{codigo: string, nombre: string, tope: int, entregadas: int, comprometidas: int, quedan: int}>
     */
    private static function bodegas(Promocion $promocion, array $porBodega): array
    {
        return array_values($promocion->topes->map(function (PromocionTope $tope) use ($porBodega): array {
            $uso = $porBodega[$tope->bodega_id] ?? ['entregadas' => 0, 'comprometidas' => 0];

            return [
                'codigo'        => $tope->bodega->codigo,
                'nombre'        => $tope->bodega->nombre,
                'tope'          => $tope->unidades,
                'entregadas'    => $uso['entregadas'],
                'comprometidas' => $uso['comprometidas'],
                'quedan'        => max(0, $tope->unidades - $uso['entregadas'] - $uso['comprometidas']),
            ];
        })->all());
    }

    /**
     * @param array<int, array{entregadas: int, comprometidas: int}> $porBodega
     *
     * @return array{entregadas: int, comprometidas: int}
     */
    private static function sumar(array $porBodega): array
    {
        $uso = ['entregadas' => 0, 'comprometidas' => 0];

        foreach ($porBodega as $deUna) {
            $uso['entregadas'] += $deUna['entregadas'];
            $uso['comprometidas'] += $deUna['comprometidas'];
        }

        return $uso;
    }

    private static function porcentajeUsado(int $tope, int $usadas): float
    {
        if ($tope <= 0) {
            return $usadas > 0 ? 100.0 : 0.0;
        }

        return round(min(100, $usadas / $tope * 100), 1);
    }
}
