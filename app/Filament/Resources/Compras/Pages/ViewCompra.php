<?php

declare(strict_types=1);

namespace App\Filament\Resources\Compras\Pages;

use App\Filament\Resources\Compras\CompraResource;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

/**
 * La compra. Mientras está por validar: «Editar» y «Validar compra»;
 * mientras no está anulada, «Anular».
 */
class ViewCompra extends ViewRecord
{
    protected static string $resource = CompraResource::class;

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            EditAction::make()->label('Editar'),
            CompraResource::accionValidar(),
            CompraResource::accionAnular(),
        ];
    }
}
