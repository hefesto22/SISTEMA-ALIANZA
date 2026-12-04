<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\RelationManagers;

use App\Filament\Resources\Productos\ProductoResource;
use App\Filament\Support\Acceso;
use App\Models\CambioPrecio;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Historial de precios del producto: quién, cuándo, de qué bodega (vacía: los
 * de base del catálogo) y de cuánto a cuánto. El encargado ve los de su
 * bodega y los de base.
 */
class CambiosPrecioRelationManager extends RelationManager
{
    protected static string $relationship = 'cambiosPrecio';

    protected static ?string $title = 'Historial de precios';

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        $verCostos = ProductoResource::puedeVerCostos();

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['presentacion.unidadMedida', 'usuario', 'bodega'])
                // El encargado, los de su bodega y los de base.
                ->when(! Acceso::veTodo(), fn (Builder $q): Builder => $q->where(fn (Builder $w): Builder => $w->whereNull('bodega_id')->orWhere('bodega_id', Acceso::usuario()->bodega_id ?? 0))))
            ->columns([
                TextColumn::make('created_at')
                    ->label('Fecha')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
                TextColumn::make('motivo')
                    ->badge(),
                TextColumn::make('presentacion')
                    ->label('En')
                    ->state(fn (CambioPrecio $record): string => $record->presentacion?->sigla() ?? 'UN')
                    ->tooltip(fn (CambioPrecio $record): ?string => $record->presentacion?->nombre())
                    ->badge()
                    ->color('gray'),
                TextColumn::make('costo')
                    ->label('Costo')
                    ->state(fn (CambioPrecio $record): string => ($record->costo_anterior === null ? '' : lempiras($record->costo_anterior, 4).' → ').lempiras($record->costo_nuevo, 4))
                    ->visible($verCostos),
                TextColumn::make('precio')
                    ->label('Precio')
                    ->state(fn (CambioPrecio $record): string => ($record->precio_anterior === null ? '' : lempiras($record->precio_anterior).' → ').lempiras($record->precio_nuevo))
                    ->weight('bold'),
                TextColumn::make('variacion')
                    ->label('Variación')
                    ->state(fn (CambioPrecio $record): ?string => ($v = $record->variacionPrecio()) === null ? null : ($v > 0 ? '+' : '').number_format($v, 2).'%')
                    ->color(fn (CambioPrecio $record): string => ($record->variacionPrecio() ?? 0) > 0 ? 'danger' : 'success')
                    ->placeholder('—'),
                TextColumn::make('margen')
                    ->label('% Util.')
                    ->formatStateUsing(fn (float $state): string => rtrim(rtrim(number_format($state * 100, 2), '0'), '.').'%')
                    ->visible($verCostos),
                TextColumn::make('usuario.name')
                    ->label('Quién')
                    ->placeholder('Sistema'),
                TextColumn::make('bodega.nombre')
                    ->label('Bodega')
                    ->placeholder('Base'),
                TextColumn::make('nota')
                    ->placeholder('—')
                    ->wrap()
                    ->toggleable(),
            ])
            ->defaultSort('created_at', 'desc');
    }
}
