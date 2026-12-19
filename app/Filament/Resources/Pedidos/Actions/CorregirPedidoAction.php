<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Actions;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\CorregirPedido;
use App\Filament\Support\Acceso;
use App\Models\Pedido;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

/**
 * Corregir un pedido ya validado (por imprimir o impreso) cuando avisan de un
 * error: quitar lo que no va, cambiar cantidades o agregar un producto que
 * no venía. Vuelve a Por imprimir. Antes de imprimir también se cambia
 * ahí si es al contado o a crédito (si solo cambia eso, no es corrección).
 *
 * Si ya se imprimió, su factura queda ANULADA (con el motivo, que se pide
 * aquí) y al reimprimir sale una factura nueva que la sustituye.
 * Un impreso solo se corrige el día de su factura (PedidoPolicy::corregir);
 * después sale Devolución (DevolucionAction).
 */
final class CorregirPedidoAction
{
    public static function make(): Action
    {
        return Action::make('corregir')
            ->label('Corregir')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->authorize('corregir')
            ->modalHeading(fn (Pedido $record): string => "Corregir · {$record->numero} · {$record->cliente->nombre}")
            ->modalDescription(fn (Pedido $record): string => $record->factura !== null
                ? "Se imprimió hoy con la factura N° {$record->factura->numero}: al guardar queda ANULADA (retírela al cliente) y al reimprimir sale otra. Solo se corrige hoy; desde mañana lo que devuelvan va como devolución. Cambie lo que sale con − y + o «No hay»."
                : 'Cambie lo que sale con − y + o «No hay», o agregue un producto. Sigue Validado.')
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel('Guardar corrección')
            ->fillForm(fn (Pedido $record): array => [
                ...LineasPedido::datos($record),
                // 0 / 1, como lo manda el botón (con true / false no pasa la validación).
                'a_credito' => (int) $record->a_credito,
            ])
            ->schema(fn (Pedido $record): array => [
                CondicionDePagoAction::campo($record),
                ...LineasPedido::schema(),
                Textarea::make('motivo')
                    ->label('Motivo de la corrección')
                    ->placeholder('Ej. no había 2 cajas de aceite')
                    ->helperText('Queda en el historial como motivo de la anulación de la factura.')
                    ->rows(2)
                    ->maxLength(200)
                    ->required()
                    ->visible($record->factura !== null),
            ])
            ->action(function (array $data, Pedido $record): void {
                $usuario = Acceso::usuario();

                if ($usuario === null) {
                    return;
                }

                $anulada = $record->factura;
                $motivo = is_string($data['motivo'] ?? null) ? $data['motivo'] : null;
                $aCredito = CondicionDePagoAction::marcado($data, $record);
                $cambiaCondicion = $aCredito !== $record->a_credito;

                try {
                    $pedido = app(CorregirPedido::class)->ejecutar($record, LineasPedido::cantidades($data, $record), $usuario, $motivo, LineasPedido::nuevas($data), LineasPedido::aperturas($data), aCredito: $aCredito);
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title($anulada !== null
                        ? "Pedido {$pedido->numero} corregido: queda para reimprimir"
                        : "Pedido {$pedido->numero} corregido")
                    ->body(($anulada !== null ? "La factura N° {$anulada->numero} quedó ANULADA: retírela al cliente. " : '').($cambiaCondicion ? ($pedido->a_credito ? 'Pasó a crédito. ' : 'Pasó a contado. ') : '').'Total para el cliente: '.lempiras($pedido->total))
                    ->success()
                    ->actions([ImprimirPedidoAction::enNotificacion($pedido)])
                    ->send();

                $record->refresh();
                $record->unsetRelation('factura');
            });
    }
}
