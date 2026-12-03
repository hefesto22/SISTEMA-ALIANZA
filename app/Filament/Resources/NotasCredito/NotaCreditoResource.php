<?php

declare(strict_types=1);

namespace App\Filament\Resources\NotasCredito;

use App\Filament\Resources\Devoluciones\Actions\ImprimirDevolucionAction;
use App\Filament\Resources\Devoluciones\DevolucionResource;
use App\Filament\Resources\NotasCredito\Pages\ListNotasCredito;
use App\Filament\Resources\Pedidos\PedidoResource;
use App\Filament\Support\Acceso;
use App\Models\Devolucion;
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
     * Una nota por renglón: número, fecha, cliente, la factura que modifica,
     * el total. En el teléfono quedan número, cliente y total.
     */
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nota_numero')
                    ->label('Nota de crédito')
                    ->fontFamily(FontFamily::Mono)
                    ->size(TextSize::Small)
                    ->weight(FontWeight::SemiBold)
                    ->searchable(query: fn (Builder $query, string $search): Builder => self::buscar($query, $search)),
                TextColumn::make('created_at')
                    ->label('Emitida')
                    ->dateTime('d/m/Y H:i')
                    ->size(TextSize::Small)
                    ->color('gray')
                    ->sortable()
                    ->visibleFrom('md'),
                // En una línea: toma el espacio que sobra y lo largo se corta con "…".
                TextColumn::make('cliente_nombre')
                    ->label('Cliente')
                    ->state(fn (Devolucion $record): string => $record->cliente_nombre ?? $record->cliente->nombre)
                    ->tooltip(fn (Devolucion $record): string => $record->cliente_nombre ?? $record->cliente->nombre)
                    ->extraCellAttributes(['class' => 'celda-recortada']),
                TextColumn::make('factura.numero')
                    ->label('Factura que modifica')
                    ->placeholder('—')
                    ->description(fn (Devolucion $record): ?string => $record->factura?->fecha_emision->format('d/m/Y'))
                    ->fontFamily(FontFamily::Mono)
                    ->size(TextSize::ExtraSmall)
                    ->visibleFrom('md'),
                TextColumn::make('numero')
                    ->label('Devolución')
                    ->description(fn (Devolucion $record): string => $record->falto ? 'Le faltó' : 'Pedido '.$record->pedido->numero)
                    ->size(TextSize::Small)
                    ->color('gray')
                    ->visibleFrom('lg'),
                TextColumn::make('productos')
                    ->label('Qué se acreditó')
                    ->state(fn (Devolucion $record): string => DevolucionResource::productos($record))
                    ->size(TextSize::ExtraSmall)
                    ->wrap()
                    ->visibleFrom('xl'),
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
                TextColumn::make('total')
                    ->formatStateUsing(fn (float $state): string => lempiras($state))
                    ->weight(FontWeight::SemiBold)
                    ->alignEnd()
                    ->sortable(),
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
