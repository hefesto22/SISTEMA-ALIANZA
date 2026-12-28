<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Actions;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\RegresarAPendiente;
use App\Filament\Support\Acceso;
use App\Models\Pedido;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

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
     * que nunca se han impreso. Si es uno solo, ya viene marcado. La lista
     * la dibuja filament/pedidos/regresar-lista; el botón del modal dice
     * cuántos regresan (Alpine.store('regresarPendientes')) y sin ninguno
     * marcado no se puede.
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
            ->modalIconColor('warning')
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel('Regresar a pendiente')
            ->modalSubmitAction(fn (Action $action): Action => $action
                ->label(new HtmlString('<span x-data x-text="$store.regresarPendientes?.boton ?? \'Regresar a pendiente\'">Regresar a pendiente</span>'))
                ->icon(Heroicon::OutlinedArrowUturnLeft)
                ->color('warning')
                ->extraAttributes(['x-bind:disabled' => "(typeof isProcessing !== 'undefined' && isProcessing) || (\$store.regresarPendientes?.vacio ?? true)"]))
            ->fillForm(function (array $arguments) use ($ids): array {
                $pedidos = self::pedidos($ids($arguments));

                return [self::PEDIDOS => count($pedidos) === 1 ? [$pedidos[0]['id']] : []];
            })
            ->schema(fn (array $arguments): array => [self::campoPedidos(self::pedidos($ids($arguments)))])
            ->action(function (array $data, array $arguments) use ($ids): void {
                $sePueden = array_column(self::pedidos($ids($arguments)), 'id');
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
     * Los que nunca se han impreso, del más viejo al más nuevo: número,
     * cliente, vendedor, cuántos productos, total y sus marcas (promoción
     * aparte, bonificación extra, a crédito).
     *
     * @param list<int> $ids
     *
     * @return list<array{id: int, numero: string, cliente: string, vendedor: string, productos: int, total: float, aparte: bool, extra: bool, credito: bool, buscar: string}>
     */
    public static function pedidos(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $lista = [];

        $pedidos = Pedido::query()
            ->whereKey($ids)
            ->whereDoesntHave('facturas')
            ->with(['cliente:id,nombre', 'vendedor:id,name,codigo'])
            ->withCount(['items as productos' => fn (Builder $q): Builder => $q->where('bonificacion', false)])
            ->orderBy('fecha')
            ->orderBy('id')
            ->get();

        foreach ($pedidos as $pedido) {
            $numero = $pedido->numero ?? '#'.$pedido->id;
            $cliente = $pedido->cliente->nombre;
            $vendedor = $pedido->vendedor->name;

            $lista[] = [
                'id'        => $pedido->id,
                'numero'    => $numero,
                'cliente'   => $cliente,
                'vendedor'  => $vendedor,
                'productos' => (int) $pedido->getAttribute('productos'),
                'total'     => round((float) $pedido->total, 2),
                'aparte'    => $pedido->promocion_aparte,
                'extra'     => $pedido->bonificacion_extra,
                'credito'   => $pedido->a_credito,
                'buscar'    => Str::lower(Str::ascii("{$numero} {$cliente} {$vendedor}")),
            ];
        }

        return $lista;
    }

    /**
     * @param list<array{id: int, numero: string, cliente: string, vendedor: string, productos: int, total: float, aparte: bool, extra: bool, credito: bool, buscar: string}> $pedidos
     */
    private static function campoPedidos(array $pedidos): ViewField
    {
        return ViewField::make(self::PEDIDOS)
            ->view('filament.pedidos.regresar-lista')
            ->viewData(['pedidos' => $pedidos])
            ->hiddenLabel()
            ->required()
            ->validationMessages(['required' => 'Marque al menos un pedido.']);
    }

    private static function explicacion(): string
    {
        return 'Regresa tal cual se validó: lo que sale de cada producto pasa a ser lo pedido, con los mismos precios (y la promoción aparte, si la llevaba). La existencia que el sistema descontó al validar se devuelve (en la bodega no se mueve nada). Sigue en su manifiesto y con su fecha: se edita en Pendiente y se vuelve a validar. Lo impreso no se regresa.';
    }
}
