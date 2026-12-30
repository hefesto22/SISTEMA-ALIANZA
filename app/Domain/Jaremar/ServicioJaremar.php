<?php

declare(strict_types=1);

namespace App\Domain\Jaremar;

use App\Models\Bodega;
use App\Models\DatosFiscales;
use App\Models\FacturaServicio;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * Lo que Distribuciones Alianza le factura cada mes a Jaremar por la
 * operación logística (2026-12-30, pedido del cliente): Jaremar manda una
 * hoja con la "Venta para pago" de cada sede y la tarifa (10.5 %); la
 * factura lleva un renglón por sede.
 *
 * Como en su hoja y en las facturas del sistema de antes: el subtotal de
 * cada sede es venta × tarifa en lempiras enteros, y sobre eso va el 15 %
 * de ISV. Por el redondeo, el total puede dar unos centavos más o menos que
 * el "Total Pago" de la hoja (cuadra()).
 *
 * Es solo de alianza (activo()) y solo la hace quien tiene el rol Facturas
 * a Jaremar (Sophia) o el super admin. No es una venta de producto: no toca
 * inventario, manifiestos, liquidaciones ni comisiones.
 */
final class ServicioJaremar
{
    /** Las sedes en el orden de las columnas de la hoja: [código => nombre]. En la factura salen por código. */
    public const SEDES = [
        'DALI0002' => 'SANTA BÁRBARA',
        'DALI0001' => 'COPÁN',
        'DALI0003' => 'OCOTEPEQUE',
        'DALI0004' => 'YAM',
    ];

    public const CLIENTE = 'GRUPO JAREMAR DE HONDURAS S.A. DE C.V.';

    public const CLIENTE_RTN = '08019017952895';

    public const CLIENTE_TELEFONO = '2238-2484';

    public const CLIENTE_DIRECCION = 'VILLANUEVA, CORTÉS, BRISAS DEL CALÁN, LA GUADALUPE, COL. LAS ACACIAS, APTO. 13, EDIF. ITALIAS';

    public const VENDEDOR = 'ALVARO VIDAL TABORA PALENCIA';

    /** La bodega con cuyo CAI se factura: Santa Rosa de Copán. */
    public const BODEGA = 'COP';

    /** Por ciento de la venta. */
    public const TARIFA = 10.5;

    public const ISV = 0.15;

    /** Hasta cuánto se puede apartar del total de la hoja por el redondeo (menos de esto, cuadra). */
    public const REDONDEO = 1.0;

    /** El RTN de Distribuidora Hosana: allá no se le factura a Jaremar. */
    private const RTN_HOSANA = '04019015749280';

    private const MESES = [1 => 'ENE', 'FEB', 'MAR', 'ABR', 'MAY', 'JUN', 'JUL', 'AGO', 'SEP', 'OCT', 'NOV', 'DIC'];

    /**
     * Si esta instalación le factura a Jaremar (en hosana, no).
     */
    public static function activo(): bool
    {
        return once(fn (): bool => DatosFiscales::actual()->rtn !== self::RTN_HOSANA);
    }

    public static function bodega(): ?Bodega
    {
        return Bodega::query()->where('codigo', self::BODEGA)->first();
    }

    /**
     * Los renglones de la factura, por código; la sede sin venta no va.
     *
     * @param array<array-key, mixed> $ventas [código => venta para pago]
     * @param array<array-key, mixed> $tarifas [código => por ciento]
     *
     * @return list<array{codigo: string, sede: string, descripcion: string, venta: float, tarifa: float, subtotal: float, isv: float, total: float}>
     */
    public static function renglones(CarbonInterface $mes, array $ventas, array $tarifas): array
    {
        $sedes = self::SEDES;
        ksort($sedes);
        $renglones = [];

        foreach ($sedes as $codigo => $sede) {
            $renglon = self::calcular(self::numero($ventas[$codigo] ?? null), self::numero($tarifas[$codigo] ?? null));

            if ($renglon['subtotal'] > 0) {
                $renglones[] = ['codigo' => $codigo, 'sede' => $sede, 'descripcion' => self::descripcion($sede, $mes)] + $renglon;
            }
        }

        return $renglones;
    }

    /**
     * @return array{venta: float, tarifa: float, subtotal: float, isv: float, total: float}
     */
    public static function calcular(float $venta, float $tarifa): array
    {
        $venta = round(max(0.0, $venta), 2);
        $tarifa = round(max(0.0, $tarifa), 2);
        $subtotal = round($venta * $tarifa / 100);
        $isv = round($subtotal * self::ISV, 2);

        return ['venta' => $venta, 'tarifa' => $tarifa, 'subtotal' => $subtotal, 'isv' => $isv, 'total' => round($subtotal + $isv, 2)];
    }

    /**
     * Lo que salió contra el "Total Pago" de la hoja: solo cambia el redondeo.
     */
    public static function cuadra(float $total, float $hoja): bool
    {
        return round(abs($total - $hoja), 2) < self::REDONDEO;
    }

    /**
     * "3,113,349.00" → 3113349.0 (lo que se escribe en las casillas).
     */
    public static function numero(mixed $valor): float
    {
        if (is_int($valor) || is_float($valor)) {
            return (float) $valor;
        }

        $limpio = is_string($valor) ? (string) preg_replace('/[^\d.]/', '', $valor) : '';

        return is_numeric($limpio) ? (float) $limpio : 0.0;
    }

    /**
     * "OTROS SERVICIOS DE OPERACIÓN LOGÍSTICA COPÁN - NOV-2026", como en las de antes.
     */
    public static function descripcion(string $sede, CarbonInterface $mes): string
    {
        return "OTROS SERVICIOS DE OPERACIÓN LOGÍSTICA {$sede} - ".self::MESES[$mes->month].'-'.$mes->year;
    }

    /**
     * El mes que toca: el que ya terminó.
     */
    public static function mesQueToca(): CarbonImmutable
    {
        return CarbonImmutable::today()->startOfMonth()->subMonth();
    }

    /**
     * Los meses que se pueden facturar: este y los seis de antes ("2026-11" => "Noviembre 2026").
     *
     * @return array<string, string>
     */
    public static function meses(): array
    {
        $este = CarbonImmutable::today()->startOfMonth();
        $meses = [];

        for ($i = 0; $i <= 6; $i++) {
            $mes = $este->subMonths($i);
            $meses[$mes->format('Y-m')] = self::nombreDelMes($mes);
        }

        return $meses;
    }

    public static function nombreDelMes(CarbonInterface $mes): string
    {
        return ucfirst((string) $mes->locale('es')->isoFormat('MMMM YYYY'));
    }

    /**
     * "2026-11" → 1 de noviembre; null si no es un mes de la lista.
     */
    public static function mes(string $clave): ?CarbonImmutable
    {
        return array_key_exists($clave, self::meses()) ? CarbonImmutable::parse("{$clave}-01")->startOfDay() : null;
    }

    /**
     * Las tarifas para empezar: las de la última factura vigente y, si no hay, 10.5 %.
     *
     * @return array<string, float>
     */
    public static function tarifas(): array
    {
        $tarifas = array_map(fn (): float => self::TARIFA, self::SEDES);
        $ultima = FacturaServicio::query()->vigentes()->with('items')->orderByDesc('mes')->first();

        foreach ($ultima->items ?? [] as $item) {
            if (array_key_exists($item->codigo, $tarifas)) {
                $tarifas[$item->codigo] = $item->tarifa;
            }
        }

        return $tarifas;
    }
}
