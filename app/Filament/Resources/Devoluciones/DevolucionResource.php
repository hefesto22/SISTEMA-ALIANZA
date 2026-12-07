<?php

declare(strict_types=1);

namespace App\Filament\Resources\Devoluciones;

use App\Enums\EstadoReposicion;
use App\Enums\TipoDevolucion;
use App\Filament\Resources\Devoluciones\Actions\ImprimirDevolucionAction;
use App\Filament\Resources\Devoluciones\Pages\ListDevoluciones;
use App\Filament\Resources\Pedidos\PedidoResource;
use App\Filament\Support\Acceso;
use App\Models\Devolucion;
use App\Models\DevolucionItem;
use App\Models\Manifiesto;
use App\Models\MotivoDevolucion;
use App\Support\Busqueda;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Historial de devoluciones, una por renglón: qué regresó (bueno o dañado),
 * si fue cambio o crédito, su nota de crédito y a qué manifiesto pertenece
 * (el de su factura). Se registran desde el pedido ("Devolución"); aquí
 * solo se consultan y se imprimen.
 *
 * @extends \Filament\Resources\Resource<Devolucion>
 */
class DevolucionResource extends Resource
{
    protected static ?string $model = Devolucion::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnLeft;

    protected static ?string $recordTitleAttribute = 'numero';

    protected static ?string $modelLabel = 'Devolución';

    protected static ?string $pluralModelLabel = 'Devoluciones';

    protected static ?int $navigationSort = 3;

    public static function getNavigationGroup(): ?string
    {
        return 'Ventas';
    }

    /**
     * Las de los pedidos que esta persona ve.
     */
    public static function getEloquentQuery(): Builder
    {
        $usuario = Acceso::usuario();
        $query = Devolucion::query()->with(['pedido:id,numero', 'factura:id,manifiesto_id', 'factura.manifiesto:id,codigo,fecha', 'cliente:id,nombre', 'bodega:id,nombre,formato_factura', 'items.producto:id,descripcion', 'items.presentacion.unidadMedida', 'reposicion.cliente:id,nombre', 'items.motivoDevolucion:id,codigo,nombre']);

        return $usuario === null ? $query->whereRaw('1 = 0') : $query->visiblesPara($usuario);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('numero')
                    ->label('Devolución')
                    ->fontFamily(FontFamily::Mono)
                    ->size(TextSize::Small)
                    ->weight(FontWeight::SemiBold)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(fn (Builder $q): Builder => $q
                        ->where('devoluciones.numero', 'ilike', "%{$search}%")
                        ->orWhere('nota_numero', 'ilike', "%{$search}%")
                        ->orWhereHas('pedido', fn (Builder $p): Builder => $p->where('numero', 'ilike', "%{$search}%"))
                        ->orWhereHas('factura.manifiesto', fn (Builder $m): Builder => $m->where('codigo', 'ilike', "%{$search}%"))
                        ->orWhereHas('cliente', fn (Builder $c): Builder => Busqueda::en($c, ['clientes.nombre', 'clientes.propietario'], $search)))),
                TextColumn::make('fecha')
                    ->date('d/m/Y')
                    ->size(TextSize::Small)
                    ->color('gray')
                    ->sortable(),
                TextColumn::make('cliente.nombre')
                    ->label('Cliente')
                    ->wrap(),
                TextColumn::make('pedido.numero')
                    ->label('Pedido')
                    ->size(TextSize::Small)
                    ->color('gray')
                    ->visibleFrom('lg'),
                // El de su factura (el día que se imprimió).
                TextColumn::make('factura.manifiesto.codigo')
                    ->label('Manifiesto')
                    ->placeholder('—')
                    ->description(fn (Devolucion $record): ?string => $record->factura?->manifiesto?->fecha->format('d/m/Y'))
                    ->fontFamily(FontFamily::Mono)
                    ->size(TextSize::ExtraSmall)
                    ->color('gray')
                    ->visibleFrom('lg'),
                TextColumn::make('productos')
                    ->label('Qué regresó o faltó')
                    ->state(fn (Devolucion $record): string => self::productos($record))
                    ->size(TextSize::ExtraSmall)
                    ->wrap()
                    ->visibleFrom('md'),
                // Los de la lista de sus productos (desde el 2026-12-07; puede haber varios); al pasar
                // el mouse, los motivos con la nota (o el escrito de antes).
                TextColumn::make('motivos')
                    ->label('Motivo')
                    ->state(fn (Devolucion $record): array => $record->items->pluck('motivoDevolucion.codigo')->filter()->unique()->sort()->values()->all())
                    ->badge()
                    ->color('gray')
                    ->placeholder('—')
                    ->tooltip(fn (Devolucion $record): ?string => $record->motivo)
                    ->visibleFrom('md'),
                TextColumn::make('tipo')
                    ->badge()
                    ->description(fn (Devolucion $record): ?string => $record->falto ? 'Le faltó' : null),
                TextColumn::make('reposicion.estado')
                    ->label('El cambio')
                    ->badge()
                    ->placeholder(fn (Devolucion $record): string => $record->del_camion ? 'Se le dio del camión' : '—')
                    ->description(fn (Devolucion $record): ?string => $record->reposicion === null
                        ? null
                        : $record->reposicion->numero.($record->reposicion->cliente_id !== $record->cliente_id ? ' · para '.$record->reposicion->cliente->nombre : ''))
                    ->tooltip('La orden de cambio (CAM): por entregar (por imprimir o esperando carga), en ruta o entregado.'),
                TextColumn::make('nota_numero')
                    ->label('Nota de crédito')
                    ->placeholder(fn (Devolucion $record): string => $record->tipo === TipoDevolucion::Credito ? 'Interno' : '—')
                    ->fontFamily(FontFamily::Mono)
                    ->size(TextSize::Small)
                    ->visibleFrom('md'),
                TextColumn::make('total')
                    ->formatStateUsing(fn (float $state): string => lempiras($state))
                    ->weight(FontWeight::SemiBold)
                    ->alignEnd(),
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
            ->searchPlaceholder('Devolución, nota, pedido, manifiesto o cliente…')
            ->filters([
                SelectFilter::make('motivo')
                    ->label('Motivo')
                    ->options(fn (): array => MotivoDevolucion::todos())
                    ->searchable()
                    // Las que tienen algún producto con ese motivo.
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('items', fn (Builder $i): Builder => $i->where('motivo_devolucion_id', (int) $data['value']))
                        : $query),
                SelectFilter::make('tipo')
                    ->options(TipoDevolucion::class),
                SelectFilter::make('manifiesto')
                    ->label('Manifiesto')
                    ->options(fn (): array => Manifiesto::opcionesPara(Acceso::usuario()))
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('factura', fn (Builder $f): Builder => $f->where('manifiesto_id', (int) $data['value']))
                        : $query),
                SelectFilter::make('cambio')
                    ->label('El cambio')
                    ->options(EstadoReposicion::class)
                    ->query(fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                        ? $query->whereHas('reposicion', fn (Builder $q): Builder => $q->where('estado', $data['value']))
                        : $query),
                SelectFilter::make('bodega_id')
                    ->label('Bodega')
                    ->relationship('bodega', 'nombre')
                    ->visible(fn (): bool => Acceso::veTodo()),
            ])
            ->recordUrl(fn (Devolucion $record): string => PedidoResource::getUrl('view', ['record' => $record->pedido_id]))
            ->recordActions([
                // La nota o la constancia, con vista previa, sin abrir otra pestaña.
                ImprimirDevolucionAction::make(),
            ]);
    }

    /**
     * "2 UN JABON (dañado) · 1 CJ12 ACEITE · 1 UN AZUCAR (se le dio a otro)".
     */
    public static function productos(Devolucion $devolucion): string
    {
        return $devolucion->items
            ->map(fn (DevolucionItem $item): string => "{$item->cantidad} {$item->presentacion->sigla()} {$item->producto->descripcion}".match (true) {
                $item->danado   => ' (dañado)',
                $item->faltante => ' (se le dio a otro)',
                default         => '',
            })
            ->implode(' · ');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDevoluciones::route('/'),
        ];
    }
}
