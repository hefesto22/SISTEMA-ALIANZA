<?php

declare(strict_types=1);

namespace App\Filament\Resources\Compras\Tables;

use App\Filament\Resources\Compras\CompraResource;
use App\Filament\Support\Acceso;
use App\Models\Compra;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/**
 * Compras registradas, la más reciente arriba. Las que están por validar
 * se editan y se validan desde aquí; cualquiera se anula.
 */
final class ComprasTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('numero')
                    ->label('Número')
                    ->searchable()
                    ->weight('semibold'),
                TextColumn::make('fecha')
                    ->date('d/m/Y')
                    ->sortable(),
                TextColumn::make('proveedor.nombre')
                    ->label('Proveedor')
                    ->searchable()
                    ->description(fn (Compra $record): ?string => $record->factura_proveedor === null ? null : 'Factura '.$record->factura_proveedor),
                TextColumn::make('bodega.nombre')
                    ->label('Bodega')
                    ->visible(fn (): bool => Acceso::veTodo()),
                TextColumn::make('total')
                    ->formatStateUsing(fn (float $state): string => lempiras($state))
                    ->description(fn (Compra $record): ?string => self::avisos($record))
                    ->alignEnd()
                    ->weight('bold')
                    ->sortable(),
                TextColumn::make('estado')
                    ->label('Estado')
                    ->badge()
                    ->state(fn (Compra $record): string => $record->estado())
                    ->color(fn (Compra $record): string => $record->colorDelEstado()),
                TextColumn::make('usuario.name')
                    ->label('Registró')
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->defaultSort('id', 'desc')
            ->searchPlaceholder('Número o proveedor')
            ->filters([
                SelectFilter::make('proveedor_id')
                    ->label('Proveedor')
                    ->relationship('proveedor', 'nombre')
                    ->searchable()
                    ->preload(),
                SelectFilter::make('bodega_id')
                    ->label('Bodega')
                    ->relationship('bodega', 'nombre')
                    ->visible(fn (): bool => Acceso::veTodo()),
            ])
            ->recordActions([
                CompraResource::accionValidar(),
                EditAction::make(),
                ViewAction::make(),
                CompraResource::accionAnular(),
            ]);
    }

    /**
     * Debajo del total: si no cuadra con la factura y lo facturado que no
     * llegó. Null si no hay nada que decir o está anulada.
     */
    private static function avisos(Compra $compra): ?string
    {
        if ($compra->estaAnulada()) {
            return null;
        }

        $avisos = array_filter([
            $compra->cuadraConFactura() === false ? $compra->textoDelCuadre() : null,
            $compra->noLlego() > 0 ? 'No llegó '.lempiras($compra->noLlego()) : null,
        ]);

        return $avisos === [] ? null : implode(' · ', $avisos);
    }
}
