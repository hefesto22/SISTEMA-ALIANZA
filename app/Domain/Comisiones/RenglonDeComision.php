<?php

declare(strict_types=1);

namespace App\Domain\Comisiones;

use Carbon\CarbonInterface;

/**
 * Un renglón de la hoja de comisiones de un vendedor: una factura que entra,
 * una ya pagada que se anuló o una devolución con crédito, con lo de cada
 * grupo (sin ISV, ya con descuentos). Los montos van en positivo: la hoja
 * dice si se suman o se descuentan.
 */
final class RenglonDeComision
{
    /** @var array<int, float> lo de cada grupo con comisión [grupo => neta] */
    public array $grupos = [];

    /** Lo de productos sin grupo: no paga comisión. */
    public float $otros = 0.0;

    public float $total = 0.0;

    /**
     * @param string|null $factura la factura de una devolución
     * @param bool $rezagada con fecha de un periodo ya cerrado (se emitió después de cerrarlo)
     */
    public function __construct(
        public readonly CarbonInterface $fecha,
        public readonly string $numero,
        public readonly ?string $factura,
        public readonly string $cliente,
        public readonly bool $rezagada = false,
    ) {}

    /**
     * Suma lo de un grupo (null = sin grupo).
     */
    public function sumar(?int $grupoId, float $neta): void
    {
        if ($grupoId === null) {
            $this->otros = round($this->otros + $neta, 2);
        } else {
            $this->grupos[$grupoId] = round(($this->grupos[$grupoId] ?? 0.0) + $neta, 2);
        }

        $this->total = round($this->total + $neta, 2);
    }
}
