<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Cómo pagó el cliente un abono de su cuenta a crédito.
 */
enum FormaDePago: string implements HasLabel
{
    case Efectivo = 'efectivo';
    case Cheque = 'cheque';
    case Transferencia = 'transferencia';

    public function getLabel(): string
    {
        return match ($this) {
            self::Efectivo      => 'Efectivo',
            self::Cheque        => 'Cheque',
            self::Transferencia => 'Transferencia',
        };
    }

    /**
     * El cheque y la transferencia llevan banco y número o referencia.
     */
    public function llevaReferencia(): bool
    {
        return $this !== self::Efectivo;
    }
}
