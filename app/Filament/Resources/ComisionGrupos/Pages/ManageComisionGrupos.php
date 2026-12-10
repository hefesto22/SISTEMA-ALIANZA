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
     * Arriba, de un vistazo y en la bodega que se ve: cuántos pagan, cuántos
     * no y cuántos productos no están en ningún grupo.
     */
    public function getSubheading(): string
    {
        return ComisionGrupoResource::resumen(ComisionGrupoResource::bodegaId($this));
    }

    protected function getHeaderActions(): array
    {
        return [
            // Los productos de la bodega que no pagan comisión porque no están en ningún grupo.
            Action::make('sinGrupo')
                ->label(fn (): string => 'Sin grupo ('.number_format(ComisionGrupoResource::productosSinGrupo(ComisionGrupoResource::bodegaId($this))->count()).')')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->color('warning')
                ->outlined()
                ->visible(fn (): bool => ComisionGrupoResource::productosSinGrupo(ComisionGrupoResource::bodegaId($this))->exists())
                ->modalHeading(fn (): string => 'Productos en ningún grupo · '.(ComisionGrupoResource::bodega($this)->nombre ?? ''))
                ->modalDescription('Lo que se vende de estos productos en esta bodega no paga comisión. Para que pague, métalo en un grupo con el botón «Productos» del grupo, o cree uno con Nuevo grupo.')
                ->modalContent(fn (): View => view('filament.comisiones.productos-sin-grupo', [
                    'productos' => ComisionGrupoResource::productosSinGrupo(ComisionGrupoResource::bodegaId($this))->with(['proveedor', 'categoria'])->get(),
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
