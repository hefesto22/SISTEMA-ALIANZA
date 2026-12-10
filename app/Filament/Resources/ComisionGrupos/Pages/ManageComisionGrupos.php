<?php

declare(strict_types=1);

namespace App\Filament\Resources\ComisionGrupos\Pages;

use App\Filament\Resources\ComisionGrupos\ComisionGrupoResource;
use App\Models\ComisionGrupo;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;

class ManageComisionGrupos extends ManageRecords
{
    protected static string $resource = ComisionGrupoResource::class;

    /**
     * Arriba, de un vistazo: cuántos pagan, cuántos no y cuántas categorías no están en ningún grupo.
     */
    public function getSubheading(): string
    {
        return ComisionGrupoResource::resumen();
    }

    protected function getHeaderActions(): array
    {
        return [
            // Las categorías que no pagan comisión porque no están en ningún grupo.
            Action::make('sinGrupo')
                ->label(fn (): string => 'Sin grupo ('.ComisionGrupoResource::categoriasSinGrupo()->count().')')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->color('warning')
                ->outlined()
                ->visible(fn (): bool => ComisionGrupoResource::categoriasSinGrupo()->isNotEmpty())
                ->modalHeading('Categorías en ningún grupo')
                ->modalDescription('Lo que se vende de estas categorías no paga comisión. Para que pague, póngala en un grupo (Editar → Categorías) o cree uno con Nuevo grupo.')
                ->modalContent(fn (): View => view('filament.comisiones.categorias-sin-grupo', [
                    'categorias' => ComisionGrupoResource::categoriasSinGrupo(),
                ]))
                ->modalWidth(Width::TwoExtraLarge)
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Cerrar'),
            CreateAction::make()
                ->label('Nuevo grupo')
                ->modalHeading('Nuevo grupo de comisión')
                ->modalWidth(Width::FourExtraLarge)
                ->using(fn (array $data): ComisionGrupo => ComisionGrupoResource::guardar(null, $data)),
        ];
    }
}
