<?php

declare(strict_types=1);

namespace App\Filament\Resources\FacturasJaremar\Pages;

use App\Filament\Resources\FacturasJaremar\FacturaJaremarResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListFacturasJaremar extends ListRecords
{
    protected static string $resource = FacturaJaremarResource::class;

    public function getSubheading(): string
    {
        return 'Servicios de operación logística, una por mes.';
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('nueva')
                ->label('Nueva factura')
                ->icon(Heroicon::OutlinedPlus)
                ->visible(fn (): bool => FacturaJaremarResource::canCreate())
                ->url(FacturaJaremarResource::getUrl('create')),
        ];
    }
}
