<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Tables;

use App\Domain\Precios\CalculadoraPrecio;
use App\Domain\Precios\PreciosDeBodega;
use App\Filament\Resources\Productos\Actions\ActualizarPrecioAction;
use App\Filament\Resources\Productos\Actions\AjustarExistenciaAction;
use App\Filament\Resources\Productos\ProductoResource;
use App\Filament\Support\Acceso;
use App\Models\Bodega;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Support\Busqueda;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\Size;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\Indicator;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * Lista de precios: una fila por producto con lo que el vendedor necesita
 * de un vistazo: el precio de venta al cliente de cada presentación que se
 * vende (con ISV si es gravado): "UN L 12.39", "CJ12 L 148.68"…; el fijo
 * (puesto a mano, las compras no lo cambian) lleva "fijo". Administración y
 * bodega ven además el costo por unidad (con ISV si es gravado) y el
 * interruptor de stock infinito de cada producto (también para varios a la
 * vez: marcarlos y "Stock infinito" arriba), que vale en todas las bodegas:
 * solo lo ve administración (2026-12-29). El encargado pone el de la suya
 * en Inventario → Productos y existencias.
 *
 * Costos y precios son los de la bodega (ListProductos los pone): la del
 * encargado o la que administración escoge en el filtro «Precios» (sin
 * escoger, los de base). Con bodega, "Se vende aquí" dice si el producto se
 * vende en ella (también para varios a la vez).
 *
 * Compacta (diseño del 2026-12-09, canvas «Pedidos compacto», «Productos y
 * precios · compacto»): el nombre en un renglón y debajo el código, la
 * categoría, el ISV (G/E) y la utilidad; Pres. · Costo · Precio · Existencia
 * con una línea por presentación, en el mismo orden en las cuatro (se lee de
 * corrido: CJ24 · costo · precio · cuántas hay; la sigla solo en Pres.).
 * Cabe sin barra de lado en una laptop (2026-12-09): celdas más angostas y,
 * en pantallas de menos de 1280 px, "Actualizar" solo con el ícono. Los
 * estilos (filas más bajas, colores de la existencia) en
 * filament/productos/estilos.
 */
class ProductosTable
{
    /** En el filtro «Tipo de producto»: los que todavía no tienen. */
    private const SIN_TIPO = 'sin';

    public static function configure(Table $table): Table
    {
        $verCostos = ProductoResource::puedeVerCostos();
        // El stock infinito de aquí vale en todas las bodegas: el encargado no toca el de las otras.
        $verInfinito = $verCostos && Acceso::veTodo();

        return $table
            ->columns([
                TextColumn::make('descripcion')
                    ->label('Producto')
                    // Sin importar tildes en la descripción (Busqueda).
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $q): Builder => $q
                        ->where('productos.codigo', 'ilike', '%'.$search.'%')
                        ->orWhere(fn (Builder $d): Builder => Busqueda::en($d, ['productos.descripcion'], $search))))
                    ->sortable()
                    ->weight('semibold')
                    // En un renglón; debajo el código, la categoría, el ISV y la utilidad.
                    ->limit(50)
                    ->tooltip(fn (Producto $record): ?string => mb_strlen($record->descripcion) > 50 ? $record->descripcion : null)
                    ->description(fn (Producto $record): HtmlString => self::datos($record, $verCostos)),
                TextColumn::make('codigo')
                    ->label('Código')
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('proveedor_etiqueta')
                    ->label('Proveedor')
                    ->state(fn (Producto $record): string => $record->proveedor->etiqueta())
                    // Los otros que también lo venden (la compra los anota sola).
                    ->description(fn (Producto $record): ?string => $record->otrosProveedores->isEmpty() ? null : 'También: '.$record->otrosProveedores->pluck('nombre')->implode(', '))
                    ->badge()
                    ->color('gray')
                    ->toggleable(isToggledHiddenByDefault: true),

                // Una línea por presentación, en el mismo orden en Pres., Costo, Precio y Existencia.
                TextColumn::make('presentaciones_siglas')
                    ->label('Pres.')
                    ->state(fn (Producto $record): array => array_map(fn (Presentacion $presentacion): string => $presentacion->sigla(), self::renglones($record)))
                    ->listWithLineBreaks()
                    ->fontFamily(FontFamily::Mono)
                    ->weight('bold')
                    ->color('gray'),
                TextColumn::make('costos')
                    ->label('Costo')
                    ->state(fn (Producto $record): array => self::costos($record))
                    ->listWithLineBreaks()
                    ->tooltip(fn (Producto $record): string => $record->gravado ? 'Costo promedio de cada presentación, con ISV' : 'Costo promedio de cada presentación')
                    ->alignEnd()
                    ->color('gray')
                    ->visible($verCostos),
                TextColumn::make('precios')
                    ->label('Precio')
                    ->state(fn (Producto $record): array => self::precios($record, $verCostos))
                    ->listWithLineBreaks()
                    ->html()
                    ->alignEnd()
                    ->weight('bold')
                    ->color('primary'),
                TextColumn::make('existencia')
                    ->label(fn (): string => Acceso::veTodo() ? 'Existencia (todas)' : 'Existencia')
                    ->state(fn (Producto $record): array => self::existencias($record))
                    ->listWithLineBreaks()
                    ->html()
                    ->tooltip(fn (): ?string => Acceso::veTodo() ? 'De todas las bodegas' : null)
                    ->weight('semibold')
                    ->alignEnd()
                    // Es la suma que trae la consulta (alias), no una columna de productos.
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('existencia', $direction === 'desc' ? 'desc' : 'asc')),
                ToggleColumn::make('se_vende_aqui')
                    ->label('Se vende')
                    ->getStateUsing(fn (Producto $record): bool => $record->presentaciones->first()->seVendeEnBodega ?? true)
                    ->tooltip('Apagado: no sale en la preventa ni en los pedidos de esta bodega.')
                    ->alignCenter()
                    ->visible(fn (mixed $livewire): bool => $verCostos && ProductoResource::bodegaDePrecios($livewire) !== null)
                    ->updateStateUsing(function (Producto $record, bool $state, mixed $livewire): bool {
                        $bodega = ProductoResource::bodegaDePrecios($livewire);

                        if ($bodega === null) {
                            return ! $state;
                        }

                        PreciosDeBodega::marcar($bodega, [$record->id], $state);

                        Notification::make()
                            ->title(($state ? 'Se vende en ' : 'Ya no se vende en ').ProductoResource::nombreDePrecios($bodega).": {$record->descripcion}")
                            ->success()
                            ->send();

                        return $state;
                    }),
                ToggleColumn::make('stock_infinito')
                    ->label('Stock ∞')
                    ->tooltip('Encendido: se vende sin límite en todas las bodegas y sus ventas no mueven la existencia (las compras y los conteos sí).')
                    ->onColor('warning')
                    ->alignCenter()
                    ->visible($verInfinito)
                    ->afterStateUpdated(function (Producto $record, bool $state): void {
                        Notification::make()
                            ->title($state ? "Stock infinito: {$record->descripcion}" : "Con inventario: {$record->descripcion}")
                            ->body($state ? 'Se vende sin límite y sus ventas no mueven la existencia.' : 'Sus ventas vuelven a descontar de la bodega.')
                            ->success()
                            ->send();
                    }),
                TextColumn::make('precio_actualizado_at')
                    ->label('Actualizado')
                    ->since()
                    ->dateTimeTooltip('d/m/Y H:i')
                    ->sortable()
                    ->color('gray')
                    ->toggleable(),
            ])
            // Con la bodega de los precios (la del encargado o la escogida): primero los que se venden ahí; luego por nombre.
            ->defaultSort(fn (Builder $query, mixed $livewire): Builder => self::primeroLosQueSeVenden($query, ProductoResource::bodegaDePrecios($livewire))->orderBy('productos.descripcion'))
            ->striped()
            ->extraAttributes(['class' => 'pp-tabla'])
            ->paginated([25, 50, 100])
            ->searchPlaceholder('Código o nombre del producto')
            ->filters([
                SelectFilter::make('categoria_id')
                    ->label('Categoría')
                    ->relationship('categoria', 'nombre')
                    ->searchable()
                    ->preload(),
                // El tipo de la sublista de productos; «Sin tipo», para encontrar los que faltan.
                SelectFilter::make('tipo')
                    ->label('Tipo de producto')
                    ->options(fn (): array => [self::SIN_TIPO => 'Sin tipo'] + TipoProducto::opciones())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => match (true) {
                        blank($data['value'] ?? null)     => $query,
                        $data['value'] === self::SIN_TIPO => $query->whereNull('productos.tipo_producto_id'),
                        default                           => $query->where('productos.tipo_producto_id', (int) $data['value']),
                    }),
                TernaryFilter::make('gravado')
                    ->label('ISV')
                    ->trueLabel('Gravados (G)')
                    ->falseLabel('Exentos (E)'),
                TernaryFilter::make('precio_fijo')
                    ->label('Precio de venta')
                    ->trueLabel('Con alguno fijo (puesto a mano)')
                    ->falseLabel('Todos calculados con el %')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereHas('presentaciones', fn (Builder $q): Builder => $q->where('precio_fijo', true)),
                        false: fn (Builder $query): Builder => $query->whereDoesntHave('presentaciones', fn (Builder $q): Builder => $q->where('precio_fijo', true)),
                    )
                    ->visible($verCostos),
                Filter::make('precios')
                    ->schema([
                        Select::make('bodega')
                            ->label('Precios de la bodega')
                            ->options(fn (): array => Bodega::query()->activas()->orderBy('nombre')->pluck('nombre', 'id')->all())
                            ->placeholder('Base del catálogo')
                            ->visible(Acceso::veTodo()),
                        Select::make('venta')
                            ->label('En la bodega')
                            ->options(['si' => 'Los que se venden', 'no' => 'Los que no se venden'])
                            ->placeholder('Todos'),
                    ])
                    ->query(fn (Builder $query, array $data): Builder => self::porVenta($query, $data))
                    ->indicateUsing(function (array $data): array {
                        $bodega = ProductoResource::bodegaDe($data['bodega'] ?? null);
                        $indicadores = [];

                        if (Acceso::veTodo() && $bodega !== null) {
                            $indicadores[] = Indicator::make('Precios de '.ProductoResource::nombreDePrecios($bodega))->removeField('bodega');
                        }

                        if ($bodega !== null && in_array($data['venta'] ?? null, ['si', 'no'], true)) {
                            $indicadores[] = Indicator::make($data['venta'] === 'si' ? 'Se venden en la bodega' : 'No se venden en la bodega')->removeField('venta');
                        }

                        return $indicadores;
                    })
                    ->visible($verCostos),
                TernaryFilter::make('activo')
                    ->label('Estado')
                    ->trueLabel('Activos')
                    ->falseLabel('Inactivos')
                    ->default(true),
                TernaryFilter::make('stock_infinito')
                    ->label('Inventario')
                    ->trueLabel('Con stock infinito')
                    ->falseLabel('Con inventario')
                    ->visible($verInfinito),
            ])
            ->recordActions([
                ActualizarPrecioAction::make()
                    ->label('Actualizar')
                    ->button()
                    ->outlined()
                    ->size(Size::Small)
                    // En pantallas angostas solo el ícono (filament/productos/estilos).
                    ->tooltip('Actualizar precio')
                    ->extraAttributes(['class' => 'pp-actualizar']),
                ActionGroup::make([
                    ViewAction::make()->label('Ver, historial y kárdex'),
                    AjustarExistenciaAction::make(),
                    EditAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    self::seVendeEnVarios(true),
                    self::seVendeEnVarios(false),
                ])
                    ->label('En la bodega')
                    ->icon(Heroicon::OutlinedBuildingStorefront)
                    ->visible(fn (mixed $livewire): bool => $verCostos && ProductoResource::bodegaDePrecios($livewire) !== null),
                BulkActionGroup::make([
                    self::stockInfinitoEnVarios(true),
                    self::stockInfinitoEnVarios(false),
                ])
                    ->label('Stock infinito')
                    ->icon(Heroicon::OutlinedAdjustmentsHorizontal)
                    ->visible($verInfinito),
                self::tipoEnVarios()->visible($verCostos),
            ]);
    }

    /**
     * Poner (o quitar) el tipo de los productos marcados: en la sublista de
     * productos lo del mismo tipo sale junto, sea del proveedor que sea
     * (2026-12-19, pedido del cliente). Se puede crear un tipo nuevo ahí mismo.
     */
    private static function tipoEnVarios(): BulkAction
    {
        return BulkAction::make('ponerTipo')
            ->label('Poner tipo')
            ->icon(Heroicon::OutlinedTag)
            ->color('gray')
            ->modalHeading(fn (Collection $records): string => 'Tipo de '.($records->count() === 1 ? '1 producto' : $records->count().' productos'))
            ->modalDescription('En la sublista de productos lo del mismo tipo sale junto, sea del proveedor que sea. Sin tipo, sale al final, en «SIN TIPO».')
            ->schema([
                Select::make('tipo')
                    ->label('Tipo de producto')
                    ->options(fn (): array => TipoProducto::opciones())
                    ->searchable()
                    ->placeholder('Sin tipo (se lo quita)')
                    ->createOptionForm([
                        TextInput::make('nombre')
                            ->label('Tipo nuevo')
                            ->placeholder('GALLETAS, MASCOTAS, JUGOS Y NÉCTARES…')
                            ->required()
                            ->maxLength(80),
                    ])
                    // Si ya existe con ese nombre, se usa ese (no se repite).
                    ->createOptionUsing(fn (array $data): int => TipoProducto::llamado((string) $data['nombre'])->id),
            ])
            ->modalSubmitActionLabel('Guardar')
            ->action(function (Collection $records, array $data): void {
                $ids = [];

                foreach ($records as $producto) {
                    if ($producto instanceof Producto) {
                        $ids[] = $producto->id;
                    }
                }

                $tipo = filled($data['tipo'] ?? null) ? TipoProducto::query()->find((int) $data['tipo']) : null;
                $cuantos = Producto::query()->whereKey($ids)->update(['tipo_producto_id' => $tipo?->id]);
                $productos = $cuantos === 1 ? '1 producto' : "{$cuantos} productos";

                Notification::make()
                    ->title($tipo === null ? "Sin tipo: {$productos}" : "{$tipo->nombre}: {$productos}")
                    ->success()
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * Filtro «Precios» → «En la bodega»: los que se venden en ella o los que no.
     *
     * @param Builder<Producto> $query
     * @param array<string, mixed> $data
     *
     * @return Builder<Producto>
     */
    private static function porVenta(Builder $query, array $data): Builder
    {
        $bodega = ProductoResource::bodegaDe($data['bodega'] ?? null);

        return match (true) {
            $bodega === null                  => $query,
            ($data['venta'] ?? null) === 'si' => $query->seVendeEn($bodega),
            ($data['venta'] ?? null) === 'no' => $query->whereKey(PreciosDeBodega::noSeVendenEn($bodega)),
            default                           => $query,
        };
    }

    /**
     * Con una bodega, primero los productos que se venden en ella y después
     * los que no (los apagados en «Se vende»). Sin bodega, como venía.
     *
     * @param Builder<Producto> $query
     *
     * @return Builder<Producto>
     */
    private static function primeroLosQueSeVenden(Builder $query, ?int $bodega): Builder
    {
        if ($bodega === null) {
            return $query;
        }

        return $query->orderByRaw('EXISTS (SELECT 1 FROM producto_bodega pb WHERE pb.producto_id = productos.id AND pb.bodega_id = ? AND pb.se_vende = false)', [$bodega]);
    }

    /**
     * Que los productos marcados se vendan (o no) en la bodega que se ve.
     */
    private static function seVendeEnVarios(bool $seVende): BulkAction
    {
        return BulkAction::make($seVende ? 'seVendeEnLaBodega' : 'noSeVendeEnLaBodega')
            ->label($seVende ? 'Se venden en la bodega' : 'No se venden en la bodega')
            ->icon($seVende ? Heroicon::OutlinedCheckCircle : Heroicon::OutlinedNoSymbol)
            ->color($seVende ? 'success' : 'gray')
            ->requiresConfirmation()
            ->modalHeading(fn (Collection $records, mixed $livewire): string => ($seVende ? 'Vender en ' : 'Dejar de vender en ').ProductoResource::nombreDePrecios(ProductoResource::bodegaDePrecios($livewire)).': '.($records->count() === 1 ? '1 producto' : $records->count().' productos'))
            ->modalDescription($seVende
                ? 'Vuelven a salir en la preventa y en los pedidos de esa bodega, con sus precios ahí (o los de base si no tiene los suyos).'
                : 'Ya no salen en la preventa ni en los pedidos de esa bodega. Los pedidos que ya los traen se quedan como están.')
            ->modalSubmitActionLabel($seVende ? 'Vender' : 'Dejar de vender')
            ->action(function (Collection $records, mixed $livewire) use ($seVende): void {
                $bodega = ProductoResource::bodegaDePrecios($livewire);

                if ($bodega === null) {
                    Notification::make()->title('Escoja la bodega en el filtro «Precios»')->warning()->send();

                    return;
                }

                $ids = [];

                foreach ($records as $producto) {
                    if ($producto instanceof Producto) {
                        $ids[] = $producto->id;
                    }
                }

                $cambiaron = PreciosDeBodega::marcar($bodega, $ids, $seVende);

                Notification::make()
                    ->title(match (true) {
                        $cambiaron === 0 => 'Ya estaban así',
                        $seVende         => ($cambiaron === 1 ? '1 producto se vende' : "{$cambiaron} productos se venden").' en '.ProductoResource::nombreDePrecios($bodega),
                        default          => ($cambiaron === 1 ? '1 producto ya no se vende' : "{$cambiaron} productos ya no se venden").' en '.ProductoResource::nombreDePrecios($bodega),
                    })
                    ->success()
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * Poner (o quitar) el stock infinito de los productos marcados.
     */
    private static function stockInfinitoEnVarios(bool $poner): BulkAction
    {
        return BulkAction::make($poner ? 'ponerStockInfinito' : 'quitarStockInfinito')
            ->label($poner ? 'Poner stock infinito' : 'Quitar stock infinito')
            ->icon($poner ? Heroicon::OutlinedCheckCircle : Heroicon::OutlinedXCircle)
            ->color($poner ? 'warning' : 'gray')
            ->requiresConfirmation()
            ->modalHeading(fn (Collection $records): string => ($poner ? 'Poner stock infinito a ' : 'Quitar el stock infinito a ').($records->count() === 1 ? '1 producto' : $records->count().' productos'))
            ->modalDescription($poner
                ? 'Se venden sin límite en todas las bodegas y sus ventas no mueven la existencia. Las compras y los conteos (Inventario → Kárdex) sí.'
                : 'Sus ventas vuelven a descontar de la bodega. Suba antes el conteo (Inventario → Kárdex) para que la existencia esté al día.')
            ->modalSubmitActionLabel($poner ? 'Poner' : 'Quitar')
            ->action(function (Collection $records) use ($poner): void {
                $ids = [];

                foreach ($records as $producto) {
                    if ($producto instanceof Producto) {
                        $ids[] = $producto->id;
                    }
                }

                $cambiaron = Producto::query()->whereKey($ids)->where('stock_infinito', ! $poner)->update(['stock_infinito' => $poner]);

                Notification::make()
                    ->title(match (true) {
                        $cambiaron === 0 => 'Ya estaban así',
                        $poner           => $cambiaron === 1 ? '1 producto con stock infinito' : "{$cambiaron} productos con stock infinito",
                        default          => $cambiaron === 1 ? '1 producto vuelve a descontar' : "{$cambiaron} productos vuelven a descontar",
                    })
                    ->success()
                    ->send();
            })
            ->deselectRecordsAfterCompletion();
    }

    /**
     * "L 12.39", "L 148.68 · fijo" de cada renglón (sin precio: "sin precio";
     * la sigla va en Pres.).
     *
     * @return list<string>
     */
    private static function precios(Producto $producto, bool $verCostos): array
    {
        return array_values(collect(self::renglones($producto))
            ->map(fn (Presentacion $presentacion): string => ($presentacion->precio > 0 ? e(lempiras($presentacion->precioConIsv())) : '<span style="color:var(--danger-600)">sin precio</span>')
                .($verCostos && $presentacion->precio_fijo ? ' <span style="opacity:.6;font-weight:500">· fijo</span>' : ''))
            ->all());
    }

    /**
     * "L 10.65", "L 511.26": el costo promedio de cada una (la sigla va en Pres.).
     *
     * @return list<string>
     */
    private static function costos(Producto $producto): array
    {
        return array_values(collect(self::renglones($producto))
            ->map(fn (Presentacion $presentacion): string => lempiras(CalculadoraPrecio::conIsv($presentacion->costo, $producto->gravado)))
            ->all());
    }

    /**
     * Las presentaciones de cada renglón, en el mismo orden en Pres., Costo,
     * Precio y Existencia: las que se venden y, si una apagada todavía tiene
     * existencia, también esa (para no esconder lo que hay).
     *
     * @return list<Presentacion>
     */
    private static function renglones(Producto $producto): array
    {
        $hay = self::porPresentacion($producto);

        return array_values($producto->presentaciones
            ->filter(fn (Presentacion $presentacion): bool => $presentacion->activo || ($hay[$presentacion->id] ?? 0) !== 0)
            ->all());
    }

    /**
     * Cuántas hay de cada presentación, una por renglón: en verde si hay, en
     * rojo si no (en gris con stock infinito, que se vende igual).
     *
     * @return list<string>
     */
    private static function existencias(Producto $producto): array
    {
        $hay = self::porPresentacion($producto);

        return array_map(function (Presentacion $presentacion) use ($hay, $producto): string {
            $cantidad = $hay[$presentacion->id] ?? 0;
            $clase = match (true) {
                $cantidad > 0             => 'pp-hay',
                $producto->stock_infinito => 'pp-infinito',
                default                   => 'pp-falta',
            };

            return '<span class="'.$clase.'">'.number_format($cantidad).'</span>';
        }, self::renglones($producto));
    }

    /**
     * Debajo del nombre: "29000231 · DEL MONTE · G · 15% util." (la
     * utilidad, solo a quien ve costos).
     */
    private static function datos(Producto $producto, bool $verCostos): HtmlString
    {
        $isv = $producto->gravado
            ? '<span class="pp-isv pp-gravado" title="Gravado 15%">G</span>'
            : '<span class="pp-isv" title="Exento">E</span>';

        return new HtmlString(
            '<span class="pp-codigo">'.e($producto->codigo).'</span> · '.e($producto->categoria->nombre)
            .($producto->tipo === null ? '' : ' · '.e($producto->tipo->nombre)).' '.$isv
            .($verCostos ? ' · '.e(self::porcentaje(self::margen($producto))).' util.' : ''),
        );
    }

    /**
     * Lo que hay de cada presentación (las existencias que trae la consulta:
     * de su bodega o de todas).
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
     * El % de utilidad de la base (en la bodega que se ve) o, si no tiene propio, el del producto.
     */
    private static function margen(Producto $producto): float
    {
        $base = $producto->presentaciones->first(fn (Presentacion $presentacion): bool => $presentacion->es_base);

        return $base->margen ?? $producto->margenAplicado();
    }

    private static function porcentaje(float $margen): string
    {
        return rtrim(rtrim(number_format($margen * 100, 2), '0'), '.').'%';
    }
}
