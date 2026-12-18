<?php

declare(strict_types=1);

namespace App\Filament\Resources\PlanesPromocion\Pages;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\PreventasConStockInfinito;
use App\Domain\Promociones\GuardarPlanPromocion;
use App\Filament\Resources\PlanesPromocion\PlanPromocionResource;
use App\Filament\Resources\PlanesPromocion\Schemas\PlanPromocionForm;
use App\Filament\Support\Acceso;
use App\Models\PlanPromocion;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Model;

class EditPlanPromocion extends EditRecord
{
    protected Width|string|null $maxContentWidth = Width::Full;

    protected static string $resource = PlanPromocionResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make()->label('Ver avance'),
            DeleteAction::make(),
        ];
    }

    /**
     * Una fila por cada línea (promoción) del plan, con su reparto por bodega.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $plan = $this->getRecord();

        return $plan instanceof PlanPromocion ? PlanPromocionForm::llenar($plan, $data) : $data;
    }

    /**
     * Lo ya regalado de cada línea sigue contando para su tope.
     *
     * @param array<string, mixed> $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $usuario = Acceso::usuario() ?? abort(403);

        if (! $record instanceof PlanPromocion) {
            abort(404);
        }

        try {
            $plan = app(GuardarPlanPromocion::class)->ejecutar($record, PlanPromocionForm::datos($data), $usuario);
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
