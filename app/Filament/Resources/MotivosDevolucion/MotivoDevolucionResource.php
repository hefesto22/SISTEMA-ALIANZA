<?php

declare(strict_types=1);

namespace App\Filament\Resources\MotivosDevolucion;

use App\Filament\Resources\MotivosDevolucion\Pages\ManageMotivosDevolucion;
use App\Models\MotivoDevolucion;
use BackedEnum;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Ventas → Motivos de devolución (2026-12-07, pedido del cliente): la lista
 * de la que se escoge el motivo al registrar una devolución, cada uno con su
 * código (MD-101 VENÍA DAÑADO…). Administración agrega los que falten. Los
 * códigos van por grupos: MD-1xx producto (se le reclama al proveedor),
 * MD-2xx ruta o camión, MD-3xx cliente; en el formulario se escriben solo
 * los tres números. No se borran: se desactivan y ya no salen para escoger
 * (las devoluciones que lo usaron lo conservan).
 */
class MotivoDevolucionResource extends Resource
{
    protected static ?string $model = MotivoDevolucion::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?string $recordTitleAttribute = 'nombre';

    protected static ?string $modelLabel = 'motivo de devolución';

    protected static ?string $pluralModelLabel = 'motivos de devolución';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'motivos-devolucion';

    protected static ?int $navigationSort = 3;

    public static function getNavigationGroup(): ?string
    {
        return 'Ventas';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(3)
            ->components([
                TextInput::make('codigo')
                    ->label('Código')
                    ->prefix(MotivoDevolucion::PREFIJO)
                    ->placeholder('103')
                    ->helperText('Tres números. MD-1xx: producto (se le reclama al proveedor) · MD-2xx: ruta o camión · MD-3xx: cliente.')
                    ->required()
                    ->maxLength(10)
                    // Se muestran solo los números; se valida y se guarda el código completo ("103" → "MD-103").
                    ->formatStateUsing(fn (?string $state): ?string => filled($state) ? str_replace(MotivoDevolucion::PREFIJO, '', $state) : $state)
                    ->mutateStateForValidationUsing(fn (?string $state): string => MotivoDevolucion::codigo($state))
                    ->regex('/^MD-[1-9][0-9]{2}$/')
                    ->validationMessages([
                        'regex'  => 'Escriba tres números, del 100 al 999 (ej. 103).',
                        'unique' => 'Ese código ya lo tiene otro motivo.',
                    ])
                    ->unique(ignoreRecord: true)
                    ->dehydrateStateUsing(fn (?string $state): string => MotivoDevolucion::codigo($state)),
                TextInput::make('nombre')
                    ->label('Motivo')
                    ->placeholder('Ej. ENVASE ROTO')
                    ->required()
                    ->maxLength(80)
                    ->columnSpan(2),
                Toggle::make('activo')
                    ->label('Activo (sale para escoger)')
                    ->default(true),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('codigo')
                    ->label('Código')
                    ->badge()
                    ->fontFamily(FontFamily::Mono)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('nombre')
                    ->label('Motivo')
                    ->searchable()
                    ->weight('bold'),
                TextColumn::make('devoluciones_count')
                    ->label('Devoluciones')
                    ->counts('devoluciones')
                    ->numeric(),
                IconColumn::make('activo')
                    ->label('Activo')
                    ->boolean(),
            ])
            ->defaultSort('codigo')
            ->recordActions([
                EditAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageMotivosDevolucion::route('/'),
        ];
    }
}
