<?php

declare(strict_types=1);

namespace App\Domain\Comisiones;

/**
 * La hoja de comisiones de un vendedor para pagarle: su resumen por grupo,
 * las facturas que entran y lo que se le descuenta. La arma HojasDeComision.
 */
final class HojaDeComision
{
    /**
     * @param array<int, string> $columnas los grupos con algo en las facturas o en lo descontado [grupo => nombre]
     * @param bool $conOtros si hay productos sin grupo (no pagan comisión)
     * @param list<RenglonDeComision> $facturas las que entran
     * @param list<RenglonDeComision> $devoluciones con crédito, se descuentan
     * @param list<RenglonDeComision> $anuladas ya pagadas en otro cierre, se descuentan
     */
    public function __construct(
        public readonly ResumenVendedor $vendedor,
        public readonly array $columnas,
        public readonly bool $conOtros,
        public readonly array $facturas,
        public readonly array $devoluciones,
        public readonly array $anuladas,
    ) {}

    /**
     * Lo facturado (sin ISV, con y sin grupo).
     */
    public function venta(): float
    {
        return self::suma($this->facturas);
    }

    public function devuelto(): float
    {
        return self::suma($this->devoluciones);
    }

    public function anulado(): float
    {
        return self::suma($this->anuladas);
    }

    /**
     * @param list<RenglonDeComision> $renglones
     */
    private static function suma(array $renglones): float
    {
        return round(array_sum(array_map(fn (RenglonDeComision $r): float => $r->total, $renglones)), 2);
    }
}
