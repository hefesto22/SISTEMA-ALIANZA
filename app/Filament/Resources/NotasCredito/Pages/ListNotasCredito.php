<?php

declare(strict_types=1);

namespace App\Filament\Resources\NotasCredito\Pages;

use App\Filament\Resources\NotasCredito\NotaCreditoResource;
use Filament\Resources\Pages\ListRecords;

/**
 * Las notas de crédito emitidas, de la más nueva a la más vieja.
 */
class ListNotasCredito extends ListRecords
{
    protected static string $resource = NotaCreditoResource::class;

    public function getSubheading(): string
    {
        return 'Cada devolución con «Su dinero» emite su nota de crédito con el CAI de notas (tipo 07). Aquí se consultan y se imprimen, con el detalle de la factura que modifican.';
    }
}
