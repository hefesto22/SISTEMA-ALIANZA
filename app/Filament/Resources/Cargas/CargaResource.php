<?php

declare(strict_types=1);

namespace App\Filament\Resources\Cargas;

use App\Domain\Cargas\CuentaCarga;
use App\Domain\Cargas\HojaDeCarga;
use App\Domain\Reportes\DetalleDePedidos;
use App\Enums\EstadoCarga;
use App\Enums\EstadoPedido;
use App\Filament\Resources\Cargas\Pages\Liquidacion;
use App\Filament\Resources\Cargas\Pages\ListCargas;
use App\Filament\Resources\Cargas\Pages\ViewCarga;
use App\Filament\Support\Acceso;
use App\Models\Carga;
use App\Models\Pedido;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Liquidaciones: la de cada manifiesto (y las cargas del camión de antes).
 *
 * Se liquida desde Pedidos → Impreso ("Liquidar" de cada manifiesto; ya no
 * se carga el camión en el sistema): cada factura se entregó, o no se
 * entregó y se anula; cada orden de cambio se entregó o pasa al manifiesto
 * siguiente; se anotan el efectivo, los cheques y las transferencias, y
 * queda el cuadre (debía traer, trajo, diferencia y, si faltó o sobró
 * L 1.00 o más, por qué). Aquí se consultan (con el filtro Diferencia: las
 * que cuadran, con faltante o con sobrante), se siguen las que quedaron a
 * medias y se imprimen (cobro y liquidación).
 * Las ven y las liquidan los que despachan (CargaPolicy); el vendedor no.
 *
 * @extends \Filament\Resources\Resource<Carga>
 */
class CargaResource extends Resource
{
    protected static ?string $model = Carga::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBanknotes;

    protected static ?string $modelLabel = 'Liquidación';

    protected static ?string $pluralModelLabel = 'Liquidaciones';

    protected static ?string $navigationLabel = 'Liquidaciones';

    protected static ?string $breadcrumb = 'Liquidaciones';

    protected static ?string $slug = 'cargas';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return 'Ventas';
    }

    public static function getRecordTitle(?Model $record): string|Htmlable|null
    {
        return $record instanceof Carga ? 'Liquidación '.$record->nombre() : 'Liquidación';
    }

    /**
     * Ver: por liquidar, las facturas y lo que debe traer si todas se
     * entregan; liquidada, el cuadre (resources/views/filament/cargas/ver.blade.php).
     * Cada factura trae el detalle de su pedido (App\Domain\Reportes\DetalleDePedidos).
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                View::make('filament.cargas.ver')
                    ->viewData(fn (Carga $record): array => [
                        'd'        => HojaDeCarga::datos($record),
                        'porTraer' => $record->enRuta() ? CuentaCarga::de($record, [], 0.0, [], []) : null,
                        'detalles' => DetalleDePedidos::deLaCarga($record),
                    ]),
            ]);
    }

    /**
     * Administración ve todas; el encargado, las de su bodega. Con cuántos
     * pedidos de su manifiesto faltan de validar o imprimir (así no se
     * liquida).
     */
    public static function getEloquentQuery(): Builder
    {
        $usuario = Acceso::usuario();
        $query = Carga::query()
            ->with(['bodega:id,nombre,codigo', 'manifiesto:id,codigo,fecha', 'repartidor:id,name', 'vendedor:id,name,codigo'])
            ->withCount('renglones')
            // La de solo un vendedor cuenta solo los pedidos de él.
            ->addSelect(['pedidos_sin_imprimir' => Pedido::query()
                ->selectRaw('count(*)')
                ->whereColumn('pedidos.manifiesto_id', 'cargas.manifiesto_id')
                ->whereRaw('(cargas.vendedor_id IS NULL OR pedidos.vendedor_id = cargas.vendedor_id)')
                ->whereIn('pedidos.estado', [EstadoPedido::Pendiente->value, EstadoPedido::PorImprimir->value]),
            ]);

        return $usuario === null ? $query->whereRaw('1 = 0') : $query->visiblesPara($usuario);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('Manifiesto')
                    ->formatStateUsing(fn (Carga $record): string => $record->nombre())
                    ->description(fn (Carga $record): ?string => match (true) {
                        $record->esSalida()          => 'Salida · '.($record->created_at ?? $record->fecha)->format('d/m/Y g:i a'),
                        $record->manifiesto === null => $record->repartidor === null ? null : 'Carga de antes · '.$record->repartidor->name,
                        default                      => 'Pedidos del '.$record->manifiesto->fecha->format('d/m/Y').($record->esDeUnVendedor() ? ' · solo las de este vendedor' : ''),
                    })
                    ->fontFamily(FontFamily::Mono)
                    ->size(TextSize::Small)
                    ->weight(FontWeight::SemiBold)
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $numero = ltrim((string) preg_replace('/\D/', '', $search), '0');

                        return $query->where(fn (Builder $q): Builder => $q
                            ->whereHas('manifiesto', fn (Builder $m): Builder => $m->where('codigo', 'ilike', "%{$search}%"))
                            ->orWhereHas('repartidor', fn (Builder $r): Builder => $r->where('name', 'ilike', "%{$search}%"))
                            ->when($numero !== '' && strlen($numero) <= 9, fn (Builder $c): Builder => $c->orWhere('cargas.id', (int) $numero)));
                    }),
                TextColumn::make('liquidada_at')
                    ->label('Liquidada')
                    ->dateTime('d/m/Y h:i a')
                    ->placeholder('—')
                    ->size(TextSize::Small)
                    ->color('gray')
                    ->sortable(),
                TextColumn::make('renglones_count')
                    ->label('Facturas')
                    ->alignEnd()
                    ->visibleFrom('md'),
                TextColumn::make('total_carga')
                    ->label('Salió con')
                    ->formatStateUsing(fn (float $state): string => lempiras($state))
                    ->weight(FontWeight::SemiBold)
                    ->alignEnd(),
                // Sin columna Cuadre (2026-12-03, pedido del cliente): el cuadre se ve al
                // abrir la liquidación. Sin liquidar, debajo del estado: si le faltan
                // pedidos por imprimir o si ya se empezó y falta guardarla.
                TextColumn::make('estado')
                    ->badge()
                    ->description(fn (Carga $record): ?string => $record->enRuta() ? self::porLiquidar($record) : null),
                TextColumn::make('bodega.nombre')
                    ->label('Bodega')
                    ->size(TextSize::Small)
                    ->color('gray')
                    ->visible(fn (): bool => Acceso::veTodo())
                    ->visibleFrom('xl'),
            ])
            ->defaultSort('id', 'desc')
            ->striped()
            ->paginated([25, 50, 100])
            ->searchPlaceholder('Manifiesto o número de carga…')
            ->filters([
                SelectFilter::make('estado')
                    ->options(EstadoCarga::class),
                SelectFilter::make('bodega_id')
                    ->label('Bodega')
                    ->relationship('bodega', 'nombre')
                    ->visible(fn (): bool => Acceso::veTodo()),
                // Las de centavos cuadran (se liquidan con redondeo).
                SelectFilter::make('diferencia')
                    ->label('Diferencia')
                    ->options([
                        CuentaCarga::CUADRA => 'Cuadran (o con redondeo de centavos)',
                        CuentaCarga::FALTA  => 'Con faltante',
                        CuentaCarga::SOBRA  => 'Con sobrante',
                    ])
                    ->query(fn (Builder $query, array $data): Builder => match ($data['value'] ?? null) {
                        CuentaCarga::CUADRA => $query->whereNotNull('cargas.diferencia')->whereRaw('ABS(cargas.diferencia) < ?', [CuentaCarga::REDONDEO]),
                        CuentaCarga::FALTA  => $query->where('cargas.diferencia', '<=', -CuentaCarga::REDONDEO),
                        CuentaCarga::SOBRA  => $query->where('cargas.diferencia', '>=', CuentaCarga::REDONDEO),
                        default             => $query,
                    }),
            ])
            ->recordActions([
                Action::make('liquidar')
                    ->label(fn (Carga $record): string => $record->empezada() ? 'Seguir liquidando' : 'Liquidar')
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->button()
                    ->size('sm')
                    ->visible(fn (Carga $record): bool => Gate::allows('liquidar', $record))
                    ->url(fn (Carga $record): string => self::getUrl('liquidar', ['record' => $record])),
            ])
            ->emptyStateIcon(Heroicon::OutlinedBanknotes)
            ->emptyStateHeading('Todavía no hay liquidaciones')
            ->emptyStateDescription('Cada manifiesto aparece aquí solo, desde que se imprimen sus facturas.');
    }

    /**
     * Cuántos pedidos de su manifiesto faltan de validar o imprimir (lo trae getEloquentQuery()).
     */
    public static function sinImprimir(Carga $carga): int
    {
        return (int) $carga->getAttribute('pedidos_sin_imprimir');
    }

    /**
     * Lo que le falta a una sin liquidar: cuántos pedidos faltan por
     * imprimir, o «Sin guardar» si ya se empezó (null si nada).
     */
    private static function porLiquidar(Carga $carga): ?string
    {
        $faltan = self::sinImprimir($carga);

        return match (true) {
            $faltan === 1      => 'Falta 1 pedido por imprimir',
            $faltan > 1        => "Faltan {$faltan} pedidos por imprimir",
            $carga->empezada() => 'Sin guardar',
            default            => null,
        };
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index'    => ListCargas::route('/'),
            'view'     => ViewCarga::route('/{record}'),
            'liquidar' => Liquidacion::route('/{record}/liquidar'),
        ];
    }
}
