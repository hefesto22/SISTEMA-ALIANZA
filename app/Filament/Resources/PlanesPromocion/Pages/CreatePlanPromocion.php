<?php

declare(strict_types=1);

namespace App\Filament\Resources\PlanesPromocion\Pages;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\PreventasConStockInfinito;
use App\Domain\Promociones\GuardarPlanPromocion;
use App\Filament\Resources\PlanesPromocion\PlanPromocionResource;
use App\Filament\Resources\PlanesPromocion\Schemas\PlanPromocionForm;
use App\Filament\Support\Acceso;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;

class CreatePlanPromocion extends CreateRecord
{
    protected static string $resource = PlanPromocionResource::class;

    protected static ?string $title = 'Nuevo plan del proveedor';

    protected static bool $canCreateAnother = false;

    protected Width|string|null $maxContentWidth = Width::Full;

    /**
     * El plan y sus líneas entran por GuardarPlanPromocion (cada línea, una promoción).
     *
     * @param array<string, mixed> $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $usuario = Acceso::usuario() ?? abort(403);

        try {
            $plan = app(GuardarPlanPromocion::class)->ejecutar(null, PlanPromocionForm::datos($data), $usuario);
            // A las preventas pendientes con stock infinito que cumplen una línea se les agrega la bonificación.
            $preventas = app(PreventasConStockInfinito::class)->delPlan($plan, $usuario);

            if ($preventas !== []) {
                Notification::make()
                    ->title(count($preventas) === 1 ? 'Se le agregó la bonificación a 1 preventa' : 'Se le agregó la bonificación a '.count($preventas).' preventas')
                    ->body('Preventas pendientes con stock infinito que cumplen el plan: '.PreventasConStockInfinito::nombrar($preventas).'. Queda en la bitácora de su manifiesto.')
                    ->success()
                    ->send();
            }

            return $plan;
        } catch (ReglaNegocioException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            $this->halt();
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
