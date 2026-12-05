<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\EntradaOBaja;
use App\Filament\Resources\Productos\Actions\AjustarExistenciaAction;
use App\Filament\Resources\Productos\ProductoResource;
use App\Filament\Support\Acceso;
use App\Models\Bodega;
use App\Models\Existencia;
use App\Models\MovimientoInventario;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Support\Busqueda;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

/**
 * Inventario → Productos y existencias: lo que hay de cada producto en la
 * bodega (por presentación: "2 CJ12 · 5 UN"), para irlo corrigiendo sin
 * subir un conteo entero:
 *
 *  - "Conteo interno": mientras se cuadra la bodega (antes de empezar a
 *    facturar), cada presentación sale con lo que hay y se deja en lo que
 *    hay ahora (escribiéndolo o con − y +): de 100 a 80 baja 20, de 100 a
 *    120 sube 20. Debajo dice cuánto sube o baja.
 *  - "Entrada": lo que está en la bodega y no se había registrado (o sobró,
 *    o llegó de otra bodega). Suma, sin compra.
 *  - "Baja": lo dañado, vencido, perdido, consumido… Resta, sin venta.
 *  - "Contar": deja cada presentación en lo que se contó
 *    (AjustarExistenciaAction, el mismo de Productos y precios).
 *
 * Todo queda en el kárdex con quién, cuándo y el motivo
 * (App\Domain\Inventario\EntradaOBaja). El encargado ve y mueve su bodega;
 * administración escoge la bodega (sin escoger, ve lo de todas y la escoge
 * al mover). Un producto que no está en el catálogo se crea en Productos y
 * precios ("Producto nuevo") y después se le da entrada aquí.
 */
class Existencias extends Page implements HasTable
{
    use InteractsWithTable;

    protected string $view = 'filament.inventario.existencias';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCube;

    protected static ?int $navigationSort = 0;

    protected static ?string $slug = 'existencias';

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

    public function getSubheading(): string
    {
        $bodega = $this->bodega();

        return ($bodega === null ? 'Lo que hay de cada producto en todas las bodegas.' : 'Lo que hay de cada producto en '.Bodega::query()->whereKey($bodega)->value('nombre').'.')
            .' «Conteo interno»: sube o baja lo que hay mientras se cuadra. «Entrada»: lo que no se había registrado. «Baja»: lo dañado, vencido o perdido. «Contar»: deja lo que se contó. Todo queda en el kárdex.';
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
                TextColumn::make('existencia')
                    ->label('Hay')
                    ->state(fn (Producto $record): string => $record->existenciaPorPresentacion(self::porPresentacion($record)))
                    ->description(fn (Producto $record): ?string => $record->stock_infinito ? 'stock infinito' : null)
                    ->color(fn (Producto $record): string => match (true) {
                        self::unidades($record) > 0 => 'success',
                        self::unidades($record) < 0 => 'danger',
                        default                     => 'gray',
                    })
                    ->weight('semibold'),
                TextColumn::make('unidades')
                    ->label('En unidades')
                    ->state(fn (Producto $record): int => self::unidades($record))
                    ->numeric()
                    ->alignEnd()
                    // Es la suma que trae la consulta (alias), no una columna de productos.
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('unidades', $direction === 'desc' ? 'desc' : 'asc'))
                    ->toggleable(),
                TextColumn::make('ultimo_movimiento')
                    ->label('Último movimiento')
                    ->since()
                    ->dateTimeTooltip('d/m/Y h:i a')
                    ->placeholder('Nunca')
                    ->color('gray')
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderByRaw('ultimo_movimiento '.($direction === 'desc' ? 'DESC' : 'ASC').' NULLS LAST')),
            ])
            ->defaultSort('descripcion')
            ->striped()
            ->paginated([25, 50, 100])
            ->searchPlaceholder('Código o nombre del producto')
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
                    ->options(['con' => 'Con existencia', 'sin' => 'Sin existencia', 'negativa' => 'En negativo'])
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
                $this->conteoInterno(),
                $this->movimiento(false),
                $this->movimiento(true),
                AjustarExistenciaAction::make()->label('Contar'),
                ActionGroup::make([
                    Action::make('verProducto')
                        ->label('Ver producto y su kárdex')
                        ->icon(Heroicon::OutlinedEye)
                        ->url(fn (Producto $record): string => ProductoResource::getUrl('view', ['record' => $record])),
                ]),
            ])
            ->emptyStateHeading('No hay productos con eso')
            ->emptyStateDescription('Si el producto no está en el catálogo, créelo con «Producto nuevo» y después dele entrada.');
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
                ->tooltip('¿No está en la lista? Créelo en Productos y precios y después dele entrada aquí.')
                ->url(fn (): string => ProductoResource::getUrl('create'))
                ->visible(fn (): bool => ProductoResource::canCreate()),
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
     * presentación) y la fecha de su último movimiento.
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

        $ultimo = MovimientoInventario::query()
            ->select('movimientos_inventario.created_at')
            ->whereColumn('movimientos_inventario.producto_id', 'productos.id')
            ->when($bodega !== null, fn (Builder $query): Builder => $query->where('movimientos_inventario.bodega_id', $bodega))
            ->orderByDesc('movimientos_inventario.id')
            ->limit(1);

        return Producto::query()
            ->select('productos.*')
            ->addSelect(['unidades' => $unidades, 'ultimo_movimiento' => $ultimo])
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
    }

    /**
     * Filtro «Existencia»: con algo, en cero o en negativo (en la bodega que se ve).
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
            default    => $query,
        };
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
     * Lo que hay en unidades base (la suma que trae la consulta).
     */
    private static function unidades(Producto $producto): int
    {
        $unidades = $producto->getAttribute('unidades');

        return is_numeric($unidades) ? (int) $unidades : 0;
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
