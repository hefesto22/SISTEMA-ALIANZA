<?php

declare(strict_types=1);

namespace App\Filament\Resources\Compras\Schemas;

use App\Domain\Inventario\RegistrarCompra;
use App\Domain\Precios\CalculadoraPrecio;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\PrecioEnCompra;
use App\Models\Compra;
use App\Models\CompraItem;
use App\Models\Presentacion;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * La compra registrada y cómo quedó cada presentación que entró: costo de
 * la factura, su costo nuevo y su precio de venta nuevo (con ISV si es
 * gravado). Mientras está por validar, lo que trae y cuánto había de los de
 * stock infinito (todavía no entra).
 */
final class CompraInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Compra')
                    ->columns(3)
                    ->columnSpanFull()
                    ->schema([
                        TextEntry::make('numero')
                            ->label('Número')
                            ->weight('bold')
                            ->copyable(),
                        TextEntry::make('estado')
                            ->label('Estado')
                            ->badge()
                            ->state(fn (Compra $record): string => $record->estado())
                            ->color(fn (Compra $record): string => $record->colorDelEstado())
                            ->helperText(fn (Compra $record): string => match (true) {
                                $record->estaAnulada()  => trim(($record->anulador->name ?? '').' · '.$record->anulada_at?->format('d/m/Y H:i').' · '.$record->motivo_anulacion, ' ·'),
                                $record->estaValidada() => trim(($record->validador->name ?? '').' · '.$record->validada_at?->format('d/m/Y H:i'), ' ·'),
                                default                 => 'Todavía no entra a la bodega: revísela y dele «Validar compra».',
                            }),
                        TextEntry::make('fecha')
                            ->date('d/m/Y'),
                        TextEntry::make('bodega.nombre')
                            ->label('Entró a'),
                        TextEntry::make('proveedor.nombre')
                            ->label('Proveedor')
                            ->helperText(fn (Compra $record): ?string => filled($record->proveedor->rtn) ? 'RTN '.$record->proveedor->rtn : null),
                        TextEntry::make('factura_proveedor')
                            ->label('Factura del proveedor')
                            ->placeholder('—'),
                        TextEntry::make('usuario.name')
                            ->label('Registró')
                            ->placeholder('—')
                            ->helperText(fn (Compra $record): ?string => $record->created_at?->format('d/m/Y H:i')),
                        TextEntry::make('subtotal')
                            ->formatStateUsing(fn (float $state): string => lempiras($state)),
                        TextEntry::make('isv')
                            ->label('ISV')
                            ->formatStateUsing(fn (float $state): string => lempiras($state)),
                        TextEntry::make('total')
                            ->formatStateUsing(fn (float $state): string => lempiras($state))
                            ->weight('bold'),
                        TextEntry::make('total_factura')
                            ->label('Total impreso en la factura')
                            ->placeholder('No se escribió')
                            ->formatStateUsing(fn (float $state): string => lempiras($state))
                            ->color(fn (Compra $record): ?string => match ($record->cuadraConFactura()) {
                                true    => 'success',
                                false   => 'danger',
                                default => null,
                            })
                            ->helperText(fn (Compra $record): ?string => $record->textoDelCuadre()),
                        TextEntry::make('no_llego')
                            ->label('No llegó, para reclamarlo al proveedor')
                            ->state(fn (Compra $record): array => self::noLlego($record))
                            ->visible(fn (Compra $record): bool => $record->noLlego() > 0)
                            ->listWithLineBreaks()
                            ->color('danger')
                            ->helperText(fn (Compra $record): string => 'Facturado '.lempiras($record->facturado ?? $record->total).'; no llegó '.lempiras($record->noLlego()).'.')
                            ->columnSpanFull(),
                        TextEntry::make('notas')
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ]),

                Section::make('Productos por validar')
                    ->description('Con ISV si el producto es gravado. Todavía no entran: al validar la compra sube la existencia y se actualizan costos y precios.')
                    ->columnSpanFull()
                    ->visible(fn (Compra $record): bool => ! $record->estaValidada() && ! $record->estaAnulada())
                    ->schema([
                        RepeatableEntry::make('por_validar')
                            ->hiddenLabel()
                            ->state(fn (Compra $record): array => self::porValidar($record))
                            ->table([
                                TableColumn::make('Producto'),
                                TableColumn::make('Código'),
                                TableColumn::make('Entra'),
                                TableColumn::make('Costo c/u'),
                                TableColumn::make('Total'),
                                TableColumn::make('Precio de venta'),
                                TableColumn::make('Había (stock infinito)'),
                            ])
                            ->schema([
                                TextEntry::make('producto'),
                                TextEntry::make('codigo'),
                                TextEntry::make('entra'),
                                TextEntry::make('costo'),
                                TextEntry::make('total')
                                    ->weight('bold'),
                                TextEntry::make('precio'),
                                TextEntry::make('habia'),
                            ]),
                    ]),

                Section::make('Productos')
                    ->visible(fn (Compra $record): bool => $record->estaValidada())
                    ->description('Con ISV si el producto es gravado. El costo nuevo y el precio nuevo son de la presentación en que entró (cada una tiene su costo; el precio sale de él con su % de utilidad, salvo precio fijo).')
                    ->columnSpanFull()
                    ->schema([
                        RepeatableEntry::make('items')
                            ->hiddenLabel()
                            ->table([
                                TableColumn::make('Producto'),
                                TableColumn::make('Entró'),
                                TableColumn::make('Costo c/u'),
                                TableColumn::make('Total'),
                                TableColumn::make('Costo unidad'),
                                TableColumn::make('Precio de venta'),
                            ])
                            ->schema([
                                TextEntry::make('producto.descripcion')
                                    ->helperText(fn (CompraItem $record): string => $record->producto->codigo),
                                TextEntry::make('cantidad')
                                    ->formatStateUsing(fn (CompraItem $record): string => $record->cantidad.' '.$record->presentacion->sigla())
                                    ->helperText(fn (CompraItem $record): ?string => $record->presentacion->contenido > 1 ? "{$record->unidades} unidades" : null),
                                TextEntry::make('costo_ingresado')
                                    ->formatStateUsing(fn (float $state): string => lempiras($state))
                                    ->helperText(fn (CompraItem $record): string => 'por '.$record->presentacion->palabra(1)),
                                TextEntry::make('total')
                                    ->formatStateUsing(fn (float $state): string => lempiras($state))
                                    ->weight('bold'),
                                TextEntry::make('costo_nuevo')
                                    ->formatStateUsing(fn (CompraItem $record): string => lempiras(CalculadoraPrecio::conIsv($record->costo_nuevo, $record->gravado), 4))
                                    ->helperText(fn (CompraItem $record): string => $record->presentacion->sigla().($record->costo_anterior === null ? '' : ' · antes '.lempiras(CalculadoraPrecio::conIsv($record->costo_anterior, $record->gravado), 4))),
                                TextEntry::make('precio_nuevo')
                                    ->formatStateUsing(fn (CompraItem $record): string => lempiras(CalculadoraPrecio::conIsv($record->precio_nuevo, $record->gravado)))
                                    ->helperText(fn (CompraItem $record): string => $record->presentacion->sigla())
                                    ->weight('bold')
                                    ->color('primary'),
                            ]),
                    ]),
            ]);
    }

    /**
     * Lo que trae la compra por validar, para verlo: producto, cuánto entra,
     * costo de la factura, total, qué pasa con el precio de venta y, de los
     * de stock infinito, cuánto había. Los montos con ISV, aunque la factura
     * los traiga sin él.
     *
     * @return list<array<string, string>>
     */
    private static function porValidar(Compra $compra): array
    {
        [$escritas, $habia, $sinIsv] = RegistrarCompra::delBorrador($compra);
        $lineas = RegistrarCompra::lineasConIsv($escritas, $sinIsv);
        $ids = array_column($lineas, 'presentacion_id');

        foreach ($habia as $deProducto) {
            $ids = [...$ids, ...array_keys($deProducto)];
        }

        $presentaciones = Presentacion::query()->with(['producto.categoria', 'unidadMedida'])->whereKey(array_values(array_unique($ids)))->get()->keyBy('id');
        PreciosDeBodega::aplicar($presentaciones, $compra->bodega_id);
        $filas = [];

        foreach ($lineas as $linea) {
            $presentacion = $presentaciones->get($linea['presentacion_id']);

            if (! $presentacion instanceof Presentacion) {
                continue;
            }

            $habiaTexto = [];

            foreach ($habia[$linea['producto_id']] ?? [] as $presentacionId => $cantidad) {
                $de = $presentaciones->get($presentacionId);
                $habiaTexto[] = $cantidad.' '.($de instanceof Presentacion ? $de->sigla() : '');
            }

            $filas[] = [
                'producto' => $presentacion->producto->descripcion,
                'codigo'   => $presentacion->producto->codigo,
                'entra'    => RegistrarCompra::entran($linea).' '.$presentacion->sigla().($linea['llegaron'] === null ? '' : " (de {$linea['cantidad']} facturadas)"),
                'costo'    => lempiras($linea['costo']),
                'total'    => lempiras(RegistrarCompra::totalDe($linea)),
                'precio'   => self::precioDeVenta($presentacion, PrecioEnCompra::tryFrom($linea['precio_venta'] ?? '')),
                'habia'    => $habiaTexto === [] ? '—' : implode(' + ', $habiaTexto),
            ];
        }

        return $filas;
    }

    /**
     * Lo facturado que no llegó: «1 CJ24 · FAST CHICHAROS 230 GR · L. 320.00».
     *
     * @return list<string>
     */
    private static function noLlego(Compra $compra): array
    {
        [$escritas, , $sinIsv] = RegistrarCompra::delBorrador($compra);
        $lineas = array_filter(RegistrarCompra::lineasConIsv($escritas, $sinIsv), fn (array $linea): bool => RegistrarCompra::entran($linea) < $linea['cantidad']);
        $presentaciones = Presentacion::query()->with(['producto', 'unidadMedida'])->whereKey(array_column($lineas, 'presentacion_id'))->get()->keyBy('id');
        $textos = [];

        foreach ($lineas as $linea) {
            $presentacion = $presentaciones->get($linea['presentacion_id']);

            if ($presentacion instanceof Presentacion) {
                $textos[] = ($linea['cantidad'] - RegistrarCompra::entran($linea)).' '.$presentacion->sigla().' · '.$presentacion->producto->descripcion.' · '.lempiras(RegistrarCompra::facturadoDe($linea) - RegistrarCompra::totalDe($linea));
            }
        }

        return $textos;
    }

    /**
     * «Se deja en L. 438.10» o «Se ajusta con 16 %», con los de la bodega.
     */
    private static function precioDeVenta(Presentacion $presentacion, ?PrecioEnCompra $decision): string
    {
        $producto = $presentacion->producto;

        if (PrecioEnCompra::seDeja($decision, $presentacion->precio, $presentacion->precio_fijo)) {
            return 'Se deja en '.lempiras(CalculadoraPrecio::conIsv($presentacion->precio, $producto->gravado));
        }

        return 'Se ajusta con '.round(($presentacion->margen ?? $producto->margenAplicado()) * 100, 2).' %';
    }
}
