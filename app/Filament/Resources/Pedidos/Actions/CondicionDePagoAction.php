<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Actions;

use App\Domain\Creditos\CambiarCondicion;
use App\Domain\Creditos\CuentaDelCliente;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Models\Pedido;
use Filament\Actions\Action;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * "Pasar a crédito" / "Pasar a contado": bodega o administración cambia la
 * condición de pago de un pedido antes de imprimir su factura (pendiente o
 * por imprimir). Lo hace App\Domain\Creditos\CambiarCondicion.
 *
 * campo() es el mismo cambio dentro de los modales de Validar y Corregir:
 * viene marcado como lo dejó el vendedor y, ya impresa la factura, bloqueado.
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
                : 'La factura sale a crédito, con '.CuentaDelCliente::PLAZO.' días para pagar. Mientras deba, al cliente solo se le vende al contado.')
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

    /**
     * «Contado / Crédito» en los modales de Validar y Corregir. Viene como lo
     * marcó el vendedor; con la factura ya impresa sale bloqueado (no se
     * cambia y no se manda).
     */
    public static function campo(Pedido $pedido): ToggleButtons
    {
        $sePuede = Gate::allows('cambiarCondicion', $pedido);

        return ToggleButtons::make('a_credito')
            ->label('Condición de pago')
            ->boolean()
            ->options([0 => 'Contado', 1 => 'Crédito'])
            ->icons([0 => Heroicon::OutlinedBanknotes, 1 => Heroicon::OutlinedCalendarDays])
            ->colors([0 => 'success', 1 => 'warning'])
            ->inline()
            ->disabled(! $sePuede)
            ->helperText($sePuede
                ? 'Viene como lo marcó el vendedor; cámbielo si hace falta. A crédito: '.CuentaDelCliente::PLAZO.' días para pagar y, mientras deba, solo se le vende al contado.'
                : 'La factura ya se imprimió: la condición de pago ya no se cambia.');
    }

    /**
     * Lo que quedó marcado en el modal; si el campo no vino (bloqueado), como
     * estaba.
     *
     * @param array<string, mixed> $data
     */
    public static function marcado(array $data, Pedido $pedido): bool
    {
        return filter_var($data['a_credito'] ?? $pedido->a_credito, FILTER_VALIDATE_BOOLEAN);
    }
}
