<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Tables;

use App\Enums\EstadoPedido;
use App\Filament\Resources\Clientes\ClienteResource;
use App\Filament\Resources\Pedidos\Actions\AnularPedidoAction;
use App\Filament\Resources\Pedidos\Actions\CorregirPedidoAction;
use App\Filament\Resources\Pedidos\Actions\ImprimirPedidoAction;
use App\Filament\Resources\Pedidos\Actions\RegresarAPendienteAction;
use App\Filament\Resources\Pedidos\Actions\ValidarDespachoAction;
use App\Filament\Resources\Pedidos\Actions\ValidarVariosAction;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Filament\Resources\Pedidos\PedidoResource;
use App\Filament\Support\Acceso;
use App\Models\Cliente;
use App\Models\Manifiesto;
use App\Models\Municipio;
use App\Models\Pedido;
use App\Models\Ruta;
use App\Support\Busqueda;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;
use Livewire\LivewireManager;

/**
 * Pedidos en filas, "Uno por uno" (diseño compacto del 2026-12-09, canvas
 * «Pedidos compacto»; filament/pedidos/tarjeta): el cliente y su estado, el
 * número, el manifiesto y el código del cliente; el vendedor y hace cuánto;
 * el total y los productos; y los botones a la derecha. En el celular cada
 * fila se apila. Arriba, en una sola barra: el cambio de vista y el resumen
 * (filament/pedidos/barra-lista), el buscador y el botón Filtros (se abren
 * en un cuadro que se despliega).
 *
 * En el celular (diseño del 2026-12-09, canvas «Pedidos compacto», «Pedidos
 * · en el celular»): cada pedido en renglones cortos, con los botones
 * pequeños a la derecha del estado; Ver se toca en el renglón (al vendedor
 * no le sale el botón, a bodega solo el ojo). Los del vendedor van por día
 * (Hoy · 09/12, Ayer · 08/12…), cada día con cuántos y cuánto suman.
 *
 * Botones según cómo va el pedido (para bodega y administración):
 *  - Pendiente: Ver · Validar
 *  - Validado: Ver · Imprimir (o, si ya se había impreso y lo
 *    corrigieron, Corregir · Reimprimir)
 *  - Impreso: Ver · Corregir
 * y el resto en "...", donde el validado trae «Regresar a pendiente»
 * (2026-12-28: en vez de Corregir, regresa tal cual se validó y se edita
 * en Pendiente). Al hacer clic en la fila se abre Validar o Corregir; si
 * no le toca, se abre el pedido.
 *
 * El vendedor (solo ve sus pendientes) tiene Ver · Cambiar, los filtros en
 * el embudo junto al buscador y, si no tiene pedidos, qué es esta lista y
 * los botones Nueva preventa e Ir a Clientes.
 *
 * Bodega puede marcar varias (ya validadas) e imprimirlas de un solo, por
 * ejemplo para reimprimir las de un cliente o un vendedor con los filtros.
 * En la pestaña Pendiente marca los pendientes y los valida de un solo
 * (ValidarVariosAction::seleccionados).
 */
class PedidosTable
{
    public static function configure(Table $table): Table
    {
        $veTodo = Acceso::veTodo();
        $esVendedor = Acceso::esVendedor();

        return $table
            ->columns([
                Stack::make([
                    ViewColumn::make('tarjeta')
                        ->view('filament.pedidos.tarjeta')
                        ->state(fn (Pedido $record): ?string => $record->numero)
                        ->searchable(query: fn (Builder $query, string $search): Builder => self::buscar($query, $search)),
                ]),
            ])
            ->recordAction(fn (Pedido $record): ?string => self::alHacerClic($record))
            ->recordUrl(fn (Pedido $record): ?string => self::alHacerClic($record) === null ? PedidoResource::getUrl('view', ['record' => $record]) : null)
            ->poll('30s')
            ->extraAttributes(['class' => 'pedidos-filas'.($esVendedor ? ' pf-vendedor' : '')])
            // Los del vendedor, por día: el más reciente arriba.
            ->defaultGroup($esVendedor ? self::porDia() : null, 'desc')
            ->groupingSettingsHidden()
            ->searchPlaceholder($esVendedor ? 'Buscar cliente o número de pedido' : 'Buscar cliente, código, pedido, factura o vendedor…')
            ->defaultSort('created_at', 'desc')
            ->paginated([12, 24, 48])
            ->defaultPaginationPageOption(12)
            ->filtersLayout(FiltersLayout::Dropdown)
            // "Filtros" con su número; sin ninguno puesto no sale el 0 (filament/pedidos/barra-lista).
            ->filtersTriggerAction(fn (Action $action): Action => $action
                ->button()
                ->label('Filtros')
                ->extraAttributes(['class' => 'pf-filtros'.($table->getActiveFiltersCount() === 0 ? ' pf-sin-filtros' : '')]))
            ->filtersFormWidth($esVendedor ? null : Width::FourExtraLarge)
            ->emptyStateIcon($esVendedor ? Heroicon::OutlinedClipboardDocumentCheck : null)
            ->emptyStateHeading($esVendedor ? 'No tiene pedidos de hoy por validar' : null)
            ->emptyStateDescription($esVendedor
                ? 'Aquí salen los pedidos que usted toma hoy, hasta que bodega los valida. Para tomar uno toque "Nueva preventa", o en Clientes toque "Tomar pedido".'
                : null)
            ->emptyStateActions($esVendedor ? [
                Action::make('nuevaPreventa')
                    ->label('Nueva preventa')
                    ->icon(Heroicon::OutlinedPlus)
                    ->url(fn (): string => PedidoResource::getUrl('create')),
                Action::make('irAClientes')
                    ->label('Ir a Clientes')
                    ->icon(Heroicon::OutlinedUserGroup)
                    ->color('gray')
                    ->url(fn (): string => ClienteResource::getUrl()),
            ] : [])
            ->filtersFormColumns($esVendedor ? 1 : ['md' => 2, 'lg' => 3])
            ->checkIfRecordIsSelectableUsing(fn (Pedido $record, Component $livewire): bool => self::seMarca($record, $livewire))
            ->toolbarActions([
                ImprimirPedidoAction::seleccionados(),
                ValidarVariosAction::seleccionados(),
            ])
            ->filters([
                SelectFilter::make('cliente_id')
                    ->label('Cliente')
                    ->relationship(
                        'cliente',
                        'nombre',
                        fn (Builder $query): Builder => self::clientesConPedidos($query),
                    )
                    ->getOptionLabelFromRecordUsing(fn (Cliente $record): string => $record->etiqueta())
                    ->searchable(['nombre', 'codigo'])
                    ->getSearchResultsUsing(fn (string $search): array => self::buscarClientes($search))
                    ->modifyFormFieldUsing(fn (Select $field): Select => $field->searchDebounce(300)),
                SelectFilter::make('bodega_id')
                    ->label('Bodega')
                    ->relationship('bodega', 'nombre')
                    ->visible($veTodo),
                SelectFilter::make('vendedor_id')
                    ->label('Vendedor')
                    // Solo los vendedores de los pedidos que esta persona ve.
                    ->relationship('vendedor', 'name', fn (Builder $query): Builder => self::vendedoresConPedidos($query))
                    ->multiple()
                    ->searchable()
                    ->visible(! $esVendedor),
                TernaryFilter::make('fuera_de_ruta')
                    ->label('Fuera de ruta'),
                Filter::make('fecha')
                    ->schema([
                        DatePicker::make('desde'),
                        DatePicker::make('hasta'),
                    ])
                    ->columns(2)
                    ->columnSpan(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['desde'] ?? null, fn (Builder $q, mixed $fecha): Builder => $q->whereDate('fecha', '>=', $fecha))
                        ->when($data['hasta'] ?? null, fn (Builder $q, mixed $fecha): Builder => $q->whereDate('fecha', '<=', $fecha)))
                    ->indicateUsing(fn (array $data): array => self::indicadoresDeFecha($data)),
                // Las de la factura emitida ese día.
                Filter::make('facturada')
                    ->schema([
                        DatePicker::make('el')->label('Facturada el'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['el'] ?? null, fn (Builder $q, mixed $fecha): Builder => $q->whereHas('factura', fn (Builder $f): Builder => $f->whereDate('fecha_emision', $fecha))))
                    ->indicateUsing(fn (array $data): ?string => filled($data['el'] ?? null) ? 'Facturadas el '.self::dma($data['el']) : null)
                    ->visible(! $esVendedor),
                // La de la factura; si todavía no se factura, la que va a llevar.
                SelectFilter::make('ruta')
                    ->label('Ruta')
                    ->options(fn (): array => self::rutas())
                    ->multiple()
                    ->searchable()
                    ->query(function (Builder $query, array $data): Builder {
                        // Una o varias: la ruta que cada pedido lleva o va a llevar.
                        $rutas = array_values(array_map(intval(...), array_filter((array) ($data['values'] ?? []), is_numeric(...))));

                        return $rutas === []
                            ? $query
                            : $query->whereRaw(Ruta::delPedidoEnSql().' IN ('.implode(', ', array_fill(0, count($rutas), '?')).')', $rutas);
                    })
                    ->visible(! $esVendedor),
                // La zona: el municipio del cliente (2026-12-23).
                SelectFilter::make('zona')
                    ->label('Zona')
                    ->options(fn (): array => self::zonas())
                    ->multiple()
                    ->searchable()
                    ->query(function (Builder $query, array $data): Builder {
                        $zonas = array_values(array_map(intval(...), array_filter((array) ($data['values'] ?? []), is_numeric(...))));

                        return $zonas === []
                            ? $query
                            : $query->whereIn('pedidos.cliente_id', Cliente::query()->whereIn('municipio_id', $zonas)->select('id'));
                    })
                    ->visible(! $esVendedor),
                // El "Ver" de un cuadro: los pedidos de ese manifiesto.
                SelectFilter::make('manifiesto')
                    ->label('Manifiesto')
                    ->options(fn (): array => self::manifiestos())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('pedidos.manifiesto_id', (int) $data['value'])
                        : $query)
                    ->visible(! $esVendedor),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label('Ver')
                    ->button()
                    ->outlined()
                    ->color('gray')
                    // En el celular: al vendedor no le sale (se toca el renglón); a bodega, solo el ojo.
                    ->extraAttributes(['class' => 'pf-ver'])
                    ->visible(fn (Pedido $record): bool => ! ($record->estado === EstadoPedido::PorImprimir && Gate::allows('corregir', $record))),
                ValidarDespachoAction::make()
                    ->button()
                    ->outlined()
                    ->color('gray'),
                CorregirPedidoAction::make()
                    ->button()
                    ->outlined(),
                ImprimirPedidoAction::make()
                    ->button()
                    ->outlined(),
                // Al vendedor (sus pedidos son pendientes): Ver · Cambiar.
                Action::make('cambiar')
                    ->label('Cambiar')
                    ->icon(Heroicon::OutlinedPencilSquare)
                    ->button()
                    ->outlined()
                    ->url(fn (Pedido $record): string => PedidoResource::getUrl('edit', ['record' => $record]))
                    ->visible(fn (Pedido $record): bool => $esVendedor && Gate::allows('update', $record)),
                ActionGroup::make([
                    EditAction::make()
                        ->hidden($esVendedor),
                    RegresarAPendienteAction::make(),
                    ImprimirPedidoAction::copia(),
                    ImprimirPedidoAction::noSalio(),
                    ImprimirPedidoAction::vistaPrevia(),
                    AnularPedidoAction::make(),
                ])
                    ->icon(Heroicon::EllipsisHorizontal)
                    ->color('gray')
                    ->tooltip('Más'),
            ]);
    }

    /**
     * Las validadas se marcan para imprimirlas; en la pestaña Pendiente, los
     * pendientes que le toca validar.
     */
    private static function seMarca(Pedido $pedido, Component $livewire): bool
    {
        if (data_get($livewire, 'activeTab') === EstadoPedido::Pendiente->value) {
            return Gate::allows('validar', $pedido);
        }

        return $pedido->estaValidado();
    }

    /**
     * Clic en la tarjeta: Validar (pendiente) o Corregir (impreso hoy) a
     * quien le toca; null = abrir el pedido (también el validado, que ya no
     * se corrige: se regresa a pendiente).
     */
    private static function alHacerClic(Pedido $pedido): ?string
    {
        return match (true) {
            Gate::allows('validar', $pedido)  => 'validarDespacho',
            Gate::allows('corregir', $pedido) => 'corregir',
            default                           => null,
        };
    }

    /**
     * Los pedidos del vendedor, por día: "Hoy · 09/12", "Ayer · 08/12", el
     * nombre del día en la última semana ("Lunes · 07/12") y si no la fecha;
     * al lado, cuántos y cuánto suman (con lo que se busca y se filtra).
     */
    private static function porDia(): Group
    {
        // Sin ->date(): con él Filament lee el título como fecha ("Hoy · 09/12" no lo es).
        // La llave es el día (AAAA-MM-DD) y con ella se ordena y se filtra.
        return Group::make('fecha')
            ->titlePrefixedWithLabel(false)
            ->getKeyFromRecordUsing(fn (Pedido $record): string => $record->fecha->toDateString())
            ->getTitleFromRecordUsing(fn (Pedido $record): string => self::tituloDelDia($record->fecha))
            ->getDescriptionFromRecordUsing(fn (Pedido $record): ?string => self::resumenDelDia($record))
            ->orderQueryUsing(fn (Builder $query, string $direction): Builder => $query->orderBy('pedidos.fecha', $direction === 'asc' ? 'asc' : 'desc'))
            ->scopeQueryByKeyUsing(fn (Builder $query, ?string $key): Builder => $query->whereDate('pedidos.fecha', (string) $key));
    }

    private static function tituloDelDia(Carbon $fecha): string
    {
        $dia = $fecha->format('d/m');

        return match (true) {
            $fecha->isToday()                       => "Hoy · {$dia}",
            $fecha->isYesterday()                   => "Ayer · {$dia}",
            $fecha->greaterThan(today()->subWeek()) => ucfirst($fecha->translatedFormat('l'))." · {$dia}",
            default                                 => $fecha->format('d/m/Y'),
        };
    }

    /**
     * "2 · L. 12,594.40": los de ese día que se ven en la lista.
     */
    private static function resumenDelDia(Pedido $pedido): ?string
    {
        $pagina = app(LivewireManager::class)->current();

        if (! $pagina instanceof ListPedidos) {
            return null;
        }

        $query = ($pagina->getFilteredTableQuery() ?? PedidoResource::getEloquentQuery())
            ->reorder()
            ->whereDate('pedidos.fecha', $pedido->fecha);

        return number_format((clone $query)->count()).' · '.lempiras((float) (clone $query)->sum('pedidos.total'));
    }

    /**
     * Lo que se ve arriba de la lista con el filtro de fecha puesto.
     *
     * @param array<string, mixed> $data
     *
     * @return list<string>
     */
    private static function indicadoresDeFecha(array $data): array
    {
        $desde = filled($data['desde'] ?? null) ? self::dma($data['desde']) : null;
        $hasta = filled($data['hasta'] ?? null) ? self::dma($data['hasta']) : null;

        return match (true) {
            $desde !== null && $desde === $hasta => ["Pedidos del {$desde}"],
            default                              => array_values(array_filter([
                $desde === null ? null : "Desde el {$desde}",
                $hasta === null ? null : "Hasta el {$hasta}",
            ])),
        };
    }

    /**
     * "2026-11-18" → "18/11/2026".
     */
    private static function dma(mixed $fecha): string
    {
        return is_string($fecha) ? Carbon::parse($fecha)->format('d/m/Y') : '';
    }

    /**
     * Las rutas de las bodegas que esta persona ve: "Ruta CO22" (sin el nombre de la zona).
     *
     * @return array<int, string>
     */
    private static function rutas(): array
    {
        $usuario = Acceso::usuario();

        if ($usuario === null) {
            return [];
        }

        return Ruta::query()
            ->when(! $usuario->veTodasLasBodegas(), fn (Builder $q): Builder => $q->where('bodega_id', $usuario->bodega_id ?? 0))
            ->with('bodega:id,codigo,prefijo_ruta')
            ->orderBy('bodega_id')
            ->orderBy('numero')
            ->get(['id', 'bodega_id', 'numero', 'nombre'])
            ->mapWithKeys(fn (Ruta $ruta): array => [$ruta->id => 'Ruta '.$ruta->codigo()])
            ->all();
    }

    /**
     * Las zonas (municipios) de los clientes que esta persona ve, por nombre.
     *
     * @return array<int, string>
     */
    private static function zonas(): array
    {
        $usuario = Acceso::usuario();

        if ($usuario === null) {
            return [];
        }

        /** @var array<int, string> $zonas */
        $zonas = Municipio::query()
            ->whereIn('id', Cliente::query()->visiblePara($usuario)->whereNotNull('municipio_id')->select('municipio_id'))
            ->orderBy('nombre')
            ->pluck('nombre', 'id')
            ->all();

        return $zonas;
    }

    /**
     * Los manifiestos de las bodegas que esta persona ve, del más nuevo al más
     * viejo: "MAN-COP-00012 · 18/11/2026".
     *
     * @return array<int, string>
     */
    private static function manifiestos(): array
    {
        $usuario = Acceso::usuario();

        if ($usuario === null) {
            return [];
        }

        return Manifiesto::query()
            ->visiblesPara($usuario)
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->limit(400)
            ->get()
            ->mapWithKeys(fn (Manifiesto $manifiesto): array => [$manifiesto->id => $manifiesto->etiqueta()])
            ->all();
    }

    /**
     * Número de pedido, de factura o de manifiesto, cliente (nombre o código) o vendedor.
     *
     * @param Builder<Model> $query
     *
     * @return Builder<Model>
     */
    private static function buscar(Builder $query, string $search): Builder
    {
        $like = '%'.$search.'%';

        return $query->where(function (Builder $q) use ($like, $search): void {
            $q->where('numero', 'ilike', $like)
                ->orWhereHas('facturas', fn (Builder $f): Builder => $f->where('numero', 'ilike', $like))
                ->orWhereHas('manifiesto', fn (Builder $m): Builder => $m->where('codigo', 'ilike', $like))
                ->orWhereHas('cliente', fn (Builder $c): Builder => Busqueda::en($c, ['clientes.nombre', 'clientes.propietario', 'clientes.codigo'], $search))
                ->orWhereHas('vendedor', fn (Builder $v): Builder => Busqueda::en($v, ['users.name', 'users.codigo'], $search));
        });
    }

    /**
     * En el filtro solo salen vendedores con pedidos que esta persona puede ver.
     *
     * @param Builder<Model> $query
     *
     * @return Builder<Model>
     */
    private static function vendedoresConPedidos(Builder $query): Builder
    {
        $usuario = Acceso::usuario();

        if ($usuario === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->whereIn('users.id', Pedido::query()->visiblePara($usuario)->select('vendedor_id'))
            ->orderBy('name');
    }

    /**
     * Lo que se busca en el filtro de cliente (clientesConPedidos), sin
     * importar tildes.
     *
     * @return array<int, string>
     */
    private static function buscarClientes(string $search): array
    {
        $usuario = Acceso::usuario();

        if ($usuario === null) {
            return [];
        }

        $clientes = Cliente::query()
            ->with('municipio')
            ->whereIn('id', Pedido::query()->visiblePara($usuario)->select('cliente_id'));

        return Busqueda::en($clientes, ['clientes.nombre', 'clientes.propietario', 'clientes.codigo'], $search)
            ->orderBy('nombre')
            ->limit(50)
            ->get()
            ->mapWithKeys(fn (Cliente $cliente): array => [$cliente->id => $cliente->etiqueta()])
            ->all();
    }

    /**
     * En el filtro solo salen clientes con pedidos que esta persona puede ver.
     *
     * @param Builder<Model> $query
     *
     * @return Builder<Model>
     */
    private static function clientesConPedidos(Builder $query): Builder
    {
        $usuario = Acceso::usuario();

        if ($usuario === null) {
            return $query->whereRaw('1 = 0');
        }

        return $query
            ->with('municipio')
            ->whereIn('id', Pedido::query()->visiblePara($usuario)->select('cliente_id'))
            ->orderBy('nombre');
    }
}
