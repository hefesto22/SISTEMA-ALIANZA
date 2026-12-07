<?php

declare(strict_types=1);

namespace App\Filament\Resources\MotivosDevolucion\Pages;

use App\Filament\Resources\MotivosDevolucion\MotivoDevolucionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageMotivosDevolucion extends ManageRecords
{
    protected static string $resource = MotivoDevolucionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nuevo motivo'),
        ];
    }
}
