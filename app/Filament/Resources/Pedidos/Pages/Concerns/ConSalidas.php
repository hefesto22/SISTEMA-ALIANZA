<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Pages\Concerns;

use App\Domain\Cargas\Salidas;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\EstadoPedido;
use App\Filament\Resources\Cargas\CargaResource;
use App\Filament\Resources\Pedidos\Actions\ReimprimirAction;
use App\Filament\Support\Acceso;
use App\Filament\Support\HojasDeSalida;
use App\Models\Bodega;
use App\Models\Carga;
use App\Models\Factura;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Gate;

/**
 * Las salidas en Pedidos → Impreso (App\Domain\Cargas\Salidas; 2026-12-19,
 * pedido del cliente): «Nueva salida» arriba (escoger las facturas impresas
 * que van en el camión, por ruta, por vendedor o una por una, de uno o
 * varios manifiestos) y, por cada salida en ruta, una tarjeta
 * (resources/views/filament/pedidos/salidas.blade.php) con sus Hojas
 * (tabulado, sublista de facturas y hoja de cobro), Imprimir facturas
 * (escoger cuáles de las suyas salen otra vez, con la vista previa;
 * 2026-12-28), Cambiar facturas (para ir agregando durante el día o quitar
 * la que no salió) y Liquidar (su propio cuadre).
 */
trait ConSalidas
{
    /** Las salidas en ruta de esta vista (se arman una vez por petición). */
    private ?array $salidasEnRuta = null;

    /**
     * «Nueva salida» (arriba, en la pestaña Impreso).
     */
    protected function nuevaSalidaAccion(): Action
    {
        return Action::make('nuevaSalida')
            ->label('Nueva salida')
            ->icon(Heroicon::OutlinedTruck)
            ->modalHeading('Nueva salida')
            ->modalDescription('Marque las facturas impresas que van en el camión: por ruta, por vendedor o una por una. Puede mezclar manifiestos; durante el día se le agregan más con «Cambiar facturas».')
            ->modalIcon(Heroicon::OutlinedTruck)
            ->modalWidth(Width::SevenExtraLarge)
            ->modalSubmitActionLabel('Crear salida')
            ->fillForm(fn (): array => ['bodega_id' => $this->bodegaDeSalida(null), 'facturas' => []])
            ->schema(fn (): array => $this->camposDeSalida(null))
            ->action(function (array $data, Action $action): void {
                $usuario = Acceso::usuario();
                $bodega = $this->bodegaDeSalida($data['bodega_id'] ?? null);

                if ($usuario === null || $bodega === null) {
                    return;
                }

                try {
                    $salida = app(Salidas::class)->crear($usuario, $bodega, (array) ($data['facturas'] ?? []));
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                $resumen = Salidas::resumen($salida);
                $this->salidasEnRuta = null;

                Notification::make()
                    ->title("{$salida->nombre()} en ruta: ".self::facturasDeSalida($resumen['facturas']).' · '.lempiras($resumen['total']))
                    ->body('Saque el tabulado y la hoja de cobro con «Hojas». Cuando regrese el camión, «Liquidar».')
                    ->success()
                    ->send();
            })
            ->visible(fn (): bool => $this->activeTab === EstadoPedido::Impreso->value && Gate::allows('create', Carga::class));
    }

    /**
     * «Cambiar facturas» de una salida en ruta (argumento salida): quedan las marcadas.
     */
    public function cambiarSalidaAction(): Action
    {
        return Action::make('cambiarSalida')
            ->modalHeading(fn (array $arguments): string => 'Cambiar facturas · '.($this->salida($arguments)?->nombre() ?? ''))
            ->modalDescription('Marque las que van en esta salida: las nuevas entran y las que desmarque regresan a su manifiesto (no salieron).')
            ->modalIcon(Heroicon::OutlinedTruck)
            ->modalWidth(Width::SevenExtraLarge)
            ->modalSubmitActionLabel('Guardar')
            ->fillForm(function (array $arguments): array {
                $salida = $this->salida($arguments);

                return ['facturas' => $salida === null ? [] : Salidas::idsDe($salida)];
            })
            ->schema(fn (array $arguments): array => $this->camposDeSalida($this->salida($arguments)))
            ->action(function (array $data, array $arguments, Action $action): void {
                $usuario = Acceso::usuario();
                $salida = $this->salida($arguments);

                if ($usuario === null || $salida === null) {
                    return;
                }

                try {
                    $cambio = app(Salidas::class)->cambiar($salida, $usuario, (array) ($data['facturas'] ?? []));
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                $this->salidasEnRuta = null;
                $partes = array_filter([
                    $cambio['entran'] > 0 ? 'entraron '.$cambio['entran'] : null,
                    $cambio['salen'] > 0 ? 'regresaron '.$cambio['salen'].' a su manifiesto' : null,
                ]);

                Notification::make()
                    ->title($cambio['borrada'] ? "{$salida->nombre()} se quitó: ya no lleva facturas" : $salida->nombre().': '.($partes === [] ? 'sin cambios' : implode(' y ', $partes)))
                    ->success()
                    ->send();
            })
            ->visible(fn (): bool => Gate::allows('create', Carga::class));
    }

    /**
     * «Imprimir facturas» de una salida en ruta (argumento salida): el modal
     * de reimprimir (ReimprimirAction) con solo las facturas que van en ella,
     * para imprimir una, varias o todas, viendo cómo van a salir. Salen como
     * copia (2026-12-28, pedido del cliente: «un botón que diga imprimir
     * facturas de esta ruta, con vista previa, y que seleccione cuáles»).
     */
    public function imprimirSalidaAction(): Action
    {
        return ReimprimirAction::modal(Action::make('imprimirSalida'), fn (array $arguments): array => $this->pedidosDeLaSalida($arguments))
            ->label('Imprimir facturas')
            ->visible(fn (): bool => Acceso::puede('Validar:Pedido'))
            ->modalHeading(fn (array $arguments): string => 'Imprimir facturas · '.($this->salida($arguments)?->nombre() ?? ''))
            ->modalDescription(fn (array $arguments): string => 'Las que van en esta salida · '.self::facturasDeSalida(count($this->pedidosDeLaSalida($arguments))).'. Marque una, varias o todas.');
    }

    /**
     * Las hojas de una salida (argumento salida).
     */
    public function hojasSalidaAction(): Action
    {
        return HojasDeSalida::accion('hojasSalida', fn (array $arguments): ?Carga => $this->salida($arguments));
    }

    /**
     * «Liquidar» de una salida (argumento salida): abre la pantalla de liquidar.
     */
    public function liquidarSalidaAction(): Action
    {
        return Action::make('liquidarSalida')
            ->visible(fn (): bool => Gate::allows('create', Carga::class))
            ->action(function (array $arguments): void {
                $salida = $this->salida($arguments);

                if ($salida === null || ! $salida->enRuta()) {
                    Notification::make()->title('Esa salida ya se liquidó')->warning()->send();

                    return;
                }

                $this->redirect(CargaResource::getUrl('liquidar', ['record' => $salida]));
            });
    }

    /**
     * Para resources/views/filament/pedidos/salidas.blade.php: las salidas en
     * ruta (en la pestaña Impreso).
     *
     * @return array{salidas: list<array<string, mixed>>, cambia: bool, imprime: bool, veTodo: bool}
     */
    protected function datosDeSalidas(): array
    {
        $usuario = Acceso::usuario();

        if ($this->salidasEnRuta === null) {
            $this->salidasEnRuta = [];

            if ($usuario !== null && $this->activeTab === EstadoPedido::Impreso->value) {
                $bodega = Acceso::veTodo() && ctype_digit((string) $this->bodegaDeCuadros) ? (int) $this->bodegaDeCuadros : null;

                foreach (Salidas::enRuta($usuario, $bodega) as $salida) {
                    $this->salidasEnRuta[] = [
                        'id'       => $salida->id,
                        'nombre'   => $salida->nombre(),
                        'bodega'   => $salida->bodega->nombre,
                        'salio'    => $salida->created_at ?? $salida->fecha,
                        'empezada' => $salida->empezada(),
                        ...Salidas::resumen($salida),
                    ];
                }
            }
        }

        return [
            'salidas' => $this->salidasEnRuta,
            'cambia'  => Gate::allows('create', Carga::class),
            'imprime' => Acceso::puede('Validar:Pedido'),
            'veTodo'  => Acceso::veTodo(),
        ];
    }

    /**
     * Los pedidos de las facturas vigentes que van en la salida (argumento
     * salida), por número de factura; vacío si no la ve o no imprime.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<int>
     */
    private function pedidosDeLaSalida(array $arguments): array
    {
        $salida = $this->salida($arguments);

        if ($salida === null || ! Acceso::puede('Validar:Pedido')) {
            return [];
        }

        return array_values(array_map(intval(...), Factura::query()->whereIn('id', Salidas::idsDe($salida))->orderBy('numero')->pluck('pedido_id')->all()));
    }

    /**
     * Los campos del modal: la bodega (administración, al crearla) y las facturas para escoger.
     *
     * @return list<Select|ViewField>
     */
    private function camposDeSalida(?Carga $salida): array
    {
        return [
            Select::make('bodega_id')
                ->label('Bodega')
                ->options(fn (): array => Bodega::query()->where('activa', true)->orderBy('nombre')->pluck('nombre', 'id')->all())
                ->required()
                ->live()
                ->visible($salida === null && Acceso::veTodo()),
            ViewField::make('facturas')
                ->hiddenLabel()
                ->view('filament.pedidos.escoger-salida')
                ->viewData(function (Get $get) use ($salida): array {
                    $bodega = $salida->bodega_id ?? $this->bodegaDeSalida($get('bodega_id'));

                    return ['filas' => $bodega === null ? [] : Salidas::filas($bodega, $salida), 'clave' => ($salida->id ?? 'nueva').'-'.($bodega ?? 0)];
                })
                ->default([]),
        ];
    }

    /**
     * La bodega de la salida: la del usuario; administración la escoge (de
     * entrada, la de arriba de los cuadros o la primera).
     */
    private function bodegaDeSalida(mixed $escogida): ?int
    {
        $usuario = Acceso::usuario();

        if ($usuario === null) {
            return null;
        }

        if (! $usuario->veTodasLasBodegas()) {
            return $usuario->bodega_id;
        }

        if (is_numeric($escogida)) {
            return (int) $escogida;
        }

        if (ctype_digit((string) $this->bodegaDeCuadros)) {
            return (int) $this->bodegaDeCuadros;
        }

        $primera = Bodega::query()->where('activa', true)->orderBy('id')->value('id');

        return is_numeric($primera) ? (int) $primera : null;
    }

    /**
     * La salida de los argumentos de una acción, si el usuario la ve.
     *
     * @param array<string, mixed> $arguments
     */
    private function salida(array $arguments): ?Carga
    {
        $usuario = Acceso::usuario();
        $id = $arguments['salida'] ?? null;

        if ($usuario === null || ! is_numeric($id)) {
            return null;
        }

        return Carga::query()->visiblesPara($usuario)->whereNotNull('salida')->with('bodega')->find((int) $id);
    }

    private static function facturasDeSalida(int $cuantas): string
    {
        return $cuantas === 1 ? '1 factura' : "{$cuantas} facturas";
    }
}
