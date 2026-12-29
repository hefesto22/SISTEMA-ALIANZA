<?php

declare(strict_types=1);

namespace App\Filament\Resources\Compras\Schemas;

use App\Enums\PrecioEnCompra;
use App\Filament\Schemas\Components\LineasCompra;
use App\Filament\Support\Acceso;
use App\Models\Bodega;
use App\Models\Proveedor;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;

/**
 * Registrar una compra como viene en la factura del proveedor. Arriba el
 * proveedor y la factura; abajo los productos como lista tipo carrito
 * (LineasCompra): solo salen los de ese proveedor, se toca uno y entra en
 * su presentación más grande (CJ de 12, CJ de 8, UN…), cuántas y, como
 * viene en la factura CON ISV (si el producto es gravado), el total de la
 * línea o el costo de cada una: se escribe el que sea más fácil y el otro
 * sale solo (2026-12-29). Abajo dice cómo quedan el costo y el precio de la
 * caja y de la unidad, y ahí se escoge si el precio de venta se deja en el
 * actual o se ajusta con el %. Si el costo cambia más de 50 % pide
 * confirmarlo.
 * "Registrar compra" va en la barra del total.
 *
 * Si la factura trae los precios sin ISV se dice arriba de los productos
 * (sin_isv) y el sistema se lo suma; si algo no llegó, se escribe igual y se
 * pone cuántas llegaron (2026-12-29). El total impreso en la factura
 * (total_factura, opcional) se escribe abajo: dice si cuadra y, si no,
 * si es porque los precios vienen sin ISV.
 *
 * Compacta: los datos de la factura en un renglón en la computadora y las
 * secciones con menos relleno, para que una compra de muchos productos no
 * se haga larga.
 *
 * Si el proveedor no está, el «+» al lado lo agrega ahí mismo (nombre,
 * nombre corto, RTN y teléfono) y queda escogido; lo demás se completa en
 * Proveedores (2026-12-08). Quien tiene «Create:Proveedor»: administración
 * y el encargado de bodega.
 *
 * Los productos con stock infinito en la bodega piden cuánto había antes
 * de la compra (LineasCompra); va en «conteos» (conteos()) y RegistrarCompra
 * les quita el stock infinito.
 */
final class CompraForm
{
    public static function configure(Schema $schema): Schema
    {
        $veTodo = Acceso::veTodo();

        return $schema
            ->columns(1)
            ->components([
                Section::make('Compra')
                    ->icon(Heroicon::OutlinedTruck)
                    ->compact()
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => $veTodo ? 5 : 4])
                    ->extraAttributes(['class' => 'pv'])
                    ->schema([
                        Select::make('proveedor_id')
                            ->label('Proveedor')
                            ->options(fn (): array => self::proveedores())
                            ->searchable()
                            ->required()
                            // Los productos que se buscan abajo son de este proveedor.
                            ->live()
                            ->createOptionForm(self::proveedorNuevo())
                            ->createOptionUsing(fn (array $data): int => self::crearProveedor($data))
                            ->createOptionAction(fn (Action $action): Action => $action
                                ->tooltip('Agregar proveedor nuevo')
                                ->modalHeading('Nuevo proveedor')
                                ->modalDescription('Queda escogido en esta compra. Lo demás (código, razón social, dirección) se completa en Precios → Proveedores.')
                                ->modalSubmitActionLabel('Agregar proveedor')
                                ->modalWidth(Width::Large)
                                ->visible(fn (): bool => Acceso::puede('Create:Proveedor')))
                            ->columnSpan(['sm' => 2]),
                        Select::make('bodega_id')
                            ->label('Entra a la bodega')
                            ->options(fn (): array => Bodega::query()->activas()->orderBy('nombre')->pluck('nombre', 'id')->all())
                            ->default(fn (): ?int => Acceso::usuario()?->bodega_id)
                            ->required()
                            ->visible($veTodo),
                        TextInput::make('factura_proveedor')
                            ->label('Factura del proveedor')
                            ->placeholder('000-001-01-00012345')
                            ->maxLength(60),
                        DatePicker::make('fecha')
                            ->label('Fecha de la factura')
                            ->default(now())
                            ->maxDate(now())
                            ->required(),
                    ]),
                Section::make('Productos')
                    ->description('Busque el producto y tóquelo. Escriba el total de la línea o el costo de cada una, como viene en la factura: el otro sale solo.')
                    ->icon(Heroicon::OutlinedArchiveBox)
                    ->compact()
                    ->extraAttributes(['class' => 'pv'])
                    ->schema([
                        LineasCompra::make('lineas')
                            ->label('Productos')
                            ->hiddenLabel(),
                        // Lo que había antes de la compra de los que tienen stock infinito (lo llena LineasCompra).
                        Hidden::make('conteos')
                            ->default([]),
                        // El total impreso en la factura, para ver si cuadra (lo llena LineasCompra).
                        Hidden::make('total_factura'),
                        // Si la factura trae los precios sin ISV y lo suma hasta abajo (lo llena LineasCompra).
                        Hidden::make('sin_isv')
                            ->default(false),
                    ]),
                Section::make('Notas')
                    ->icon(Heroicon::OutlinedChatBubbleBottomCenterText)
                    ->compact()
                    ->extraAttributes(['class' => 'pv'])
                    ->schema([
                        Textarea::make('notas')
                            ->hiddenLabel()
                            ->placeholder('Ej. La caja que faltó la mandan el lunes…')
                            ->rows(2)
                            ->autosize()
                            ->maxLength(1000),
                    ]),
            ]);
    }

    /**
     * Las líneas del formulario como las recibe RegistrarCompra: con el
     * total de la línea si se escribió ese (el costo sale de él) y lo que se
     * escogió para el precio de venta (PrecioEnCompra).
     *
     * @param array<string, mixed> $data
     *
     * @return list<array{producto_id: int, presentacion_id: int, cantidad: int, costo: float, total: float|null, confirmado: bool, precio_venta: string|null, llegaron: int|null}>
     */
    public static function lineas(array $data): array
    {
        $lineas = [];

        foreach ((array) ($data['lineas'] ?? []) as $fila) {
            if (! is_array($fila) || ! is_numeric($fila['producto_id'] ?? null)) {
                continue;
            }

            $lineas[] = [
                'producto_id'     => (int) $fila['producto_id'],
                'presentacion_id' => (int) self::numero($fila['presentacion_id'] ?? 0),
                'cantidad'        => (int) self::numero($fila['cantidad'] ?? 0),
                'costo'           => self::numero($fila['costo'] ?? 0),
                'total'           => is_numeric($fila['total'] ?? null) ? (float) $fila['total'] : null,
                'confirmado'      => (bool) ($fila['confirmado'] ?? false),
                'precio_venta'    => PrecioEnCompra::tryFrom(is_string($fila['precio_venta'] ?? null) ? $fila['precio_venta'] : '')?->value,
                'llegaron'        => is_numeric($fila['llegaron'] ?? null) ? (int) $fila['llegaron'] : null,
            ];
        }

        return $lineas;
    }

    /**
     * Si la factura trae los precios sin ISV.
     *
     * @param array<string, mixed> $data
     */
    public static function sinIsv(array $data): bool
    {
        return (bool) ($data['sin_isv'] ?? false);
    }

    /**
     * El total impreso en la factura; null si no se escribió.
     *
     * @param array<string, mixed> $data
     */
    public static function totalFactura(array $data): ?float
    {
        $total = self::numero($data['total_factura'] ?? null);

        return $total > 0 ? $total : null;
    }

    /**
     * Lo que había antes de la compra de cada producto con stock infinito en
     * la bodega, como lo recibe RegistrarCompra: [producto_id =>
     * [presentacion_id => cantidad]]. Lo vacío no va (RegistrarCompra avisa
     * que falta).
     *
     * @param array<string, mixed> $data
     *
     * @return array<int, array<int, int>>
     */
    public static function conteos(array $data): array
    {
        $conteos = [];

        foreach ((array) ($data['conteos'] ?? []) as $producto => $presentaciones) {
            $productoId = (int) ltrim((string) $producto, 'p');

            if ($productoId < 1 || ! is_array($presentaciones)) {
                continue;
            }

            foreach ($presentaciones as $presentacion => $cantidad) {
                $presentacionId = (int) ltrim((string) $presentacion, 'r');

                if ($presentacionId > 0 && is_numeric($cantidad)) {
                    $conteos[$productoId][$presentacionId] = (int) $cantidad;
                }
            }
        }

        return $conteos;
    }

    /**
     * El modal «Nuevo proveedor» de la compra: lo básico; lo demás se
     * completa en Proveedores.
     *
     * @return list<Grid>
     */
    private static function proveedorNuevo(): array
    {
        return [
            Grid::make(['default' => 1, 'sm' => 2])->schema([
                TextInput::make('nombre')
                    ->label('Nombre')
                    ->required()
                    ->maxLength(255)
                    ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (is_string($value) && Proveedor::query()->whereRaw('UPPER(nombre) = ?', [mb_strtoupper(trim($value))])->exists()) {
                            $fail('Ese proveedor ya existe: búsquelo en la lista.');
                        }
                    })
                    ->columnSpanFull(),
                TextInput::make('nombre_corto')
                    ->label('Nombre corto')
                    ->placeholder('Ej. LACEIBA')
                    ->maxLength(40),
                TextInput::make('rtn')
                    ->label('RTN')
                    ->maxLength(20),
                TextInput::make('telefono')
                    ->label('Teléfono')
                    ->tel()
                    ->maxLength(60)
                    ->columnSpanFull(),
            ]),
        ];
    }

    /**
     * Crea el proveedor del modal y devuelve su id (queda escogido).
     *
     * @param array<string, mixed> $data
     */
    private static function crearProveedor(array $data): int
    {
        abort_unless(Acceso::puede('Create:Proveedor'), 403);

        $texto = function (string $campo) use ($data): ?string {
            $valor = $data[$campo] ?? null;

            return is_string($valor) && trim($valor) !== '' ? trim($valor) : null;
        };

        return Proveedor::query()->create([
            'nombre'       => (string) $texto('nombre'),
            'nombre_corto' => $texto('nombre_corto'),
            'rtn'          => $texto('rtn'),
            'telefono'     => $texto('telefono'),
            'activo'       => true,
        ])->id;
    }

    /**
     * "DISTRIBUIDORA X · RTN 08019985012345" (los activos).
     *
     * @return array<int, string>
     */
    private static function proveedores(): array
    {
        /** @var array<int, string> $opciones */
        $opciones = Proveedor::query()
            ->activos()
            ->orderBy('nombre')
            ->get()
            ->mapWithKeys(fn (Proveedor $proveedor): array => [
                $proveedor->id => $proveedor->nombre.(filled($proveedor->rtn) ? " · RTN {$proveedor->rtn}" : ''),
            ])
            ->all();

        return $opciones;
    }

    private static function numero(mixed $valor): float
    {
        return is_numeric($valor) ? (float) $valor : 0.0;
    }
}
