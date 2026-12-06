<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Actions;

use App\Domain\Inventario\ModoInventario;
use App\Domain\Pedidos\HojaDeAlisto;
use App\Domain\Pedidos\PedidosValidados;
use App\Domain\Pedidos\ValidarVarios;
use App\Enums\EstadoPedido;
use App\Enums\ModoImpresion;
use App\Filament\Support\Acceso;
use App\Models\Pedido;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Component as Livewire;

/**
 * Validar muchos pendientes de un solo (App\Domain\Pedidos\ValidarVarios),
 * como si bodega abriera el Validar de cada uno y le diera Validar sin
 * cambiar nada:
 *  - "Validar los N" de un cuadro de Pendiente (ListPedidos::validarManifiestoAction).
 *  - "Validar todos" de la pestaña Pendiente, con los filtros y la búsqueda.
 *  - "Validar seleccionados", los marcados en "Uno por uno" (seleccionados()).
 *
 * El modal trae la lista de los pedidos (número, cliente, cuánto, cuántos
 * productos y vendedor), todos marcados de entrada: el que se desmarca se
 * queda pendiente. Dice cuántos son y por cuánto, qué no alcanza para todos y, con
 * "controlar existencias", qué hacer con el pedido al que no le alcanza:
 * mandar lo que hay (como trae de entrada el Validar de cada uno) o dejarlo
 * pendiente. En "¿Faltó algo al alistar?" se anota lo que no se encontró en
 * la bodega de cada producto: a los últimos pedidos les sale menos. El aviso dice cuántos quedaron por
 * imprimir (con el botón Imprimir las N), cuáles no van completos y cuáles
 * siguen pendientes.
 */
final class ValidarVariosAction
{
    public const SI_NO_ALCANZA = 'si_no_alcanza';

    public const LO_QUE_HAY = 'lo_que_hay';

    public const DEJARLO = 'dejarlo';

    /** Los pedidos que se marcaron en el modal (de entrada, todos). */
    public const PEDIDOS = 'pedidos';

    /** Lo que faltó al alistar: [{clave: "bodega:presentación", cantidad}]. */
    public const FALTARON = 'faltaron';

    /** Cuántos números (o productos) se nombran; del resto se dice cuántos más. */
    private const NOMBRADOS = 6;

    /**
     * Lo de todos los modales; quien lo usa pone el título, el schema
     * (schema()), la descripción (descripcion()) y la acción (ejecutar()).
     */
    public static function modal(Action $action): Action
    {
        return $action
            ->modalIcon(Heroicon::OutlinedClipboardDocumentCheck)
            ->modalIconColor('success')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalSubmitActionLabel('Validar')
            ->fillForm([self::SI_NO_ALCANZA => self::LO_QUE_HAY, self::FALTARON => []]);
    }

    /**
     * La lista de los pedidos (campoPedidos()), lo que no alcanza para todos
     * (con "controlar existencias"), qué hacer con el pedido al que no le
     * alcanza y lo que faltó al alistar.
     *
     * @param list<int> $ids
     *
     * @return array<int, Component>
     */
    public static function schema(array $ids): array
    {
        $hoja = HojaDeAlisto::datos($ids);
        // Solo las bodegas que controlan lo que hay (no las de stock infinito).
        $controladas = array_values(array_filter($hoja, fn (array $bodega): bool => ModoInventario::controla($bodega['bodegaId'])));
        $controla = $controladas !== [];
        $faltan = ValidarVarios::noAlcanzanEn($controladas);
        $productos = HojaDeAlisto::paraAnotar($hoja);
        $topes = [];

        foreach (HojaDeAlisto::cobrado($hoja) as $bodega => $presentaciones) {
            foreach ($presentaciones as $presentacion => $cobra) {
                $topes["{$bodega}:{$presentacion}"] = $cobra;
            }
        }

        return [
            self::campoPedidos($ids),
            Callout::make('No alcanza para todos')
                ->description(self::nombrar($faltan, ' · ').'. Van del más viejo al más nuevo: a los últimos les toca lo que quede.')
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->warning()
                ->visible($faltan !== []),
            ToggleButtons::make(self::SI_NO_ALCANZA)
                ->label('Si a un pedido no le alcanza algo')
                ->options([
                    self::LO_QUE_HAY => 'Mandar lo que hay',
                    self::DEJARLO    => 'Dejarlo pendiente',
                ])
                ->icons([
                    self::LO_QUE_HAY => Heroicon::OutlinedTruck,
                    self::DEJARLO    => Heroicon::OutlinedPauseCircle,
                ])
                ->inline()
                ->required()
                ->helperText('Mandar lo que hay: sale lo que alcanza, como trae de entrada el Validar de cada uno, y el aviso dice cuáles no van completos. Dejarlo pendiente: queda para revisarlo uno por uno. Si no hay nada de lo que pidió, queda pendiente.')
                ->visible($controla),
            Repeater::make(self::FALTARON)
                ->label('¿Faltó algo al alistar?')
                ->helperText('Lo que no encontró en la bodega al sacarlo. De ese producto, a los primeros pedidos les sale completo y a los últimos menos; lo demás se aparta hoy.')
                ->schema([
                    Select::make('clave')
                        ->label('Producto')
                        ->options($productos)
                        ->searchable()
                        ->required()
                        ->distinct()
                        ->live()
                        ->columnSpan(['default' => 1, 'sm' => 3]),
                    TextInput::make('cantidad')
                        ->label('Faltó')
                        ->numeric()
                        ->integer()
                        ->minValue(1)
                        ->maxValue(fn (Get $get): ?int => $topes[(string) $get('clave')] ?? null)
                        ->required(),
                ])
                ->columns(['default' => 1, 'sm' => 4])
                ->defaultItems(0)
                ->addActionLabel('Agregar lo que faltó')
                ->reorderable(false)
                ->visible($productos !== []),
        ];
    }

    /**
     * "Son 45 pedidos por L 52,300.00. Sale todo lo pedido de cada uno…".
     *
     * @param list<int> $ids
     */
    public static function descripcion(array $ids): string
    {
        $pedidos = Pedido::query()->whereKey($ids)->where('estado', EstadoPedido::Pendiente);
        $cuantos = (clone $pedidos)->count();
        $total = (float) (clone $pedidos)->sum('total');

        return ($cuantos === 1 ? 'Es 1 pedido por ' : "Son {$cuantos} pedidos por ").lempiras($total).'. '
            .($cuantos > 1 ? 'Abajo están todos, marcados: quítele la marca al que no va a validar ahora y se queda pendiente. ' : '')
            .'Sale todo lo pedido de cada uno, del más viejo al más nuevo: se descuenta de la bodega y quedan Validados. '
            .'Para cambiar algo de uno, valídelo uno por uno.';
    }

    /**
     * Valida los que le tocan al usuario (PedidoPolicy::validar) y avisa.
     *
     * @param list<int> $ids
     * @param array<string, mixed> $data
     */
    public static function ejecutar(array $ids, array $data): void
    {
        $usuario = Acceso::usuario();

        if ($usuario === null) {
            return;
        }

        $ids = self::marcados($data, $ids);

        if ($ids === []) {
            Notification::make()->title('Marque al menos un pedido')->warning()->send();

            return;
        }

        $suyos = Pedido::query()
            ->whereKey($ids)
            ->where('estado', EstadoPedido::Pendiente)
            ->get()
            ->filter(fn (Pedido $pedido): bool => Gate::forUser($usuario)->allows('validar', $pedido))
            ->modelKeys();

        if ($suyos === []) {
            Notification::make()->title('No hay pedidos pendientes que validar')->warning()->send();

            return;
        }

        // Muchos pedidos tardan (unos 3 s cada 100): que no se corte a medias; igual cada uno se guarda solo.
        set_time_limit(max(60, count($suyos)));

        $resultado = app(ValidarVarios::class)->ejecutar(
            array_values(array_map(intval(...), $suyos)),
            $usuario,
            conLoQueHay: ($data[self::SI_NO_ALCANZA] ?? self::LO_QUE_HAY) !== self::DEJARLO,
            faltaron: self::faltaron($data),
        );

        self::avisar($resultado);
    }

    /**
     * "Validar seleccionados" en "Uno por uno" de la pestaña Pendiente.
     */
    public static function seleccionados(): BulkAction
    {
        $action = BulkAction::make('validarSeleccionados')
            ->label('Validar seleccionados')
            ->icon(Heroicon::OutlinedClipboardDocumentCheck)
            ->color('success')
            ->visible(fn (Livewire $livewire): bool => Acceso::puede('Validar:Pedido')
                && data_get($livewire, 'activeTab') === EstadoPedido::Pendiente->value)
            ->modalHeading(fn (Collection $records): string => $records->count() === 1 ? 'Validar el pedido marcado' : 'Validar los '.$records->count().' pedidos marcados')
            ->modalDescription(fn (Collection $records): string => self::descripcion(self::idsDe($records)))
            ->schema(fn (Collection $records): array => self::schema(self::idsDe($records)))
            ->action(function (array $data, Collection $records): void {
                self::ejecutar(self::idsDe($records), $data);
            })
            ->deselectRecordsAfterCompletion();

        self::modal($action);

        return $action;
    }

    /**
     * El aviso al terminar: cuántos quedaron por imprimir y por cuánto (con
     * Imprimir las N), cuáles no van completos y cuáles siguen pendientes.
     */
    private static function avisar(PedidosValidados $resultado): void
    {
        $validados = count($resultado->validados);
        $partes = [];

        if ($validados > 0) {
            $partes[] = 'Total para los clientes: '.lempiras($resultado->total()).'.';
        }

        if ($resultado->incompletos !== []) {
            $partes[] = 'No van completos ('.count($resultado->incompletos).', salió lo que había): '.self::nombrar($resultado->incompletos, ', ').'.';
        }

        if ($resultado->pendientes !== []) {
            $porQue = [];

            foreach ($resultado->pendientes as $numero => $motivo) {
                $porQue[] = "{$numero}: ".rtrim($motivo, '.');
            }

            $partes[] = 'Quedaron pendientes ('.count($resultado->pendientes).'), revíselos uno por uno: '.self::nombrar($porQue, '; ').'.';
        }

        $aviso = Notification::make()
            ->title(match ($validados) {
                0       => 'No se validó ninguno',
                1       => '1 pedido validado: queda por imprimir',
                default => "{$validados} pedidos validados: quedan por imprimir",
            })
            ->body(implode(' ', $partes));

        if ($validados === 0) {
            $aviso->warning()->persistent()->send();

            return;
        }

        $aviso
            ->success()
            ->actions([
                Action::make('imprimir')
                    ->label($validados === 1 ? 'Imprimir' : "Imprimir las {$validados}")
                    ->dispatch(ImprimirPedidoAction::PEDIR, ['ids' => $resultado->ids(), 'modo' => ModoImpresion::Originales->value])
                    ->close(),
            ]);

        if ($resultado->incompletos !== [] || $resultado->pendientes !== []) {
            $aviso->persistent();
        }

        $aviso->send();
    }

    /**
     * La lista de los pedidos, del más viejo al más nuevo (el orden en que se
     * validan): "PED-00012 · CLIENTE" y debajo "L. 2,429.15 · 12 productos ·
     * VENDEDOR". De entrada van todos marcados; arriba dice cuántos van y
     * por cuánto.
     *
     * @param list<int> $ids
     */
    private static function campoPedidos(array $ids): CheckboxList
    {
        $pedidos = Pedido::query()
            ->whereKey($ids)
            ->where('estado', EstadoPedido::Pendiente)
            ->with(['cliente', 'vendedor'])
            ->withCount(['items' => fn (Builder $items): Builder => $items->where('bonificacion', false)])
            ->orderBy('fecha')
            ->orderBy('id')
            ->get();
        $variosDias = $pedidos->map(fn (Pedido $pedido): string => $pedido->fecha->toDateString())->unique()->count() > 1;
        $opciones = [];
        $descripciones = [];
        $totales = [];

        foreach ($pedidos as $pedido) {
            $productos = (int) $pedido->getAttribute('items_count');
            $opciones[$pedido->id] = ($pedido->numero ?? '#'.$pedido->id).' · '.$pedido->cliente->nombre;
            $descripciones[$pedido->id] = implode(' · ', array_filter([
                lempiras($pedido->total),
                $productos === 1 ? '1 producto' : "{$productos} productos",
                $pedido->vendedor->name,
                $variosDias ? $pedido->fecha->format('d/m/Y') : null,
            ]));
            $totales[$pedido->id] = $pedido->total;
        }

        $todos = array_keys($opciones);

        return CheckboxList::make(self::PEDIDOS)
            ->label(function (Get $get) use ($totales, $todos): string {
                $marcados = self::marcados([self::PEDIDOS => $get(self::PEDIDOS)], $todos);
                $suma = array_sum(array_intersect_key($totales, array_flip($marcados)));

                return 'Pedidos a validar: '.count($marcados).' de '.count($todos).' · '.lempiras($suma);
            })
            ->options($opciones)
            ->descriptions($descripciones)
            ->afterStateHydrated(function (CheckboxList $component, mixed $state) use ($todos): void {
                // De entrada van todos.
                if (! is_array($state) || $state === []) {
                    $component->state($todos);
                }
            })
            ->bulkToggleable()
            ->searchable(count($todos) > 6)
            ->searchPrompt('Buscar por número, cliente o vendedor')
            ->columns(['default' => 1, 'sm' => 2])
            ->extraAttributes(['style' => 'max-height: 22rem; overflow-y: auto;'])
            ->helperText('Van del más viejo al más nuevo. El que no se marca se queda pendiente. Para ver lo que lleva uno, use Ver en el cuadro o Uno por uno.')
            ->required()
            ->validationMessages(['required' => 'Marque al menos un pedido.'])
            ->live(debounce: 400);
    }

    /**
     * De $ids, los que se marcaron en el modal. Si el modal no trae la lista,
     * van todos.
     *
     * @param array<string, mixed> $data
     * @param list<int> $ids
     *
     * @return list<int>
     */
    public static function marcados(array $data, array $ids): array
    {
        if (! array_key_exists(self::PEDIDOS, $data)) {
            return $ids;
        }

        $marcados = array_map(intval(...), array_filter((array) $data[self::PEDIDOS], is_numeric(...)));

        return array_values(array_intersect($ids, $marcados));
    }

    /**
     * Lo que faltó al alistar, del modal: [bodega => [presentación => cuántas]].
     *
     * @param array<string, mixed> $data
     *
     * @return array<int, array<int, int>>
     */
    public static function faltaron(array $data): array
    {
        $faltaron = [];

        foreach ((array) ($data[self::FALTARON] ?? []) as $fila) {
            if (! is_array($fila) || ! is_string($fila['clave'] ?? null) || ! is_numeric($fila['cantidad'] ?? null)) {
                continue;
            }

            $partes = explode(':', $fila['clave']);
            $bodega = (int) ($partes[0] ?? 0);
            $presentacion = (int) ($partes[1] ?? 0);
            $cantidad = (int) $fila['cantidad'];

            if ($bodega > 0 && $presentacion > 0 && $cantidad > 0) {
                $faltaron[$bodega][$presentacion] = ($faltaron[$bodega][$presentacion] ?? 0) + $cantidad;
            }
        }

        return $faltaron;
    }

    /**
     * "A, B, C, D, E, F y 3 más".
     *
     * @param list<string> $partes
     */
    private static function nombrar(array $partes, string $separador): string
    {
        $resto = count($partes) - self::NOMBRADOS;

        return implode($separador, array_slice($partes, 0, self::NOMBRADOS)).($resto > 0 ? " y {$resto} más" : '');
    }

    /**
     * @param Collection<array-key, mixed> $records
     *
     * @return list<int>
     */
    private static function idsDe(Collection $records): array
    {
        $ids = [];

        foreach ($records as $pedido) {
            if ($pedido instanceof Pedido) {
                $ids[] = $pedido->id;
            }
        }

        return $ids;
    }
}
