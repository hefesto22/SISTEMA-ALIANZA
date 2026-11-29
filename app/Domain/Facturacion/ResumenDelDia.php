<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Resumen de las facturas de un manifiesto (un día de una bodega), para
 * cuadrar: todas las que se emitieron ese día en el orden de su número, con
 * el total de las vigentes, lo exento, lo gravado y el ISV. Las anuladas
 * salen en la lista (su número se usó ese día) pero no suman; cada una dice
 * cuándo se anuló y cuál la sustituye, y la que sustituye dice a cuál (con
 * su manifiesto, si es de otro día). Solo lo que el usuario ve
 * (Factura::visiblesPara).
 *
 * Hoja: App\Http\Controllers\ManifiestoController (?hoja=resumen).
 */
final class ResumenDelDia
{
    /**
     * @return array{
     *     manifiesto: string,
     *     dia: string,
     *     fecha: string,
     *     fechaCorta: string,
     *     bodega: string,
     *     facturas: list<Factura>,
     *     vigentes: int,
     *     anuladas: int,
     *     sustituciones: int,
     *     copias: int,
     *     exento: float,
     *     gravado: float,
     *     isv: float,
     *     total: float,
     *     numeros: string|null,
     * }
     */
    public static function delManifiesto(User $usuario, Manifiesto $manifiesto): array
    {
        $facturas = Factura::query()
            ->visiblesPara($usuario)
            ->where('facturas.manifiesto_id', $manifiesto->id)
            ->with([
                'pedido:id,numero,vendedor_id',
                'pedido.vendedor:id,name,codigo',
                'reemplazo:id,reemplaza_a_id,numero,fecha_emision,manifiesto_id',
                'reemplazo.manifiesto:id,codigo',
                'reemplazaA:id,numero,fecha_emision,manifiesto_id',
                'reemplazaA.manifiesto:id,codigo',
            ])
            ->orderBy('facturas.numero')
            ->get();

        $vigentes = $facturas->reject(fn (Factura $factura): bool => $factura->estaAnulada());
        $suma = fn (string $campo): float => round((float) $vigentes->sum($campo), 2);
        $dia = $manifiesto->fecha->toDateString();

        return [
            'manifiesto'    => $manifiesto->codigo,
            'dia'           => $dia,
            'fecha'         => self::fechaLarga($dia),
            'fechaCorta'    => $manifiesto->fecha->format('d/m/Y'),
            'bodega'        => $manifiesto->bodega->nombre,
            'facturas'      => array_values($facturas->all()),
            'vigentes'      => $vigentes->count(),
            'anuladas'      => $facturas->count() - $vigentes->count(),
            'sustituciones' => $vigentes->whereNotNull('reemplaza_a_id')->count(),
            'copias'        => (int) $facturas->sum(fn (Factura $factura): int => max(0, $factura->impresiones - 1)),
            'exento'        => $suma('importe_exento'),
            'gravado'       => $suma('importe_gravado'),
            'isv'           => $suma('isv'),
            'total'         => $suma('total'),
            'numeros'       => self::numeros($facturas->first()?->numero, $facturas->last()?->numero),
        ];
    }

    /**
     * "000-999-01 · del 4106 al 4142" (de CAI distintos, los números completos).
     */
    private static function numeros(?string $desde, ?string $hasta): ?string
    {
        if ($desde === null || $hasta === null) {
            return null;
        }

        $rango = DiaDeFacturacion::rango($desde, $hasta);

        return str_contains($rango, '-') ? "del {$rango}" : substr($desde, 0, 10)." · del {$rango}";
    }

    /**
     * "miércoles 18 de noviembre de 2026".
     */
    public static function fechaLarga(string $dia): string
    {
        $fecha = CarbonImmutable::parse($dia);
        $enEspanol = $fecha->locale('es');

        return $enEspanol instanceof CarbonImmutable
            ? $enEspanol->isoFormat('dddd D [de] MMMM [de] YYYY')
            : $fecha->format('d/m/Y');
    }
}
