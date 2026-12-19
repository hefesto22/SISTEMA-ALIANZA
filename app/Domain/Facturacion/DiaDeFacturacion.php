<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Domain\Cargas\CuentaCarga;
use Carbon\CarbonImmutable;

/**
 * Un cuadro de la vista por manifiesto de Pedidos: un manifiesto (los
 * pedidos de un día de una bodega, MAN-COP-00012): $manifiestoId, su código
 * ($manifiesto) y su día ($dia).
 *
 *  - Pendiente y Validado: $cuantas pedidos en ese estado, su $total, de
 *    cuántos $vendedores y cuántas son $reimpresiones (corregidos después
 *    de impresos).
 *  - Impreso y Liquidado: $cuantas facturas vigentes y su $total, las
 *    $anuladas, las $copias, el primer y el último número usados y cuántas
 *    vigentes son $sustituciones (de una anulada). De las vigentes, cuántas
 *    faltan $porLiquidar (las demás ya se entregaron: liquidadas()); cuántos
 *    pedidos del manifiesto faltan de validar o imprimir ($sinImprimir: al
 *    liquidarlo pasan al que sigue; la de un vendedor no se liquida así),
 *    cuántas órdenes de cambio van con él ($cambios) y su
 *    liquidación ($cargaId: se abre sola al imprimir; $liquidando si
 *    alguien ya la empezó; ya liquidado si $liquidado, con su $diferencia).
 */
final readonly class DiaDeFacturacion
{
    public function __construct(
        public CarbonImmutable $dia,
        public int $bodegaId,
        public string $bodega,
        public int $cuantas,
        public float $total,
        public int $vendedores = 0,
        public int $reimpresiones = 0,
        public int $anuladas = 0,
        public int $copias = 0,
        public ?string $desde = null,
        public ?string $hasta = null,
        public int $sustituciones = 0,
        public int $porLiquidar = 0,
        public ?int $manifiestoId = null,
        public ?string $manifiesto = null,
        public int $sinImprimir = 0,
        public int $cambios = 0,
        public ?int $cargaId = null,
        public bool $liquidando = false,
        public bool $liquidado = false,
        public ?float $diferencia = null,
    ) {}

    /**
     * Las vigentes que ya se entregaron (liquidadas).
     */
    public function liquidadas(): int
    {
        return max(0, $this->cuantas - $this->porLiquidar);
    }

    /**
     * "m-12" (el manifiesto) o "2026-11-18-3" (día y bodega): para wire:key.
     */
    public function clave(): string
    {
        return $this->manifiestoId !== null ? 'm-'.$this->manifiestoId : $this->dia->format('Y-m-d').'-'.$this->bodegaId;
    }

    /**
     * Los números usados, corto: "4106 al 4142" (si son del mismo CAI; si
     * no, completos). Null si no es un cuadro de impresas.
     */
    public function numeros(): ?string
    {
        return $this->desde === null || $this->hasta === null ? null : self::rango($this->desde, $this->hasta);
    }

    /**
     * "000-999-01-00004106" y "000-999-01-00004142" → "4106 al 4142"; de
     * CAI distintos, completos.
     */
    public static function rango(string $desde, string $hasta): string
    {
        $prefijo = substr($desde, 0, 11);

        if (strlen($desde) < 12 || substr($hasta, 0, 11) !== $prefijo) {
            return "{$desde} al {$hasta}";
        }

        return ltrim(substr($desde, 11), '0').' al '.ltrim(substr($hasta, 11), '0');
    }

    /**
     * "Cuadra", "Falta L 120.00" o "Sobra L 15.00" (null si no se ha liquidado).
     */
    public function cuadre(): ?string
    {
        return $this->diferencia === null ? null : CuentaCarga::texto($this->diferencia);
    }

    /**
     * "Hoy", "Ayer" o el día de la semana ("Martes").
     */
    public function nombre(): string
    {
        $enEspanol = $this->dia->locale('es');

        return match (true) {
            $this->dia->isToday()     => 'Hoy',
            $this->dia->isYesterday() => 'Ayer',
            default                   => mb_ucfirst($enEspanol instanceof CarbonImmutable ? $enEspanol->dayName : $this->dia->dayName),
        };
    }
}
