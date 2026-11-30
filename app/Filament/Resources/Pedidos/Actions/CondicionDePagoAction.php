<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Actions;

use App\Domain\Creditos\CambiarCondicion;
use App\Domain\Creditos\CuentaDelCliente;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Models\Pedido;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * "Pasar a crédito" / "Pasar a contado": bodega o administración cambia la
 * condición de pago de un pedido antes de imprimir su factura (pendiente o
 * por imprimir). Lo hace App\Domain\Creditos\CambiarCondicion.
 */
final class CondicionDePagoAction
{
    public static function make(): Action
    {
        return Action::make('condicionDePago')
            ->label(fn (Pedido $record): string => $record->a_credito ? 'Pasar a contado' : 'Pasar a crédito')
            ->icon(fn (Pedido $record): Heroicon => $record->a_credito ? Heroicon::OutlinedBanknotes : Heroicon::OutlinedCalendarDays)
            ->color('gray')
            ->outlined()
            ->visible(fn (Pedido $record): bool => Gate::allows('cambiarCondicion', $record))
            ->requiresConfirmation()
            ->modalHeading(fn (Pedido $record): string => $record->a_credito ? "¿Pasar el pedido {$record->numero} a contado?" : "¿Pasar el pedido {$record->numero} a crédito?")
            ->modalDescription(fn (Pedido $record): string => $record->a_credito
                ? 'La factura sale al contado: se cobra al entregar.'
                : 'La factura sale a crédito, con '.CuentaDelCliente::PLAZO.' días para pagar. Mientras deba, al cliente no se le vende otra vez.')
            ->modalSubmitActionLabel(fn (Pedido $record): string => $record->a_credito ? 'Pasar a contado' : 'Pasar a crédito')
            ->action(function (Pedido $record): void {
                try {
                    $pedido = app(CambiarCondicion::class)->ejecutar($record, ! $record->a_credito);
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title('No se cambió')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }

                $record->refresh();

                Notification::make()
                    ->title("Pedido {$pedido->numero}: ".($pedido->a_credito ? 'a crédito ('.CuentaDelCliente::PLAZO.' días)' : 'al contado'))
                    ->success()
                    ->send();
            });
    }
}
