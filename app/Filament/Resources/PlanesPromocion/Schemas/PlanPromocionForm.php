<?php

declare(strict_types=1);

namespace App\Filament\Resources\PlanesPromocion\Schemas;

use App\Domain\Promociones\GuardarPlanPromocion;
use App\Models\Bodega;
use App\Models\PlanPromocion;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\PromocionCondicion;
use App\Models\PromocionTope;
use App\Models\Proveedor;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Flex;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Enums\VerticalAlignment;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * El plan del proveedor como viene en su hoja (lo arma administración):
 *
 *   Proveedor · Nombre · Desde · Hasta
 *   Bodegas donde vale (ninguna = todas) · La hoja (imagen o PDF) · Notas
 *   Líneas autorizadas, una por línea de la hoja, con lo de la hoja:
 *     Productos (código · producto), a lo ancho
 *     Mecánica ([24] + [1]) · Se mezclan · Producto a bonificar · Unidades
 *     Por bodega · Total al costo
 *
 * "24+1" se cumple con 24 unidades de un mismo producto, sueltas o en caja
 * (con "Se mezclan", de cualquiera de la línea juntos: suavizante de dos
 * aromas, 6 + 6 = 12), y se regala 1 unidad del producto a bonificar de la
 * hoja o, si se deja vacío, de ese mismo producto (si se mezclan, el
 * primero). Las unidades para ejecución son el tope de regalo de toda la
 * línea; si vale en varias bodegas, se dice cuántas van a cada una (tienen
 * que sumar las unidades). El total es lo que vale al costo (unidades ×
 * costo de la unidad del regalo; si regala del mismo, el promedio).
 *
 * Al guardar, cada fila queda como una promoción del plan
 * (GuardarPlanPromocion). Los productos de las líneas son solo los del
 * proveedor escogido; si se cambia de proveedor, se quitan los de otro.
 */
final class PlanPromocionForm
{
    public static function configure(Schema $schema): Schema
    {
        $bodegas = Bodega::query()->activas()->orderBy('id')->get(['id', 'codigo', 'nombre']);

        return $schema
            ->columns(1)
            ->components([
                Section::make('Plan')
                    ->icon(Heroicon::OutlinedClipboardDocumentList)
                    ->compact()
                    ->columns(['default' => 1, 'md' => 2, 'xl' => 12])
                    ->schema([
                        Select::make('proveedor_id')
                            ->label('Proveedor')
                            ->options(fn (): array => self::proveedores())
                            ->searchable()
                            ->required()
                            // Los productos de las líneas son de este proveedor: si cambia, se quitan los de otro.
                            ->live()
                            ->afterStateUpdated(function (mixed $state, Get $get, Set $set): void {
                                $suyos = self::productosDe($state);
                                $lineas = is_array($get('lineas')) ? $get('lineas') : [];

                                foreach ($lineas as $clave => $linea) {
                                    if (! is_array($linea)) {
                                        continue;
                                    }

                                    $linea['productos'] = array_values(array_filter(self::enteros($linea['productos'] ?? []), fn (int $id): bool => isset($suyos[$id])));
                                    $linea['regalo_id'] = array_values(array_filter(self::enteros($linea['regalo_id'] ?? []), fn (int $id): bool => isset($suyos[$id])));
                                    $lineas[$clave] = $linea;
                                }

                                $set('lineas', $lineas);
                            })
                            ->columnSpan(['xl' => 4]),
                        TextInput::make('nombre')
                            ->label('Nombre del plan')
                            ->placeholder('Ej. Plan OPL noviembre 2026')
                            ->default(fn (): string => 'Plan OPL '.today()->translatedFormat('F Y'))
                            ->required()
                            ->maxLength(255)
                            ->columnSpan(['xl' => 4]),
                        DatePicker::make('vigente_desde')
                            ->label('Desde')
                            ->default(fn (): string => today()->startOfMonth()->toDateString())
                            ->required()
                            ->live()
                            ->columnSpan(['xl' => 2]),
                        DatePicker::make('vigente_hasta')
                            ->label('Hasta')
                            ->default(fn (): string => today()->endOfMonth()->toDateString())
                            ->minDate(fn (Get $get): ?string => filled($get('vigente_desde')) ? (string) $get('vigente_desde') : null)
                            ->required()
                            ->columnSpan(['xl' => 2]),
                        Select::make('bodegas')
                            ->label('Bodegas donde vale')
                            ->options($bodegas->pluck('nombre', 'id')->all())
                            ->multiple()
                            ->placeholder('Todas las bodegas')
                            ->helperText('Sin escoger ninguna, vale en todas. Las unidades de cada línea se reparten entre estas.')
                            ->live()
                            ->columnSpan(['xl' => 4]),
                        FileUpload::make('archivo')
                            ->label('Hoja del proveedor (imagen o PDF)')
                            ->disk(PlanPromocion::DISCO)
                            ->directory(PlanPromocion::CARPETA)
                            ->acceptedFileTypes(['image/png', 'image/jpeg', 'image/webp', 'application/pdf'])
                            ->maxSize(10240)
                            ->openable()
                            ->downloadable()
                            ->columnSpan(['xl' => 4]),
                        TextInput::make('notas')
                            ->label('Notas (opcional)')
                            ->placeholder('Ej. Autorizado por el supervisor de zona')
                            ->maxLength(500)
                            ->columnSpan(['xl' => 4]),
                    ]),

                Section::make('Líneas autorizadas')
                    ->description('Una por cada línea de la hoja. 24+1 se cumple con 24 unidades de un mismo producto, sueltas o en caja, salvo que diga "Se mezclan". Producto a bonificar vacío: regala de ese mismo producto. Las unidades para ejecución son el tope de regalo de toda la línea; si vale en varias bodegas, ponga cuántas van a cada una.')
                    ->icon(Heroicon::OutlinedGift)
                    ->compact()
                    ->schema([
                        Repeater::make('lineas')
                            ->hiddenLabel()
                            ->schema([
                                Hidden::make('id'),
                                // A lo ancho: los nombres y los códigos son largos.
                                Select::make('productos')
                                    ->label('Productos que compra (código · producto)')
                                    ->multiple()
                                    ->searchable()
                                    // Solo los del proveedor escogido arriba.
                                    ->options(fn (Get $get): array => self::productosDe($get('../../proveedor_id')))
                                    ->placeholder(fn (Get $get): string => filled($get('../../proveedor_id')) ? 'Escoja uno o varios…' : 'Primero escoja el proveedor')
                                    ->disabled(fn (Get $get): bool => blank($get('../../proveedor_id')))
                                    ->required()
                                    ->live()
                                    ->columnSpanFull(),
                                // Como en la hoja: [24] + [1] (cuántas compra y cuántas se regalan).
                                Fieldset::make('Mecánica')
                                    ->contained(false)
                                    ->markAsRequired()
                                    // Las casillas a la altura de las de al lado.
                                    ->extraAttributes(['style' => 'padding-top: 0.25rem'])
                                    ->columns(1)
                                    ->schema([
                                        Flex::make([
                                            TextInput::make('compra')
                                                ->label('Compra')
                                                ->hiddenLabel()
                                                ->extraFieldWrapperAttributes(['style' => 'min-width: 4rem'])
                                                ->numeric()
                                                ->integer()
                                                ->minValue(1)
                                                ->placeholder('24')
                                                ->required()
                                                ->live(debounce: 500),
                                            Text::make('+')
                                                ->weight(FontWeight::Bold)
                                                ->grow(false),
                                            TextInput::make('regala')
                                                ->label('Regala')
                                                ->hiddenLabel()
                                                ->extraFieldWrapperAttributes(['style' => 'min-width: 4rem'])
                                                ->numeric()
                                                ->integer()
                                                ->minValue(1)
                                                ->placeholder('1')
                                                ->default(1)
                                                ->required()
                                                ->live(debounce: 500),
                                        ])
                                            ->verticalAlignment(VerticalAlignment::Center)
                                            ->dense(),
                                    ])
                                    ->columnSpan(['md' => 2, 'lg' => 3]),
                                Toggle::make('mezclar')
                                    ->label('Se mezclan')
                                    ->inline(false)
                                    ->live()
                                    ->columnSpan(['md' => 1, 'lg' => 2]),
                                // Como los productos: el escogido queda en su etiqueta y no se repite.
                                Select::make('regalo_id')
                                    ->label('Producto a bonificar')
                                    ->multiple()
                                    ->maxItems(1)
                                    ->maxItemsMessage('Se bonifica un solo producto: quite el que está para escoger otro.')
                                    ->searchable()
                                    ->options(fn (Get $get): array => self::productosDe($get('../../proveedor_id')))
                                    ->placeholder(fn (Get $get): string => $get('mezclar') ? 'El primero de la lista' : 'El mismo que compra')
                                    ->disabled(fn (Get $get): bool => blank($get('../../proveedor_id')))
                                    ->live()
                                    ->columnSpan(['md' => 3, 'lg' => 4]),
                                TextInput::make('tope')
                                    ->label('Unidades para ejecución')
                                    ->numeric()
                                    ->integer()
                                    ->minValue(0)
                                    ->placeholder('500')
                                    ->required()
                                    ->live(debounce: 500)
                                    ->columnSpan(['md' => 3, 'lg' => 3]),
                                self::porBodega($bodegas)
                                    ->columnSpan(['md' => 6, 'lg' => 9]),
                                TextEntry::make('total')
                                    ->label('Total al costo')
                                    ->state(fn (Get $get): string => self::total($get))
                                    ->weight(FontWeight::SemiBold)
                                    ->columnSpan(['md' => 3, 'lg' => 3]),
                            ])
                            ->columns(['default' => 1, 'md' => 6, 'lg' => 12])
                            ->itemLabel(fn (mixed $state, ?int $index): string => self::titulo(is_array($state) ? $state : [], $index))
                            ->collapsible()
                            ->defaultItems(1)
                            ->minItems(1)
                            ->cloneable()
                            ->addActionLabel('Agregar otra línea')
                            ->reorderable(false),
                    ]),
            ]);
    }

    /**
     * Los datos del plan para el formulario de cambiar: sus bodegas y una
     * fila por cada línea (promoción), con su reparto por bodega.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function llenar(PlanPromocion $plan, array $data): array
    {
        $plan->loadMissing(['bodegas', 'promociones.condiciones', 'promociones.topes']);

        $data['bodegas'] = $plan->bodegas->modelKeys();
        $data['lineas'] = $plan->promociones->map(fn (Promocion $p): array => [
            'id'        => $p->id,
            'productos' => $p->condiciones->map(fn (PromocionCondicion $c): int => $c->producto_id)->values()->all(),
            'compra'    => $p->compra_unidades,
            'regala'    => $p->cantidad_beneficio,
            'mezclar'   => $p->se_mezclan,
            'regalo_id' => $p->regala_el_mismo ? [] : [$p->producto_beneficio_id],
            'tope'      => $p->tope_unidades,
            'topes'     => $p->topes->mapWithKeys(fn (PromocionTope $t): array => ['b'.$t->bodega_id => $t->unidades])->all(),
        ])->values()->all();

        return $data;
    }

    /**
     * Lo del formulario como lo pide GuardarPlanPromocion.
     *
     * @param array<string, mixed> $data
     *
     * @return array{proveedor_id: int, nombre: string, vigente_desde: string, vigente_hasta: string, archivo: string|null, notas: string|null, bodegas: list<int>, lineas: list<array{id: int|null, productos: list<int>, compra: int, regala: int, mezclar: bool, regalo_id: int|null, tope: int, topes: array<int, int>}>}
     */
    public static function datos(array $data): array
    {
        $lineas = [];

        foreach (is_array($data['lineas'] ?? null) ? $data['lineas'] : [] as $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $lineas[] = [
                'id'        => is_numeric($fila['id'] ?? null) ? (int) $fila['id'] : null,
                'productos' => self::enteros($fila['productos'] ?? []),
                'compra'    => self::entero($fila['compra'] ?? null),
                'regala'    => self::entero($fila['regala'] ?? null),
                'mezclar'   => (bool) ($fila['mezclar'] ?? false),
                'regalo_id' => self::regalo($fila['regalo_id'] ?? null),
                'tope'      => self::entero($fila['tope'] ?? null),
                'topes'     => self::topes($fila['topes'] ?? null),
            ];
        }

        $archivo = $data['archivo'] ?? null;

        if (is_array($archivo)) {
            $archivo = reset($archivo);
        }

        return [
            'proveedor_id'  => self::entero($data['proveedor_id'] ?? null),
            'nombre'        => is_string($data['nombre'] ?? null) ? $data['nombre'] : '',
            'vigente_desde' => Carbon::parse(is_string($data['vigente_desde'] ?? null) ? $data['vigente_desde'] : 'today')->toDateString(),
            'vigente_hasta' => Carbon::parse(is_string($data['vigente_hasta'] ?? null) ? $data['vigente_hasta'] : 'today')->toDateString(),
            'archivo'       => is_string($archivo) && $archivo !== '' ? $archivo : null,
            'notas'         => is_string($data['notas'] ?? null) && $data['notas'] !== '' ? $data['notas'] : null,
            'bodegas'       => self::enteros($data['bodegas'] ?? []),
            'lineas'        => $lineas,
        ];
    }

    /**
     * "Por bodega": cuántas de las unidades van a cada bodega donde vale el
     * plan (una casilla por bodega, con su código adelante) y cuánto falta
     * por repartir. Si vale en una sola, van todas ahí.
     *
     * @param Collection<int, Bodega> $bodegas las activas
     */
    private static function porBodega(Collection $bodegas): Fieldset
    {
        $casillas = [];

        foreach ($bodegas as $bodega) {
            $casillas[] = TextInput::make('b'.$bodega->id)
                ->label($bodega->codigo)
                ->hiddenLabel()
                ->prefix($bodega->codigo)
                ->numeric()
                ->integer()
                ->minValue(0)
                ->placeholder('0')
                ->required(fn (Get $get): bool => count(self::dondeVale($get, $bodegas)) > 1)
                ->visible(fn (Get $get): bool => count(self::dondeVale($get, $bodegas)) > 1 && in_array($bodega->id, self::dondeVale($get, $bodegas), true))
                ->live(debounce: 500);
        }

        return Fieldset::make('Por bodega')
            ->contained(false)
            // Las casillas a la altura de las de al lado.
            ->extraAttributes(['style' => 'padding-top: 0.25rem'])
            ->statePath('topes')
            ->columns(['default' => 2, 'lg' => 4])
            ->schema([
                ...$casillas,
                Text::make(fn (Get $get): string => self::repartido($get, $bodegas))
                    ->size(TextSize::Small)
                    ->color(fn (Get $get): string => preg_match('/^(Faltan|Sobran)/', self::repartido($get, $bodegas)) === 1 ? 'danger' : 'gray')
                    ->columnSpanFull(),
            ]);
    }

    /**
     * Las bodegas donde vale el plan (las escogidas; ninguna = todas las activas).
     * Desde una casilla de "Por bodega" (dentro de topes, dentro de la línea).
     *
     * @param Collection<int, Bodega> $bodegas
     *
     * @return list<int>
     */
    private static function dondeVale(Get $get, Collection $bodegas): array
    {
        $escogidas = self::enteros($get('../../../bodegas') ?? []);

        return $escogidas !== [] ? $escogidas : array_values(array_map(intval(...), $bodegas->modelKeys()));
    }

    /**
     * "Todas en COPÁN", "Repartidas las 500", "Faltan 50 de 500" o "Sobran 20"
     * (nada mientras no se ponen las unidades).
     *
     * @param Collection<int, Bodega> $bodegas
     */
    private static function repartido(Get $get, Collection $bodegas): string
    {
        $donde = self::dondeVale($get, $bodegas);
        $total = self::entero($get('../tope'));

        if (! is_numeric($get('../tope'))) {
            return '';
        }

        if (count($donde) === 1) {
            return 'Todas en '.($bodegas->find($donde[0])->nombre ?? 'la bodega');
        }

        $repartido = 0;

        foreach ($donde as $id) {
            $repartido += self::entero($get('b'.$id));
        }

        return match (true) {
            $repartido === $total => 'Repartidas las '.number_format($total),
            $repartido < $total   => 'Faltan '.number_format($total - $repartido).' de '.number_format($total),
            default               => 'Sobran '.number_format($repartido - $total),
        };
    }

    /**
     * Las casillas de "Por bodega" ("b4" => "150") como [bodega_id => unidades].
     *
     * @return array<int, int>
     */
    private static function topes(mixed $casillas): array
    {
        $topes = [];

        foreach (is_array($casillas) ? $casillas : [] as $clave => $unidades) {
            if (is_string($clave) && preg_match('/^b(\d+)$/', $clave, $id) === 1 && is_numeric($unidades)) {
                $topes[(int) $id[1]] = (int) $unidades;
            }
        }

        return $topes;
    }

    /**
     * @return array<int, string>
     */
    private static function proveedores(): array
    {
        /** @var array<int, string> $opciones */
        $opciones = Proveedor::query()->activos()->orderBy('nombre')->pluck('nombre', 'id')->all();

        return $opciones;
    }

    /**
     * Los productos activos del proveedor, para escoger en las líneas (una
     * consulta por proveedor en cada petición). Sin proveedor, ninguno.
     *
     * @return array<int, string>
     */
    private static function productosDe(mixed $proveedorId): array
    {
        if (! is_numeric($proveedorId)) {
            return [];
        }

        /** @var array<int, array<int, string>> $cache */
        static $cache = [];

        if (! isset($cache[(int) $proveedorId])) {
            /** @var array<int, string> $opciones */
            $opciones = Producto::query()
                ->activos()
                ->where('proveedor_id', (int) $proveedorId)
                ->orderBy('descripcion')
                ->get()
                ->mapWithKeys(fn (Producto $producto): array => [$producto->id => $producto->etiqueta()])
                ->all();

            $cache[(int) $proveedorId] = $opciones;
        }

        return $cache[(int) $proveedorId];
    }

    /**
     * Lo que vale al costo lo autorizado de la línea (como el "Total" de la
     * hoja): unidades × costo de la unidad del regalo (si regala del mismo,
     * el promedio de los de la línea). "—" si falta algo o no hay costo.
     */
    private static function total(Get $get): string
    {
        $productos = self::enteros($get('productos') ?? []);
        $tope = $get('tope');

        if ($productos === [] || ! is_numeric($tope)) {
            return '—';
        }

        $regaloId = self::regalo($get('regalo_id'));
        $bases = Presentacion::query()
            ->whereIn('producto_id', [...$productos, ...($regaloId !== null ? [$regaloId] : [])])
            ->where('es_base', true)
            ->get()
            ->keyBy('producto_id');

        $baseRegalo = $regaloId !== null ? $bases->get($regaloId) : $bases->get($productos[0]);
        $costo = GuardarPlanPromocion::costoDelRegalo($regaloId !== null || $get('mezclar') ? [$baseRegalo] : $bases->only($productos)->all());

        return $costo !== null ? lempiras(round((int) $tope * $costo, 2)) : '—';
    }

    /**
     * Lo que dice la línea arriba (también cerrada): "Línea 2 · 24+1 · 6
     * productos · 500 unidades".
     *
     * @param array<mixed> $linea
     */
    private static function titulo(array $linea, ?int $indice): string
    {
        $partes = ['Línea '.(($indice ?? 0) + 1)];
        $productos = count(self::enteros($linea['productos'] ?? []));

        if (is_numeric($linea['compra'] ?? null) && is_numeric($linea['regala'] ?? null)) {
            $partes[] = self::entero($linea['compra']).'+'.self::entero($linea['regala']);
        }

        if ($productos > 0) {
            $partes[] = $productos === 1 ? '1 producto' : $productos.' productos';
        }

        if (is_numeric($linea['tope'] ?? null)) {
            $partes[] = number_format(self::entero($linea['tope'])).' unidades';
        }

        return implode(' · ', $partes);
    }

    /**
     * El producto a bonificar (la casilla guarda una lista de uno, como la de
     * los productos), o null si regala del mismo que compra.
     */
    private static function regalo(mixed $valor): ?int
    {
        return self::enteros(is_array($valor) ? $valor : [$valor])[0] ?? null;
    }

    private static function entero(mixed $valor): int
    {
        return is_numeric($valor) ? (int) $valor : 0;
    }

    /**
     * @return list<int>
     */
    private static function enteros(mixed $valores): array
    {
        $ids = [];

        foreach (is_array($valores) ? $valores : [] as $valor) {
            if (is_numeric($valor) && (int) $valor > 0) {
                $ids[] = (int) $valor;
            }
        }

        return array_values(array_unique($ids));
    }
}
