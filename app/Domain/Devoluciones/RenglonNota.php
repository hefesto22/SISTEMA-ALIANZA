<?php

declare(strict_types=1);

namespace App\Domain\Devoluciones;

use App\Models\Devolucion;
use App\Models\DevolucionItem;
use App\Models\Producto;

/**
 * Un renglón del detalle de la nota de crédito (o la constancia), como en
 * la factura (App\Domain\Facturacion\RenglonFactura): un producto con lo
 * que regresó en caja (CJ12, FD6…) en la columna CJ y lo suelto en la
 * columna UN, en el mismo renglón. Lo de otro estado (dañado, bueno) y el
 * regalo de una promoción van en su propio renglón.
 *
 * Los montos salen de lo que se abonó (`devolucion_items`): el precio de
 * la factura por unidad, el descuento que tenía (lo de la factura menos lo
 * que se abona), el ISV y el total con ISV.
 */
final class RenglonNota
{
    private ?DevolucionItem $caja = null;

    private int $cajas = 0;

    private int $sueltas = 0;

    private bool $haySueltas = false;

    private float $bruto = 0.0;

    private float $subtotal = 0.0;

    private float $isv = 0.0;

    private float $total = 0.0;

    private function __construct(private readonly Devolucion $devolucion, private readonly DevolucionItem $item)
    {
        $this->sumar($item);
    }

    /**
     * Los renglones en el orden en que se registraron.
     *
     * @return list<self>
     */
    public static function deLaDevolucion(Devolucion $devolucion): array
    {
        $renglones = [];

        foreach ($devolucion->items->sortBy('id') as $item) {
            foreach ($renglones as $renglon) {
                if ($renglon->junta($item)) {
                    continue 2;
                }
            }

            $renglones[] = new self($devolucion, $item);
        }

        return $renglones;
    }

    public function producto(): Producto
    {
        return $this->item->producto;
    }

    /**
     * Cuántas en caja (columna CJ); null si no regresó en caja.
     */
    public function cajas(): ?int
    {
        return $this->caja === null ? null : $this->cajas;
    }

    /**
     * Cuántas sueltas (columna UN); null si no regresaron sueltas.
     */
    public function unidades(): ?int
    {
        return $this->haySueltas ? $this->sueltas : null;
    }

    /**
     * La medida de la caja si no es CJ ("FD", "SC"), para ponerla junto a la cantidad.
     */
    public function medidaCaja(): ?string
    {
        $medida = $this->caja?->presentacion->unidadMedida->codigo;

        return $medida === null || $medida === 'CJ' ? null : $medida;
    }

    /**
     * El precio de la factura por unidad, sin ISV ni descuento (columna Precio Unit.).
     */
    public function precioUnidad(): float
    {
        $linea = $this->item->pedidoItem;

        if ($linea !== null) {
            return round($linea->precio / max(1, $linea->contenido), 2);
        }

        return round($this->item->precio / max(1, $this->item->presentacion->contenido), 2);
    }

    /**
     * Lo que se descontó en la factura de lo que regresa (promoción, regalo, venta en bodega).
     */
    public function descuento(): float
    {
        return max(0.0, round($this->bruto - $this->subtotal, 2));
    }

    public function isv(): float
    {
        return round($this->isv, 2);
    }

    /**
     * Con ISV, como en la columna Total de la factura.
     */
    public function total(): float
    {
        return round($this->total, 2);
    }

    public function gravado(): bool
    {
        return $this->item->gravado;
    }

    /**
     * Lo que va debajo de la descripción: en qué estado regresó y si era regalo.
     *
     * @return list<string>
     */
    public function notas(): array
    {
        $item = $this->item;
        $notas = [match (true) {
            $item->faltante                           => 'Se le dio a otro cliente en un cambio',
            $this->devolucion->falto && $item->danado => 'Le faltó en la entrega',
            $this->devolucion->falto                  => 'Le faltó en la entrega (no se subió al camión)',
            $item->danado                             => 'Regresó dañado',
            default                                   => 'Regresó en buen estado',
        }];

        if ($this->esRegalo()) {
            $notas[] = 'Regalo de una promoción (sin cobro)';
        }

        return $notas;
    }

    /**
     * Lo de un regalo de promoción: se abona 0.
     */
    public function esRegalo(): bool
    {
        return $this->item->pedidoItem->bonificacion ?? false;
    }

    /**
     * Si es del mismo producto, estado y tipo (regalo o no) y su columna
     * está libre (o es la misma caja), entra a este renglón.
     */
    private function junta(DevolucionItem $item): bool
    {
        $mio = $this->item;

        if ($mio->producto_id !== $item->producto_id
            || $mio->danado !== $item->danado
            || $mio->faltante !== $item->faltante
            || $mio->gravado !== $item->gravado
            || ($mio->pedidoItem->bonificacion ?? false) !== ($item->pedidoItem->bonificacion ?? false)) {
            return false;
        }

        if (self::esCaja($item) && $this->caja !== null && $this->caja->presentacion_id !== $item->presentacion_id) {
            return false;
        }

        $this->sumar($item);

        return true;
    }

    private function sumar(DevolucionItem $item): void
    {
        if (self::esCaja($item)) {
            $this->caja ??= $item;
            $this->cajas += $item->cantidad;
        } else {
            $this->haySueltas = true;
            $this->sueltas += $item->cantidad;
        }

        $linea = $item->pedidoItem;
        $porUnidad = $linea !== null
            ? $linea->precio / max(1, $linea->contenido)
            : $item->precio / max(1, $item->presentacion->contenido);

        $this->bruto += $item->cantidad * max(1, $item->presentacion->contenido) * $porUnidad;
        $this->subtotal += $item->subtotal;
        $this->isv += $item->isv;
        $this->total += $item->total;
    }

    private static function esCaja(DevolucionItem $item): bool
    {
        return $item->presentacion->contenido > 1;
    }
}
