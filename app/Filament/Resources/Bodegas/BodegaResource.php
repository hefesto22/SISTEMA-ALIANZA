<?php

declare(strict_types=1);

namespace App\Filament\Resources\Bodegas;

use App\Enums\FormatoFactura;
use App\Filament\Resources\Bodegas\Pages\ManageBodegas;
use App\Filament\Schemas\Components\UbicacionFields;
use App\Models\Bodega;
use App\Support\Texto;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class BodegaResource extends Resource
{
    protected static ?string $model = Bodega::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $modelLabel = 'Bodega';

    protected static ?string $pluralModelLabel = 'Bodegas';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return 'Administración';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('codigo')
                    ->label('Código')
                    ->helperText('Prefijo de los pedidos de esta bodega. Ej: COP, OCO.')
                    ->required()
                    ->maxLength(10)
                    ->mutateStateForValidationUsing(fn (?string $state): ?string => filled($state) ? Texto::mayusculas($state) : $state)
                    ->unique(ignoreRecord: true)
                    ->dehydrateStateUsing(fn (?string $state): string => mb_strtoupper(trim((string) $state))),
                TextInput::make('prefijo_ruta')
                    ->label('Prefijo de rutas')
                    ->placeholder('Ej. CO')
                    ->helperText('Las rutas de esta bodega salen así en la factura: CO1, CO2… Si lo deja vacío, se usan las dos primeras letras del código.')
                    ->maxLength(4)
                    ->rule('alpha')
                    ->mutateStateForValidationUsing(fn (?string $state): ?string => filled($state) ? Texto::mayusculas($state) : null)
                    ->unique(ignoreRecord: true)
                    ->validationMessages(['unique' => 'Ese prefijo ya es de otra bodega.', 'alpha' => 'Solo letras.'])
                    ->dehydrateStateUsing(fn (?string $state): ?string => filled($state) ? mb_strtoupper(trim($state)) : null),
                TextInput::make('nombre')
                    ->required()
                    ->maxLength(255),
                ...UbicacionFields::make(required: false),
                TextInput::make('direccion')
                    ->label('Dirección')
                    ->maxLength(255),
                TextInput::make('telefono')
                    ->label('Teléfono')
                    ->tel()
                    ->maxLength(30),
                Toggle::make('activa')
                    ->default(true),
                Toggle::make('stock_infinito')
                    ->label('Stock infinito')
                    ->helperText('Para facturar aunque no se haya cargado el inventario de esta bodega: se vende y se despacha sin límite y las ventas no mueven la existencia. Las compras y los conteos (Inventario → Kárdex) sí. Apáguelo cuando suba su conteo.')
                    ->default(false)
                    ->columnSpanFull(),
                Radio::make('formato_factura')
                    ->label('Impresora de facturas')
                    ->helperText('En qué papel salen las facturas de esta bodega. En la hoja abierta en otra pestaña se puede cambiar en el momento.')
                    ->options(FormatoFactura::class)
                    ->default(FormatoFactura::Continuo)
                    ->required()
                    ->columnSpanFull(),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('codigo')
                    ->label('Código')
                    ->badge()
                    ->searchable()
                    ->sortable(),
                TextColumn::make('nombre')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                TextColumn::make('municipio.nombre')
                    ->label('Municipio')
                    ->description(fn (Bodega $record): ?string => $record->municipio?->departamento->nombre)
                    ->placeholder('—'),
                TextColumn::make('rutas_count')
                    ->label('Rutas')
                    ->counts('rutas')
                    ->description(fn (Bodega $record): string => $record->prefijoDeRutas().'1, '.$record->prefijoDeRutas().'2…'),
                TextColumn::make('usuarios_count')
                    ->label('Usuarios')
                    ->counts('usuarios'),
                TextColumn::make('direccion')
                    ->label('Dirección')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('telefono')
                    ->label('Teléfono')
                    ->placeholder('—'),
                TextColumn::make('stock_infinito')
                    ->label('Inventario')
                    ->badge()
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Stock infinito' : 'Con inventario')
                    ->color(fn (bool $state): string => $state ? 'warning' : 'gray'),
                IconColumn::make('activa')
                    ->boolean(),
            ])
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('municipio.departamento'))
            ->defaultSort('codigo')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageBodegas::route('/'),
        ];
    }
}
