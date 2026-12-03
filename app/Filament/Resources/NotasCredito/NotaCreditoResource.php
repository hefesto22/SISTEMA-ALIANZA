<?php

declare(strict_types=1);

namespace App\Filament\Resources\NotasCredito;

use App\Filament\Resources\Devoluciones\Actions\ImprimirDevolucionAction;
use App\Filament\Resources\Devoluciones\DevolucionResource;
use App\Filament\Resources\NotasCredito\Pages\ListNotasCredito;
use App\Filament\Resources\Pedidos\PedidoResource;
use App\Filament\Support\Acceso;
use App\Models\Devolucion;
use App\Models\DevolucionItem;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Support\Busqueda;
use BackedEnum;
use Filament\Forms\Components\DatePicker;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Las notas de crédito que emitió el sistema (CAI tipo 07), una por
 * renglón, como el módulo de Facturas (2026-12-03, pedido del cliente).
 * Cada una sale de una devolución con "Su dinero" (crédito); aquí solo se
 * consultan y se imprimen, con el diseño de la factura.
 *
 * Es la misma tabla de devoluciones (las que tienen `nota_numero`); el
 * acceso es el de Devoluciones (administración y bodega).
 *
 * @extends \Filament\Resources\Resource<Devolucion>
 */
class NotaCreditoResource extends Resource
{
    protected static ?string $model = Devolucion::class;

    protected static ?string $slug = 'notas-de-credito';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptRefund;

    protected static ?string $modelLabel = 'Nota de crédito';

    protected static ?string $pluralModelLabel = 'Notas de crédito';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return 'Ventas';
    }

    /**
     * Las emitidas de los pedidos que esta persona ve.
     */
    public static function getEloquentQuery(): Builder
    {
        $usuario = Acceso::usuario();
        $query = Devolucion::query()
            ->whereNotNull('nota_numero')
            ->with([
                'pedido:id,numero',
                'factura:id,numero,fecha_emision,manifiesto_id',
                'factura.manifiesto:id,codigo',
                'cliente:id,nombre',
                'bodega:id,nombre,formato_factura',
                'items.producto:id,descripcion',
                'items.presentacion.unidadMedida',
            ]);

        return $usuario === null ? $query->whereRaw('1 = 0') : $query->visiblesPara($usuario);
    }

    /**
     * Una nota por renglón, en una línea como Facturas (2026-12-03, pedido
     * del cliente): número y cuándo se emitió, cliente, la factura que
     * modifica, el motivo (con lo que se acreditó al pasar el mouse), el ISV
     * y el total; abajo, lo que suman las de la lista. En el teléfono quedan
     * número, cliente y total.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nota_numero')
                    ->label('Nota de crédito')
                    ->description(fn (Devolucion $record): ?string => $record->created_at?->format('d/m/Y h:i a'))
                    ->fontFamily(FontFamily::Mono)
                    ->size(TextSize::Small)
                    ->weight(FontWeight::SemiBold)
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::buscar($query, $search))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('devoluciones.id', $direction === 'desc' ? 'desc' : 'asc')),
                // En una línea: toma el espacio que sobra y lo largo se corta con "…".
                TextColumn::make('cliente_nombre')
                    ->label('Cliente')
                    ->state(fn (Devolucion $record): string => $record->cliente_nombre ?? $record->cliente->nombre)
                    ->description(fn (Devolucion $record): string => 'Pedido '.$record->pedido->numero)
                    ->tooltip(fn (Devolucion $record): string => $record->cliente_nombre ?? $record->cliente->nombre)
                    ->extraCellAttributes(['class' => 'celda-recortada']),
                TextColumn::make('factura.numero')
                    ->label('Factura que modifica')
                    ->placeholder('—')
                    ->description(fn (Devolucion $record): ?string => $record->factura?->fecha_emision->format('d/m/Y'))
                    ->fontFamily(FontFamily::Mono)
                    ->size(TextSize::ExtraSmall)
                    ->visibleFrom('md'),
                TextColumn::make('motivo_nota')
                    ->label('Motivo')
                    ->state(fn (Devolucion $record): string => self::motivo($record))
                    ->badge()
                    ->color(fn (Devolucion $record): string => match (self::motivo($record)) {
                        'Producto dañado' => 'danger',
                        'Le faltó'        => 'warning',
                        default           => 'gray',
                    })
                    ->description(fn (Devolucion $record): string => (string) $record->numero)
                    ->tooltip(fn (Devolucion $record): string => 'Se acreditó: '.DevolucionResource::productos($record))
                    ->visibleFrom('lg'),
                TextColumn::make('factura.manifiesto.codigo')
                    ->label('Manifiesto')
                    ->placeholder('—')
                    ->fontFamily(FontFamily::Mono)
                    ->size(TextSize::ExtraSmall)
                    ->color('gray')
                    ->visibleFrom('xl'),
                TextColumn::make('bodega.nombre')
                    ->label('Bodega')
                    ->size(TextSize::Small)
                    ->color('gray')
                    ->visible(fn (): bool => Acceso::veTodo())
                    ->visibleFrom('xl'),
                TextColumn::make('isv')
                    ->label('ISV')
                    ->formatStateUsing(fn (float $state): string => lempiras($state))
                    ->size(TextSize::Small)
                    ->color('gray')
                    ->alignEnd()
                    ->summarize(Sum::make()->label('ISV')->formatStateUsing(fn (mixed $state): string => lempiras((float) $state)))
                    ->visibleFrom('md'),
                TextColumn::make('total')
                    ->label('Total')
                    ->formatStateUsing(fn (float $state): string => lempiras($state))
                    ->weight(FontWeight::SemiBold)
                    ->alignEnd()
                    ->sortable()
                    ->summarize(Sum::make()->label('Total')->formatStateUsing(fn (mixed $state): string => lempiras((float) $state))),
            ])
            ->defaultSort('id', 'desc')
            ->striped()
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->searchPlaceholder('Número de nota, de factura o de devolución, cliente o RTN…')
            ->filters([
                SelectFilter::make('bodega_id')
                    ->label('Bodega')
                    ->relationship('bodega', 'nombre')
                    ->visible(fn (): bool => Acceso::veTodo()),
                SelectFilter::make('manifiesto')
                    ->label('Manifiesto')
                    ->options(fn (): array => Manifiesto::opcionesPara(Acceso::usuario()))
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('factura', fn (Builder $f): Builder => $f->where('manifiesto_id', (int) $data['value']))
                        : $query),
                Filter::make('emitida')
                    ->label('Fecha de emisión')
                    ->schema([
                        DatePicker::make('desde'),
                        DatePicker::make('hasta'),
                    ])
                    ->columns(2)
                    ->query(function (Builder $query, array $data): Builder {
                        if (filled($data['desde'] ?? null)) {
                            $query->where('devoluciones.created_at', '>=', Carbon::parse((string) $data['desde'])->startOfDay());
                        }

                        if (filled($data['hasta'] ?? null)) {
                            $query->where('devoluciones.created_at', '<=', Carbon::parse((string) $data['hasta'])->endOfDay());
                        }

                        return $query;
                    }),
            ])
            ->recordUrl(fn (Devolucion $record): string => PedidoResource::getUrl('view', ['record' => $record->pedido_id]))
            ->recordActions([
                // La nota con vista previa e impresora, sin abrir otra pestaña.
                ImprimirDevolucionAction::make(),
            ])
            ->emptyStateIcon(Heroicon::OutlinedReceiptRefund)
            ->emptyStateHeading('Todavía no hay notas de crédito')
            ->emptyStateDescription('Se emiten al registrar una devolución con «Su dinero»: en Ver pedido o al liquidar el manifiesto.');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListNotasCredito::route('/'),
        ];
    }

    /**
     * Por qué se emitió, corto: "Producto dañado", "Le faltó" o "Devolución".
     */
    public static function motivo(Devolucion $devolucion): string
    {
        return match (true) {
            $devolucion->falto                                                          => 'Le faltó',
            $devolucion->items->every(fn (DevolucionItem $item): bool => $item->danado) => 'Producto dañado',
            default                                                                     => 'Devolución',
        };
    }

    /**
     * Número de nota, de factura o de devolución, cliente (negocio o nombre del cliente) o RTN.
     *
     * @param Builder<Model> $query
     *
     * @return Builder<Model>
     */
    private static function buscar(Builder $query, string $search): Builder
    {
        $like = '%'.$search.'%';

        return $query->where(fn (Builder $q): Builder => $q
            ->where('devoluciones.nota_numero', 'ilike', $like)
            ->orWhere('devoluciones.numero', 'ilike', $like)
            ->orWhere('devoluciones.cliente_rtn', 'ilike', $like)
            ->orWhere(fn (Builder $c): Builder => Busqueda::en($c, ['devoluciones.cliente_nombre'], $search))
            ->orWhereIn('devoluciones.factura_id', Factura::query()->where('numero', 'ilike', $like)->select('id')));
    }
}
