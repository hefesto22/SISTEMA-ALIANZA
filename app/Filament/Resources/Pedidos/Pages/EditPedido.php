<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Pages;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\CambiosDeLineas;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\VentaEnBodega;
use App\Enums\AccionBitacora;
use App\Filament\Resources\Pedidos\PedidoResource;
use App\Filament\Resources\Pedidos\Schemas\PedidoForm;
use App\Filament\Support\Acceso;
use App\Models\Bitacora;
use App\Models\Pedido;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditPedido extends EditRecord
{
    protected static string $resource = PedidoResource::class;

    /**
     * Guardar va en una transacción con el pedido bloqueado (beforeValidate):
     * si bodega lo está validando, uno espera al otro.
     */
    protected ?bool $hasDatabaseTransactions = true;

    /**
     * Lo que pedía antes de guardar (beforeValidate), para anotar en la
     * bitácora qué cambió de cada producto.
     *
     * @var array<int, array{cantidad: int, unitario: float}>
     */
    private array $pedia = [];

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    /**
     * Arriba, el número del pedido (la pestaña del navegador sigue diciendo
     * "Editar COP-…"); debajo, cómo va y de qué día. Canvas «Pedidos
     * compacto», «Pedidos · en el celular» (2026-12-09).
     */
    public function getHeading(): string
    {
        $pedido = $this->getRecord();

        return $pedido instanceof Pedido ? (string) $pedido->numero : '';
    }

    public function getSubheading(): ?string
    {
        $pedido = $this->getRecord();

        if (! $pedido instanceof Pedido) {
            return null;
        }

        $dia = match (true) {
            $pedido->fecha->isToday()     => 'hoy, '.$pedido->fecha->format('d/m'),
            $pedido->fecha->isYesterday() => 'ayer, '.$pedido->fecha->format('d/m'),
            default                       => 'del '.$pedido->fecha->format('d/m/Y'),
        };

        return $pedido->estado->getLabel().' · '.$dia.' · bodega lo confirma al validar';
    }

    /**
     * Antes de guardar, el pedido queda bloqueado y se revisa que siga
     * pendiente: si bodega lo validó mientras se editaba, no se guarda (si
     * no, una línea nueva se cobraría sin que bodega la haya despachado).
     */
    protected function beforeValidate(): void
    {
        $actual = Pedido::query()->lockForUpdate()->find($this->getRecord()->getKey());
        $this->pedia = $actual === null ? [] : CambiosDeLineas::pide($actual);

        if ($actual === null || ! $actual->estaPendiente()) {
            Notification::make()
                ->title('Este pedido ya no se puede editar')
                ->body('Bodega ya lo validó'.($actual !== null ? " (está {$actual->estado->getLabel()})" : '').'. Si hay que cambiar algo, bodega lo corrige.')
                ->danger()
                ->persistent()
                ->send();

            $this->halt(shouldRollbackDatabaseTransaction: true);
        }
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $usuario = Acceso::usuario();

        // Solo administración puede mover un pedido de bodega o de vendedor.
        if ($usuario !== null && ! $usuario->veTodasLasBodegas()) {
            unset($data['bodega_id']);

            if ($usuario->esVendedor()) {
                unset($data['vendedor_id']);
                $data = PedidoForm::marcarFueraDeRuta($data, $usuario);
            }
        }

        // Al cliente que no tenía RTN ni DNI con su nombre se le guardan los que dio.
        try {
            $data = PedidoForm::guardarDatosParaFacturar($data);
        } catch (ReglaNegocioException $e) {
            Notification::make()
                ->title('Faltan los datos para facturar')
                ->body($e->getMessage())
                ->danger()
                ->persistent()
                ->send();

            $this->halt(shouldRollbackDatabaseTransaction: true);
        }

        $pedido = $this->getRecord();

        // Venta en bodega o no, y el descuento, según el vendedor y el cliente que quedan.
        return VentaEnBodega::datos([
            ...$data,
            'vendedor_id' => $data['vendedor_id'] ?? ($pedido instanceof Pedido ? $pedido->vendedor_id : null),
            'cliente_id'  => $data['cliente_id'] ?? ($pedido instanceof Pedido ? $pedido->cliente_id : null),
        ]);
    }

    /**
     * Se recalcula con los precios de hoy. La venta en bodega (que quedó
     * pendiente porque no se pudo validar) se intenta validar otra vez.
     */
    protected function afterSave(): void
    {
        /** @var Pedido $pedido */
        $pedido = $this->getRecord();

        app(RecalcularPedido::class)->ejecutar($pedido, preciosVigentes: true);

        Bitacora::anotar($pedido->manifiesto_id, AccionBitacora::Cambio, Bitacora::delPedido($pedido).' · '.lempiras($pedido->total), pedidoId: $pedido->id, cambios: CambiosDeLineas::entre($this->pedia, CambiosDeLineas::pide($pedido)));

        if ($pedido->en_bodega) {
            CreatePedido::validarVentaEnBodega($pedido);
        }
    }

    /**
     * "Guardar cambios" va en la barra de abajo con el total (PedidoForm).
     *
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            $this->getCancelFormAction(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
