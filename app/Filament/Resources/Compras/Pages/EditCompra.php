<?php

declare(strict_types=1);

namespace App\Filament\Resources\Compras\Pages;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\RegistrarCompra;
use App\Filament\Resources\Compras\CompraResource;
use App\Filament\Resources\Compras\Schemas\CompraForm;
use App\Filament\Support\Acceso;
use App\Models\Bodega;
use App\Models\Compra;
use App\Models\Proveedor;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Corregir la compra que está por validar (2026-12-21): el mismo formulario
 * de Registrar, lleno con lo que trae (compras.borrador). La validada ya no
 * se edita (CompraPolicy::update).
 */
class EditCompra extends EditRecord
{
    protected static string $resource = CompraResource::class;

    protected static ?string $title = 'Editar compra';

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        $compra = $this->getRecord();

        if (! $compra instanceof Compra) {
            return $data;
        }

        [$lineas, $habia, $sinIsv] = RegistrarCompra::delBorrador($compra);
        $conteos = [];

        foreach ($habia as $producto => $presentaciones) {
            foreach ($presentaciones as $presentacion => $cantidad) {
                $conteos['p'.$producto]['r'.$presentacion] = $cantidad;
            }
        }

        return [
            ...$data,
            'fecha'   => $compra->fecha->toDateString(),
            'lineas'  => $lineas,
            'conteos' => $conteos,
            'sin_isv' => $sinIsv,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $usuario = Acceso::usuario() ?? abort(403);

        if (! $record instanceof Compra) {
            abort(404);
        }

        $bodegaId = $usuario->veTodasLasBodegas() ? $data['bodega_id'] ?? $record->bodega_id : $record->bodega_id;
        $bodega = is_numeric($bodegaId) ? Bodega::query()->find((int) $bodegaId) : null;

        if (! $bodega instanceof Bodega) {
            Notification::make()->title('Escoja la bodega a la que entra la compra')->danger()->send();

            $this->halt();
        }

        try {
            return app(RegistrarCompra::class)->guardar(
                $bodega,
                Proveedor::query()->findOrFail($data['proveedor_id'] ?? null),
                CompraForm::lineas($data),
                $usuario,
                is_string($data['factura_proveedor'] ?? null) ? $data['factura_proveedor'] : null,
                filled($data['fecha'] ?? null) ? Carbon::parse((string) $data['fecha']) : null,
                is_string($data['notas'] ?? null) ? $data['notas'] : null,
                CompraForm::conteos($data),
                $record,
                CompraForm::totalFactura($data),
                CompraForm::sinIsv($data),
            );
        } catch (ReglaNegocioException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            $this->halt();
        }
    }

    /**
     * "Guardar cambios" va en la barra de abajo con el total (LineasCompra).
     *
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            $this->getCancelFormAction(),
        ];
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getSavedNotificationTitle(): ?string
    {
        return 'Compra guardada, sigue por validar';
    }

    protected function getRedirectUrl(): string
    {
        return CompraResource::getUrl('view', ['record' => $this->getRecord()]);
    }
}
