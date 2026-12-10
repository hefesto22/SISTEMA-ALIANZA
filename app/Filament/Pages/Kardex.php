<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\ConteoDeInventario;
use App\Domain\Precios\CalculadoraPrecio;
use App\Enums\TipoMovimiento;
use App\Exports\PlantillaConteo;
use App\Filament\Resources\Productos\ProductoResource;
use App\Filament\Support\Acceso;
use App\Models\Bodega;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\User;
use App\Support\Busqueda;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Inventario → Kárdex: cada entrada y salida de cada producto en cada
 * bodega (compras, despachos, correcciones, devoluciones, órdenes de cambio,
 * cajas abiertas y conteos), con lo que quedó, el costo, de dónde vino y
 * quién. Arriba, qué bodegas y cuántos productos están con stock infinito.
 *
 * Para cargar el inventario la primera vez y para cuadrar (pedido del
 * cliente, 2026-11-30), el conteo de cada bodega se sube de un solo
 * (ConteoDeInventario):
 *  - "Descargar plantilla": el Excel de la bodega, un renglón por caja de
 *    cada producto con lo que dice el sistema y vacías «Cajas» y
 *    «Unidades» (las sueltas, en el primer renglón del producto). Al final,
 *    con ISV, el costo y el precio de la caja y de la unidad, cada uno con su
 *    «Nuevo…» vacío (2026-12-01): si no es el correcto, se escribe el bueno.
 *  - "Subir conteo": el archivo lleno; antes de guardar se ve qué cambia
 *    (confirmarConteo) y al guardar cada presentación queda en lo contado
 *    ("Ajuste por conteo" en el kárdex) y los costos y precios nuevos de
 *    la bodega en el historial de precios (solo quien puede editar
 *    productos). Si es el "Inventario completo de la bodega", además, los
 *    productos que trae se venden en ella con sus costos y precios y los
 *    que no trae ya no (ConteoDeInventario::inventarioCompleto); el "Conteo
 *    para cuadrar" solo cambia lo que viene.
 *
 * Un solo producto se cuadra en Inventario → Productos y existencias
 * («Contar», «Conteo interno», «Entrada» y «Baja» en su renglón).
 *
 * Lo usan administración (escoge la bodega) y el encargado (la suya), con
 * el permiso de ajustar existencias.
 */
class Kardex extends Page implements HasTable
{
    use InteractsWithTable;

    /** «Es» del archivo que se sube: el inventario completo de la bodega (la otra, "CONTEO", es para cuadrar). */
    public const COMPLETO = 'INVENTARIO COMPLETO';

    protected string $view = 'filament.inventario.kardex';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'kardex';

    public function getTitle(): string
    {
        return 'Kárdex';
    }

    public static function getNavigationLabel(): string
    {
        return 'Kárdex';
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
        return 'Cada entrada y salida de cada producto. Para cargar el inventario o cuadrarlo: descargue la plantilla de la bodega, llene las cajas y las unidades y súbala.';
    }

    /**
     * Las bodegas con stock infinito que ve este usuario (para el aviso de arriba).
     *
     * @return list<string>
     */
    public function conStockInfinito(): array
    {
        return array_values(self::bodegas()->where('stock_infinito', true)->pluck('nombre')->all());
    }

    /**
     * Cuántos productos activos tienen stock infinito: en todas las bodegas
     * (Productos y precios) o en la del encargado (Productos y existencias,
     * de los que se venden en ella; administración: en cualquiera).
     */
    public function productosConStockInfinito(): int
    {
        $usuario = Acceso::usuario();
        $bodega = ($usuario?->veTodasLasBodegas() ?? false) ? null : ($usuario->bodega_id ?? 0);

        return Producto::query()
            ->activos()
            ->seVendeEn($bodega)
            ->sinLimiteEn($bodega)
            ->count();
    }

    public function table(Table $table): Table
    {
        $usuario = Acceso::usuario();
        $todas = $usuario?->veTodasLasBodegas() ?? false;
        $verCostos = ProductoResource::puedeVerCostos();

        return $table
            ->query(fn (): Builder => MovimientoInventario::query()
                ->when(! $todas, fn (Builder $q): Builder => $q->where('bodega_id', $usuario->bodega_id ?? 0))
                ->with(['bodega', 'producto', 'presentacion.unidadMedida', 'compra', 'pedido', 'usuario']))
            ->columns([
                TextColumn::make('created_at')
                    ->label('Fecha')
                    ->dateTime('d/m/Y h:i a')
                    ->sortable(),
                TextColumn::make('bodega.nombre')
                    ->label('Bodega')
                    ->visible($todas),
                TextColumn::make('producto.descripcion')
                    ->label('Producto')
                    ->description(fn (MovimientoInventario $record): string => (string) $record->producto->codigo)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('producto', fn (Builder $p): Builder => Busqueda::en($p, ['productos.codigo', 'productos.descripcion'], $search)))
                    ->wrap(),
                TextColumn::make('tipo')
                    ->badge(),
                TextColumn::make('cantidad')
                    ->label('Entró / salió')
                    ->formatStateUsing(fn (int $state, MovimientoInventario $record): string => ($state > 0 ? '+' : '').$state.' '.$record->presentacion->sigla())
                    ->color(fn (int $state): string => $state > 0 ? 'success' : 'danger')
                    ->weight('semibold')
                    ->alignEnd(),
                TextColumn::make('existencia')
                    ->label('Quedó')
                    ->formatStateUsing(fn (int $state, MovimientoInventario $record): string => $state.' '.$record->presentacion->sigla())
                    ->color(fn (int $state): ?string => $state < 0 ? 'danger' : null)
                    ->alignEnd(),
                TextColumn::make('costo_unidad')
                    ->label('Costo')
                    ->formatStateUsing(fn (float $state, MovimientoInventario $record): string => lempiras(CalculadoraPrecio::conIsv($state, $record->producto->gravado), 4))
                    ->description(fn (MovimientoInventario $record): string => 'cada '.$record->presentacion->sigla())
                    ->color('gray')
                    ->alignEnd()
                    ->visible($verCostos),
                TextColumn::make('referencia')
                    ->label('De')
                    ->state(fn (MovimientoInventario $record): ?string => $record->compra->numero ?? $record->pedido->numero ?? null)
                    ->placeholder('—'),
                TextColumn::make('usuario.name')
                    ->label('Quién')
                    ->placeholder('Sistema'),
                TextColumn::make('nota')
                    ->placeholder('—')
                    ->wrap()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('bodega_id')
                    ->label('Bodega')
                    ->options(fn (): array => self::bodegas()->pluck('nombre', 'id')->all())
                    ->visible($todas),
                SelectFilter::make('tipo')
                    ->options(TipoMovimiento::class)
                    ->multiple(),
                Filter::make('fecha')
                    ->schema([
                        DatePicker::make('desde')->label('Desde'),
                        DatePicker::make('hasta')->label('Hasta'),
                    ])
                    ->columns(2)
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['desde'] ?? null, fn (Builder $q, mixed $fecha): Builder => $q->whereDate('created_at', '>=', $fecha))
                        ->when($data['hasta'] ?? null, fn (Builder $q, mixed $fecha): Builder => $q->whereDate('created_at', '<=', $fecha))),
            ])
            ->defaultSort('id', 'desc')
            ->emptyStateHeading('Todavía no hay movimientos')
            ->emptyStateDescription('Las compras, los despachos y los conteos van quedando aquí. Para cargar el inventario, descargue la plantilla de la bodega y súbala con lo contado.');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('plantilla')
                ->label('Descargar plantilla')
                ->icon(Heroicon::OutlinedArrowDownTray)
                ->color('gray')
                ->modalHeading('Plantilla de conteo')
                ->modalDescription('Un Excel con los productos de la bodega: la caja en que viene cada uno, lo que dice el sistema y, para llenar (a mano o en el Excel), «Cajas» (las cerradas) y «Unidades» (las sueltas). Si un producto viene en dos cajas, sale un renglón por caja. Al final, con ISV, el costo y el precio de la caja y de la unidad en esa bodega: si alguno no es el correcto, se escribe el bueno en su «Nuevo…». Súbalo con «Subir conteo».')
                ->modalSubmitActionLabel('Descargar')
                ->modalWidth(Width::Large)
                ->schema(fn (): array => self::campoBodega())
                ->action(function (array $data): ?BinaryFileResponse {
                    $usuario = Acceso::usuario();
                    $bodega = self::bodegaEscogida($data);

                    if ($usuario === null || $bodega === null) {
                        Notification::make()->title('Escoja la bodega')->danger()->send();

                        return null;
                    }

                    return Excel::download(self::hojaDePlantilla($bodega, $usuario), self::archivoDePlantilla($bodega));
                }),
            Action::make('subirConteo')
                ->label('Subir conteo')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->modalHeading('Subir conteo')
                ->modalDescription('El Excel de la plantilla con las cajas y las unidades llenas (y los costos o precios nuevos, si hay). Antes de guardar se ve qué cambia.')
                ->modalSubmitActionLabel('Revisar')
                ->modalWidth(Width::Large)
                ->schema(fn (): array => [
                    ...self::campoBodega(),
                    FileUpload::make('archivo')
                        ->label('Archivo')
                        ->disk('local')
                        ->directory('conteos')
                        // Algunos Excel (Google, LibreOffice) se reconocen como zip o sin tipo: lo revisa leer().
                        ->acceptedFileTypes([
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            'application/vnd.ms-excel',
                            'application/zip',
                            'application/octet-stream',
                            'text/csv',
                            'text/plain',
                        ])
                        ->maxSize(10240)
                        ->required(),
                    Radio::make('motivo')
                        ->label('Es')
                        ->options([self::COMPLETO => 'Inventario completo de la bodega', 'CONTEO' => 'Conteo para cuadrar'])
                        ->descriptions([
                            self::COMPLETO => 'Trae todo lo que se vende en la bodega: esos productos quedan con los costos y precios del archivo y los que no vienen ya no se venden en ella.',
                            'CONTEO'       => 'Solo cambia lo que viene llenado; lo vacío no se toca.',
                        ])
                        ->default('CONTEO')
                        ->required(),
                    TextInput::make('nota')
                        ->label('Nota (opcional)')
                        ->maxLength(150),
                ])
                ->action(function (array $data): void {
                    self::borrarViejos();
                    $bodega = self::bodegaEscogida($data);
                    $archivo = is_string($data['archivo'] ?? null) ? $data['archivo'] : null;

                    if ($bodega === null || $archivo === null) {
                        Notification::make()->title('Escoja la bodega y el archivo')->danger()->send();

                        return;
                    }

                    try {
                        ConteoDeInventario::leer(Storage::disk('local')->path($archivo), $bodega);
                    } catch (ReglaNegocioException $e) {
                        Storage::disk('local')->delete($archivo);
                        Notification::make()->title('No se subió nada')->body($e->getMessage())->danger()->persistent()->send();

                        return;
                    }

                    $motivo = (string) ($data['motivo'] ?? 'CONTEO');
                    $nota = trim($motivo.(filled($data['nota'] ?? null) ? ' · '.trim((string) $data['nota']) : ''));

                    $this->replaceMountedAction('confirmarConteo', ['archivo' => $archivo, 'bodega' => $bodega->id, 'nota' => $nota, 'completo' => $motivo === self::COMPLETO]);
                }),
        ];
    }

    /**
     * El Excel de la plantilla de conteo de la bodega (ConteoDeInventario lee esas columnas).
     */
    public static function hojaDePlantilla(Bodega $bodega, User $usuario): PlantillaConteo
    {
        return new PlantillaConteo(ConteoDeInventario::encabezado($bodega, $usuario), ConteoDeInventario::plantilla($bodega));
    }

    /**
     * El nombre del Excel: de qué sistema (lo primero de su dominio:
     * alianza.hozana.cloud → alianza, hosana.hozana.cloud → hosana, para no
     * confundir las plantillas de los dos), de qué bodega y de qué día:
     * alianza-conteo-sb-2026-12-01.xlsx.
     */
    public static function archivoDePlantilla(Bodega $bodega): string
    {
        $sistema = self::sistema();

        return ($sistema === '' ? '' : $sistema.'-').'conteo-'.mb_strtolower($bodega->codigo).'-'.now()->format('Y-m-d').'.xlsx';
    }

    /**
     * De qué sistema es, para el nombre de los Excel: lo primero del dominio
     * (alianza.hozana.cloud → alianza); vacío si no se sabe.
     */
    public static function sistema(): string
    {
        $dominio = parse_url(config()->string('app.url'), PHP_URL_HOST);

        return Str::slug(Str::before(is_string($dominio) ? $dominio : '', '.'));
    }

    /**
     * Lo que cambia con el conteo, antes de guardarlo (lo abre "Subir conteo").
     */
    public function confirmarConteoAction(): Action
    {
        return Action::make('confirmarConteo')
            ->modalHeading(fn (array $arguments): string => 'Revisar conteo · '.(Bodega::query()->find((int) ($arguments['bodega'] ?? 0))->nombre ?? ''))
            ->modalDescription(fn (array $arguments): string => ($arguments['completo'] ?? false)
                ? 'Inventario completo: así queda cada presentación con lo contado, y los productos que no vienen ya no se venden en esta bodega.'
                : 'Así queda cada presentación con lo contado. Lo que no está en la lista no cambia.')
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitActionLabel('Guardar conteo')
            ->modalContent(function (array $arguments): ?View {
                $bodega = Bodega::query()->find((int) ($arguments['bodega'] ?? 0));

                // De otra bodega o sin el archivo, nada que mostrar: al guardar dice por qué.
                if ($bodega === null || ! self::puedeEn($bodega->id)) {
                    return null;
                }

                try {
                    $leido = ConteoDeInventario::leerTodo(self::ruta($arguments), $bodega);
                    $revision = ConteoDeInventario::revisar($bodega, $leido['filas'], $leido['precios'], (bool) ($arguments['completo'] ?? false));
                } catch (ReglaNegocioException) {
                    return null;
                }

                $usuario = Acceso::usuario();

                return view('filament.inventario.revisar-conteo', [
                    'bodega'        => $bodega,
                    'revision'      => $revision,
                    'cambiaPrecios' => $usuario !== null && $usuario->can('update', Producto::class),
                ]);
            })
            ->action(function (array $arguments): void {
                $usuario = Acceso::usuario();
                $bodega = Bodega::query()->find((int) ($arguments['bodega'] ?? 0));
                $archivo = (string) ($arguments['archivo'] ?? '');

                if ($usuario === null || $bodega === null || ! self::puedeEn($bodega->id)) {
                    Notification::make()->title('No puede subir el conteo de esa bodega')->danger()->send();

                    return;
                }

                $nota = (string) ($arguments['nota'] ?? 'CONTEO');
                $completo = (bool) ($arguments['completo'] ?? false);

                try {
                    $leido = ConteoDeInventario::leerTodo(self::ruta($arguments), $bodega);
                    $conteo = app(ConteoDeInventario::class);
                    // Todo o nada: lo contado, los precios y (inventario completo) lo que se vende en la bodega.
                    [$cambiaron, $precios, $enVenta] = DB::transaction(fn (): array => [
                        $conteo->aplicar($bodega, $leido['filas'], $usuario, $nota),
                        $conteo->aplicarPrecios($bodega, $leido['precios'], $usuario, $nota),
                        $completo ? $conteo->inventarioCompleto($bodega, $leido['filas'], $leido['precios']) : ['fuera' => 0, 'vuelven' => 0],
                    ]);
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title('No se guardó el conteo')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }

                Storage::disk('local')->delete($archivo);

                $partes = array_filter([
                    $cambiaron > 0 ? "cambiaron {$cambiaron}" : null,
                    $precios > 0 ? ($precios === 1 ? '1 producto cambió de costo o precio' : "{$precios} productos cambiaron de costo o precio") : null,
                ]);
                $venta = array_filter([
                    $enVenta['fuera'] > 0 ? ($enVenta['fuera'] === 1 ? '1 producto ya no se vende en la bodega' : "{$enVenta['fuera']} productos ya no se venden en la bodega") : null,
                    $enVenta['vuelven'] > 0 ? ($enVenta['vuelven'] === 1 ? '1 vuelve a venderse' : "{$enVenta['vuelven']} vuelven a venderse") : null,
                ]);

                Notification::make()
                    ->title(match (true) {
                        $partes !== [] => 'Conteo guardado: '.implode(' y ', $partes),
                        $completo      => 'Inventario guardado',
                        default        => 'No cambió nada: ya estaba así',
                    })
                    ->body("{$bodega->nombre}. Cada cambio de cantidad quedó en el kárdex como ajuste por conteo".($precios > 0 ? ' y cada costo o precio en el historial de precios.' : '.')
                        .($completo ? ' Los productos del archivo quedan con sus costos y precios en esta bodega'.($venta === [] ? '.' : '; '.implode(' y ', $venta).'.') : ''))
                    ->success()
                    ->send();
            });
    }

    /**
     * Las bodegas que ve este usuario: administración, todas las activas; el encargado, la suya.
     *
     * @return Collection<int, Bodega>
     */
    private static function bodegas(): Collection
    {
        $usuario = Acceso::usuario();

        return Bodega::query()
            ->activas()
            ->when(! ($usuario?->veTodasLasBodegas() ?? false), fn (Builder $q): Builder => $q->whereKey($usuario->bodega_id ?? 0))
            ->orderBy('nombre')
            ->get();
    }

    /**
     * La bodega: administración la escoge; el encargado, la suya (sin campo).
     *
     * @return list<Select>
     */
    private static function campoBodega(): array
    {
        if (! Acceso::veTodo()) {
            return [];
        }

        return [
            Select::make('bodega_id')
                ->label('Bodega')
                ->options(fn (): array => self::bodegas()->pluck('nombre', 'id')->all())
                ->required(),
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function bodegaEscogida(array $data): ?Bodega
    {
        $id = Acceso::veTodo() ? (int) ($data['bodega_id'] ?? 0) : (int) (Acceso::usuario()->bodega_id ?? 0);

        return self::puedeEn($id) ? Bodega::query()->find($id) : null;
    }

    private static function puedeEn(int $bodegaId): bool
    {
        return $bodegaId > 0 && self::bodegas()->contains('id', $bodegaId);
    }

    /**
     * Dónde quedó el archivo subido (solo dentro de la carpeta de conteos).
     *
     * @param array<string, mixed> $arguments
     *
     * @throws ReglaNegocioException
     */
    private static function ruta(array $arguments): string
    {
        $archivo = (string) ($arguments['archivo'] ?? '');

        if (! str_starts_with($archivo, 'conteos/') || str_contains($archivo, '..') || ! Storage::disk('local')->exists($archivo)) {
            throw new ReglaNegocioException('El archivo ya no está: vuelva a subirlo.');
        }

        return Storage::disk('local')->path($archivo);
    }

    /**
     * Los archivos de conteos que se subieron y no se guardaron (se cerró la revisión), de más de un día.
     */
    private static function borrarViejos(): void
    {
        $disco = Storage::disk('local');

        foreach ($disco->files('conteos') as $archivo) {
            if ($disco->lastModified($archivo) < now()->subDay()->getTimestamp()) {
                $disco->delete($archivo);
            }
        }
    }
}
