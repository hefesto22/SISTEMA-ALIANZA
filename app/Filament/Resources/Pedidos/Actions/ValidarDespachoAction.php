<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Actions;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\ModoInventario;
use App\Domain\Pedidos\ValidarDespacho;
use App\Enums\PrecioAlDespachar;
use App\Filament\Support\Acceso;
use App\Models\Configuracion;
use App\Models\Pedido;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Bodega revisa el pedido línea por línea: lo que no hay se marca "No hay",
 * lo que no alcanzó se baja y, si el cliente pidió más, se sube; también puede
 * agregar un producto que no venía en el pedido. Al confirmar, el
 * pedido se recalcula (precio según Configuración), sale de la existencia
 * de la bodega y queda Por imprimir. Arriba sale si es al contado o a
 * crédito, como lo marcó el vendedor, y ahí mismo se cambia.
 *
 * Siempre sale «La promoción se valida aparte» (apagado; no en la
 * bonificación extra): prendido, el pedido sale sin la promoción (sin
 * regalos ni descuento de promoción) porque se registra aparte, a mano
 * (2026-12-23).
 *
 * Las líneas quitadas no se borran del pedido: quedan con "sale 0" para que
 * se sepa qué faltó (en la impresión salen tachadas).
 */
final class ValidarDespachoAction
{
    public static function make(): Action
    {
        return Action::make('validarDespacho')
            ->label('Validar')
            ->icon(Heroicon::OutlinedClipboardDocumentCheck)
            ->color('success')
            ->authorize('validar')
            ->modalHeading(fn (Pedido $record): string => "Validar · {$record->numero} · {$record->cliente->nombre}")
            ->modalDescription(fn (Pedido $record): string => self::descripcion($record))
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel('Validar')
            ->fillForm(fn (Pedido $record): array => [
                ...LineasPedido::datos($record, segunExistencia: true),
                // 0 / 1, como lo manda el botón (con true / false no pasa la validación).
                'a_credito'        => (int) $record->a_credito,
                'promocion_aparte' => $record->promocion_aparte,
            ])
            ->schema(fn (Pedido $record): array => [
                CondicionDePagoAction::campo($record),
                self::promocionAparte($record),
                ...LineasPedido::schema(paraValidar: true),
            ])
            ->action(function (array $data, Pedido $record): void {
                $usuario = Acceso::usuario();

                if ($usuario === null) {
                    return;
                }

                try {
                    $pedido = app(ValidarDespacho::class)->ejecutar(
                        $record,
                        LineasPedido::cantidades($data, $record),
                        $usuario,
                        LineasPedido::nuevas($data),
                        LineasPedido::aperturas($data),
                        aCredito: CondicionDePagoAction::marcado($data, $record),
                        promocionAparte: array_key_exists('promocion_aparte', $data) ? (bool) $data['promocion_aparte'] : null,
                    );
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()
                    ->title("Pedido {$pedido->numero} validado: queda por imprimir")
                    ->body('Total para el cliente: '.lempiras($pedido->total).($pedido->a_credito ? ', a crédito' : ', al contado').'. '.LineasPedido::incompletas($pedido))
                    ->success()
                    ->actions([ImprimirPedidoAction::enNotificacion($pedido)])
                    ->send();

                $record->refresh();
            });
    }

    /**
     * «La promoción se valida aparte»: en todo pedido (menos la bonificación
     * extra, que ya va sin promociones), porque la promoción puede salir al
     * validar aunque la preventa no la trajera. Apagado de entrada.
     */
    private static function promocionAparte(Pedido $pedido): Toggle
    {
        return Toggle::make('promocion_aparte')
            ->label('La promoción se valida aparte')
            ->helperText('Prendido, este pedido sale sin promoción (sin regalos ni descuento de promoción): la promoción se registra aparte, a mano.')
            ->default(false)
            ->visible(! $pedido->bonificacion_extra);
    }

    private static function descripcion(Pedido $pedido): string
    {
        $configuracion = Configuracion::actual();

        $precio = $configuracion->precio_al_despachar === PrecioAlDespachar::Pedido
            ? 'Se cobra el precio del pedido (el de hoy si quedaría bajo el costo)'
            : 'Se cobran los precios de hoy';

        $existencia = ModoInventario::controla($pedido->bodega_id)
            ? ' Ya viene ajustado a lo que hay.'
            : '';

        $conInfinito = $pedido->items()->whereHas('producto', fn (Builder $producto): Builder => $producto->sinLimiteEn($pedido->bodega_id))->exists();

        $descuenta = match (true) {
            ModoInventario::stockInfinito($pedido->bodega_id) => 'La bodega está con stock infinito: no se descuenta nada',
            $conInfinito                                      => 'Al validar se descuenta de la bodega (lo de stock infinito no)',
            default                                           => 'Al validar se descuenta de la bodega',
        };

        return "Revise lo que sale de cada producto; si algo no hay o no alcanza, cámbielo ahí mismo con − y + o «No hay».{$existencia} {$precio}. {$descuenta} y el pedido pasa a Validado (listo para imprimir).";
    }
}
