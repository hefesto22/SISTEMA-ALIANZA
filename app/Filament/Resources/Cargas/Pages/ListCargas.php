<?php

declare(strict_types=1);

namespace App\Filament\Resources\Cargas\Pages;

use App\Enums\EstadoCarga;
use App\Filament\Resources\Cargas\CargaResource;
use App\Filament\Resources\Pedidos\Actions\DevolucionAction;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

/**
 * Las liquidaciones de los manifiestos (y las cargas de antes): las que se
 * empezaron y falta guardar, las liquidadas y todas. Se liquida desde
 * Pedidos → Impreso.
 */
class ListCargas extends ListRecords
{
    protected static string $resource = CargaResource::class;

    public function getSubheading(): string
    {
        return 'Cada manifiesto aparece aquí desde que se imprimen sus facturas. Cuando regresa el camión, «Liquidar»: lo que se entregó, lo que no y cuánto dinero regresó, en un solo cuadre.';
    }

    /**
     * Por liquidar (empezadas, sin guardar), liquidadas y todas.
     *
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $enRuta = CargaResource::getEloquentQuery()->where('estado', EstadoCarga::EnRuta)->count();

        return [
            'en_ruta' => Tab::make('Por liquidar')
                ->badge($enRuta > 0 ? (string) $enRuta : null)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('estado', EstadoCarga::EnRuta)),
            'liquidadas' => Tab::make('Liquidadas')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('estado', EstadoCarga::Liquidada)),
            'todas' => Tab::make('Todas'),
        ];
    }

    public function getDefaultActiveTab(): string
    {
        return CargaResource::getEloquentQuery()->where('estado', EstadoCarga::EnRuta)->exists() ? 'en_ruta' : 'liquidadas';
    }

    /**
     * La devolución de una factura de una liquidación sin guardar: la abre
     * "Devolución" de la fila (DevolucionAction::enLaLista), ya con la
     * factura escogida.
     */
    public function devolucionAction(): Action
    {
        return DevolucionAction::deUnaCarga();
    }
}
