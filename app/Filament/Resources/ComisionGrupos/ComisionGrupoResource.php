<?php

declare(strict_types=1);

namespace App\Filament\Resources\ComisionGrupos;

use App\Domain\Comisiones\GuardarEscalaBodega;
use App\Domain\Comisiones\GuardarGrupoComision;
use App\Domain\Comisiones\GuardarProductosDelGrupo;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Filament\Resources\ComisionGrupos\Pages\ManageComisionGrupos;
use App\Filament\Support\Acceso;
use App\Models\Bodega;
use App\Models\ComisionEscalaBodega;
use App\Models\ComisionGrupo;
use App\Models\ComisionGrupoProducto;
use App\Models\Producto;
use App\Support\Texto;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ViewField;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\ViewColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Str;

/**
 * Grupos de comisión: "LIMPIEZA" tiene su escala (0.5% desde 0, 1% desde
 * 80,000, 2% desde 100,000) y sus productos. Lo que no está en un grupo no
 * paga comisión.
 *
 * Los grupos y su escala son de todas las bodegas; administración los arma.
 * Los productos de cada grupo los escoge cada bodega (2026-12-10: no todas
 * trabajan igual), con el botón "Productos": un producto va en un solo grupo
 * de la bodega. Administración escoge arriba la bodega que ve; el encargado
 * ve y arma solo la suya. Cada bodega también puede poner sus propios montos
 * ("Por bodega" / "Mi bodega") y si no, usa la escala del grupo. Las metas
 * propias de un vendedor se ponen en Metas por vendedor.
 *
 * @extends \Filament\Resources\Resource<ComisionGrupo>
 */
class ComisionGrupoResource extends Resource
{
    /** El campo de la lista de productos en "Productos". */
    private const PRODUCTOS = 'productos';

    protected static ?string $model = ComisionGrupo::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $modelLabel = 'Grupo de comisión';

    protected static ?string $pluralModelLabel = 'Grupos de comisión';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?int $navigationSort = 3;

    public static function getNavigationGroup(): ?string
    {
        return 'Comisiones';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('nombre')
                    ->label('Nombre del grupo')
                    ->placeholder('Ej. Limpieza')
                    ->required()
                    ->maxLength(80)
                    ->mutateStateForValidationUsing(fn (?string $state): ?string => filled($state) ? Texto::mayusculas($state) : $state)
                    ->unique(ignoreRecord: true),
                Toggle::make('activo')
                    ->label('Paga comisión')
                    ->default(true)
                    ->inline(false)
                    ->helperText('Apagado, lo que se vende de sus productos no paga comisión.'),
                TextInput::make('descripcion')
                    ->label('Descripción')
                    ->placeholder('Opcional')
                    ->maxLength(255)
                    ->columnSpanFull(),
                CampoEscalones::make()
                    ->label('Escala para todas las bodegas')
                    ->columnSpanFull(),
                // Al cambiarlo, administración marca dónde se aplica la escala (sin ir bodega por bodega en «Por bodega»).
                CheckboxList::make('bodegas')
                    ->label('Se aplica en estas bodegas')
                    ->options(fn (): array => Bodega::query()->where('activa', true)->orderBy('nombre')->pluck('nombre', 'id')->all())
                    ->columns(3)
                    ->bulkToggleable()
                    ->required()
                    ->validationMessages(['required' => 'Marque al menos una bodega.'])
                    ->helperText('Las marcadas quedan con esta escala. Las demás se quedan como están: con sus montos de «Por bodega» o con la escala que tenían.')
                    ->visible(fn (string $operation): bool => $operation === 'edit' && Acceso::veTodo())
                    ->columnSpanFull(),
            ]);
    }

    public static function getEloquentQuery(): Builder
    {
        return ComisionGrupo::query()->with(['escalasBodega.bodega'])->withCount('metas');
    }

    public static function table(Table $table): Table
    {
        return $table
            // Una tarjeta por grupo: su escala en escalones, cómo va en cada bodega y sus productos en la bodega que se ve.
            ->columns([
                Stack::make([
                    ViewColumn::make('tarjeta')
                        ->view('filament.comisiones.tarjeta-grupo')
                        ->viewData(fn (HasTable $livewire): array => ['bodegaId' => self::bodegaId($livewire)])
                        ->state(fn (ComisionGrupo $record): string => $record->nombre)
                        ->searchable(query: fn (Builder $query, string $search, HasTable $livewire): Builder => $query->where(fn (Builder $q): Builder => $q
                            ->where('nombre', 'ilike', '%'.$search.'%')
                            ->orWhereHas('productos', fn (Builder $gp): Builder => self::deLaBodega($gp, self::bodegaId($livewire))
                                ->whereHas('producto', fn (Builder $p): Builder => $p->where(fn (Builder $w): Builder => $w
                                    ->where('descripcion', 'ilike', '%'.$search.'%')
                                    ->orWhere('codigo', 'ilike', '%'.$search.'%')))))),
                ]),
            ])
            ->contentGrid(['md' => 2, '2xl' => 3])
            ->extraAttributes(['class' => 'grupos-tarjetas'])
            ->searchPlaceholder('Grupo, código o producto')
            // Primero los que pagan; luego los que no tienen productos en la bodega y al final los apagados.
            ->defaultSort(function (Builder $query, HasTable $livewire): Builder {
                $bodegaId = self::bodegaId($livewire);
                $tiene = 'SELECT 1 FROM comision_grupo_productos gp WHERE gp.comision_grupo_id = comision_grupos.id';

                return $query
                    ->orderByDesc('activo')
                    ->orderByRaw($bodegaId === null ? "NOT EXISTS ({$tiene})" : "NOT EXISTS ({$tiene} AND gp.bodega_id = ?)", $bodegaId === null ? [] : [$bodegaId])
                    ->orderBy('nombre');
            })
            ->filters([
                // La bodega que se ve (solo administración; el encargado ve la suya). No filtra los grupos: cambia sus productos.
                SelectFilter::make('bodega')
                    ->label('Bodega')
                    ->options(fn (): array => Bodega::query()->where('activa', true)->orderBy('nombre')->pluck('nombre', 'id')->all())
                    ->default(fn (): ?int => self::primeraBodega())
                    ->selectablePlaceholder(false)
                    ->query(fn (Builder $query): Builder => $query)
                    ->indicateUsing(fn (): array => [])
                    ->visible(fn (): bool => Acceso::veTodo()),
                TernaryFilter::make('activo')
                    ->label('Paga comisión'),
            ])
            ->filtersLayout(FiltersLayout::AboveContent)
            ->deferFilters(false)
            ->emptyStateHeading('Sin grupos de comisión')
            ->emptyStateDescription('Cree un grupo (ej. Limpieza) con su escala: desde cuánto vende y qué % gana. Después escoja sus productos con «Productos».')
            ->recordActions([
                self::accionProductos(),
                self::accionBodega(),
                EditAction::make()
                    ->button()
                    ->size(Size::Small)
                    ->outlined()
                    ->color('gray')
                    ->modalHeading(fn (ComisionGrupo $record): string => 'Grupo '.$record->nombre)
                    ->modalWidth(Width::FourExtraLarge)
                    ->mutateRecordDataUsing(fn (array $data, ComisionGrupo $record): array => [
                        ...$data,
                        'escalones' => $record->escala()->paraFormulario(),
                        'bodegas'   => self::bodegasConLaEscala($record),
                    ])
                    ->using(fn (array $data, ComisionGrupo $record): ComisionGrupo => self::guardar($record, $data)),
                DeleteAction::make()
                    ->iconButton()
                    ->tooltip('Borrar el grupo'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageComisionGrupos::route('/'),
        ];
    }

    /**
     * Con lo que no se pudo guardar, avisa y deja el formulario abierto.
     *
     * @param array<string, mixed> $data
     */
    public static function guardar(?ComisionGrupo $grupo, array $data): ComisionGrupo
    {
        try {
            return app(GuardarGrupoComision::class)->ejecutar($grupo, $data, Acceso::usuario());
        } catch (ReglaNegocioException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            throw new Halt;
        }
    }

    /**
     * Las bodegas activas que usan la escala del grupo (no pusieron sus
     * montos en «Por bodega»): las que salen marcadas al editarlo.
     *
     * @return list<int>
     */
    public static function bodegasConLaEscala(ComisionGrupo $grupo): array
    {
        $propias = array_map(intval(...), $grupo->escalasBodega()->get()
            ->reject(fn (ComisionEscalaBodega $e): bool => $e->escala()->vacia())
            ->pluck('bodega_id')
            ->all());

        return array_values(array_map(intval(...), Bodega::query()->where('activa', true)->whereNotIn('id', $propias)->orderBy('nombre')->pluck('id')->all()));
    }

    /**
     * La bodega que se ve en Grupos de comisión: la del encargado; para
     * administración, la escogida arriba (y si no, la primera).
     */
    public static function bodegaId(mixed $livewire = null): ?int
    {
        $usuario = Acceso::usuario();

        if ($usuario !== null && ! $usuario->veTodasLasBodegas()) {
            return $usuario->bodega_id;
        }

        $escogida = $livewire instanceof HasTable ? ($livewire->getTableFilterState('bodega')['value'] ?? null) : null;

        return is_numeric($escogida) ? (int) $escogida : self::primeraBodega();
    }

    public static function bodega(mixed $livewire = null): ?Bodega
    {
        $id = self::bodegaId($livewire);

        return $id === null ? null : Bodega::query()->find($id);
    }

    private static function primeraBodega(): ?int
    {
        $id = Bodega::query()->where('activa', true)->orderBy('nombre')->value('id');

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * "Productos": los productos del grupo en la bodega que se ve. Se marcan
     * en una lista con buscador, proveedor y vistas (todos, en este grupo,
     * sin grupo, en otro grupo); el que está en otro grupo de la bodega sale
     * apagado. Lo guarda GuardarProductosDelGrupo.
     */
    private static function accionProductos(): Action
    {
        return Action::make('productos')
            ->label('Productos')
            ->icon(Heroicon::OutlinedCube)
            ->button()
            ->size(Size::Small)
            ->visible(fn (): bool => Acceso::puede('EscalaBodega:ComisionGrupo') && (Acceso::veTodo() || Acceso::usuario()?->bodega_id !== null))
            ->modalHeading(fn (ComisionGrupo $record, HasTable $livewire): string => 'Productos de '.$record->nombre.' · '.(self::bodega($livewire)->nombre ?? 'sin bodega'))
            ->modalDescription('Marque los productos que pagan comisión en este grupo. Un producto va en un solo grupo de la bodega: el que ya está en otro sale apagado. Lo que no está en ningún grupo no paga comisión.')
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitActionLabel('Guardar')
            ->fillForm(fn (ComisionGrupo $record, HasTable $livewire): array => [
                self::PRODUCTOS => self::idsEnElGrupo($record, self::bodegaId($livewire)),
            ])
            ->schema(fn (ComisionGrupo $record, HasTable $livewire): array => [
                self::campoProductos($record, self::bodega($livewire)),
            ])
            ->action(function (array $data, ComisionGrupo $record, HasTable $livewire): void {
                $usuario = Acceso::usuario() ?? abort(403);
                $bodega = self::bodega($livewire);

                if ($bodega === null) {
                    Notification::make()->title('Escoja la bodega')->danger()->send();

                    throw new Halt;
                }

                try {
                    $hecho = app(GuardarProductosDelGrupo::class)->ejecutar($record, $bodega, (array) ($data[self::PRODUCTOS] ?? []), $usuario);
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    throw new Halt;
                }

                $cambios = array_filter([
                    $hecho['agregados'] > 0 ? '+'.$hecho['agregados'].($hecho['agregados'] === 1 ? ' nuevo' : ' nuevos') : '',
                    $hecho['quitados'] > 0 ? '−'.$hecho['quitados'].($hecho['quitados'] === 1 ? ' se quitó' : ' se quitaron') : '',
                ]);

                Notification::make()
                    ->title($record->nombre.': '.self::cuantosProductos($hecho['total']).' en '.$bodega->nombre)
                    ->body($cambios === [] ? 'Sin cambios.' : implode(' · ', $cambios))
                    ->success()
                    ->send();
            });
    }

    /**
     * Los productos del grupo en la bodega.
     *
     * @return list<int>
     */
    private static function idsEnElGrupo(ComisionGrupo $grupo, ?int $bodegaId): array
    {
        if ($bodegaId === null) {
            return [];
        }

        return array_values(array_map(intval(...), ComisionGrupoProducto::query()
            ->where('comision_grupo_id', $grupo->id)
            ->where('bodega_id', $bodegaId)
            ->pluck('producto_id')
            ->all()));
    }

    /**
     * La lista para marcar (filament/comisiones/productos-del-grupo): los
     * productos activos que se venden en la bodega, más los que ya están en
     * un grupo de ella aunque ya no (para poder quitarlos), por proveedor y
     * descripción, con el grupo de la bodega en que está cada uno.
     */
    private static function campoProductos(ComisionGrupo $grupo, ?Bodega $bodega): ViewField
    {
        $lista = [];
        $proveedores = [];

        if ($bodega !== null) {
            /** @var array<int, int> $enGrupos producto => grupo */
            $enGrupos = array_map(intval(...), ComisionGrupoProducto::query()->where('bodega_id', $bodega->id)->pluck('comision_grupo_id', 'producto_id')->all());
            $nombres = ComisionGrupo::query()->pluck('nombre', 'id')->all();

            $productos = Producto::query()->with(['proveedor', 'categoria'])->activos()->seVendeEn($bodega->id)->get();
            $faltan = array_values(array_diff(array_keys($enGrupos), $productos->modelKeys()));

            if ($faltan !== []) {
                $productos = $productos->merge(Producto::query()->with(['proveedor', 'categoria'])->whereKey($faltan)->get());
            }

            foreach ($productos as $producto) {
                $proveedor = $producto->proveedor->etiqueta();
                $grupoId = $enGrupos[$producto->id] ?? null;
                $otro = $grupoId !== null && $grupoId !== $grupo->id ? $nombres[$grupoId] ?? null : null;

                $lista[] = [
                    'id'          => $producto->id,
                    'codigo'      => $producto->codigo,
                    'descripcion' => $producto->descripcion,
                    'proveedor'   => $proveedor,
                    'categoria'   => $producto->categoria->nombre,
                    'otro'        => is_string($otro) ? $otro : null,
                    'buscar'      => Str::lower(Str::ascii($producto->codigo.' '.$producto->descripcion)),
                ];
                $proveedores[$proveedor] = true;
            }

            usort($lista, fn (array $a, array $b): int => [$a['proveedor'], $a['descripcion']] <=> [$b['proveedor'], $b['descripcion']]);
            ksort($proveedores);
        }

        return ViewField::make(self::PRODUCTOS)
            ->view('filament.comisiones.productos-del-grupo')
            ->viewData([
                'productos'   => $lista,
                'proveedores' => array_keys($proveedores),
                'antes'       => self::idsEnElGrupo($grupo, $bodega?->id),
                'grupo'       => $grupo->nombre,
                'bodega'      => $bodega->nombre ?? '',
            ])
            ->hiddenLabel();
    }

    /**
     * Los montos del grupo en una bodega: administración escoge la bodega; el
     * encargado, la suya. Apagado "propios montos", la bodega usa los del grupo.
     */
    private static function accionBodega(): Action
    {
        return Action::make('bodega')
            ->label(fn (): string => Acceso::veTodo() ? 'Por bodega' : 'Mi bodega')
            ->icon(Heroicon::OutlinedBuildingStorefront)
            ->button()
            ->size(Size::Small)
            ->outlined()
            ->color('gray')
            ->visible(fn (): bool => Acceso::puede('EscalaBodega:ComisionGrupo') && (Acceso::veTodo() || Acceso::usuario()?->bodega_id !== null))
            ->modalHeading(fn (ComisionGrupo $record): string => Acceso::veTodo() ? $record->nombre.' por bodega' : $record->nombre.' en '.(Acceso::usuario()->bodega->nombre ?? 'su bodega'))
            ->modalDescription(fn (ComisionGrupo $record): string => 'Para todas las bodegas: '.$record->escala()->texto().'. La bodega que no ponga sus montos usa esta.')
            ->modalWidth(Width::ThreeExtraLarge)
            ->modalSubmitActionLabel('Guardar')
            ->fillForm(fn (ComisionGrupo $record): array => self::datosBodega($record, Acceso::veTodo() ? null : Acceso::usuario()?->bodega_id))
            ->schema([
                Hidden::make('grupo_id'),
                Select::make('bodega_id')
                    ->label('Bodega')
                    ->options(fn (): array => Bodega::query()->orderBy('nombre')->pluck('nombre', 'id')->all())
                    ->required()
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                        $grupo = is_numeric($get('grupo_id')) ? ComisionGrupo::query()->find((int) $get('grupo_id')) : null;

                        if ($grupo !== null) {
                            $datos = self::datosBodega($grupo, is_numeric($state) ? (int) $state : null);
                            $set('propia', $datos['propia']);
                            $set('escalones', $datos['escalones']);
                        }
                    })
                    ->visible(fn (): bool => Acceso::veTodo()),
                Toggle::make('propia')
                    ->label('Esta bodega pone sus propios montos')
                    ->helperText('Apagado, usa la escala del grupo.')
                    ->live(),
                CampoEscalones::make()
                    ->label('Escala en la bodega')
                    ->visible(fn (Get $get): bool => (bool) $get('propia')),
            ])
            ->action(function (array $data, ComisionGrupo $record): void {
                $usuario = Acceso::usuario() ?? abort(403);
                $bodegaId = $usuario->veTodasLasBodegas() ? ($data['bodega_id'] ?? null) : $usuario->bodega_id;

                try {
                    app(GuardarEscalaBodega::class)->ejecutar($record->id, $bodegaId, ($data['propia'] ?? false) ? ($data['escalones'] ?? []) : null, $usuario);
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    throw new Halt;
                }

                Notification::make()->title(($data['propia'] ?? false) ? 'Escala de la bodega guardada' : 'La bodega usa la escala del grupo')->success()->send();
            });
    }

    /**
     * Para llenar el formulario de "Por bodega": sus montos si los puso; si
     * no, los del grupo (para empezar a cambiarlos desde ahí).
     *
     * @return array{grupo_id: int, bodega_id: int|null, propia: bool, escalones: list<array{desde: string, porcentaje: float}>}
     */
    private static function datosBodega(ComisionGrupo $grupo, ?int $bodegaId): array
    {
        $propia = $bodegaId === null ? null : ComisionEscalaBodega::query()->where('comision_grupo_id', $grupo->id)->where('bodega_id', $bodegaId)->first();

        return [
            'grupo_id'  => $grupo->id,
            'bodega_id' => $bodegaId,
            'propia'    => $propia !== null,
            'escalones' => ($propia?->escala() ?? $grupo->escala())->paraFormulario(),
        ];
    }

    /**
     * Lo que muestra la tarjeta del grupo (resources/views/filament/comisiones/tarjeta-grupo.blade.php):
     *  - escalones: la escala para todas las bodegas, con la meta (el último).
     *  - bodegas: las que pusieron sus montos (el encargado, solo la suya).
     *  - productos: los primeros 3 del grupo en la bodega que se ve (cuantos: todos).
     *  - estado: paga, sin-productos (prendido pero no paga nada en la bodega) o apagado.
     *
     * @return array{estado: 'paga'|'sin-productos'|'apagado', todas: bool, escalones: list<array{desde: float, porcentaje: float, meta: bool}>, bodegas: list<array{nombre: string, escala: string}>, bodega: string, productos: list<string>, cuantos: int, metas: int}
     */
    public static function tarjeta(ComisionGrupo $grupo, ?int $bodegaId): array
    {
        $usuario = Acceso::usuario();
        $todas = $usuario?->veTodasLasBodegas() ?? false;
        $escalones = $grupo->escala()->escalones;
        $ultimo = count($escalones) - 1;

        $delGrupo = self::deLaBodega(ComisionGrupoProducto::query()->where('comision_grupo_id', $grupo->id), $bodegaId);
        $cuantos = $delGrupo->count();
        $primeros = $cuantos === 0 ? [] : Producto::query()
            ->whereIn('id', $delGrupo->select('producto_id'))
            ->orderBy('descripcion')
            ->limit(3)
            ->pluck('descripcion')
            ->all();
        $bodega = $bodegaId === null ? null : Bodega::query()->whereKey($bodegaId)->value('nombre');

        return [
            'estado' => match (true) {
                ! $grupo->activo => 'apagado',
                $cuantos === 0   => 'sin-productos',
                default          => 'paga',
            },
            'todas'     => $todas,
            'escalones' => array_map(fn (array $e, int $i): array => [...$e, 'meta' => $i === $ultimo && $e['desde'] > 0], $escalones, array_keys($escalones)),
            'bodegas'   => array_values($grupo->escalasBodega
                ->filter(fn (ComisionEscalaBodega $e): bool => $todas || ($usuario !== null && $e->bodega_id === $usuario->bodega_id))
                ->sortBy(fn (ComisionEscalaBodega $e): string => $e->bodega->nombre)
                ->map(fn (ComisionEscalaBodega $e): array => ['nombre' => $e->bodega->nombre, 'escala' => $e->escala()->texto()])
                ->all()),
            'bodega'    => is_string($bodega) ? $bodega : '',
            'productos' => array_values(array_map(strval(...), $primeros)),
            'cuantos'   => $cuantos,
            'metas'     => (int) $grupo->getAttribute('metas_count'),
        ];
    }

    /**
     * La línea de arriba de Grupos de comisión, en la bodega que se ve:
     * cuántos grupos pagan, cuántos no (sin productos o apagados) y cuántos
     * productos que se venden ahí no están en ningún grupo (no pagan comisión).
     */
    public static function resumen(?int $bodegaId): string
    {
        $grupos = ComisionGrupo::query()
            ->withCount(['productos' => fn (Builder $q): Builder => self::deLaBodega($q, $bodegaId)])
            ->get();
        $conProductos = fn (ComisionGrupo $g): bool => (int) $g->getAttribute('productos_count') > 0;
        $partes = [
            self::cuantos($grupos->filter(fn (ComisionGrupo $g): bool => $g->activo && $conProductos($g))->count(), 'paga comisión', 'pagan comisión'),
            self::cuantos($grupos->filter(fn (ComisionGrupo $g): bool => $g->activo && ! $conProductos($g))->count(), 'sin productos (no paga)', 'sin productos (no pagan)'),
            self::cuantos($grupos->where('activo', false)->count(), 'apagado', 'apagados'),
            self::cuantos(self::productosSinGrupo($bodegaId)->count(), 'producto en ningún grupo (no paga)', 'productos en ningún grupo (no pagan)'),
        ];
        $bodega = $bodegaId === null ? null : Bodega::query()->whereKey($bodegaId)->value('nombre');
        $texto = implode(' · ', array_filter($partes)) ?: 'Sin grupos todavía.';

        return is_string($bodega) ? $bodega.': '.$texto : $texto;
    }

    /**
     * Los productos activos que se venden en la bodega y no están en ningún
     * grupo de ella: lo que se vende de ellos ahí no paga comisión.
     *
     * @return Builder<Producto>
     */
    public static function productosSinGrupo(?int $bodegaId): Builder
    {
        return Producto::query()
            ->activos()
            ->seVendeEn($bodegaId)
            ->whereNotExists(function (QueryBuilder $q) use ($bodegaId): void {
                $q->selectRaw('1')
                    ->from('comision_grupo_productos')
                    ->whereColumn('comision_grupo_productos.producto_id', 'productos.id');

                if ($bodegaId !== null) {
                    $q->where('comision_grupo_productos.bodega_id', $bodegaId);
                }
            });
    }

    /**
     * "18 productos"; "1 producto".
     */
    public static function cuantosProductos(int $n): string
    {
        return $n === 1 ? '1 producto' : number_format($n).' productos';
    }

    /**
     * Solo los de la bodega (sin bodega, todos).
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param Builder<TModel> $query
     *
     * @return Builder<TModel>
     */
    private static function deLaBodega(Builder $query, ?int $bodegaId): Builder
    {
        return $bodegaId === null ? $query : $query->where('bodega_id', $bodegaId);
    }

    /**
     * "3 pagan comisión"; con 0, vacío.
     */
    private static function cuantos(int $n, string $uno, string $varios): string
    {
        return match ($n) {
            0       => '',
            1       => "1 {$uno}",
            default => "{$n} {$varios}",
        };
    }
}
