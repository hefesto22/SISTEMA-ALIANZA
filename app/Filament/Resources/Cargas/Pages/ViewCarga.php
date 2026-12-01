<?php

declare(strict_types=1);

namespace App\Filament\Resources\Cargas\Pages;

use App\Domain\Facturacion\ResumenDelDia;
use App\Filament\Resources\Cargas\CargaResource;
use App\Filament\Resources\Pedidos\Actions\DevolucionAction;
use App\Filament\Support\HojasDelManifiesto;
use App\Filament\Support\VistaImpresion;
use App\Http\Controllers\ImprimirCargaController;
use App\Models\Carga;
use App\Models\Factura;
use App\Models\Manifiesto;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Una liquidación (la de un manifiesto o una carga de antes): sin guardar,
 * cuánto debe traer, las facturas (con buscador y Devolución en cada una) y
 * las órdenes de cambio que van; liquidada, el cuadre. Arriba: Hojas del
 * manifiesto (lo que se subió al camión se revisa con sus sublistas),
 * Seguir liquidando (sin guardar) e Imprimir (hoja de cobro y la
 * liquidación; la hoja de carga, solo en una carga de antes).
 */
class ViewCarga extends ViewRecord
{
    protected static string $resource = CargaResource::class;

    protected Width|string|null $maxContentWidth = Width::Full;

    protected function getHeaderActions(): array
    {
        return [
            HojasDelManifiesto::accion('hojasManifiesto', fn (): ?Manifiesto => $this->carga()->manifiesto)
                ->visible(fn (): bool => $this->carga()->manifiesto !== null && Gate::allows('viewAny', Factura::class)),
            Action::make('liquidar')
                ->label(fn (): string => $this->carga()->empezada() ? 'Seguir liquidando' : 'Liquidar')
                ->icon(Heroicon::OutlinedBanknotes)
                ->visible(fn (): bool => Gate::allows('liquidar', $this->carga()))
                ->url(fn (): string => CargaResource::getUrl('liquidar', ['record' => $this->carga()])),
            ActionGroup::make([
                // Lo que lleva el camión: en un manifiesto, sus sublistas (Hojas del manifiesto).
                $this->hoja('hojaCarga', 'carga', Heroicon::OutlinedTruck)
                    ->visible(fn (): bool => $this->carga()->manifiesto === null),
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

    public function getTitle(): string
    {
        return 'Liquidación '.$this->carga()->nombre();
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
