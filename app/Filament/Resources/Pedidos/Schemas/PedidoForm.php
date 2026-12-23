<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Schemas;

use App\Domain\Creditos\CuentaDelCliente;
use App\Domain\Facturacion\GuardarDatosParaFacturar;
use App\Domain\Facturacion\Receptor;
use App\Domain\Pedidos\BonificacionExtra;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\VentaEnBodega;
use App\Domain\Precios\CalculadoraPrecio;
use App\Domain\Precios\PreciosDeBodega;
use App\Domain\Promociones\LineaPromocion;
use App\Domain\Promociones\MotorPromociones;
use App\Domain\Promociones\ResultadoPromociones;
use App\Domain\Promociones\UsoDePromociones;
use App\Enums\Rol;
use App\Filament\Resources\Clientes\Schemas\ClienteForm;
use App\Filament\Resources\Pedidos\Pages\CreateBonificacionExtra;
use App\Filament\Resources\Pedidos\Pages\EditPedido;
use App\Filament\Schemas\Components\LineasPedido;
use App\Filament\Schemas\Components\RTNField;
use App\Filament\Support\Acceso;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Busqueda;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * Preventa: el vendedor escoge el cliente y agrega productos, cada uno en
 * sus presentaciones (UN, CJ12, FB6…).
 * Los precios que ve son los de hoy; bodega los confirma al despachar.
 *
 * Pensada para el teléfono y para pedidos largos: los productos van en una
 * lista tipo carrito (App\Filament\Schemas\Components\LineasPedido) con el
 * buscador arriba y, abajo, el total con el botón Guardar siempre a la vista.
 *
 * Promociones de la bodega: van dentro de la lista de productos (se agregan
 * de un toque, y al tocar un producto que está en promoción se le pregunta
 * al vendedor si la agrega) y el total estimado ya trae el descuento. El
 * regalo de las gratis no se escribe: se avisa y se agrega solo al guardar
 * (bonificación). Si no hay promociones, el formulario queda como siempre.
 *
 * Venta a crédito: se marca debajo del cliente (30 días de plazo; sin
 * marcar, al contado). Al cliente que debe una venta a crédito, o tiene otro
 * pedido a crédito sin facturar, solo se le vende al contado: se avisa al
 * escogerlo y, si se marca a crédito, no se guarda (CuentaDelCliente::impedimento).
 *
 * Datos para facturar: al escoger un cliente que no tiene RTN, ni DNI con
 * el nombre del cliente, sale "Registre los datos para facturar": el RTN
 * arriba, solo; debajo "Si no tiene RTN:" con el DNI y el nombre del
 * cliente (el del negocio ya está; al escribir el RTN se esconden). Se guardan
 * en el cliente y no se vuelven a pedir (GuardarDatosParaFacturar). Con
 * ellos la factura sale como debe (Receptor): con RTN al negocio; sin RTN,
 * a consumidor final hasta L 10,000 y arriba a nombre del cliente con su DNI.
 * Si el cliente no da ninguno, el pedido se guarda igual: la factura sale a
 * consumidor final y se entrega al negocio (de más de L 10,000, bodega no lo
 * valida sin ellos).
 *
 * Venta en bodega (mayoreo): el usuario de bodega puede quedar como
 * vendedor (él le vende al cliente que llega a la bodega). Entonces sale
 * "Venta en bodega": un descuento a todo el pedido hasta su tope (Usuarios)
 * y si el cliente se lo lleva o va en camión. Al guardar queda validada
 * (VentaEnBodega).
 *
 * Descuento al mayorista: el vendedor de ruta que tiene descuento en
 * Usuarios, con un cliente mayorista, ve "Descuento al mayorista" con el
 * mismo campo (hasta su tope). El pedido sigue siendo de preventa.
 */
class PedidoForm
{
    public static function configure(Schema $schema): Schema
    {
        $veTodo = Acceso::veTodo();
        $esVendedor = Acceso::esVendedor();

        return $schema
            ->components([
                Section::make('Cliente')
                    ->icon(Heroicon::OutlinedUser)
                    ->columns(['default' => 1, 'md' => 2])
                    ->columnSpanFull()
                    ->extraAttributes(['class' => 'pv'])
                    ->schema([
                        Select::make('cliente_id')
                            ->label('Cliente')
                            ->relationship(
                                'cliente',
                                'nombre',
                                fn (Builder $query, Get $get, ?Model $record): Builder => self::clientesVisibles(
                                    $query,
                                    fueraDeRuta: (bool) $get('fuera_de_ruta'),
                                    actual: $record instanceof Pedido ? $record->cliente_id : null,
                                ),
                            )
                            // La lista va en renglones (nombre; código, municipio y dueño; la referencia
                            // de dónde queda): con HTML, todo lo del cliente va escapado.
                            ->allowHtml()
                            ->getOptionLabelFromRecordUsing(fn (Cliente $record): string => e($record->etiqueta()))
                            ->searchable(['nombre', 'codigo', 'rtn', 'identidad', 'propietario'])
                            // Sin importar tildes ("belen" encuentra "BELÉN") y sin esperar un segundo.
                            ->getSearchResultsUsing(fn (string $search, Get $get, ?Model $record): array => self::buscarClientes(
                                $search,
                                fueraDeRuta: (bool) $get('fuera_de_ruta'),
                                actual: $record instanceof Pedido ? $record->cliente_id : null,
                            ))
                            ->searchDebounce(300)
                            ->searchingMessage('Buscando…')
                            ->noSearchResultsMessage('Ningún cliente con ese nombre, código, RTN o DNI.')
                            ->searchPrompt('Escriba nombre, código, RTN o DNI')
                            ->placeholder('Buscar cliente…')
                            ->default(fn (): ?int => self::clienteDeLaUrl())
                            ->required()
                            ->createOptionForm(ClienteForm::components())
                            ->createOptionModalHeading('Nuevo cliente')
                            ->createOptionAction(fn (Action $action): Action => $action
                                ->modalSubmitActionLabel('Guardar cliente')
                                ->extraModalWindowAttributes(['class' => 'modal-telefono'])
                                ->fillForm(fn (Select $component): ?array => self::clienteNuevoDesde($component)))
                            ->createOptionUsing(fn (array $data): int => (int) Cliente::query()->create(ClienteForm::completar($data))->getKey())
                            // Al que debe una venta a crédito (o tiene otro pedido a crédito sin facturar) solo al contado.
                            ->live()
                            ->afterStateUpdated(fn (mixed $state, Set $set) => $set('facturacion', self::datosDelCliente($state)))
                            ->helperText(fn (mixed $state, ?Model $record, Get $get): ?HtmlString => self::avisoDeCredito($state, $record, (bool) $get('a_credito')))
                            ->rules([
                                fn (?Model $record, Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record, $get): void {
                                    $impedimento = is_numeric($value)
                                        ? CuentaDelCliente::impedimento((int) $value, $record instanceof Pedido ? $record->id : null, aCredito: (bool) $get('a_credito'))
                                        : null;

                                    if ($impedimento !== null) {
                                        $fail($impedimento);
                                    }
                                },
                            ])
                            ->columnSpanFull(),
                        // Al cliente que no tiene RTN ni DNI con su nombre se le piden una vez (Receptor).
                        // Compacto para el teléfono: el RTN arriba, solo; debajo, "Si no tiene
                        // RTN:" con el DNI y el nombre, que se esconden al escribir el RTN. Si no
                        // da ninguno, se deja en blanco: consumidor final, entregar al negocio.
                        Group::make([
                            Text::make(fn (Get $get): string => self::sinDatosParaFacturar($get('../cliente_id')))
                                ->color('warning')
                                ->weight(FontWeight::SemiBold)
                                ->columnSpanFull(),
                            RTNField::make('rtn')
                                ->hiddenLabel()
                                ->placeholder('RTN (14 dígitos)')
                                ->helperText(null)
                                ->live(debounce: 500)
                                ->validationMessages([
                                    'size'  => 'El RTN lleva 14 dígitos.',
                                    'regex' => 'El RTN lleva 14 dígitos, sin guiones.',
                                ])
                                ->columnSpanFull(),
                            Text::make('Si no tiene RTN:')
                                ->color('gray')
                                ->size(TextSize::Small)
                                ->visible(fn (Get $get): bool => blank($get('rtn')))
                                ->columnSpanFull(),
                            ClienteForm::identidad()
                                ->hiddenLabel()
                                ->placeholder('DNI (13 dígitos)')
                                ->visible(fn (Get $get): bool => blank($get('rtn')))
                                ->validationMessages(['regex' => 'El DNI lleva 13 dígitos, sin guiones.']),
                            TextInput::make('propietario')
                                ->hiddenLabel()
                                ->placeholder('Nombre del cliente')
                                ->maxLength(120)
                                ->autocomplete(false)
                                ->required(fn (Get $get): bool => filled($get('identidad')))
                                ->markAsRequired(false)
                                ->visible(fn (Get $get): bool => blank($get('rtn')))
                                ->validationMessages(['required' => 'Con el DNI va el nombre del cliente.']),
                            Text::make(fn (Get $get): string => self::siNoLosDa($get('../cliente_id')))
                                ->color('gray')
                                ->size(TextSize::Small)
                                ->visible(fn (Get $get): bool => blank($get('rtn')))
                                ->columnSpanFull(),
                        ])
                            ->statePath('facturacion')
                            ->columns(['default' => 2])
                            ->columnSpanFull()
                            ->extraAttributes(['class' => 'pv-facturar'])
                            ->visible(fn (Get $get): bool => self::sinDatosParaFacturar($get('cliente_id')) !== ''),
                        Toggle::make('fuera_de_ruta')
                            ->label('El cliente no es de mi ruta')
                            ->helperText('Queda marcado como fuera de ruta, con el motivo.')
                            ->live()
                            ->afterStateUpdated(function (mixed $state, Set $set): void {
                                if (! $state) {
                                    $set('cliente_id', null);
                                    $set('motivo_fuera_ruta', null);
                                }
                            })
                            ->visible($esVendedor)
                            ->columnSpanFull(),
                        TextInput::make('motivo_fuera_ruta')
                            ->label('Motivo')
                            ->placeholder('Ej. Cubriendo la ruta de HO04 / El cliente llamó para pedir')
                            ->required()
                            ->maxLength(255)
                            ->visible(fn (Get $get): bool => $esVendedor && (bool) $get('fuera_de_ruta'))
                            ->columnSpanFull(),
                        // Quién ve qué: el vendedor no escoge vendedor ni bodega (son los
                        // suyos); el encargado escoge el vendedor y la bodega es la suya;
                        // administración escoge los dos (al escoger el vendedor se pone
                        // su bodega, y se puede cambiar).
                        Select::make('vendedor_id')
                            ->label('Vendedor')
                            ->relationship(
                                'vendedor',
                                'name',
                                // Bonificación extra: solo el vendedor de bonificaciones (Usuarios).
                                fn (Builder $query, mixed $livewire): Builder => self::esBonificacionExtra($livewire) ? BonificacionExtra::vendedores($query) : self::vendedoresQuePuedeEscoger($query),
                            )
                            ->default(fn (mixed $livewire): ?int => self::esBonificacionExtra($livewire) ? BonificacionExtra::vendedor()?->id : null)
                            ->getOptionLabelFromRecordUsing(fn (User $record): string => collect([$record->codigo, $record->name, $record->vendeEnBodega() ? 'venta en bodega' : null])->filter()->implode(' · '))
                            ->searchable(['name', 'codigo'])
                            ->preload()
                            ->required()
                            ->live()
                            ->afterStateUpdated(function (mixed $state, Set $set) use ($veTodo): void {
                                // Otro vendedor: el descuento se vuelve a escribir (cada quien tiene su tope).
                                $set('descuento_mayoreo_porcentaje', 0);

                                if (! $veTodo || ! is_numeric($state)) {
                                    return;
                                }

                                $bodega = User::query()->whereKey((int) $state)->value('bodega_id');

                                if ($bodega !== null) {
                                    $set('bodega_id', $bodega);
                                }
                            })
                            ->helperText(fn (mixed $livewire): ?string => match (true) {
                                self::esBonificacionExtra($livewire) => 'Bonificación extra: va a nombre del vendedor de bonificaciones (se marca en Usuarios).',
                                $veTodo                              => null,
                                default                              => 'Escoja al vendedor de la preventa. Para vender usted en la bodega (sin comisión para nadie), escójase a sí mismo.',
                            })
                            ->visible(! $esVendedor),
                        Select::make('bodega_id')
                            ->label('Bodega que despacha')
                            ->relationship('bodega', 'nombre', fn (Builder $query): Builder => $query->where('activa', true))
                            ->preload()
                            ->required()
                            ->default(fn (): ?int => Acceso::usuario()?->bodega_id)
                            ->visible($veTodo),
                        DatePicker::make('fecha')
                            ->label('Fecha')
                            ->default(now())
                            ->maxDate(now())
                            ->required()
                            ->helperText($esVendedor ? null : '¿Se le olvidó a un vendedor? Con la fecha de ayer entra al manifiesto de ayer.')
                            // En el celular, en un solo renglón (filament/pedidos/estilos-movil).
                            ->extraFieldWrapperAttributes(['class' => 'pf-fila']),
                        Toggle::make('a_credito')
                            ->label('Venta a crédito')
                            ->helperText(CuentaDelCliente::PLAZO.' días para pagar. Mientras deba, solo se le vende al contado.')
                            ->default(false)
                            ->live()
                            ->visible(fn (mixed $livewire): bool => ! self::esBonificacionExtra($livewire))
                            ->columnSpanFull(),
                    ]),

                Section::make(fn (Get $get): string => self::vendedorEnBodega($get) instanceof User ? 'Venta en bodega' : 'Descuento al mayorista')
                    ->description(fn (Get $get): string => (self::vendedorEnBodega($get) instanceof User
                        ? 'El cliente está en la bodega. Al guardar, la venta queda validada (sale de la bodega) y lista para imprimir.'
                        : 'El cliente es mayorista.')
                        // Al mayorista el 3 % va solo, venda quien venda (2026-12-23).
                        .(VentaEnBodega::esMayorista($get('cliente_id'))
                            ? ' Cliente mayorista: se le descuenta '.self::porcentajeTexto(VentaEnBodega::descuentoMayorista()).' automático a todos los productos, gravados o exentos, también a los de promoción.'
                            : ''))
                    ->icon(fn (Get $get): Heroicon => self::vendedorEnBodega($get) instanceof User ? Heroicon::OutlinedBuildingStorefront : Heroicon::OutlinedReceiptPercent)
                    ->columns(['default' => 1, 'md' => 2])
                    ->columnSpanFull()
                    ->extraAttributes(['class' => 'pv'])
                    ->visible(fn (Get $get, mixed $livewire): bool => ! self::esBonificacionExtra($livewire) && (self::vendedorEnBodega($get) instanceof User || self::topeDe($get) > 0 || VentaEnBodega::esMayorista($get('cliente_id'))))
                    ->schema([
                        TextInput::make('descuento_mayoreo_porcentaje')
                            ->label('Descuento a todo el pedido')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(fn (Get $get): float => self::topeDe($get))
                            ->step(0.5)
                            ->suffix('%')
                            ->default(0)
                            ->disabled(fn (Get $get): bool => self::topeDe($get) <= 0)
                            // Al mayorista no se escribe: va el tope, solo.
                            ->visible(fn (Get $get): bool => ! VentaEnBodega::esMayorista($get('cliente_id')))
                            ->helperText(fn (Get $get): string => self::topeDe($get) <= 0
                                ? 'Este usuario no tiene descuento autorizado (se pone en Usuarios).'
                                : 'Hasta '.self::porcentajeTexto(self::topeDe($get)).'. Va a '.self::aQueProductos($get).' que no traen promoción, sin bajar del costo.'),
                        // Solo la venta en bodega escoge si se lo lleva; la preventa va en camión.
                        ToggleButtons::make('se_lo_lleva')
                            ->label('Entrega')
                            ->boolean('Se lo lleva', 'Va en camión')
                            ->icons([1 => Heroicon::OutlinedShoppingBag, 0 => Heroicon::OutlinedTruck])
                            ->colors([1 => 'primary', 0 => 'gray'])
                            ->default(true)
                            ->required()
                            ->inline()
                            ->helperText('Se lo lleva: no pasa por Cargar camión. Va en camión: queda en Impreso para cargarlo.')
                            ->visible(fn (Get $get): bool => self::vendedorEnBodega($get) instanceof User),
                    ]),

                Section::make('Productos')
                    ->description(fn (mixed $livewire): string => self::esBonificacionExtra($livewire)
                        ? 'Bonificación extra: todo sale en L 0.00 (100 % de descuento); bodega lo confirma al despachar.'
                        : 'Precios de hoy con ISV; bodega los confirma al despachar.')
                    ->icon(Heroicon::OutlinedShoppingCart)
                    ->columnSpanFull()
                    ->extraAttributes(['class' => 'pv'])
                    ->schema([
                        LineasPedido::make('items')
                            ->label('Productos')
                            ->hiddenLabel(),
                    ]),

                Section::make('Notas para bodega')
                    ->icon(Heroicon::OutlinedChatBubbleBottomCenterText)
                    ->columnSpanFull()
                    ->compact()
                    ->extraAttributes(['class' => 'pv'])
                    ->schema([
                        Textarea::make('notas')
                            ->hiddenLabel()
                            ->placeholder('Ej. Entregar por la mañana, cobrar en efectivo…')
                            ->rows(2)
                            ->autosize(),
                    ]),
            ]);
    }

    /**
     * Total del pedido con los precios de hoy y las promociones de la bodega
     * que ya aplican: lo mismo que verá bodega (misma cuenta que
     * RecalcularPedido). Lo pide la lista de productos cada que se deja de
     * tocar. "descuentos" es lo que la promoción le quita a cada producto,
     * con ISV, para mostrarlo en su fila. Las promociones con tope cuentan
     * lo que les queda sin $sinPedido (el que se está editando).
     *
     * Venta en bodega: con $porcentaje (ya revisado contra el tope) cada
     * producto sin promoción lleva el descuento, sin bajar del costo;
     * "rebaja" es lo que suma (sin ISV), aparte de las promociones.
     *
     * Para que la hoja de promociones diga cuánto queda al momento:
     * "regalos" es lo que este pedido lleva de cada promoción y "quedan" lo
     * que le queda a cada una con tope sin contar este pedido (con los
     * pedidos que otros guardaron mientras tanto).
     *
     * Bonificación extra ($bonificacion): todo va regalado, el total es 0 y
     * no hay promociones.
     *
     * @param list<array{id: int|null, producto_id: int, presentacion_id: int, cantidad: int}> $lineas
     *
     * @return array{total: float, ahorro: float, rebaja: float, promociones: string, descuentos: array<int, float>, regalos: array<int, int>, quedan: array<int, int>}
     */
    public static function resumenDe(array $lineas, ?int $bodegaId = null, ?int $sinPedido = null, float $porcentaje = 0.0, ?int $soloProveedor = null, bool $bonificacion = false): array
    {
        [$conProducto, $promociones, $quedan] = self::calcular($lineas, $bodegaId, $sinPedido);
        $tasaIsv = CalculadoraPrecio::tasaIsv();
        $regalos = [];

        foreach ($promociones->regalos as $regalo) {
            $regalos[$regalo->promocion->id] = ($regalos[$regalo->promocion->id] ?? 0) + $regalo->cantidad;
        }
        $total = 0.0;
        $ahorro = 0.0;
        $rebaja = 0.0;
        $descuentos = [];

        // Bruto − descuento = neto, ISV sobre el neto.
        foreach ($conProducto as $clave => $linea) {
            $gravado = $linea['producto']->gravado;
            $bruto = round($linea['presentacion']->precio * $linea['cantidad'], 2);

            if ($bonificacion) {
                $id = $linea['producto']->id;
                $descuentos[$id] = round(($descuentos[$id] ?? 0.0) + $bruto + ($gravado ? round($bruto * $tasaIsv, 2) : 0.0), 2);

                continue;
            }

            $aplicado = $promociones->descuentoDe($clave);
            $descuento = round(min($bruto, $aplicado->monto ?? 0.0), 2);

            // Sin promoción: el descuento del pedido (como RecalcularPedido; si es de un proveedor, a sus productos).
            if ($porcentaje > 0 && $descuento <= 0 && ($soloProveedor === null || $linea['producto']->proveedor_id === $soloProveedor)) {
                $mayoreo = RecalcularPedido::descuentoHastaElCosto($bruto, $linea['presentacion']->costo * $linea['cantidad'], $porcentaje);
                $rebaja += $mayoreo;
                $neto = round($bruto - $mayoreo, 2);
                $total += $neto + ($gravado ? round($neto * $tasaIsv, 2) : 0.0);

                continue;
            }

            $neto = round($bruto - $descuento, 2);

            $ahorro += $descuento;
            $total += $neto + ($gravado ? round($neto * $tasaIsv, 2) : 0.0);

            if ($descuento > 0) {
                $id = $linea['producto']->id;
                $conIsv = ($gravado ? round($bruto * $tasaIsv, 2) - round($neto * $tasaIsv, 2) : 0.0) + $descuento;
                $descuentos[$id] = round(($descuentos[$id] ?? 0.0) + $conIsv, 2);
            }
        }

        return [
            'total'       => round($total, 2),
            'ahorro'      => round($ahorro, 2),
            'rebaja'      => round($rebaja, 2),
            'promociones' => ! $bonificacion && Promocion::query()->vigentes()->paraBodega($bodegaId)->exists() ? self::promocionesAplicadas($promociones) : '',
            'descuentos'  => $descuentos,
            'regalos'     => $bonificacion ? [] : $regalos,
            'quedan'      => $quedan,
        ];
    }

    /**
     * Si el formulario es de una «Bonificación extra»: la página nueva, o al
     * editar un pedido que ya lo es.
     */
    public static function esBonificacionExtra(mixed $livewire): bool
    {
        if ($livewire instanceof CreateBonificacionExtra) {
            return true;
        }

        $pedido = $livewire instanceof EditPedido ? $livewire->getRecord() : null;

        return $pedido instanceof Pedido && $pedido->bonificacion_extra;
    }

    /**
     * El % de descuento que vale con lo escogido en el formulario (vendedor,
     * cliente y %): sin pasar del tope que tiene el vendedor con ese cliente
     * (VentaEnBodega::topeDeDescuento). El vendedor de ruta no escoge
     * vendedor: es él. Para el total de la preventa.
     */
    public static function porcentajeDe(mixed $vendedorId, mixed $porcentaje, mixed $clienteId = null): float
    {
        if (! is_numeric($vendedorId) && Acceso::esVendedor()) {
            $vendedorId = Acceso::usuario()?->id;
        }

        $datos = VentaEnBodega::datos(['vendedor_id' => $vendedorId, 'cliente_id' => $clienteId, 'descuento_mayoreo_porcentaje' => $porcentaje]);

        return is_float($datos['descuento_mayoreo_porcentaje']) ? $datos['descuento_mayoreo_porcentaje'] : 0.0;
    }

    /**
     * El vendedor escogido, si vende en bodega (mayoreo); null si no.
     */
    private static function vendedorEnBodega(Get $get): ?User
    {
        $id = $get('vendedor_id');
        $vendedor = is_numeric($id) ? User::query()->find((int) $id) : null;

        return $vendedor instanceof User && $vendedor->vendeEnBodega() ? $vendedor : null;
    }

    /**
     * El proveedor al que se limita el descuento del vendedor del pedido
     * (Usuarios); null: a todos los productos. El vendedor de ruta es él.
     */
    public static function proveedorDelDescuentoDe(mixed $vendedorId): ?int
    {
        $vendedor = is_numeric($vendedorId) ? User::query()->find((int) $vendedorId) : (Acceso::esVendedor() ? Acceso::usuario() : null);

        return $vendedor?->descuento_proveedor_id;
    }

    /**
     * Hasta cuánto descuento puede dar el vendedor del pedido al cliente
     * escogido (VentaEnBodega::topeDeDescuento): el de bodega, su tope; el de
     * ruta, su tope si el cliente es mayorista; si no, 0.
     */
    private static function topeDe(Get $get): float
    {
        $id = $get('vendedor_id');
        $vendedor = is_numeric($id) ? User::query()->find((int) $id) : (Acceso::esVendedor() ? Acceso::usuario() : null);

        return VentaEnBodega::topeDeDescuento($vendedor, $get('cliente_id'));
    }

    /**
     * "todos los productos" o "los productos de EDT HONDURAS".
     */
    private static function aQueProductos(Get $get): string
    {
        $proveedor = self::proveedorDelDescuentoDe($get('vendedor_id'));
        $nombre = $proveedor === null ? null : Proveedor::query()->whereKey($proveedor)->value('nombre');

        return is_string($nombre) ? 'los productos de '.$nombre : 'todos los productos';
    }

    /**
     * "5 %", "7.5 %".
     */
    public static function porcentajeTexto(float $porcentaje): string
    {
        return rtrim(rtrim(number_format($porcentaje, 2), '0'), '.').' %';
    }

    /**
     * Cliente nuevo desde el pedido: administración ya trae puesta la bodega
     * que escogió en el pedido. A los demás no se les llena nada (la bodega es
     * la suya y quedan los valores por defecto, como su municipio si tiene uno).
     *
     * @return array<string, mixed>|null
     */
    private static function clienteNuevoDesde(Select $cliente): ?array
    {
        if (! Acceso::veTodo()) {
            return null;
        }

        $bodega = $cliente->makeGetUtility()('bodega_id');

        return ['bodega_id' => is_numeric($bodega) ? (int) $bodega : null];
    }

    /**
     * Los clientes que puede escoger (clientesVisibles) que tienen cada
     * palabra buscada en el nombre del negocio, el del cliente, el código,
     * el RTN o el DNI, sin importar tildes. Los primeros 25, cada uno en
     * dos renglones (opcionCliente).
     *
     * @return array<int, string>
     */
    private static function buscarClientes(string $search, bool $fueraDeRuta, ?int $actual): array
    {
        $query = self::clientesVisibles(Cliente::query(), fueraDeRuta: $fueraDeRuta, actual: $actual);

        return Busqueda::en($query, ['clientes.nombre', 'clientes.propietario', 'clientes.codigo', 'clientes.rtn', 'clientes.identidad'], $search)
            ->orderBy('nombre')
            ->limit(25)
            ->with('municipio:id,nombre')
            ->get(['clientes.id', 'clientes.codigo', 'clientes.nombre', 'clientes.propietario', 'clientes.rtn', 'clientes.identidad', 'clientes.municipio_id', 'clientes.direccion'])
            ->mapWithKeys(fn (Cliente $cliente): array => [$cliente->id => self::opcionCliente($cliente)])
            ->all();
    }

    /**
     * Un cliente en la lista del buscador: el nombre del negocio arriba y,
     * abajo y más chico, el código, el municipio y el nombre del cliente (y
     * si le faltan el RTN o el DNI) y, si la tiene, la referencia de dónde
     * queda (2026-12-19, pedido del cliente: "que aparezca la referencia,
     * porque quieren saber de dónde es"). Todo escapado: va como HTML.
     */
    public static function opcionCliente(Cliente $cliente): string
    {
        $detalle = collect([$cliente->codigo, $cliente->municipio?->nombre, $cliente->propietario])
            ->filter(fn (?string $parte): bool => filled($parte))
            ->map(fn (?string $parte): string => e((string) $parte))
            ->implode(' · ');

        if (! Receptor::tieneDatos($cliente)) {
            $detalle .= ' · <span style="color: var(--warning-600)">sin RTN ni DNI</span>';
        }

        $referencia = filled($cliente->direccion)
            ? '<span style="display: block; font-size: 0.75rem; line-height: 1.35; color: var(--gray-500)">Referencia: '.e((string) $cliente->direccion).'</span>'
            : '';

        return '<span style="display: block; font-weight: 600; line-height: 1.3">'.e($cliente->nombre).'</span>'
            .'<span style="display: block; margin-top: 0.1rem; font-size: 0.75rem; line-height: 1.35; color: var(--gray-500)">'.$detalle.'</span>'
            .$referencia;
    }

    /**
     * El aviso de Datos para facturar, en un renglón: "Registre los datos
     * para facturar" (o solo el nombre, si ya tiene el DNI); vacío si el
     * cliente ya los tiene (o no hay cliente).
     */
    private static function sinDatosParaFacturar(mixed $cliente): string
    {
        $cliente = is_numeric($cliente) ? Cliente::query()->find((int) $cliente) : null;

        if ($cliente === null || Receptor::tieneDatos($cliente)) {
            return '';
        }

        return filled($cliente->identidad)
            ? 'Registre el nombre del cliente'
            : 'Registre los datos para facturar';
    }

    /**
     * Debajo de Datos para facturar: qué pasa si el cliente no da ninguno
     * (el monto sin partirse en dos renglones).
     */
    private static function siNoLosDa(mixed $cliente): string
    {
        $cliente = is_numeric($cliente) ? Cliente::query()->find((int) $cliente) : null;

        if ($cliente === null) {
            return '';
        }

        return 'Si no da ninguno, sale a consumidor final y se entrega a '.$cliente->nombre.'. '
            .'Si pasa de '.str_replace(' ', "\u{00A0}", lempiras(Receptor::CONSUMIDOR_FINAL_HASTA, 0)).', sí son obligatorios.';
    }

    /**
     * Lo que el cliente ya tiene, para llenar Datos para facturar al escogerlo.
     *
     * @return array{rtn: string|null, identidad: string|null, propietario: string|null}
     */
    private static function datosDelCliente(mixed $cliente): array
    {
        $cliente = is_numeric($cliente) ? Cliente::query()->find((int) $cliente) : null;

        return [
            'rtn'         => $cliente?->rtn,
            'identidad'   => $cliente?->identidad,
            'propietario' => $cliente?->propietario,
        ];
    }

    /**
     * Guarda en el cliente los datos para facturar que se le pidieron en el
     * pedido (si le faltaban y dio alguno) y los quita de lo que se guarda del
     * pedido. Lanza ReglaNegocioException si vienen mal.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function guardarDatosParaFacturar(array $data): array
    {
        $datos = $data['facturacion'] ?? null;
        unset($data['facturacion']);

        $cliente = is_numeric($data['cliente_id'] ?? null) ? Cliente::query()->find((int) $data['cliente_id']) : null;

        if ($cliente === null || Receptor::tieneDatos($cliente)) {
            return $data;
        }

        /** @var array{rtn?: mixed, identidad?: mixed, propietario?: mixed} $datos */
        $datos = is_array($datos) ? $datos : [];

        // No dio ninguno: la factura sale a consumidor final (Receptor).
        if (blank($datos['rtn'] ?? null) && blank($datos['identidad'] ?? null) && blank($datos['propietario'] ?? null)) {
            return $data;
        }

        app(GuardarDatosParaFacturar::class)->ejecutar($cliente, $datos);

        return $data;
    }

    /**
     * Debajo del cliente, por qué no se le puede dar a crédito (debe una
     * venta a crédito o tiene otro pedido a crédito sin facturar): en
     * naranja si va al contado (se le vende), en rojo si está marcado a
     * crédito (así no se guarda).
     */
    private static function avisoDeCredito(mixed $cliente, ?Model $pedido, bool $aCredito): ?HtmlString
    {
        $impedimento = is_numeric($cliente) ? CuentaDelCliente::impedimento((int) $cliente, $pedido instanceof Pedido ? $pedido->id : null) : null;

        if ($impedimento === null) {
            return null;
        }

        $color = $aCredito ? 'var(--danger-600)' : 'var(--warning-600)';

        return new HtmlString('<span style="color: '.$color.'; font-weight: 600">'.e(($aCredito ? '' : 'Solo al contado. ').$impedimento).'</span>');
    }

    /**
     * El vendedor que le vende a un cliente que no es de sus rutas: el pedido
     * queda marcado con el motivo. Se calcula aquí con el cliente escogido,
     * sin confiar en lo que mandó el formulario.
     *
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    public static function marcarFueraDeRuta(array $data, User $vendedor): array
    {
        $fuera = filled($data['cliente_id'] ?? null)
            && ! Cliente::query()->visiblePara($vendedor)->whereKey($data['cliente_id'])->exists();

        $motivo = trim(is_string($data['motivo_fuera_ruta'] ?? null) ? $data['motivo_fuera_ruta'] : '');

        $data['fuera_de_ruta'] = $fuera;
        $data['motivo_fuera_ruta'] = $fuera ? ($motivo !== '' ? $motivo : 'Sin motivo') : null;

        return $data;
    }

    /**
     * Vendedores para el pedido: los de ruta y los usuarios de bodega (venta
     * en bodega). Administración escoge cualquiera; el encargado, solo los
     * de su bodega (si no, el pedido se le iría a otra).
     *
     * @param Builder<Model> $query
     *
     * @return Builder<Model>
     */
    private static function vendedoresQuePuedeEscoger(Builder $query): Builder
    {
        $usuario = Acceso::usuario();
        $query->whereHas('roles', fn (Builder $q): Builder => $q->whereIn('name', [Rol::Vendedor->value, Rol::Bodega->value]));

        if ($usuario === null) {
            return $query->whereRaw('1 = 0');
        }

        if (! $usuario->veTodasLasBodegas()) {
            $query->where('bodega_id', $usuario->bodega_id);
        }

        return $query;
    }

    /**
     * "Tomar pedido" desde Clientes (?cliente=5): la preventa empieza con ese
     * cliente escogido, si es de los que le tocan (activo y, al vendedor, de
     * sus rutas). Si no, se escoge como siempre.
     */
    private static function clienteDeLaUrl(): ?int
    {
        $usuario = Acceso::usuario();
        $id = request()->integer('cliente');

        if ($usuario === null || $id <= 0) {
            return null;
        }

        return Cliente::filtrarVisibles(Cliente::query()->where('activo', true), $usuario)->whereKey($id)->exists() ? $id : null;
    }

    /**
     * Clientes activos que le tocan a quien levanta el pedido: al vendedor,
     * los de los municipios de sus rutas (o todos si marcó fuera de ruta).
     * Al editar, el cliente que ya tiene el pedido siempre se puede dejar.
     *
     * @template TModel of Model
     *
     * @param Builder<TModel> $query
     *
     * @return Builder<TModel>
     */
    private static function clientesVisibles(Builder $query, bool $fueraDeRuta = false, ?int $actual = null): Builder
    {
        $usuario = Acceso::usuario();
        $query->with('municipio');

        if ($usuario === null || ($fueraDeRuta && $usuario->esVendedor())) {
            return $query->where('activo', true);
        }

        return $query->where(function (Builder $q) use ($usuario, $actual): void {
            $q->where(fn (Builder $visibles): Builder => Cliente::filtrarVisibles($visibles->where('activo', true), $usuario));

            if ($actual !== null) {
                $q->orWhere($q->qualifyColumn('id'), $actual);
            }
        });
    }

    /**
     * Las líneas con su producto, y lo que dejan las promociones vigentes en la bodega.
     *
     * @param list<array{id: int|null, producto_id: int, presentacion_id: int, cantidad: int}> $lineas
     *
     * @return array{0: array<int, array{producto: Producto, presentacion: Presentacion, cantidad: int}>, 1: ResultadoPromociones, 2: array<int, int>} [líneas, promociones, lo que le queda a cada una con tope]
     */
    private static function calcular(array $lineas, ?int $bodegaId, ?int $sinPedido = null): array
    {
        if ($lineas === []) {
            return [[], new ResultadoPromociones, []];
        }

        $presentaciones = Presentacion::query()->with('producto')->whereKey(array_column($lineas, 'presentacion_id'))->get()->keyBy('id');
        // Con los precios de la bodega (o los de base si no tiene los suyos).
        PreciosDeBodega::aplicar($presentaciones, $bodegaId);
        $conProducto = [];
        $paraMotor = [];

        foreach ($lineas as $clave => $linea) {
            $presentacion = $presentaciones->get($linea['presentacion_id']);

            if (! $presentacion instanceof Presentacion || $presentacion->producto_id !== $linea['producto_id']) {
                continue;
            }

            $producto = $presentacion->producto;

            $conProducto[$clave] = ['producto' => $producto, 'presentacion' => $presentacion, 'cantidad' => $linea['cantidad']];
            $paraMotor[] = new LineaPromocion($clave, $producto->id, $presentacion->id, $presentacion->contenido, $linea['cantidad'], $presentacion->precio);
        }

        $vigentes = Promocion::query()->vigentes()->paraBodega($bodegaId)->with([...Promocion::PARA_CALCULAR, 'condiciones.producto'])->orderBy('id')->get();
        $disponibles = UsoDePromociones::disponibles($vigentes, $sinPedido, $bodegaId);

        return [$conProducto, app(MotorPromociones::class)->calcular($paraMotor, $vigentes, $disponibles), $disponibles];
    }

    private static function promocionesAplicadas(ResultadoPromociones $resultado): string
    {
        $filas = [];

        foreach ($resultado->porPromocion() as $grupo) {
            $filas[] = '<div style="color:#16a34a">'.self::icono('heroicon-m-check-circle').' <b>'.e((string) $grupo['promocion']->codigo).'</b> '.e($grupo['promocion']->nombre)
                .': −'.e(lempiras($grupo['monto'])).' (sin ISV)</div>';
        }

        foreach ($resultado->regalos as $regalo) {
            $filas[] = '<div style="color:'.($regalo->recortado() ? '#d97706' : '#16a34a').'">'.self::icono('heroicon-m-gift').' '.e($regalo->texto()).' Se agrega solo al guardar.</div>';
        }

        foreach ($resultado->agotadas as $agotada) {
            $filas[] = '<div style="color:#d97706">'.self::icono('heroicon-m-exclamation-triangle').' '.e($agotada->texto()).'</div>';
        }

        foreach ($resultado->faltantes as $faltante) {
            $filas[] = '<div style="color:#d97706">'.self::icono('heroicon-m-exclamation-triangle').' '.e($faltante->texto()).'</div>';
        }

        if ($filas === []) {
            return '<span style="opacity:.6">Todavía no aplica ninguna promoción a este pedido.</span>';
        }

        return '<div style="font-size:.875rem">'.implode('', $filas).'</div>';
    }

    private static function icono(string $nombre): string
    {
        return svg($nombre, '', ['style' => 'display:inline-block;width:1rem;height:1rem;vertical-align:-3px'])->toHtml();
    }
}
