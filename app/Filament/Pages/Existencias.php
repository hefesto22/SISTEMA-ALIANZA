<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\EntradaOBaja;
use App\Domain\Inventario\ModoInventario;
use App\Domain\Inventario\StockInfinitoEnBodega;
use App\Enums\TipoMovimiento;
use App\Exports\HojaReporte;
use App\Filament\Resources\Productos\Actions\AjustarExistenciaAction;
use App\Filament\Resources\Productos\ProductoResource;
use App\Filament\Support\Acceso;
use App\Models\Bodega;
use App\Models\Existencia;
use App\Models\MovimientoInventario;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\ProductoBodega;
use App\Models\User;
use App\Support\Busqueda;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Inventario → Productos y existencias: lo que hay de cada producto en la
 * bodega (cada presentación en su cajita: "100 CJ24 · 100 UN", y debajo en
 * unidades), para irlo corrigiendo sin subir un conteo entero.
 *
 * Arriba, cinco tarjetas que también filtran (verSolo()): productos, con
 * existencia, sin existencia, en negativo y con stock infinito. Botones:
 * «Excel» (lo que se ve), «Subir conteo» (abre el del Kárdex) y «Kárdex».
 *
 * En cada renglón:
 *  - "Entrada": lo que está en la bodega y no se había registrado (o sobró,
 *    o llegó de otra bodega). Suma, sin compra.
 *  - "Baja": lo dañado, vencido, perdido, consumido… Resta, sin venta.
 *  - "Contar": deja cada presentación en lo que se contó
 *    (AjustarExistenciaAction, el mismo de Productos y precios).
 *  - En el menú: "Conteo interno" (mientras se cuadra la bodega, cada
 *    presentación sale con lo que hay y se deja en lo que hay ahora, con −
 *    y +; debajo dice cuánto sube o baja) y "Ver producto y su kárdex".
 *  - "Stock ∞" (2026-12-07): el interruptor del stock infinito del producto
 *    en esta bodega (StockInfinitoEnBodega). Al ponerlo se explica qué pasa
 *    y se puede anotar el motivo; al quitarlo se deja lo que hay de verdad
 *    (queda como conteo interno). El de todas las bodegas (Productos y
 *    precios) se ve encendido y no se cambia aquí. Con el de la bodega
 *    entera (2026-12-10) el encargado también se lo quita a uno (o a
 *    varios): la bodega pasa a tener el de cada producto
 *    (StockInfinitoEnBodega::porProducto) y los demás siguen sin límite.
 *    Marcando varios: «Poner stock infinito», «Quitar stock infinito» y
 *    «Excel».
 *
 * Todo queda en el kárdex con quién, cuándo y el motivo
 * (App\Domain\Inventario\EntradaOBaja). El encargado ve y mueve su bodega;
 * administración escoge la bodega (sin escoger, ve lo de todas y la escoge
 * al mover; el stock infinito pide la bodega). Un producto que no está en
 * el catálogo se crea en Productos y precios ("Producto nuevo") y después
 * se le da entrada aquí.
 */
class Existencias extends Page implements HasTable
{
    use InteractsWithTable;

    /** Lo que se ve con cada tarjeta de arriba (el filtro «Existencia»). */
    public const VER = [
        'con'      => 'Con existencia',
        'sin'      => 'Sin existencia',
        'negativa' => 'En negativo',
        'infinito' => 'Con stock infinito',
    ];

    protected string $view = 'filament.inventario.existencias';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?int $navigationSort = 0;

    protected static ?string $slug = 'existencias';

    /** @var array<int, bool> si la bodega entera tiene stock infinito (solo en esta petición) */
    private array $enteras = [];

    public function getTitle(): string
    {
        return 'Productos y existencias';
    }

    public static function getNavigationLabel(): string
    {
        return 'Productos y existencias';
    }

    public static function getNavigationGroup(): ?string
    {
        return 'Inventario';
    }

    public static function canAccess(): bool
    {
        return Acceso::puede('AjustarExistencia:Producto');
    }

    public function getSubheading(): Htmlable
    {
        return new HtmlString('<span class="ex-bodega">'.svg('heroicon-o-map-pin')->toHtml().e($this->nombreBodega()).'</span>'
            .'<span>Todo lo que entra o sale queda en el kárdex.</span>');
    }

    /**
     * La bodega que se ve: la del encargado o la escogida en el filtro
     * (administración; sin escoger, todas).
     */
    public function bodega(): ?int
    {
        $usuario = Acceso::usuario();

        if ($usuario !== null && ! $usuario->veTodasLasBodegas()) {
            return $usuario->bodega_id;
        }

        return self::entero($this->getTableFilterState('bodega')['value'] ?? null);
    }

    public function nombreBodega(): string
    {
        $bodega = $this->bodega();

        return $bodega === null ? 'TODAS LAS BODEGAS' : (string) Bodega::query()->whereKey($bodega)->value('nombre');
    }

    /**
     * La bodega que se ve tiene stock infinito entera (Administración → Bodegas).
     */
    public function bodegaEntera(): bool
    {
        $bodega = $this->bodega();

        if ($bodega === null) {
            return false;
        }

        return $this->enteras[$bodega] ??= ModoInventario::stockInfinito($bodega);
    }

    /**
     * Las tarjetas de arriba: cuántos productos activos hay en cada caso
     * (en la bodega que se ve).
     *
     * @return array{productos: int, con: int, sin: int, negativa: int, infinito: int}
     */
    public function resumen(): array
    {
        $activos = fn (): Builder => $this->soloDeLaBodega(Producto::query()->activos());
        $infinito = $this->bodegaEntera() ? $activos()->count() : $this->porExistencia($activos(), 'infinito')->count();

        return [
            'productos' => $activos()->count(),
            'con'       => $this->porExistencia($activos(), 'con')->count(),
            'sin'       => $this->porExistencia($activos(), 'sin')->count(),
            'negativa'  => $this->porExistencia($activos(), 'negativa')->count(),
            'infinito'  => $infinito,
        ];
    }

    /**
     * Lo que se está viendo con las tarjetas (null: todos).
     */
    public function seVe(): ?string
    {
        $valor = $this->getTableFilterState('existencia')['value'] ?? null;

        return is_string($valor) && array_key_exists($valor, self::VER) ? $valor : null;
    }

    /**
     * Una tarjeta de arriba: ver solo esos (o todos, con '').
     */
    public function verSolo(string $cual): void
    {
        $this->tableFilters['existencia']['value'] = array_key_exists($cual, self::VER) ? $cual : null;
        $this->updatedTableFilters();
    }

    /**
     * Si el producto se vende sin límite en la bodega que se ve y por qué:
     * 'bodega' (la bodega entera), 'producto' (en todas las bodegas) o
     * 'aqui' (solo en esta, con desde cuándo y quién); null si no. Sin
     * bodega escogida, solo el de todas.
     *
     * @return array{de: string, desde: Carbon|null, por: string|null, motivo: string|null}|null
     */
    public function sinLimiteAqui(Producto $producto): ?array
    {
        $aqui = $this->bodega() !== null && (bool) $producto->getAttribute('stock_infinito_aqui');
        $desde = $producto->getAttribute('stock_infinito_desde');
        $por = $producto->getAttribute('stock_infinito_quien');
        $motivo = $producto->getAttribute('stock_infinito_motivo');

        return match (true) {
            $this->bodegaEntera()     => ['de' => 'bodega', 'desde' => null, 'por' => null, 'motivo' => null],
            $producto->stock_infinito => ['de' => 'producto', 'desde' => null, 'por' => null, 'motivo' => null],
            $aqui                     => [
                'de'     => 'aqui',
                'desde'  => is_string($desde) ? Carbon::parse($desde) : null,
                'por'    => is_string($por) ? $por : null,
                'motivo' => is_string($motivo) && $motivo !== '' ? $motivo : null,
            ],
            default => null,
        };
    }

    /**
     * Lo que hay de cada presentación, la más grande primero, sin las que
     * están en 0: [['cantidad' => 100, 'sigla' => 'CJ24'], …].
     *
     * @return list<array{cantidad: int, sigla: string}>
     */
    public static function cajitas(Producto $producto): array
    {
        $cantidades = self::porPresentacion($producto);
        $cajitas = [];

        foreach ($producto->presentaciones->sortByDesc('contenido') as $presentacion) {
            $cantidad = $cantidades[$presentacion->id] ?? 0;

            if ($cantidad !== 0) {
                $cajitas[] = ['cantidad' => $cantidad, 'sigla' => $presentacion->sigla()];
            }
        }

        return $cajitas;
    }

    /**
     * Lo que hay en unidades base (la suma que trae la consulta).
     */
    public static function unidades(Producto $producto): int
    {
        $unidades = $producto->getAttribute('unidades');

        return is_numeric($unidades) ? (int) $unidades : 0;
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => $this->consulta())
            ->columns([
                TextColumn::make('descripcion')
                    ->label('Producto')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $q): Builder => $q
                        ->where('productos.codigo', 'ilike', '%'.$search.'%')
                        ->orWhere(fn (Builder $d): Builder => Busqueda::en($d, ['productos.descripcion'], $search))))
                    ->sortable()
                    ->weight('semibold')
                    ->wrap()
                    ->description(fn (Producto $record): string => "{$record->codigo} · {$record->proveedor->etiqueta()}"),
                ViewColumn::make('hay')
                    ->label('Hay')
                    ->view('filament.inventario.existencias.hay'),
                TextColumn::make('unidades')
                    ->label('En unidades')
                    ->state(fn (Producto $record): int => self::unidades($record))
                    ->numeric()
                    ->alignEnd()
                    // Es la suma que trae la consulta (alias), no una columna de productos.
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('unidades', $direction === 'desc' ? 'desc' : 'asc'))
                    ->toggleable(isToggledHiddenByDefault: true),
                ViewColumn::make('stock_infinito_aqui')
                    ->label('Stock ∞')
                    ->view('filament.inventario.existencias.interruptor')
                    ->alignCenter()
                    ->tooltip(fn (Producto $record): string => $this->ayudaDelInterruptor($record))
                    ->action($this->stockInfinito())
                    ->visible(fn (): bool => $this->bodega() !== null),
                TextColumn::make('ultimo_movimiento')
                    ->label('Último movimiento')
                    ->since()
                    ->dateTimeTooltip('d/m/Y h:i a')
                    ->placeholder('Nunca')
                    ->color('gray')
                    ->description(fn (Producto $record): ?string => self::tipoDelUltimo($record), position: 'above')
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw('ultimo_movimiento '.($direction === 'desc' ? 'DESC' : 'ASC').' NULLS LAST')),
            ])
            ->defaultSort('descripcion')
            ->striped()
            ->paginated([25, 50, 100])
            ->searchPlaceholder('Código o nombre')
            ->filters([
                SelectFilter::make('bodega')
                    ->label('Bodega')
                    ->options(fn (): array => Bodega::query()->activas()->orderBy('nombre')->pluck('nombre', 'id')->all())
                    ->placeholder('Todas las bodegas')
                    // Solo dice de qué bodega es la existencia (consulta()): no quita productos.
                    ->query(fn (Builder $query): Builder => $query)
                    ->visible(Acceso::veTodo()),
                SelectFilter::make('existencia')
                    ->label('Existencia')
                    ->options(self::VER)
                    ->query(fn (Builder $query, array $data): Builder => $this->porExistencia($query, $data['value'] ?? null)),
                SelectFilter::make('proveedor_id')
                    ->label('Proveedor')
                    ->relationship('proveedor', 'nombre')
                    ->searchable()
                    ->preload(),
                TernaryFilter::make('activo')
                    ->label('Estado')
                    ->trueLabel('Activos')
                    ->falseLabel('Inactivos')
                    ->default(true),
            ])
            ->recordActions([
                $this->movimiento(false),
                $this->movimiento(true),
                AjustarExistenciaAction::make()->label('Contar'),
                ActionGroup::make([
                    $this->conteoInterno(),
                    Action::make('verProducto')
                        ->label('Ver producto y su kárdex')
                        ->icon(Heroicon::OutlinedEye)
                        ->url(fn (Producto $record): string => ProductoResource::getUrl('view', ['record' => $record])),
                ]),
            ])
            ->toolbarActions([
                $this->stockInfinitoEnVarios(true),
                $this->stockInfinitoEnVarios(false),
                BulkAction::make('excelDeLosMarcados')
                    ->label('Excel')
                    ->icon(Heroicon::OutlinedArrowDownTray)
                    ->color('gray')
                    ->action(fn (Collection $records): BinaryFileResponse => $this->excel($records))
                    ->deselectRecordsAfterCompletion(),
            ])
            ->emptyStateHeading('No hay productos con eso')
            ->emptyStateDescription('Aquí salen los que se venden en la bodega. Búsquelo en Productos y precios: si ya está, enciéndale «Se vende»; si no, créelo con «Producto nuevo» y después dele entrada.');
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('productoNuevo')
                ->label('Producto nuevo')
                ->icon(Heroicon::OutlinedPlus)
                ->color('gray')
                ->tooltip('¿No está en la lista? Búsquelo primero en Productos y precios: puede que ya esté y solo falte encenderle «Se vende».')
                ->url(fn (): string => ProductoResource::getUrl('create'))
                ->visible(fn (): bool => ProductoResource::canCreate()),
            Action::make('excel')
                ->label('Excel')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->tooltip('Lo que se ve en la lista (con los filtros y la búsqueda), en un Excel.')
                ->action(function (): ?BinaryFileResponse {
                    $consulta = $this->getFilteredSortedTableQuery();

                    return $consulta === null ? null : $this->excel($consulta->get());
                }),
            Action::make('subirConteo')
                ->label('Subir conteo')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('gray')
                ->tooltip('El conteo de toda la bodega en la plantilla de Excel (se sube en el Kárdex).')
                ->url(fn (): string => Kardex::getUrl(['action' => 'subirConteo'])),
            Action::make('irAlKardex')
                ->label('Kárdex')
                ->icon(Heroicon::OutlinedArrowsRightLeft)
                ->color('gray')
                ->url(fn (): string => Kardex::getUrl()),
        ];
    }

    /**
     * Los productos con lo que hay en la bodega (o en todas): "unidades" (en
     * unidades base, para ordenar), las existencias cargadas (cuánto de cada
     * presentación), su último movimiento (cuándo y de qué tipo) y, con una
     * bodega, su stock infinito en ella (si lo tiene, desde cuándo, quién y
     * por qué).
     *
     * @return Builder<Producto>
     */
    private function consulta(): Builder
    {
        $bodega = $this->bodega();

        $unidades = Existencia::query()
            ->join('presentaciones as pe', 'pe.id', '=', 'existencias.presentacion_id')
            ->selectRaw('COALESCE(SUM(existencias.cantidad * pe.contenido), 0)')
            ->whereColumn('existencias.producto_id', 'productos.id')
            ->when($bodega !== null, fn (Builder $query): Builder => $query->where('existencias.bodega_id', $bodega));

        $ultimo = fn (string $columna): Builder => MovimientoInventario::query()
            ->select("movimientos_inventario.{$columna}")
            ->whereColumn('movimientos_inventario.producto_id', 'productos.id')
            ->when($bodega !== null, fn (Builder $query): Builder => $query->where('movimientos_inventario.bodega_id', $bodega))
            ->orderByDesc('movimientos_inventario.id')
            ->limit(1);

        $consulta = Producto::query()
            ->select('productos.*')
            ->addSelect(['unidades' => $unidades, 'ultimo_movimiento' => $ultimo('created_at'), 'ultimo_tipo' => $ultimo('tipo')])
            ->with([
                'proveedor',
                'presentaciones.unidadMedida',
                // Al cargar la relación llega la relación (no un Builder); se filtra en ella.
                'existencias' => function (Relation $existencias) use ($bodega): void {
                    if ($bodega !== null) {
                        $existencias->where('bodega_id', $bodega);
                    }
                },
            ]);

        if ($bodega === null) {
            return $consulta;
        }

        $consulta = $this->soloDeLaBodega($consulta);

        $enLaBodega = fn (string $columna): Builder => ProductoBodega::query()
            ->select("producto_bodega.{$columna}")
            ->whereColumn('producto_bodega.producto_id', 'productos.id')
            ->where('producto_bodega.bodega_id', $bodega)
            ->where('producto_bodega.stock_infinito', true)
            ->limit(1);

        return $consulta->addSelect([
            'stock_infinito_aqui'   => $enLaBodega('stock_infinito'),
            'stock_infinito_desde'  => $enLaBodega('stock_infinito_desde'),
            'stock_infinito_motivo' => $enLaBodega('stock_infinito_motivo'),
            'stock_infinito_quien'  => User::query()
                ->select('users.name')
                ->join('producto_bodega as sq', 'sq.stock_infinito_por', '=', 'users.id')
                ->whereColumn('sq.producto_id', 'productos.id')
                ->where('sq.bodega_id', $bodega)
                ->where('sq.stock_infinito', true)
                ->limit(1),
        ]);
    }

    /**
     * Con una bodega, solo los productos que se venden ahí (Productos y
     * precios → "Se vende aquí") y los que ya no se venden pero todavía
     * tienen existencia ahí, para que no se escondan. Sin bodega, todos.
     *
     * @param Builder<Producto> $query
     *
     * @return Builder<Producto>
     */
    private function soloDeLaBodega(Builder $query): Builder
    {
        $bodega = $this->bodega();

        if ($bodega === null) {
            return $query;
        }

        return $query->where(fn (Builder $q): Builder => $q
            ->whereIn('productos.id', Producto::query()->select('productos.id')->seVendeEn($bodega))
            ->orWhereIn('productos.id', Existencia::query()->select('producto_id')->where('bodega_id', $bodega)->where('cantidad', '!=', 0)));
    }

    /**
     * Filtro «Existencia» (y las tarjetas): con algo, en cero, en negativo o
     * con stock infinito (en la bodega que se ve).
     *
     * @param Builder<Producto> $query
     *
     * @return Builder<Producto>
     */
    private function porExistencia(Builder $query, mixed $cual): Builder
    {
        $bodega = $this->bodega();
        $enBodega = fn (Builder $existencias): Builder => $existencias->when($bodega !== null, fn (Builder $q): Builder => $q->where('bodega_id', $bodega));

        return match ($cual) {
            'con'      => $query->whereHas('existencias', fn (Builder $q): Builder => $enBodega($q)->where('cantidad', '>', 0)),
            'sin'      => $query->whereDoesntHave('existencias', fn (Builder $q): Builder => $enBodega($q)->where('cantidad', '!=', 0)),
            'negativa' => $query->whereHas('existencias', fn (Builder $q): Builder => $enBodega($q)->where('cantidad', '<', 0)),
            'infinito' => $this->bodegaEntera() ? $query : $query->sinLimiteEn($bodega),
            default    => $query,
        };
    }

    /**
     * Lo que dice el interruptor al pasarle encima.
     */
    private function ayudaDelInterruptor(Producto $producto): string
    {
        $sinLimite = $this->sinLimiteAqui($producto);

        return match ($sinLimite['de'] ?? null) {
            'bodega'   => 'Toda la bodega está con stock infinito. Toque para quitárselo solo a este producto.',
            'producto' => 'Con stock infinito en todas las bodegas (lo quita administración en Productos y precios).',
            'aqui'     => 'Con stock infinito en esta bodega'.self::desdeYQuien($sinLimite).'. Toque para quitarlo.',
            default    => 'Toque para ponerle stock infinito en esta bodega.',
        };
    }

    /**
     * " desde el 05/12/2026 · R. GONZALEZ · TODAVÍA NO SE HA CONTADO".
     *
     * @param array{de: string, desde: Carbon|null, por: string|null, motivo: string|null}|null $sinLimite
     */
    private static function desdeYQuien(?array $sinLimite): string
    {
        if ($sinLimite === null) {
            return '';
        }

        $partes = array_filter([
            $sinLimite['desde'] === null ? null : 'desde el '.$sinLimite['desde']->format('d/m/Y'),
            $sinLimite['por'],
            $sinLimite['motivo'],
        ]);

        return $partes === [] ? '' : ' '.implode(' · ', $partes);
    }

    /**
     * De qué fue el último movimiento: "Conteo interno", "Despacho", "Baja"…
     */
    private static function tipoDelUltimo(Producto $producto): ?string
    {
        $tipo = TipoMovimiento::tryFrom((string) $producto->getAttribute('ultimo_tipo'));

        return $tipo === null ? null : Str::before($tipo->getLabel(), ' (');
    }

    /**
     * El interruptor «Stock ∞» de un renglón: sin stock infinito, lo pone
     * (dice qué pasa y se puede anotar el motivo); con el de esta bodega o
     * el de la bodega entera, lo quita y deja lo que hay de verdad (como
     * conteo interno; con el de la bodega entera, los demás productos se
     * quedan con el suyo). El de todas las bodegas solo se explica.
     */
    private function stockInfinito(): Action
    {
        return Action::make('stockInfinito')
            ->modalHeading(fn (Producto $record): string => match ($this->estadoDe($record)) {
                null             => 'Poner stock infinito',
                'aqui', 'bodega' => 'Quitar stock infinito',
                default          => 'Stock infinito',
            })
            ->modalDescription(fn (Producto $record): string => "{$record->descripcion} · {$record->codigo}. ".match ($this->estadoDe($record)) {
                null       => "Solo en {$this->nombreBodega()}; las demás bodegas siguen igual.",
                'aqui'     => 'Desde ahora cada venta descuenta. Déjelo en lo que hay de verdad: lo que cambie queda en el kárdex como conteo interno.',
                'producto' => 'Tiene stock infinito en todas las bodegas: lo quita administración en Productos y precios.',
                default    => 'Toda la bodega está con stock infinito. A este producto se le quita: desde ahora sus ventas descuentan. Los demás siguen sin límite, cada uno con el suyo, y se les quita igual (uno por uno o marcando varios). Déjelo en lo que hay de verdad: lo que cambie queda en el kárdex como conteo interno.',
            })
            ->modalWidth(Width::Large)
            ->fillForm(fn (Producto $record): array => in_array($this->estadoDe($record), ['aqui', 'bodega'], true)
                ? ['bodega_id' => $this->bodega(), 'quedan' => self::loQueHay($record, (int) $this->bodega())]
                : ['motivo' => null])
            ->schema(fn (Producto $record): array => match ($this->estadoDe($record)) {
                null => [
                    View::make('filament.inventario.existencias.que-pasa')
                        ->viewData(['hay' => EntradaOBaja::hay((int) $this->bodega(), $record)]),
                    TextInput::make('motivo')
                        ->label('Motivo (opcional)')
                        ->placeholder('Ej. todavía no se ha contado')
                        ->maxLength(200),
                ],
                'aqui' => [
                    Hidden::make('bodega_id'),
                    TextEntry::make('desde')
                        ->label('Con stock infinito')
                        ->state(fn (): string => ltrim(self::desdeYQuien($this->sinLimiteAqui($this->conSuStock($record))))),
                    Grid::make(['default' => 2])->schema(self::camposDeConteo($record)),
                ],
                'bodega' => [
                    Hidden::make('bodega_id'),
                    Grid::make(['default' => 2])->schema(self::camposDeConteo($record)),
                ],
                default => [],
            })
            ->modalSubmitActionLabel(fn (Producto $record): string => in_array($this->estadoDe($record), ['aqui', 'bodega'], true) ? 'Quitar y guardar lo que hay' : 'Poner stock infinito')
            ->modalSubmitAction(fn (Action $action, Producto $record): Action|false => $this->estadoDe($record) === 'producto' ? false : $action)
            ->modalCancelActionLabel(fn (Producto $record): string => $this->estadoDe($record) === 'producto' ? 'Cerrar' : 'Cancelar')
            ->action(function (array $data, Producto $record, Action $action): void {
                $usuario = Acceso::usuario();
                $bodega = $this->bodega();

                if ($usuario === null || $bodega === null) {
                    Notification::make()->title('Escoja la bodega')->danger()->send();
                    $action->halt();

                    return;
                }

                $estado = $this->estadoDe($record);
                $servicio = app(StockInfinitoEnBodega::class);

                if ($estado === null) {
                    $servicio->poner($bodega, [$record->id], is_string($data['motivo'] ?? null) ? $data['motivo'] : null, $usuario);

                    Notification::make()
                        ->title('Stock infinito puesto')
                        ->body("{$record->descripcion}: se vende sin límite en {$this->nombreBodega()} y sus ventas no descuentan. Lo que hay se queda igual.")
                        ->success()
                        ->send();

                    return;
                }

                if (! in_array($estado, ['aqui', 'bodega'], true)) {
                    return;
                }

                $quedan = [];

                foreach (is_array($data['quedan'] ?? null) ? $data['quedan'] : [] as $id => $cantidad) {
                    if (is_numeric($id) && is_numeric($cantidad)) {
                        $quedan[(int) $id] = (int) $cantidad;
                    }
                }

                try {
                    // Con el de la bodega entera, primero cada producto queda con el suyo (los demás siguen igual).
                    $cambiaron = DB::transaction(function () use ($servicio, $estado, $bodega, $record, $quedan, $usuario): int {
                        if ($estado === 'bodega') {
                            $servicio->porProducto($bodega, $usuario);
                        }

                        return $servicio->quitarYContar($bodega, $record, $quedan, $usuario);
                    });
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();
                    $action->halt();

                    return;
                }

                $this->enteras = [];

                Notification::make()
                    ->title('Stock infinito quitado')
                    ->body("{$record->descripcion}: desde ahora cada venta descuenta. Hay ".EntradaOBaja::hay($bodega, $record).'.'.($cambiaron > 0 ? ' El conteo quedó en el kárdex.' : ''))
                    ->success()
                    ->send();
            });
    }

    /**
     * Cómo está el stock infinito del producto en la bodega que se ve (lo
     * lee de la base, no de la lista): 'bodega', 'producto', 'aqui' o null.
     */
    private function estadoDe(Producto $producto): ?string
    {
        $bodega = $this->bodega();

        return match (true) {
            $bodega === null                                           => null,
            $this->bodegaEntera()                                      => 'bodega',
            $producto->stock_infinito                                  => 'producto',
            StockInfinitoEnBodega::de($bodega, [$producto->id]) !== [] => 'aqui',
            default                                                    => null,
        };
    }

    /**
     * El producto con su stock infinito en la bodega que se ve (desde
     * cuándo, quién y por qué), para el modal.
     */
    private function conSuStock(Producto $producto): Producto
    {
        $renglon = StockInfinitoEnBodega::renglon((int) $this->bodega(), $producto->id);

        $producto->setAttribute('stock_infinito_aqui', $renglon !== null);
        $producto->setAttribute('stock_infinito_desde', $renglon?->stock_infinito_desde?->toDateTimeString());
        $producto->setAttribute('stock_infinito_quien', $renglon?->puestoPor?->name);
        $producto->setAttribute('stock_infinito_motivo', $renglon?->stock_infinito_motivo);

        return $producto;
    }

    /**
     * «Poner stock infinito» o «Quitar stock infinito» a los marcados, en la
     * bodega que se ve (administración sin bodega escogida: la escoge).
     */
    private function stockInfinitoEnVarios(bool $poner): BulkAction
    {
        return BulkAction::make($poner ? 'ponerStockInfinito' : 'quitarStockInfinito')
            ->label($poner ? 'Poner stock infinito' : 'Quitar stock infinito')
            ->icon($poner ? Heroicon::OutlinedCheckCircle : Heroicon::OutlinedXCircle)
            ->color($poner ? 'primary' : 'gray')
            ->modalHeading(fn (Collection $records): string => ($poner ? 'Poner stock infinito a ' : 'Quitar el stock infinito a ').($records->count() === 1 ? '1 producto' : $records->count().' productos'))
            ->modalDescription($poner
                ? 'En la bodega se venden sin límite y sus ventas, devoluciones y cambios no les mueven la existencia; las compras, entradas, bajas y conteos sí. Lo que hay se queda igual y las demás bodegas siguen igual.'
                : 'Desde ahora sus ventas descuentan de la bodega. Lo que hay se queda igual: después cuéntelos con «Contar» o «Conteo interno».')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel($poner ? 'Poner stock infinito' : 'Quitar stock infinito')
            ->schema(fn (): array => array_values(array_filter([
                $this->bodega() === null
                    ? Select::make('bodega_id')
                        ->label('Bodega')
                        ->options(fn (): array => Bodega::query()->activas()->orderBy('nombre')->pluck('nombre', 'id')->all())
                        ->required()
                    : null,
                $poner
                    ? TextInput::make('motivo')
                        ->label('Motivo (opcional)')
                        ->placeholder('Ej. todavía no se ha contado')
                        ->maxLength(200)
                    : null,
            ])))
            ->action(function (array $data, Collection $records) use ($poner): void {
                $usuario = Acceso::usuario();
                $bodega = $usuario !== null && $usuario->veTodasLasBodegas() ? ($this->bodega() ?? self::entero($data['bodega_id'] ?? null)) : $usuario?->bodega_id;

                if ($usuario === null || $bodega === null) {
                    Notification::make()->title('Escoja la bodega')->danger()->send();

                    return;
                }

                $ids = [];

                foreach ($records as $producto) {
                    if ($producto instanceof Producto) {
                        $ids[] = $producto->id;
                    }
                }

                $servicio = app(StockInfinitoEnBodega::class);

                // Con el de la bodega entera, primero cada producto queda con el suyo: a los marcados se les quita.
                if (! $poner) {
                    $servicio->porProducto($bodega, $usuario);
                    $this->enteras = [];
                }

                $cambiaron = $poner
                    ? $servicio->poner($bodega, $ids, is_string($data['motivo'] ?? null) ? $data['motivo'] : null, $usuario)
                    : $servicio->quitar($bodega, $ids);

                Notification::make()
                    ->title(match (true) {
                        $cambiaron === 0 => 'Ya estaban así',
                        $poner           => $cambiaron === 1 ? '1 producto con stock infinito' : "{$cambiaron} productos con stock infinito",
                        default          => $cambiaron === 1 ? '1 producto vuelve a descontar' : "{$cambiaron} productos vuelven a descontar",
                    })
                    ->body(Bodega::query()->whereKey($bodega)->value('nombre'))
                    ->success()
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * El Excel de esos productos (los de la lista o los marcados): código,
     * producto, proveedor, lo que hay, en unidades, si tiene stock infinito
     * y su último movimiento.
     *
     * @param iterable<mixed> $productos
     */
    private function excel(iterable $productos): BinaryFileResponse
    {
        $bodega = $this->bodega();
        $codigo = $bodega === null ? 'todas' : mb_strtolower((string) Bodega::query()->whereKey($bodega)->value('codigo'));
        $sistema = Kardex::sistema();
        $filas = [];

        foreach ($productos as $producto) {
            if (! $producto instanceof Producto) {
                continue;
            }

            $sinLimite = $this->sinLimiteAqui($producto);
            $ultimo = $producto->getAttribute('ultimo_movimiento');
            $tipo = self::tipoDelUltimo($producto);

            $filas[] = [
                $producto->codigo,
                $producto->descripcion,
                $producto->proveedor->nombre,
                $producto->existenciaPorPresentacion(self::porPresentacion($producto)),
                self::unidades($producto),
                match ($sinLimite['de'] ?? null) {
                    'bodega'   => 'TODA LA BODEGA',
                    'producto' => 'EN TODAS LAS BODEGAS',
                    'aqui'     => 'SÍ'.self::desdeYQuien($sinLimite),
                    default    => '',
                },
                is_string($ultimo) ? Carbon::parse($ultimo)->format('d/m/Y h:i a').($tipo === null ? '' : ' · '.$tipo) : 'NUNCA',
            ];
        }

        $hoja = new HojaReporte('Existencias', [
            'Productos y existencias · '.$this->nombreBodega(),
            'Al '.now()->format('d/m/Y h:i a').' · '.(Acceso::usuario()->name ?? ''),
        ], [
            'Código'            => HojaReporte::TEXTO,
            'Producto'          => HojaReporte::TEXTO,
            'Proveedor'         => HojaReporte::TEXTO,
            'Hay'               => HojaReporte::TEXTO,
            'En unidades'       => HojaReporte::ENTERO,
            'Stock infinito'    => HojaReporte::TEXTO,
            'Último movimiento' => HojaReporte::TEXTO,
        ], $filas);

        return Excel::download($hoja, ($sistema === '' ? '' : $sistema.'-').'existencias-'.$codigo.'-'.now()->format('Y-m-d').'.xlsx');
    }

    /**
     * "Conteo interno" de un producto: cada presentación con lo que hay, para
     * dejarla en lo que hay ahora (con − y + al lado; debajo, cuánto sube o
     * baja) y, si se quiere, un detalle.
     */
    private function conteoInterno(): Action
    {
        return Action::make('conteoInterno')
            ->label('Conteo interno')
            ->icon(Heroicon::OutlinedArrowsUpDown)
            ->color('primary')
            ->modalHeading(fn (Producto $record): string => 'Conteo interno · '.$record->descripcion)
            ->modalDescription('Mientras se cuadra la bodega: cada presentación sale con lo que hay; déjela en lo que hay ahora (escríbalo o use − y +). Si había 100 y escribe 80, baja 20; si escribe 120, sube 20. Las cajas cerradas y las unidades sueltas van aparte. Queda en el kárdex como conteo interno; el costo no cambia.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Guardar')
            ->fillForm(function (Producto $record): array {
                $bodega = $this->bodega();

                return ['bodega_id' => $bodega, 'quedan' => $bodega === null ? [] : self::loQueHay($record, $bodega), 'detalle' => null];
            })
            ->schema(fn (Producto $record): array => [
                Select::make('bodega_id')
                    ->label('Bodega')
                    ->options(fn (): array => Bodega::query()->activas()->orderBy('nombre')->pluck('nombre', 'id')->all())
                    ->required()
                    ->live()
                    // Con otra bodega, cada presentación vuelve a salir con lo que hay en ella.
                    ->afterStateUpdated(function (mixed $state, Set $set) use ($record): void {
                        $bodega = self::entero($state);
                        $set('quedan', $bodega === null ? [] : self::loQueHay($record, $bodega));
                    })
                    ->visible(Acceso::veTodo()),
                TextEntry::make('hay')
                    ->label('Hay ahora')
                    ->state(function (Get $get) use ($record): string {
                        $bodega = self::bodegaDelModal($get('bodega_id'));

                        return $bodega === null ? 'Escoja la bodega' : EntradaOBaja::hay($bodega, $record);
                    }),
                Grid::make(['default' => 2])->schema(self::camposDeConteo($record)),
                TextInput::make('detalle')
                    ->label('Detalle (opcional)')
                    ->placeholder('Ej. cuadre del pasillo 3')
                    ->maxLength(200),
            ])
            ->action(function (array $data, Producto $record, Action $action): void {
                $usuario = Acceso::usuario();

                if ($usuario === null) {
                    return;
                }

                $bodega = $usuario->veTodasLasBodegas() ? self::entero($data['bodega_id'] ?? null) : $usuario->bodega_id;

                if ($bodega === null) {
                    Notification::make()->title($usuario->veTodasLasBodegas() ? 'Escoja la bodega' : 'Su usuario no tiene bodega asignada')->danger()->send();

                    $action->halt();

                    return;
                }

                // Lo vacío no se toca.
                $quedan = [];

                foreach (is_array($data['quedan'] ?? null) ? $data['quedan'] : [] as $id => $cantidad) {
                    if (is_numeric($id) && is_numeric($cantidad)) {
                        $quedan[(int) $id] = (int) $cantidad;
                    }
                }

                $antes = EntradaOBaja::hay($bodega, $record);

                try {
                    $cambiaron = app(EntradaOBaja::class)->conteoInterno($bodega, $record, $quedan, is_string($data['detalle'] ?? null) ? $data['detalle'] : null, $usuario);
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    $action->halt();

                    return;
                }

                if ($cambiaron === 0) {
                    Notification::make()->title('No cambió: ya había eso')->body("{$record->descripcion}: {$antes}.")->info()->send();

                    return;
                }

                Notification::make()
                    ->title('Conteo interno guardado')
                    ->body("{$record->descripcion}: {$antes} → ".EntradaOBaja::hay($bodega, $record).'. Quedó en el kárdex.')
                    ->success()
                    ->send();
            });
    }

    /**
     * "Entrada" o "Baja" de un producto: cuántas de cada presentación, el
     * motivo y (con «Otro», obligatorio) el detalle.
     */
    private function movimiento(bool $baja): Action
    {
        return Action::make($baja ? 'baja' : 'entrada')
            ->label($baja ? 'Baja' : 'Entrada')
            ->icon($baja ? Heroicon::OutlinedArchiveBoxXMark : Heroicon::OutlinedPlusCircle)
            ->color($baja ? 'danger' : 'success')
            ->modalHeading(fn (Producto $record): string => ($baja ? 'Dar de baja · ' : 'Entrada · ').$record->descripcion)
            ->modalDescription($baja
                ? 'Lo que sale de la bodega y no se vende: dañado, vencido, perdido… Escriba cuántas de cada presentación (las cajas cerradas y las unidades sueltas aparte). Queda en el kárdex como baja, con el motivo.'
                : 'Lo que está en la bodega y no se había registrado (o sobró, o llegó de otra bodega). Escriba cuántas entran de cada presentación. Queda en el kárdex como entrada sin compra, con el motivo; el costo no cambia.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel($baja ? 'Dar de baja' : 'Registrar entrada')
            ->fillForm(fn (): array => [
                'bodega_id'  => $this->bodega(),
                'motivo'     => $baja ? 'DAÑADO' : 'NO REGISTRADO',
                'cantidades' => [],
                'detalle'    => null,
            ])
            ->schema(fn (Producto $record): array => [
                Select::make('bodega_id')
                    ->label('Bodega')
                    ->options(fn (): array => Bodega::query()->activas()->orderBy('nombre')->pluck('nombre', 'id')->all())
                    ->required()
                    ->live()
                    ->visible(Acceso::veTodo()),
                TextEntry::make('hay')
                    ->label('Hay ahora')
                    ->state(function (Get $get) use ($record): string {
                        $bodega = self::bodegaDelModal($get('bodega_id'));

                        return $bodega === null ? 'Escoja la bodega' : EntradaOBaja::hay($bodega, $record);
                    }),
                Select::make('motivo')
                    ->label('Motivo')
                    ->options($baja ? EntradaOBaja::BAJAS : EntradaOBaja::ENTRADAS)
                    ->required()
                    ->live(),
                Grid::make(['default' => 2])->schema(self::campos($record)),
                TextInput::make('detalle')
                    ->label('Detalle')
                    ->placeholder($baja ? 'Ej. se mojaron con la lluvia' : 'Ej. estaba en el fondo de la bodega')
                    ->required(fn (Get $get): bool => $get('motivo') === 'OTRO')
                    ->maxLength(200),
            ])
            ->action(function (array $data, Producto $record, Action $action) use ($baja): void {
                $usuario = Acceso::usuario();

                if ($usuario === null) {
                    return;
                }

                $bodega = $usuario->veTodasLasBodegas() ? self::entero($data['bodega_id'] ?? null) : $usuario->bodega_id;

                if ($bodega === null) {
                    Notification::make()->title($usuario->veTodasLasBodegas() ? 'Escoja la bodega' : 'Su usuario no tiene bodega asignada')->danger()->send();

                    $action->halt();

                    return;
                }

                $cantidades = [];

                foreach (is_array($data['cantidades'] ?? null) ? $data['cantidades'] : [] as $id => $cantidad) {
                    if (is_numeric($id) && is_numeric($cantidad) && (int) $cantidad !== 0) {
                        $cantidades[(int) $id] = (int) $cantidad;
                    }
                }

                $motivo = is_string($data['motivo'] ?? null) ? $data['motivo'] : '';
                $detalle = is_string($data['detalle'] ?? null) ? $data['detalle'] : null;
                $antes = EntradaOBaja::hay($bodega, $record);
                $servicio = app(EntradaOBaja::class);

                try {
                    if ($baja) {
                        $servicio->baja($bodega, $record, $cantidades, $motivo, $detalle, $usuario);
                    } else {
                        $servicio->entrada($bodega, $record, $cantidades, $motivo, $detalle, $usuario);
                    }
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    $action->halt();

                    return;
                }

                Notification::make()
                    ->title($baja ? 'Baja registrada' : 'Entrada registrada')
                    ->body("{$record->descripcion}: {$antes} → ".EntradaOBaja::hay($bodega, $record).'. Quedó en el kárdex.')
                    ->success()
                    ->send();
            });
    }

    /**
     * Un campo por presentación (las que se venden y las que todavía tienen
     * algo en alguna bodega), la más grande primero: cuántas entran o salen.
     *
     * @return list<TextInput>
     */
    private static function campos(Producto $producto): array
    {
        $presentaciones = self::presentacionesDe($producto);
        $varias = $producto->presentaciones->count() > 1;

        return array_map(fn (Presentacion $presentacion): TextInput => TextInput::make("cantidades.{$presentacion->id}")
            ->label(self::etiqueta($presentacion, $varias))
            ->placeholder('0')
            ->numeric()
            ->integer()
            ->minValue(0)
            ->maxValue(EntradaOBaja::MAXIMO), $presentaciones);
    }

    /**
     * Conteo interno: un campo por presentación con lo que hay ahora (sale
     * con lo que había), con − y + a los lados y, debajo, cuánto sube o
     * baja: "Había 100 · baja 20".
     *
     * @return list<TextInput>
     */
    private static function camposDeConteo(Producto $producto): array
    {
        $presentaciones = self::presentacionesDe($producto);
        $varias = $producto->presentaciones->count() > 1;

        return array_map(function (Presentacion $presentacion) use ($varias): TextInput {
            $campo = "quedan.{$presentacion->id}";

            return TextInput::make($campo)
                ->label(self::etiqueta($presentacion, $varias))
                ->numeric()
                ->integer()
                ->minValue(0)
                ->maxValue(EntradaOBaja::MAXIMO)
                ->live(debounce: 400)
                ->prefixAction(Action::make('restar')
                    ->icon(Heroicon::Minus)
                    ->label('Uno menos')
                    ->action(fn (Set $set, mixed $state): mixed => $set($campo, max(0, self::numero($state) - 1))))
                ->suffixAction(Action::make('sumar')
                    ->icon(Heroicon::Plus)
                    ->label('Uno más')
                    ->action(fn (Set $set, mixed $state): mixed => $set($campo, self::numero($state) + 1)))
                ->helperText(function (Get $get, mixed $state) use ($presentacion): string {
                    $bodega = self::bodegaDelModal($get('bodega_id'));

                    if ($bodega === null) {
                        return '';
                    }

                    $habia = Existencia::de($bodega, $presentacion->id);

                    if (! is_numeric($state)) {
                        return "Había {$habia} · se queda igual";
                    }

                    $cambio = (int) $state - $habia;

                    return "Había {$habia} · ".match (true) {
                        $cambio > 0 => "sube {$cambio}",
                        $cambio < 0 => 'baja '.(-$cambio),
                        default     => 'sin cambio',
                    };
                });
        }, $presentaciones);
    }

    /**
     * Lo que hay de cada presentación del conteo en la bodega, para llenarlo.
     *
     * @return array<int, int>
     */
    private static function loQueHay(Producto $producto, int $bodegaId): array
    {
        $hay = Existencia::porPresentacion($bodegaId, $producto->id);
        $quedan = [];

        foreach (self::presentacionesDe($producto) as $presentacion) {
            $quedan[$presentacion->id] = $hay[$presentacion->id] ?? 0;
        }

        return $quedan;
    }

    /**
     * Las que se mueven: las que se venden y las que todavía tienen algo en
     * alguna bodega, la más grande primero.
     *
     * @return list<Presentacion>
     */
    private static function presentacionesDe(Producto $producto): array
    {
        $producto->loadMissing('presentaciones.unidadMedida');
        $conExistencia = Existencia::query()->where('producto_id', $producto->id)->where('cantidad', '!=', 0)->pluck('presentacion_id')->all();

        return array_values($producto->presentaciones
            ->filter(fn (Presentacion $presentacion): bool => $presentacion->activo || in_array($presentacion->id, $conExistencia, true))
            ->sortByDesc('contenido')
            ->all());
    }

    /**
     * "Cajas de 24 (CJ24)", "Unidades sueltas (UN)".
     */
    private static function etiqueta(Presentacion $presentacion, bool $varias): string
    {
        return mb_ucfirst($presentacion->palabra(2)).($presentacion->es_base && $varias ? ' sueltas' : '')." ({$presentacion->sigla()})";
    }

    private static function numero(mixed $valor): int
    {
        return is_numeric($valor) ? (int) $valor : 0;
    }

    /**
     * Lo que hay de cada presentación (las existencias que trae la consulta).
     *
     * @return array<int, int>
     */
    private static function porPresentacion(Producto $producto): array
    {
        $cantidades = [];

        foreach ($producto->existencias as $existencia) {
            $cantidades[$existencia->presentacion_id] = ($cantidades[$existencia->presentacion_id] ?? 0) + $existencia->cantidad;
        }

        return $cantidades;
    }

    /**
     * En el modal: la bodega escogida (administración) o la del encargado.
     */
    private static function bodegaDelModal(mixed $escogida): ?int
    {
        $usuario = Acceso::usuario();

        if ($usuario !== null && ! $usuario->veTodasLasBodegas()) {
            return $usuario->bodega_id;
        }

        return self::entero($escogida);
    }

    private static function entero(mixed $valor): ?int
    {
        return is_numeric($valor) && (int) $valor > 0 ? (int) $valor : null;
    }
}
