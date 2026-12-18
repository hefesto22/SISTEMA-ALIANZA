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
use App\Models\Producto;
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
 * queda pendiente. Al tocar uno se abre su detalle: cada producto en un
 * renglón, con lo que hay en la bodega y cada medida que pidió (la caja y
 * las sueltas, el fardo y las sueltas) una debajo de la otra: lo que pidió,
 * lo que sale y el precio; un subtotal por producto. Ahí se baja lo que no
 * se encontró o se sube lo que el cliente pidió de más (− / + de cada
 * medida, o No hay para todo el producto) y el pedido va "Con cambios". Lo de menos baja la venta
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
            ->modalWidth(Width::FiveExtraLarge)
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
     * entrada van todos marcados. Cada uno trae su detalle (detalle()): un
     * renglón por producto con sus medidas, y los regalos. Aparte, en qué
     * lugar va cada producto en la vista Productos: por descripción y código,
     * igual que la sublista de productos que se imprime (Sublista), para
     * cotejar una con la otra renglón por renglón. La dibuja y la cuenta
     * filament/pedidos/validar-varios-lista.
     *
     * @param list<int> $ids
     */
    private static function campoPedidos(array $ids): ViewField
    {
        $pedidos = Pedido::query()
            ->whereKey($ids)
            ->where('estado', EstadoPedido::Pendiente)
            ->with(['bodega', 'cliente', 'vendedor', 'items.producto', 'items.presentacion.unidadMedida'])
            ->orderBy('fecha')
            ->orderBy('id')
            ->get();
        $variosDias = $pedidos->map(fn (Pedido $pedido): string => $pedido->fecha->toDateString())->unique()->count() > 1;
        $hay = self::existencias($pedidos);
        $sinLimite = self::sinLimite($pedidos);
        $lista = [];
        $productos = [];

        foreach ($pedidos as $pedido) {
            $numero = $pedido->numero ?? '#'.$pedido->id;
            $cliente = $pedido->cliente->nombre;
            $vendedor = $pedido->vendedor->name;
            $detalle = self::detalle($pedido, $hay[$pedido->bodega_id] ?? null, $sinLimite[$pedido->bodega_id] ?? []);

            foreach ($detalle['lineas'] as $linea) {
                $productos[$linea['id']] = [$linea['producto'], $linea['codigo']];
            }

            $lista[] = [
                'id'           => $pedido->id,
                'numero'       => $numero,
                'cliente'      => $cliente,
                'vendedor'     => $vendedor,
                'bodega'       => $pedido->bodega_id,
                'nombreBodega' => $pedido->bodega->nombre,
                'productos'    => count($detalle['lineas']),
                'total'        => round($pedido->total, 2),
                'fecha'        => $variosDias ? $pedido->fecha->format('d/m/Y') : null,
                'buscar'       => Str::lower(Str::ascii("{$numero} {$cliente} {$vendedor}")),
                'lineas'       => $detalle['lineas'],
                'regalos'      => $detalle['regalos'],
            ];
        }

        $todos = array_column($lista, 'id');
        $orden = self::ordenDeProductos($productos);

        return ViewField::make(self::PEDIDOS)
            ->view('filament.pedidos.validar-varios-lista')
            ->viewData(['pedidos' => $lista, 'orden' => $orden, 'cambiosPath' => self::CAMBIOS])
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
     * En qué lugar va cada producto ([producto => 0, 1, 2…]): por descripción
     * y luego por código, como Sublista ordena los renglones de la sublista
     * de productos que se imprime.
     *
     * @param array<int, array{0: string, 1: string}> $productos [producto => [descripción, código]]
     *
     * @return array<int, int>
     */
    public static function ordenDeProductos(array $productos): array
    {
        uasort($productos, fn (array $a, array $b): int => $a <=> $b);

        return array_flip(array_keys($productos));
    }

    /**
     * Lo que lleva el pedido, para su detalle: un renglón por producto (en el
     * orden en que se pidieron) con cada medida que pidió, de la más grande a
     * la más chica (la caja y luego las sueltas; el fardo y luego las
     * sueltas): lo que pidió y el precio de cada una con ISV y descuento. De
     * cada producto, lo que hay en la bodega de esas medidas ("3 CJ12 · 12
     * UN"); nada si la bodega o el producto son de stock infinito. Los
     * regalos van aparte. $hay es lo que hay en la bodega del pedido
     * ([presentación => cuántas]; null si es de stock infinito) y $sinLimite
     * los productos que en esa bodega se venden sin límite. Cada medida trae
     * también su contenido (para poner la caja antes que las sueltas) y
     * cuántas hay de ella (null sin límite), para la vista Productos del
     * modal.
     *
     * @param array<int, int>|null $hay
     * @param list<int> $sinLimite
     *
     * @return array{lineas: list<array{id: int, producto: string, codigo: string, hay: string|null, infinito: bool, medidas: list<array{id: int, sigla: string, codigo: string, contenido: int, pide: int, unitario: float, hay: int|null}>}>, regalos: list<string>}
     */
    public static function detalle(Pedido $pedido, ?array $hay, array $sinLimite = []): array
    {
        $porProducto = [];
        $regalos = [];

        foreach ($pedido->items->sortBy('id') as $item) {
            if ($item->bonificacion) {
                $regalos[] = "{$item->cantidadFacturable()} {$item->presentacion->sigla()} · {$item->producto->descripcion}";

                continue;
            }

            $porProducto[$item->producto_id] ??= ['producto' => $item->producto->descripcion, 'codigo' => $item->producto->codigo, 'items' => []];
            $porProducto[$item->producto_id]['items'][] = $item;
        }

        $lineas = [];

        foreach ($porProducto as $productoId => ['producto' => $descripcion, 'codigo' => $codigo, 'items' => $items]) {
            usort($items, fn (PedidoItem $a, PedidoItem $b): int => [$b->contenido, $a->id] <=> [$a->contenido, $b->id]);
            $infinito = in_array($productoId, $sinLimite, true);
            $medidas = [];
            $enBodega = [];

            foreach ($items as $item) {
                $sigla = $item->presentacion->sigla();
                $pide = $item->cantidadFacturable();

                $medidas[] = [
                    'id'        => $item->id,
                    'sigla'     => $sigla,
                    'codigo'    => $item->presentacion->unidadMedida->codigo,
                    'contenido' => $item->presentacion->contenido,
                    'pide'      => $pide,
                    'unitario'  => $pide > 0 ? round($item->total / $pide, 4) : 0.0,
                    'hay'       => $hay === null || $infinito ? null : ($hay[$item->presentacion_id] ?? 0),
                ];

                if ($hay !== null) {
                    $enBodega[$sigla] = ($hay[$item->presentacion_id] ?? 0).' '.$sigla;
                }
            }

            $lineas[] = [
                'id'       => $productoId,
                'producto' => $descripcion,
                'codigo'   => $codigo,
                'hay'      => $hay === null || $infinito ? null : implode(' · ', $enBodega),
                'infinito' => $infinito,
                'medidas'  => $medidas,
            ];
        }

        return ['lineas' => $lineas, 'regalos' => $regalos];
    }

    /**
     * De lo que llevan esos pedidos, los productos que se venden sin límite
     * en la bodega de cada uno (stock infinito en todas las bodegas o solo en
     * esa; ModoInventario::sinLimite): [bodega => [producto, …]].
     *
     * @param Collection<int, Pedido> $pedidos
     *
     * @return array<int, list<int>>
     */
    private static function sinLimite(Collection $pedidos): array
    {
        $sinLimite = [];

        foreach ($pedidos->groupBy('bodega_id') as $bodegaId => $deLaBodega) {
            $sinLimite[(int) $bodegaId] = ModoInventario::sinLimite(
                $deLaBodega->flatMap(fn (Pedido $pedido): array => array_map(fn (PedidoItem $item): Producto => $item->producto, $pedido->items->all())),
                (int) $bodegaId,
            );
        }

        return $sinLimite;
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
