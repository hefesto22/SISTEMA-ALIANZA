<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Models\UnidadMedida;

/**
 * Las columnas Bulto y Unid. de la factura y de la nota de crédito
 * (RenglonFactura, App\Domain\Devoluciones\RenglonNota) y la leyenda de
 * abajo. Cada cantidad va con su medida ("3 CJ", "2 SQ", "5 FB", "4 UN")
 * y la leyenda dice solo las que salen: "CJ = caja, SQ = saco, UN = unidad".
 */
final class Medidas
{
    /**
     * "3 CJ".
     */
    public static function conMedida(int $cantidad, UnidadMedida $unidad): string
    {
        return "{$cantidad} {$unidad->codigo}";
    }

    /**
     * "CJ = caja, SQ = saco, FB = fardo, UN = unidad": las de bulto en el
     * orden en que salen y UN al final.
     *
     * @param iterable<array<string, string>> $medidas [código => nombre] de cada renglón
     */
    public static function leyenda(iterable $medidas): string
    {
        $todas = [];

        foreach ($medidas as $delRenglon) {
            $todas += $delRenglon;
        }

        if (array_key_exists(UnidadMedida::BASE, $todas)) {
            $base = $todas[UnidadMedida::BASE];
            unset($todas[UnidadMedida::BASE]);
            $todas[UnidadMedida::BASE] = $base;
        }

        return implode(', ', array_map(
            fn (string $codigo, string $nombre): string => $codigo.' = '.mb_strtolower($nombre),
            array_map(strval(...), array_keys($todas)),
            array_values($todas),
        ));
    }
}
