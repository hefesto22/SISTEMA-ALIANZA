<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Por qué no se entregó una factura (desde el 2026-12-10, obligatorio al
 * marcar "No se entregó" en la liquidación). La factura se anula: el
 * cliente no recibió ni la factura ni el producto (el original regresa con
 * el camión y se guarda con las copias, marcado ANULADA) y lo que llevaba
 * regresa a la bodega. "Otro" lleva la explicación.
 *
 * Queda en el renglón de la liquidación (carga_factura.motivo_no_entrega y
 * nota_no_entrega), en el motivo de la factura anulada, en la bitácora, en
 * la hoja de liquidación y en el reporte de devoluciones y pérdidas (Ver:
 * No entregadas).
 */
enum MotivoNoEntrega: string implements HasLabel
{
    case ClienteCerrado = 'cliente_cerrado';
    case SinDinero = 'sin_dinero';
    case NoQuiso = 'no_quiso';
    case NoLoPidio = 'no_lo_pidio';
    case SinDireccion = 'sin_direccion';
    case Otro = 'otro';

    public function getLabel(): string
    {
        return match ($this) {
            self::ClienteCerrado => 'Cliente cerrado',
            self::SinDinero      => 'No tenía dinero',
            self::NoQuiso        => 'No quiso el producto',
            self::NoLoPidio      => 'No lo pidió (error del vendedor)',
            self::SinDireccion   => 'No se encontró la dirección',
            self::Otro           => 'Otro',
        };
    }

    /**
     * Si hay que explicarlo (solo "Otro").
     */
    public function pideNota(): bool
    {
        return $this === self::Otro;
    }

    /**
     * En palabras: "Cliente cerrado" u "Otro: EL DUEÑO ESTABA DE VIAJE".
     */
    public function texto(?string $nota = null): string
    {
        $nota = trim((string) $nota);

        return $this->pideNota() && $nota !== '' ? $this->getLabel().': '.mb_strtoupper($nota) : $this->getLabel();
    }

    /**
     * Las opciones de la lista: [valor => nombre].
     *
     * @return array<string, string>
     */
    public static function opciones(): array
    {
        $opciones = [];

        foreach (self::cases() as $motivo) {
            $opciones[$motivo->value] = $motivo->getLabel();
        }

        return $opciones;
    }
}
