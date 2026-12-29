<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Schemas;

use App\Domain\Precios\CalculadoraPrecio;
use App\Domain\Precios\PreciosDeBodega;
use App\Filament\Resources\Productos\ProductoResource;
use App\Filament\Support\Acceso;
use App\Models\Existencia;
use App\Models\Presentacion;
use App\Models\Producto;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Collection;

/**
 * Ver producto: sus datos y, por presentación (UN, CJ12, FB6…), si se
 * vende, el precio de venta (calculado o fijo), cuánto hay (en su bodega o
 * en todas), su costo promedio y la utilidad. Costos y precios de la bodega
 * del encargado (PreciosDeBodega); administración ve los de base.
 */
class ProductoInfolist
{
    public static function configure(Schema $schema): Schema
    {
        $verCostos = ProductoResource::puedeVerCostos();
        $usuario = Acceso::usuario();
        $todas = $usuario === null || $usuario->veTodasLasBodegas();
        $bodegaId = $usuario?->bodega_id;
        $dePrecios = ProductoResource::bodegaDe(null);

        return $schema
            ->components([
                Section::make('Producto')
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('descripcion')
                            ->label('Descripción')
                            ->weight('bold')
                            ->columnSpan(2),
                        TextEntry::make('codigo')
                            ->label('Código')
                            ->copyable(),
                        TextEntry::make('proveedor.nombre')
                            ->label('Proveedor'),
                        TextEntry::make('otrosProveedores.nombre')
                            ->label('También lo venden')
                            ->badge()
                            ->color('gray')
                            ->placeholder('Solo su proveedor'),
                        TextEntry::make('categoria.nombre')
                            ->label('Categoría'),
                        TextEntry::make('tipo.nombre')
                            ->label('Tipo de producto')
                            ->placeholder('Sin tipo'),
                        TextEntry::make('unidadMedida.nombre')
                            ->label('Se cuenta en')
                            ->formatStateUsing(fn (Producto $record): string => "{$record->unidadMedida->codigo} · ".mb_ucfirst(mb_strtolower($record->unidadMedida->nombre))),
                        TextEntry::make('gravado')
                            ->label('ISV')
                            ->badge()
                            ->formatStateUsing(fn (bool $state): string => $state ? 'G · Gravado 15%' : 'E · Exento')
                            ->color(fn (bool $state): string => $state ? 'info' : 'gray'),
                        TextEntry::make('margen_aplicado')
                            ->label('% de utilidad')
                            ->state(fn (Producto $record): string => self::porcentaje($record->margenAplicado()))
                            ->helperText(fn (Producto $record): string => $record->margen === null ? 'el de su categoría' : 'propio del producto')
                            ->visible($verCostos),
                        TextEntry::make('activo')
                            ->label('Estado')
                            ->badge()
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Activo' : 'Inactivo')
                            ->color(fn (bool $state): string => $state ? 'success' : 'gray'),
                        TextEntry::make('creadoPor.name')
                            ->label('Creado por')
                            ->placeholder('Sin dato (venía en el catálogo)')
                            ->helperText(fn (Producto $record): ?string => $record->created_by === null ? null : $record->created_at?->format('d/m/Y H:i'))
                            ->visible($verCostos),
                    ]),

                Section::make('Presentaciones y precios ('.($dePrecios === null ? 'los de base del catálogo' : 'en '.ProductoResource::nombreDePrecios($dePrecios)).')')
                    ->description(fn (Producto $record): string => ($record->gravado
                        ? 'Precio de venta con ISV incluido. La utilidad es sobre el costo con ISV.'
                        : 'Producto exento: el precio de venta no lleva ISV.').' Cada presentación lleva su existencia (las sueltas también se llenan al abrir una caja). El costo es uno por unidad, el promedio de lo que se ha comprado en cualquier presentación, y cada una cuesta ese × lo que trae.'
                        .($dePrecios === null ? ' Cada bodega puede tener los suyos (Productos y precios → filtro «Precios»).' : ''))
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('presentaciones')
                            ->state(fn (Producto $record): Collection => PreciosDeBodega::producto($record, $dePrecios)->presentaciones)
                            ->hiddenLabel()
                            ->columnSpanFull()
                            ->table(array_values(array_filter([
                                TableColumn::make('Presentación'),
                                TableColumn::make('Se vende'),
                                TableColumn::make('Precio de venta'),
                                TableColumn::make('Existencia'),
                                $verCostos ? TableColumn::make('Costo') : null,
                                $verCostos ? TableColumn::make('Utilidad') : null,
                            ])))
                            ->schema(array_values(array_filter([
                                TextEntry::make('sigla')
                                    ->state(fn (Presentacion $record): string => $record->sigla())
                                    ->helperText(fn (Presentacion $record): string => $record->nombre())
                                    ->weight('bold'),
                                TextEntry::make('activo')
                                    ->state(fn (Presentacion $record): string => match (true) {
                                        ! $record->activo          => 'No',
                                        ! $record->seVendeEnBodega => 'No en la bodega',
                                        default                    => 'Sí',
                                    })
                                    ->badge()
                                    ->color(fn (string $state): string => $state === 'Sí' ? 'success' : 'gray'),
                                TextEntry::make('precio')
                                    ->state(fn (Presentacion $record): string => $record->precio > 0 ? lempiras($record->precioConIsv()) : 'Sin precio')
                                    ->helperText(fn (Presentacion $record): string => ($verCostos && $record->precio_fijo ? 'fijo · ' : '').($record->producto->gravado ? 'sin ISV '.lempiras($record->precio) : 'exento'))
                                    ->weight('bold')
                                    ->color(fn (Presentacion $record): string => $record->precio > 0 ? 'primary' : 'danger'),
                                TextEntry::make('existencia')
                                    ->state(fn (Presentacion $record): string => (string) $record->existencias->filter(fn (Existencia $existencia): bool => $todas || $existencia->bodega_id === $bodegaId)->sum('cantidad'))
                                    ->helperText($todas ? 'todas las bodegas' : 'en su bodega'),
                                $verCostos ? TextEntry::make('costo')
                                    ->state(fn (Presentacion $record): string => lempiras($record->costoConIsv(), 4))
                                    ->helperText(fn (Presentacion $record): ?string => $record->producto->gravado ? 'sin ISV '.lempiras($record->costo, 4) : null) : null,
                                $verCostos ? TextEntry::make('utilidad')
                                    ->state(fn (Presentacion $record): string => self::porcentaje(CalculadoraPrecio::margenReal($record->costo, $record->precio)))
                                    ->helperText(fn (Presentacion $record): string => $record->precio_fijo ? 'precio fijo' : 'con '.self::porcentaje($record->margenAplicado()).($record->margen !== null ? ' (de la presentación)' : '')) : null,
                            ]))),
                        TextEntry::make('precio_actualizado_at')
                            ->label('Último cambio')
                            ->dateTime('d/m/Y H:i')
                            ->placeholder('—')
                            ->helperText(fn (Producto $record): ?string => $record->actualizadoPor?->name),
                    ]),
            ]);
    }

    private static function porcentaje(float $fraccion): string
    {
        return rtrim(rtrim(number_format($fraccion * 100, 2), '0'), '.').'%';
    }
}
