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
use App\Models\Existencia;
use App\Models\Pedido;
use App\Models\PedidoItem;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Component as Livewire;

/**
 * Validar muchos pendientes de un solo (App\Domain\Pedidos\ValidarVarios),
 * como si bodega abriera el Validar de cada uno y le diera Validar sin
 * cambiar nada:
 *  - "Validar los N" de un cuadro de Pendiente (ListPedidos::validarManifiestoAction).
 *  - "Validar todos" de la pestaña Pendiente, con los filtros y la búsqueda.
 *  - "Validar seleccionados", los marcados en "Uno por uno" (seleccionados()).
 *
 * El modal trae la tabla de los pedidos (número, cliente, vendedor, cuántos
 * productos y cuánto), todos marcados de entrada: el que se desmarca se
 * queda pendiente. Al tocar uno se abre su detalle: cada producto con lo que
 * pidió, lo que sale, el precio, el subtotal y lo que hay en la bodega; ahí
 * se baja lo que no se encontró o se sube lo que el cliente pidió de más
 * (− / + o No hay) y el pedido va "Con cambios". Lo de menos baja la venta
 * de la comisión del vendedor; lo de más se le cobra al cliente pero no
 * cuenta para la comisión (ComisionesDelPeriodo). Arriba dice cuántos van, por cuánto y cuántos van con cambios,
 * y el botón "Validar 8 pedidos · L. …". Dice qué no alcanza para todos y,
 * con "controlar existencias", qué hacer con el pedido al que no le
 * alcanza: mandar lo que hay (como trae de entrada el Validar de cada uno)
 * o dejarlo pendiente. El aviso dice cuántos quedaron por imprimir (con el
 * botón Imprimir las N), cuáles no van completos y cuáles siguen
 * pendientes.
 */
final class ValidarVariosAction
{
    public const SI_NO_ALCANZA = 'si_no_alcanza';

    public const LO_QUE_HAY = 'lo_que_hay';

    public const DEJARLO = 'dejarlo';

    /** Los pedidos que se marcaron en el modal (de entrada, todos). */
    public const PEDIDOS = 'pedidos';

    /** Lo que se bajó en el detalle de cada pedido: [pedido => [línea => cuánto sale]]. */
    public const CAMBIOS = 'cambios';

    /** Cuántos números (o productos) se nombran; del resto se dice cuántos más. */
    private const NOMBRADOS = 6;

    /**
     * Lo de todos los modales; quien lo usa pone el título, la descripción,
     * el schema (schema()) y la acción (ejecutar()). El botón Validar, en
     * verde, dice cuántos van y por cuánto (lo cuenta la tabla de los
     * pedidos, filament/pedidos/validar-varios-lista) y sin ninguno marcado
     * no se puede.
     */
    public static function modal(Action $action): Action
    {
        return $action
            ->modalIcon(Heroicon::OutlinedClipboardDocumentCheck)
            ->modalIconColor('success')
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel('Validar')
            ->modalSubmitAction(fn (Action $action): Action => $action
                ->label(new HtmlString('<span x-data x-text="$store.validarPedidos?.boton ?? \'Validar\'">Validar</span>'))
                ->color('success')
                ->icon(Heroicon::OutlinedCheck)
                ->extraAttributes(['x-bind:disabled' => "(typeof isProcessing !== 'undefined' && isProcessing) || (\$store.validarPedidos?.vacio ?? false)"]))
            ->fillForm([self::SI_NO_ALCANZA => self::LO_QUE_HAY, self::CAMBIOS => []]);
    }

    /**
     * La tabla de los pedidos con su detalle (campoPedidos(); lo que se baja
     * en el detalle va en CAMBIOS), lo que no alcanza para todos y, con
     * "controlar existencias", qué hacer con el pedido al que no le alcanza.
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

        return [
            self::campoPedidos($ids),
            Hidden::make(self::CAMBIOS),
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
        ];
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
            cambios: self::cambios($data),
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
            ->modalDescription('Los que marcó en «Uno por uno».')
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
            $partes[] = 'No van completos ('.count($resultado->incompletos).', salió lo que había o se bajó algo): '.self::nombrar($resultado->incompletos, ', ').'.';
        }

        if ($resultado->conMas !== []) {
            $partes[] = 'Van con más de lo pedido ('.count($resultado->conMas).'; lo de más no cuenta para la comisión del vendedor): '.self::nombrar($resultado->conMas, ', ').'.';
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

        if ($resultado->incompletos !== [] || $resultado->conMas !== [] || $resultado->pendientes !== []) {
            $aviso->persistent();
        }

        $aviso->send();
    }

    /**
     * La tabla de los pedidos, del más viejo al más nuevo (el orden en que se
     * validan): número, cliente, vendedor, cuántos productos y cuánto. De
     * entrada van todos marcados. Cada uno trae su detalle: sus líneas (lo
     * que pidió, el precio de la unidad con ISV y descuento, y lo que hay en
     * la bodega, si no es de stock infinito) y sus regalos. La dibuja y la
     * cuenta filament/pedidos/validar-varios-lista.
     *
     * @param list<int> $ids
     */
    private static function campoPedidos(array $ids): ViewField
    {
        $pedidos = Pedido::query()
            ->whereKey($ids)
            ->where('estado', EstadoPedido::Pendiente)
            ->with(['cliente', 'vendedor', 'items.producto', 'items.presentacion.unidadMedida'])
            ->orderBy('fecha')
            ->orderBy('id')
            ->get();
        $variosDias = $pedidos->map(fn (Pedido $pedido): string => $pedido->fecha->toDateString())->unique()->count() > 1;
        $hay = self::existencias($pedidos);
        $lista = [];

        foreach ($pedidos as $pedido) {
            $numero = $pedido->numero ?? '#'.$pedido->id;
            $cliente = $pedido->cliente->nombre;
            $vendedor = $pedido->vendedor->name;
            $lineas = [];
            $regalos = [];

            foreach ($pedido->items->sortBy('id') as $item) {
                $sigla = $item->presentacion->sigla();
                $pide = $item->cantidadFacturable();

                if ($item->bonificacion) {
                    $regalos[] = "{$pide} {$sigla} · {$item->producto->descripcion}";

                    continue;
                }

                $lineas[] = [
                    'id'       => $item->id,
                    'producto' => $item->producto->descripcion,
                    'sigla'    => $sigla,
                    'pide'     => $pide,
                    'unitario' => $pide > 0 ? round($item->total / $pide, 4) : 0.0,
                    'hay'      => isset($hay[$pedido->bodega_id]) ? ($hay[$pedido->bodega_id][$item->presentacion_id] ?? 0) : null,
                ];
            }

            $lista[] = [
                'id'        => $pedido->id,
                'numero'    => $numero,
                'cliente'   => $cliente,
                'vendedor'  => $vendedor,
                'productos' => count($lineas),
                'total'     => round($pedido->total, 2),
                'fecha'     => $variosDias ? $pedido->fecha->format('d/m/Y') : null,
                'buscar'    => Str::lower(Str::ascii("{$numero} {$cliente} {$vendedor}")),
                'lineas'    => $lineas,
                'regalos'   => $regalos,
            ];
        }

        $todos = array_column($lista, 'id');

        return ViewField::make(self::PEDIDOS)
            ->view('filament.pedidos.validar-varios-lista')
            ->viewData(['pedidos' => $lista, 'cambiosPath' => self::CAMBIOS])
            ->hiddenLabel()
            ->afterStateHydrated(function (ViewField $component, mixed $state) use ($todos): void {
                // De entrada van todos.
                if (! is_array($state) || $state === []) {
                    $component->state($todos);
                }
            })
            ->required()
            ->validationMessages(['required' => 'Marque al menos un pedido.']);
    }

    /**
     * Lo que hay en la bodega de lo que llevan esos pedidos: [bodega =>
     * [presentación => cuántas]]. Las bodegas de stock infinito no van.
     *
     * @param Collection<int, Pedido> $pedidos
     *
     * @return array<int, array<int, int>>
     */
    private static function existencias(Collection $pedidos): array
    {
        $bodegas = array_values(array_filter(
            array_unique(array_map(fn (Pedido $pedido): int => $pedido->bodega_id, $pedidos->all())),
            fn (int $bodega): bool => ! ModoInventario::stockInfinito($bodega),
        ));
        $presentaciones = $pedidos->flatMap(fn (Pedido $pedido): array => array_map(fn (PedidoItem $item): int => $item->presentacion_id, $pedido->items->all()))->unique()->values()->all();
        $hay = array_fill_keys($bodegas, []);

        if ($bodegas === [] || $presentaciones === []) {
            return $hay;
        }

        foreach (Existencia::query()->whereIn('bodega_id', $bodegas)->whereIn('presentacion_id', $presentaciones)->get() as $existencia) {
            $hay[$existencia->bodega_id][$existencia->presentacion_id] = $existencia->cantidad;
        }

        return $hay;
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
     * Lo que se bajó en el detalle de cada pedido, del modal: [pedido =>
     * [línea => cuánto sale]]. Lo que no se entiende se salta; que la línea
     * sea del pedido y no pase de lo pedido lo revisa ValidarVarios.
     *
     * @param array<string, mixed> $data
     *
     * @return array<int, array<int, int>>
     */
    public static function cambios(array $data): array
    {
        $cambios = [];

        foreach ((array) ($data[self::CAMBIOS] ?? []) as $pedido => $lineas) {
            if (! is_numeric($pedido) || ! is_array($lineas)) {
                continue;
            }

            foreach ($lineas as $linea => $cuanto) {
                if (is_numeric($linea) && is_numeric($cuanto) && (int) $cuanto >= 0) {
                    $cambios[(int) $pedido][(int) $linea] = (int) $cuanto;
                }
            }
        }

        return $cambios;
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
