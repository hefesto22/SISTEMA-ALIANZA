<?php

declare(strict_types=1);

namespace App\Filament\Resources\Cargas\Pages;

use App\Domain\Facturacion\ResumenDelDia;
use App\Filament\Resources\Cargas\CargaResource;
use App\Filament\Resources\Pedidos\Actions\DevolucionAction;
use App\Filament\Support\VistaImpresion;
use App\Http\Controllers\ImprimirCargaController;
use App\Models\Carga;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Una liquidación (la de un manifiesto o una carga de antes): sin guardar,
 * lo que lleva (cada producto con sus cajas y unidades, y las facturas);
 * liquidada, el cuadre. Arriba: Seguir liquidando (sin guardar) e Imprimir
 * (hoja de cobro y la liquidación). Sin guardar, cada factura trae
 * Devolución (lo que el cliente regresó).
 */
class ViewCarga extends ViewRecord
{
    protected static string $resource = CargaResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('liquidar')
                ->label('Seguir liquidando')
                ->icon(Heroicon::OutlinedBanknotes)
                ->visible(fn (): bool => Gate::allows('liquidar', $this->carga()))
                ->url(fn (): string => CargaResource::getUrl('liquidar', ['record' => $this->carga()])),
            ActionGroup::make([
                $this->hoja('hojaCarga', 'carga', Heroicon::OutlinedTruck),
                $this->hoja('hojaCobro', 'cobro', Heroicon::OutlinedPencilSquare),
                $this->hoja('hojaLiquidacion', 'liquidacion', Heroicon::OutlinedBanknotes)
                    ->visible(fn (): bool => ! $this->carga()->enRuta()),
            ])
                ->label('Imprimir')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('gray')
                ->button(),
        ];
    }

    /**
     * "Devolución" de una factura de la liquidación (botón de cada factura).
     */
    public function devolucionAction(): Action
    {
        return DevolucionAction::deLaCarga($this->carga());
    }

    public function getSubheading(): string
    {
        $carga = $this->carga();
        $manifiesto = $carga->manifiesto;
        $dia = $manifiesto === null
            ? 'Carga de antes · '.mb_ucfirst(ResumenDelDia::fechaLarga($carga->fecha->toDateString()))
            : 'Pedidos del '.ResumenDelDia::fechaLarga($manifiesto->fecha->toDateString());

        return $dia.' · '.$carga->bodega->nombre.' · '.$carga->estado->getLabel();
    }

    /**
     * Una hoja de la liquidación en la vista de impresión (modal).
     */
    private function hoja(string $nombre, string $hoja, Heroicon $icono): Action
    {
        $titulo = ImprimirCargaController::HOJAS[$hoja];

        return VistaImpresion::accion($titulo.' · '.$this->carga()->nombre(), fn (): string => route('cargas.imprimir', [
            'carga'    => $this->carga(),
            'hoja'     => $hoja,
            'embebido' => 1,
        ]))
            ->name($nombre)
            ->label($titulo)
            ->icon($icono);
    }

    private function carga(): Carga
    {
        $carga = $this->getRecord();
        abort_unless($carga instanceof Carga, 404);

        return $carga;
    }
}
