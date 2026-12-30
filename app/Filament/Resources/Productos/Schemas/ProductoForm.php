<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Schemas;

use App\Filament\Support\Acceso;
use App\Models\Categoria;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\UnidadMedida;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;

/**
 * Datos del producto y sus presentaciones.
 *
 * Presentaciones: la base (en qué se cuenta la existencia, casi siempre UN;
 * trae 1) siempre está y se dice si se vende por ella. Lo que no trae
 * unidades (un saco, un galón) se cuenta en SC o GL: esa es su base. Abajo,
 * en una tabla, las que traen varias del MISMO producto (mismo código): CJ
 * de 8, CJ de 10, FD de 6… Cada una se vende con su precio.
 *
 * Al crear, costo y precios son opcionales: el costo lo pone la primera
 * compra y el precio sale del costo con el % de utilidad; si se escribe un
 * precio, queda ese. El costo es uno por unidad: con el de una presentación
 * basta (si se escriben varios, manda el de la base). Después se cambian con "Actualizar precio" para que
 * quede historial.
 *
 * Los campos de presentaciones no son columnas del producto: los guarda
 * CreateProducto / EditProducto con App\Domain\Productos\GuardarPresentaciones.
 */
class ProductoForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Producto')
                    ->compact()
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 4])
                    ->columnSpanFull()
                    ->schema([
                        Select::make('proveedor_id')
                            ->label('Proveedor')
                            ->relationship('proveedor', 'nombre')
                            ->searchable()
                            ->preload()
                            ->required()
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('categoria_id', null))
                            ->columnSpan(['xl' => 2]),
                        Select::make('categoria_id')
                            ->label('Categoría (% de utilidad)')
                            ->options(fn (Get $get): array => Categoria::query()
                                ->where('proveedor_id', $get('proveedor_id'))
                                ->orderBy('nombre')
                                ->get()
                                ->mapWithKeys(fn (Categoria $c): array => [
                                    $c->id => $c->nombre.' ('.rtrim(rtrim(number_format($c->margen * 100, 2), '0'), '.').'%)',
                                ])
                                ->all())
                            ->required()
                            ->disabled(fn (Get $get): bool => blank($get('proveedor_id')))
                            ->columnSpan(['xl' => 2]),
                        TextInput::make('codigo')
                            ->label('Código')
                            ->required()
                            ->maxLength(50)
                            ->unique(
                                ignoreRecord: true,
                                modifyRuleUsing: fn (Unique $rule, Get $get): Unique => $rule->where('proveedor_id', $get('proveedor_id')),
                            )
                            ->validationMessages(['unique' => 'Ese código ya está en el sistema con este proveedor: búsquelo en Productos y precios y enciéndale «Se vende».']),
                        TextInput::make('descripcion')
                            ->label('Descripción')
                            ->required()
                            ->maxLength(255)
                            ->columnSpan(['md' => 2, 'xl' => 3])
                            ->dehydrateStateUsing(fn (?string $state): string => mb_strtoupper(trim((string) $state))),
                        Select::make('unidad_medida_id')
                            ->label('Se cuenta en (base)')
                            ->options(fn (?Producto $record): array => UnidadMedida::opciones($record?->unidad_medida_id))
                            ->default(fn (): ?int => UnidadMedida::query()->where('codigo', UnidadMedida::BASE)->value('id'))
                            ->helperText('Existencia y costo van en esta unidad.')
                            ->required()
                            ->live(),
                        TextInput::make('margen')
                            ->label('% de utilidad propio')
                            ->placeholder('El de la categoría')
                            ->helperText('Solo si es otro que el de la categoría. Vacío o en 0, usa el de la categoría.')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(99.99)
                            ->step(0.01)
                            ->suffix('%')
                            ->formatStateUsing(fn (mixed $state): ?float => is_numeric($state) ? round((float) $state * 100, 2) : null)
                            // El 0 no es un % propio: con él se vendería al costo (2026-12-30). Para eso está «Con %» en Actualizar precio.
                            ->dehydrateStateUsing(fn (mixed $state): ?float => is_numeric($state) && (float) $state > 0 ? round((float) $state / 100, 4) : null),
                        Toggle::make('gravado')
                            ->label('Paga ISV')
                            ->helperText('Apagado = exento.')
                            ->inline(false)
                            ->default(true)
                            ->live(),
                        Toggle::make('activo')
                            ->label('Activo (se vende)')
                            ->inline(false)
                            ->default(true),
                        Toggle::make('stock_infinito')
                            // Lo que crea un encargado es de su bodega (CreateProducto). El del producto vale en todas:
                            // al editar solo lo ve administración; el encargado pone el suyo en Productos y existencias.
                            ->visible(fn (string $operation): bool => $operation === 'create' || Acceso::veTodo())
                            ->label(fn (string $operation): string => self::soloEnSuBodega($operation) ? 'Stock infinito en su bodega' : 'Stock infinito en todas las bodegas')
                            ->helperText(fn (string $operation): string => 'Se vende sin límite en '.(self::soloEnSuBodega($operation) ? 'su bodega' : 'todas las bodegas').' y sus ventas no mueven la existencia (las compras y los conteos sí). Para facturarlo aunque no se haya contado.')
                            ->inline(false)
                            ->default(false)
                            ->columnSpan(['md' => 2]),
                        Select::make('tipo_producto_id')
                            ->label('Tipo de producto')
                            ->relationship('tipo', 'nombre')
                            ->searchable()
                            ->preload()
                            ->placeholder('Sin tipo')
                            ->helperText('En la sublista de productos lo del mismo tipo sale junto, sea del proveedor que sea. Sin tipo, sale al final, en «SIN TIPO».')
                            ->createOptionForm([
                                TextInput::make('nombre')
                                    ->label('Tipo nuevo')
                                    ->placeholder('GALLETAS, MASCOTAS, JUGOS Y NÉCTARES…')
                                    ->required()
                                    ->maxLength(80),
                            ])
                            // Si ya existe con ese nombre, se usa ese (no se repite).
                            ->createOptionUsing(fn (array $data): int => TipoProducto::llamado((string) $data['nombre'])->id)
                            ->columnSpan(['md' => 2]),
                        // Un producto lo puede vender más de un proveedor (2026-12-19): la compra anota sola al que falte.
                        Select::make('otrosProveedores')
                            ->label('También lo venden')
                            ->relationship('otrosProveedores', 'nombre', fn (Builder $query, Get $get): Builder => $query->whereKeyNot((int) $get('proveedor_id')))
                            ->multiple()
                            ->searchable()
                            ->preload()
                            ->placeholder('Solo su proveedor')
                            ->helperText('Otros proveedores a los que se les compra (por ejemplo, en otra bodega). La categoría y el % son los del proveedor de arriba. Si se le compra a otro, la compra lo agrega aquí sola.')
                            ->columnSpanFull(),
                    ]),

                Section::make('Presentaciones')
                    ->description(fn (string $operation): string => $operation === 'create'
                        ? 'La base siempre está. Agregue las que traen varias (CJ de 12, FD de 6…). Costo y precio son opcionales: sin precio, sale del costo con el % de utilidad.'
                        : 'Lo que trae una que ya se usó no se cambia: apáguela y agregue otra. Los precios se cambian con "Actualizar precio".')
                    ->compact()
                    ->columnSpanFull()
                    ->schema([
                        Grid::make(['default' => 1, 'md' => 4])
                            ->schema([
                                Toggle::make('base_activa')
                                    ->label(fn (Get $get): string => 'Se vende por '.self::codigo($get('unidad_medida_id')).' (la base)')
                                    ->helperText('Apagado: solo en las de abajo.')
                                    ->default(true)
                                    ->dehydrated(false)
                                    ->columnSpan(['md' => 2]),
                                TextInput::make('base_costo')
                                    ->label(fn (Get $get): string => 'Costo '.self::codigo($get('unidad_medida_id')).($get('gravado') ? ' con ISV' : ''))
                                    ->helperText('Con el costo de una presentación basta: es uno por unidad y las demás salen de él.')
                                    ->numeric()
                                    ->minValue(0)
                                    ->prefix('L.')
                                    ->placeholder('Opcional')
                                    ->dehydrated(false)
                                    ->visibleOn('create'),
                                TextInput::make('base_precio')
                                    ->label(fn (Get $get): string => 'Precio '.self::codigo($get('unidad_medida_id')).($get('gravado') ? ' con ISV' : ''))
                                    ->numeric()
                                    ->minValue(0.01)
                                    ->prefix('L.')
                                    ->placeholder('Opcional')
                                    ->dehydrated(false)
                                    ->visibleOn('create'),
                            ]),
                        Repeater::make('otras')
                            ->label('Las que traen varias')
                            ->addActionLabel('Agregar presentación')
                            ->defaultItems(0)
                            ->reorderable(false)
                            ->dehydrated(false)
                            ->compact()
                            ->table(fn (Get $get, string $operation): array => self::columnas($get('unidad_medida_id'), $operation === 'create', (bool) $get('gravado')))
                            ->schema([
                                Hidden::make('id'),
                                Select::make('unidad_medida_id')
                                    ->label('Medida')
                                    ->hiddenLabel()
                                    ->options(fn (Get $get): array => UnidadMedida::opciones(is_numeric($get('unidad_medida_id')) ? (int) $get('unidad_medida_id') : null))
                                    ->default(fn (): ?int => UnidadMedida::query()->where('codigo', 'CJ')->value('id'))
                                    ->required()
                                    ->live()
                                    ->disabled(fn (Get $get): bool => self::enUso($get('id'))),
                                TextInput::make('contenido')
                                    ->label(fn (Get $get): string => 'Trae ('.self::codigo($get('../../unidad_medida_id')).')')
                                    ->hiddenLabel()
                                    // Solo de guía (gris), para que se vea dónde se escribe; el campo queda vacío.
                                    ->placeholder('0')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(2)
                                    ->maxValue(100000)
                                    ->required()
                                    ->live(debounce: 500)
                                    ->disabled(fn (Get $get): bool => self::enUso($get('id'))),
                                Toggle::make('activo')
                                    ->label('Se vende')
                                    ->hiddenLabel()
                                    ->default(true),
                                TextInput::make('costo')
                                    ->label('Costo')
                                    ->hiddenLabel()
                                    ->numeric()
                                    ->minValue(0)
                                    ->prefix('L.')
                                    ->placeholder('Opcional')
                                    ->visibleOn('create'),
                                TextInput::make('precio')
                                    ->label('Precio')
                                    ->hiddenLabel()
                                    ->numeric()
                                    ->minValue(0.01)
                                    ->prefix('L.')
                                    ->placeholder('Opcional')
                                    ->visibleOn('create'),
                            ]),
                    ]),
            ]);
    }

    /**
     * Lo está creando un encargado: queda solo en su bodega.
     */
    private static function soloEnSuBodega(string $operation): bool
    {
        return $operation === 'create' && ! Acceso::veTodo();
    }

    /**
     * Encabezados de la tabla de presentaciones: medida, cuántas trae de la
     * base, si se vende y (al crear) costo y precio, con ISV si paga ISV.
     *
     * @return list<TableColumn>
     */
    private static function columnas(mixed $baseId, bool $alCrear, bool $gravado): array
    {
        $columnas = [
            TableColumn::make('Medida')->markAsRequired(),
            TableColumn::make('Trae ('.self::codigo($baseId).')')->markAsRequired()->width('9rem'),
            TableColumn::make('Se vende')->width('6rem'),
        ];

        if ($alCrear) {
            $conIsv = $gravado ? ' con ISV' : '';
            $columnas[] = TableColumn::make('Costo'.$conIsv)->width('11rem');
            $columnas[] = TableColumn::make('Precio'.$conIsv)->width('11rem');
        }

        return $columnas;
    }

    /**
     * Para llenar el formulario al editar: si la base se vende y las demás presentaciones.
     *
     * @return array{base_activa: bool, otras: list<array{id: int, unidad_medida_id: int, contenido: int, activo: bool}>}
     */
    public static function presentacionesParaEditar(Producto $producto): array
    {
        $producto->loadMissing('presentaciones');
        $otras = [];

        foreach ($producto->presentaciones as $presentacion) {
            if (! $presentacion->es_base) {
                $otras[] = [
                    'id'               => $presentacion->id,
                    'unidad_medida_id' => $presentacion->unidad_medida_id,
                    'contenido'        => $presentacion->contenido,
                    'activo'           => $presentacion->activo,
                ];
            }
        }

        return [
            'base_activa' => $producto->presentacionBase()->activo,
            'otras'       => $otras,
        ];
    }

    /**
     * Las filas de "otras" como las recibe GuardarPresentaciones, con el
     * costo y el precio que se escribieron (solo al crear).
     *
     * @param array<string, mixed> $datos el estado del formulario
     *
     * @return list<array{id: int|null, unidad_medida_id: int, contenido: int, activo: bool, costo: float|null, precio: float|null}>
     */
    public static function otras(array $datos): array
    {
        $filas = [];

        foreach (array_values((array) ($datos['otras'] ?? [])) as $fila) {
            if (! is_array($fila) || ! is_numeric($fila['unidad_medida_id'] ?? null) || ! is_numeric($fila['contenido'] ?? null)) {
                continue;
            }

            $filas[] = [
                'id'               => is_numeric($fila['id'] ?? null) ? (int) $fila['id'] : null,
                'unidad_medida_id' => (int) $fila['unidad_medida_id'],
                'contenido'        => (int) $fila['contenido'],
                'activo'           => (bool) ($fila['activo'] ?? true),
                'costo'            => self::monto($fila['costo'] ?? null),
                'precio'           => self::monto($fila['precio'] ?? null),
            ];
        }

        return $filas;
    }

    public static function monto(mixed $valor): ?float
    {
        return is_numeric($valor) && (float) $valor > 0 ? (float) $valor : null;
    }

    private static function codigo(mixed $medidaId): string
    {
        if (! is_numeric($medidaId)) {
            return UnidadMedida::BASE;
        }

        return (string) (UnidadMedida::query()->whereKey((int) $medidaId)->value('codigo') ?? UnidadMedida::BASE);
    }

    private static function enUso(mixed $id): bool
    {
        if (! is_numeric($id)) {
            return false;
        }

        $presentacion = Presentacion::query()->find((int) $id);

        return $presentacion instanceof Presentacion && $presentacion->enUso();
    }
}
