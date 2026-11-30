<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Tables;

use App\Enums\EstadoPedido;
use App\Filament\Resources\Clientes\ClienteResource;
use App\Filament\Resources\Pedidos\Actions\AnularPedidoAction;
use App\Filament\Resources\Pedidos\Actions\CorregirPedidoAction;
use App\Filament\Resources\Pedidos\Actions\HojaDeAlistoAction;
use App\Filament\Resources\Pedidos\Actions\ImprimirPedidoAction;
use App\Filament\Resources\Pedidos\Actions\ValidarDespachoAction;
use App\Filament\Resources\Pedidos\Actions\ValidarVariosAction;
use App\Filament\Resources\Pedidos\PedidoResource;
use App\Filament\Support\Acceso;
use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\Cliente;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\Ruta;
use App\Models\User;
use App\Support\Busqueda;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

/**
 * Pedidos en tarjetas (como Cuentas abiertas): cliente, estado, hace cuánto,
 * número y código del cliente, vendedor y total.
 *
 * Botones según cómo va el pedido (para bodega y administración):
 *  - Pendiente: Ver · Validar
 *  - Por imprimir: Corregir · Imprimir (o Reimprimir)
 *  - Impreso: Ver · Corregir
 * y el resto en "...". Al hacer clic en la tarjeta se abre Validar o
 * Corregir; si no le toca, se abre el pedido.
 *
 * El vendedor (solo ve sus pendientes) tiene Ver · Cambiar, los filtros en
 * el embudo junto al buscador y, si no tiene pedidos, qué es esta lista y
 * los botones Nueva preventa e Ir a Clientes.
 *
 * Bodega puede marcar varias (ya validadas) e imprimirlas de un solo, por
 * ejemplo para reimprimir las de un cliente o un vendedor con los filtros.
 * En la pestaña Pendiente marca los pendientes, saca su hoja de alisto
 * (HojaDeAlistoAction::seleccionados) y los valida de un solo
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
            ->contentGrid(['md' => 2, 'xl' => 3, '2xl' => 4])
            ->recordAction(fn (Pedido $record): ?string => self::alHacerClic($record))
            ->recordUrl(fn (Pedido $record): ?string => self::alHacerClic($record) === null ? PedidoResource::getUrl('view', ['record' => $record]) : null)
            ->poll('30s')
            ->extraAttributes(['class' => 'pedidos-tarjetas'])
            ->searchPlaceholder($esVendedor ? 'Buscar cliente o número de pedido' : 'Buscar por cliente, código, número de pedido o de factura, o vendedor…')
            ->defaultSort('created_at', 'desc')
            ->paginated([12, 24, 48])
            ->defaultPaginationPageOption(12)
            ->filtersLayout($esVendedor ? FiltersLayout::Dropdown : FiltersLayout::AboveContentCollapsible)
            ->emptyStateIcon($esVendedor ? Heroicon::OutlinedClipboardDocumentCheck : null)
            ->emptyStateHeading($esVendedor ? 'No tiene pedidos por validar' : null)
            ->emptyStateDescription($esVendedor
                ? 'Aquí salen los pedidos que usted toma, hasta que bodega los valida. Para tomar uno toque "Nueva preventa", o en Clientes toque "Tomar pedido".'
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
            ->filtersFormColumns($esVendedor ? 1 : ['md' => 2, 'xl' => 4])
            ->checkIfRecordIsSelectableUsing(fn (Pedido $record, Component $livewire): bool => self::seMarca($record, $livewire))
            ->toolbarActions([
                ImprimirPedidoAction::seleccionados(),
                HojaDeAlistoAction::seleccionados(),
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
                // El "Ver" de un cuadro de Impresos: las de la factura emitida ese día.
                Filter::make('facturada')
                    ->schema([
                        DatePicker::make('el')->label('Facturada el'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['el'] ?? null, fn (Builder $q, mixed $fecha): Builder => $q->whereHas('factura', fn (Builder $f): Builder => $f->whereDate('fecha_emision', $fecha))))
                    ->indicateUsing(fn (array $data): ?string => filled($data['el'] ?? null) ? 'Facturadas el '.self::dma($data['el']) : null)
                    ->visible(! $esVendedor),
                SelectFilter::make('ruta')
                    ->label('Ruta')
                    ->options(fn (): array => self::rutas())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->where('pedidos.ruta_id', (int) $data['value'])
                        : $query)
                    ->visible(! $esVendedor),
                // El que salió con la carga: los que llevó en alguna.
                SelectFilter::make('conductor')
                    ->label('Conductor')
                    ->options(fn (): array => self::conductores())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('facturas', fn (Builder $f): Builder => $f->whereIn(
                            'facturas.id',
                            CargaFactura::query()->whereIn('carga_id', Carga::query()->where('repartidor_id', (int) $data['value'])->select('id'))->select('factura_id'),
                        ))
                        : $query)
                    ->visible(! $esVendedor),
                // El "Ver" de un cuadro de Impreso o Cargado: las de la factura vigente de ese manifiesto.
                SelectFilter::make('manifiesto')
                    ->label('Manifiesto')
                    ->options(fn (): array => self::manifiestos())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('factura', fn (Builder $f): Builder => $f->where('manifiesto_id', (int) $data['value']))
                        : $query)
                    ->visible(! $esVendedor),
            ])
            ->recordActions([
                ViewAction::make()
                    ->label('Ver')
                    ->button()
                    ->outlined()
                    ->color('gray')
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
     * Clic en la tarjeta: Validar (pendiente) o Corregir (ya validado) a
     * quien le toca; null = abrir el pedido.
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
     * Los que han salido con una carga de las bodegas que esta persona ve.
     *
     * @return array<int, string>
     */
    private static function conductores(): array
    {
        $usuario = Acceso::usuario();

        if ($usuario === null) {
            return [];
        }

        return User::query()
            ->whereIn('id', Carga::query()->when(! $usuario->veTodasLasBodegas(), fn (Builder $q): Builder => $q->where('bodega_id', $usuario->bodega_id ?? 0))->select('repartidor_id'))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->mapWithKeys(fn (User $conductor): array => [$conductor->id => $conductor->name])
            ->all();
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
                ->orWhereHas('facturas.manifiesto', fn (Builder $m): Builder => $m->where('codigo', 'ilike', $like))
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
