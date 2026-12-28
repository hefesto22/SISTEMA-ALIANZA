<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Actions;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\RegresarAPendiente;
use App\Filament\Support\Acceso;
use App\Models\Pedido;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * «Regresar a pendiente» (2026-12-28, pedido del cliente: en bodega se
 * equivocan seguido al validar): un pedido validado que todavía no se
 * imprimió regresa a Pendiente tal cual se validó, para seguirlo editando
 * y volverlo a validar (RegresarAPendiente). Reemplaza a Corregir en los
 * validados: Corregir queda solo para lo impreso.
 *
 *  - make(): uno, desde «Más» en la lista y arriba en el pedido.
 *  - modal(): el botón de un cuadro de Validado; se escogen cuáles.
 */
final class RegresarAPendienteAction
{
    public const PEDIDOS = 'pedidos';

    public static function make(): Action
    {
        return Action::make('regresarAPendiente')
            ->label('Regresar a pendiente')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('warning')
            ->authorize('regresarAPendiente')
            ->requiresConfirmation()
            ->modalHeading(fn (Pedido $record): string => "¿Regresar a pendiente el pedido {$record->numero}?")
            ->modalDescription(self::explicacion())
            ->modalSubmitActionLabel('Regresar a pendiente')
            ->action(function (Pedido $record): void {
                self::ejecutar([$record->id]);
            });
    }

    /**
     * Los que se pueden escoger son los de $ids (lo que se ve en el cuadro)
     * que nunca se han impreso. Si es uno solo, ya viene marcado.
     *
     * @param Closure(array<string, mixed>): list<int> $ids
     */
    public static function modal(Action $action, Closure $ids): Action
    {
        return $action
            ->label('Regresar a pendiente')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('warning')
            ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitActionLabel('Regresar a pendiente')
            ->fillForm(function (array $arguments) use ($ids): array {
                $opciones = self::opciones($ids($arguments));

                return [self::PEDIDOS => count($opciones) === 1 ? array_map(strval(...), array_keys($opciones)) : []];
            })
            ->schema(function (array $arguments) use ($ids): array {
                $opciones = self::opciones($ids($arguments));

                return [
                    CheckboxList::make(self::PEDIDOS)
                        ->label('¿Cuáles regresan a pendiente?')
                        ->helperText(self::explicacion())
                        ->options($opciones)
                        ->required()
                        ->validationMessages(['required' => 'Marque al menos un pedido.'])
                        ->bulkToggleable(count($opciones) > 1)
                        ->searchable(count($opciones) > 8),
                ];
            })
            ->action(function (array $data, array $arguments) use ($ids): void {
                $sePueden = array_keys(self::opciones($ids($arguments)));
                $escogidos = array_map(intval(...), array_filter((array) ($data[self::PEDIDOS] ?? []), is_numeric(...)));

                self::ejecutar(array_values(array_intersect($sePueden, $escogidos)));
            });
    }

    /**
     * Regresa cada uno (del más viejo al más nuevo) y avisa cuántos; los que
     * no se pudieron, con el motivo.
     *
     * @param list<int> $ids
     */
    public static function ejecutar(array $ids): void
    {
        $usuario = Acceso::usuario();

        if ($usuario === null || $ids === []) {
            Notification::make()->title('No se regresó ningún pedido')->warning()->send();

            return;
        }

        $regresados = [];
        $errores = [];

        foreach (Pedido::query()->whereKey($ids)->orderBy('fecha')->orderBy('id')->get() as $pedido) {
            if (Gate::forUser($usuario)->denies('regresarAPendiente', $pedido)) {
                $errores[] = "El pedido {$pedido->numero} no se puede regresar a pendiente.";

                continue;
            }

            try {
                app(RegresarAPendiente::class)->ejecutar($pedido, $usuario);
                $regresados[] = (string) $pedido->numero;
            } catch (ReglaNegocioException $e) {
                $errores[] = $e->getMessage();
            }
        }

        if ($regresados !== []) {
            Notification::make()
                ->title(count($regresados) === 1 ? "El pedido {$regresados[0]} regresó a pendiente" : count($regresados).' pedidos regresaron a pendiente')
                ->body((count($regresados) === 1 ? '' : implode(', ', $regresados).'. ').'Están en la pestaña Pendiente, tal cual se validaron: ahí se editan y se vuelven a validar.')
                ->success()
                ->send();
        }

        if ($errores !== []) {
            Notification::make()->title('No se regresaron')->body(implode(' ', $errores))->danger()->persistent()->send();
        }
    }

    /**
     * [id => "OCO-000335 · PULPERIA PINEDA MARY · L 1,093.67"], del más viejo
     * al más nuevo; los que nunca se han impreso.
     *
     * @param list<int> $ids
     *
     * @return array<int, string>
     */
    public static function opciones(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $opciones = [];

        $pedidos = Pedido::query()
            ->whereKey($ids)
            ->whereDoesntHave('facturas')
            ->with('cliente:id,nombre')
            ->orderBy('fecha')
            ->orderBy('id')
            ->get(['id', 'numero', 'cliente_id', 'total', 'promocion_aparte']);

        foreach ($pedidos as $pedido) {
            $opciones[$pedido->id] = ($pedido->numero ?? '#'.$pedido->id).' · '.$pedido->cliente->nombre.' · '.lempiras($pedido->total).($pedido->promocion_aparte ? ' · promoción aparte' : '');
        }

        return $opciones;
    }

    private static function explicacion(): string
    {
        return 'Regresa tal cual se validó: lo que sale de cada producto pasa a ser lo pedido, con los mismos precios (y la promoción aparte, si la llevaba), y lo que salió vuelve a la bodega. Después se edita en Pendiente y se vuelve a validar. Lo impreso no se regresa.';
    }
}
