<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Por liquidar (en_ruta): se empezó a liquidar el manifiesto (o, en las
 * cargas de antes, el camión salió); todavía no se cuadra.
 * Liquidada: se cuadró lo entregado y el dinero; ya no cambia.
 */
enum EstadoCarga: string implements HasColor, HasLabel
{
    case EnRuta = 'en_ruta';
    case Liquidada = 'liquidada';

    public function getLabel(): string
    {
        return match ($this) {
            self::EnRuta    => 'Por liquidar',
            self::Liquidada => 'Liquidada',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::EnRuta    => 'warning',
            self::Liquidada => 'success',
        };
    }
}
