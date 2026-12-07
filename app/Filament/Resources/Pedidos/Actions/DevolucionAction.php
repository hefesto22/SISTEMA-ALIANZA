<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Actions;

use App\Domain\Cargas\HojaDeCarga;
use App\Domain\Devoluciones\OrdenesDeCambio;
use App\Domain\Devoluciones\RegistrarDevolucion;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Precios\CalculadoraPrecio;
use App\Enums\EstadoPedido;
use App\Enums\TipoDevolucion;
use App\Filament\Resources\Devoluciones\Actions\ImprimirDevolucionAction;
use App\Filament\Support\Acceso;
use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\Configuracion;
use App\Models\Devolucion;
use App\Models\Pedido;
use App\Models\Reposicion;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Support\HtmlString;
use Livewire\Component;

/**
 * "Devolución" en un pedido ya entregado (impreso), en tres pasos:
 *
 *  1. Qué pasó: regresó producto dañado (pérdida), o le faltó producto de
 *     su factura (y por qué: se le dio a otro cliente en un cambio o se
 *     dañó en el camión, pérdida: lo dañado regresa con el camión; no se
 *     subió, vuelve a la bodega). Lo que no se anota estaba bien.
 *  2. Qué regresó dañado o qué le faltó, producto por producto, en CJ (la
 *     presentación de la línea) y UN (unidades sueltas), como la factura.
 *  3. Qué se le da: lo mismo en el próximo viaje (orden de cambio) o su
 *     dinero (crédito, con nota de crédito si está encendida).
 *
 * En la ruta el conductor va sacando producto y entrega completo a los
 * primeros; si a uno le cambió producto dañado con lo del camión, eso no se
 * registra: al que al final le falte se le registra el faltante ("Se le dio
 * a otro cliente"), y ahí queda la pérdida (2026-11-30, pedido del cliente;
 * antes se registraba "Ya se le cambió del camión").
 *
 * La orden de cambio se imprime de una vez al registrar: así el conductor
 * sabe qué llevarle. Impresa, sale de la bodega y va con el manifiesto de
 * hoy: sale en sus hojas ("Órdenes de cambio que van") y se marca entregada
 * al liquidarlo, con la firma del cliente al recibir.
 *
 * Lo hace RegistrarDevolucion.
 *
 * Diseño compacto (2026-12-07, pedido del cliente: "más compacto, sencillo
 * e intuitivo"): los tres pasos numerados, cada pregunta como botones
 * seguidos con una sola línea que explica lo escogido; la tabla compacta
 * con lo que vale lo que se anota (como lo cobra RegistrarDevolucion); y
 * abajo el resumen ("1 producto · 2 unidades · L. 24.18" y qué va a pasar).
 * El botón dice "Registrar faltante" o "Registrar devolución".
 *
 * Sale en Ver pedido y, por cada factura, al liquidar el manifiesto y en
 * Ver liquidación (deLaCarga()): lo que el cliente regresó o lo que le
 * faltó. En la lista de liquidaciones ya no (2026-12-03, pedido del
 * cliente: la tabla queda solo con Liquidar).
 */
final class DevolucionAction
{
    public const DEVOLVIO = 'devolvio';

    public const FALTO = 'falto';

    public const POR_OTRO = 'otro';

    public const SE_DANO = 'danado';

    public const NO_SALIO = 'bodega';

    /** Por qué le faltó, en palabras (también es el motivo si no se escribe otro). */
    public const CAUSAS = [
        self::POR_OTRO => 'Se le dio a otro cliente en un cambio',
        self::SE_DANO  => 'Se dañó en el camión',
        self::NO_SALIO => 'No se subió al camión',
    ];

    /** Lo que dice debajo de "¿Por qué?", según lo escogido. */
    private const AYUDA_CAUSA = [
        self::POR_OTRO => 'Se usó en la ruta para cambiarle producto dañado a otro cliente. Es pérdida: lo dañado regresa con el camión.',
        self::SE_DANO  => 'Es pérdida: lo dañado regresa con el camión.',
        self::NO_SALIO => 'Nunca salió: vuelve a contar en la bodega.',
    ];

    public static function make(): Action
    {
        return Action::make('devolucion')
            ->label('Devolución')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->visible(fn (mixed $record): bool => $record instanceof Pedido && $record->estado === EstadoPedido::Impreso && (Acceso::usuario()?->can('create', Devolucion::class) ?? false))
            ->modalHeading('Devolución o faltante')
            // Con la factura, para que se sepa de cuál es (en una liquidación van muchas).
            ->modalDescription(fn (Pedido $record): string => implode(' · ', array_filter([
                $record->cliente->nombre,
                $record->factura === null ? null : 'factura '.HojaDeCarga::corto($record->factura->numero),
                'pedido '.$record->numero,
            ])))
            ->modalIcon(Heroicon::OutlinedArrowUturnLeft)
            ->modalWidth(Width::FourExtraLarge)
            ->modalSubmitActionLabel(fn (Action $action): string => self::textoDelBoton($action->getRawData()))
            // Estilo compacto: etiquetas a la izquierda con su número, la tabla y el resumen.
            ->modalContentFooter(fn (): ViewContract => view('filament.devoluciones.formulario'))
            ->fillForm(fn (Pedido $record): array => [
                'que'    => self::DEVOLVIO,
                'causa'  => self::POR_OTRO,
                'tipo'   => TipoDevolucion::Cambio->value,
                'lineas' => self::lineas($record),
            ])
            ->schema([
                // 1. Qué pasó (y, si le faltó, por qué): botones seguidos y una línea con lo escogido.
                ToggleButtons::make('que')
                    ->label(self::paso(1, '¿Qué pasó?'))
                    ->options([
                        self::DEVOLVIO => 'Regresó producto dañado',
                        self::FALTO    => 'Le faltó producto',
                    ])
                    ->grouped()
                    ->inlineLabel()
                    ->helperText(fn (Get $get): string => $get('que') === self::FALTO
                        ? 'No recibió todo lo que dice su factura.'
                        : 'Dañado o vencido: es pérdida para la empresa.')
                    ->extraFieldWrapperAttributes(['class' => 'dev-campo'])
                    ->markAsRequired(false)
                    ->required()
                    ->live(),
                ToggleButtons::make('causa')
                    ->label('¿Por qué?')
                    ->options([
                        self::POR_OTRO => 'Se le dio a otro cliente',
                        self::SE_DANO  => 'Se dañó en el camión',
                        self::NO_SALIO => 'No se subió al camión',
                    ])
                    ->grouped()
                    ->inlineLabel()
                    ->helperText(function (Get $get): string {
                        $causa = $get('causa');

                        return is_string($causa) && isset(self::AYUDA_CAUSA[$causa]) ? self::AYUDA_CAUSA[$causa] : self::AYUDA_CAUSA[self::POR_OTRO];
                    })
                    ->extraFieldWrapperAttributes(['class' => 'dev-campo dev-sin-paso'])
                    ->markAsRequired(false)
                    ->required(fn (Get $get): bool => $get('que') === self::FALTO)
                    ->visible(fn (Get $get): bool => $get('que') === self::FALTO)
                    ->live(),

                // 2. Lo dañado o lo que le faltó, producto por producto, en cajas y en unidades (como en la factura), con lo que vale.
                Repeater::make('lineas')
                    ->label(fn (Get $get): HtmlString => self::paso(2, $get('que') === self::FALTO ? '¿Qué le faltó?' : '¿Qué regresó dañado?'))
                    ->helperText(fn (Get $get): string => $get('que') === self::FALTO
                        ? 'Anote solo lo que no recibió; deje en blanco lo demás.'
                        : 'Anote solo lo que regresó; deje en blanco lo que estaba bien.')
                    ->compact()
                    ->table([
                        TableColumn::make('Producto'),
                        TableColumn::make('Salió')->width('150px'),
                        TableColumn::make('CJ')->width('90px'),
                        TableColumn::make('UN')->width('90px'),
                        TableColumn::make('Valor')->width('110px')->alignment(Alignment::End),
                    ])
                    ->schema([
                        Hidden::make('id'),
                        Hidden::make('producto')->dehydrated(false),
                        Hidden::make('codigo')->dehydrated(false),
                        Hidden::make('salio')->dehydrated(false),
                        Hidden::make('puede')->dehydrated(false),
                        Hidden::make('con_cj')->dehydrated(false),
                        Hidden::make('con_un')->dehydrated(false),
                        Hidden::make('contenido')->dehydrated(false),
                        Hidden::make('neto_cj')->dehydrated(false),
                        Hidden::make('neto_un')->dehydrated(false),
                        Hidden::make('gravado')->dehydrated(false),
                        TextEntry::make('ver_producto')
                            ->hiddenLabel()
                            ->state(fn (Get $get): string => (string) $get('producto'))
                            ->helperText(fn (Get $get): string => (string) $get('codigo'))
                            ->weight(FontWeight::SemiBold),
                        TextEntry::make('ver_salio')
                            ->hiddenLabel()
                            ->state(fn (Get $get): string => (string) $get('salio'))
                            ->helperText(fn (Get $get): string => (string) $get('puede')),
                        self::cantidad('cj', 'con_cj'),
                        self::cantidad('un', 'con_un'),
                        TextEntry::make('ver_valor')
                            ->hiddenLabel()
                            ->state(fn (Get $get): string => self::valor(self::fila($get)) > 0 ? str_replace(' ', "\u{00A0}", lempiras(self::valor(self::fila($get)))) : '—')
                            ->alignEnd(),
                    ])
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false),

                // 3. Qué se le da: una sola decisión.
                ToggleButtons::make('tipo')
                    ->label(self::paso(3, '¿Qué se le da?'))
                    ->options(fn (Get $get): array => [
                        TipoDevolucion::Cambio->value  => $get('que') === self::FALTO ? 'Se le lleva en el próximo viaje' : 'Lo mismo, en el próximo viaje',
                        TipoDevolucion::Credito->value => 'Su dinero',
                    ])
                    ->grouped()
                    ->inlineLabel()
                    ->helperText(fn (Get $get): string => self::tipo($get('tipo')) === TipoDevolucion::Credito
                        ? (Configuracion::actual()->notas_credito ? 'Nota de crédito por lo que pagó: paga menos.' : 'Crédito interno por lo que pagó: paga menos.')
                        : 'Se imprime una orden de cambio y va con el manifiesto de hoy: sale en sus hojas y el cliente firma al recibir. La factura no cambia.')
                    ->extraFieldWrapperAttributes(['class' => 'dev-campo'])
                    ->markAsRequired(false)
                    ->required()
                    ->live(),

                TextInput::make('motivo')
                    ->label('Motivo')
                    ->inlineLabel()
                    ->placeholder(fn (Get $get): string => $get('que') === self::FALTO ? 'Opcional · si no escribe nada, queda el porqué de arriba' : 'Opcional · ej. venían golpeados')
                    ->extraFieldWrapperAttributes(['class' => 'dev-campo dev-sin-paso'])
                    ->maxLength(200),

                // Abajo, cuánto va y qué va a pasar.
                TextEntry::make('resumen')
                    ->hiddenLabel()
                    ->state(fn (Get $get): string => self::resumen($get('lineas')))
                    ->helperText(fn (Get $get): string => self::queVaAPasar($get('lineas'), $get('que') === self::FALTO, self::tipo($get('tipo'))))
                    ->weight(FontWeight::SemiBold)
                    ->extraAttributes(['class' => 'dev-resumen']),
            ])
            ->action(function (array $data, Pedido $record, Component $livewire): void {
                $usuario = Acceso::usuario();

                if ($usuario === null) {
                    return;
                }

                $falto = ($data['que'] ?? null) === self::FALTO;
                $causa = is_string($data['causa'] ?? null) && array_key_exists($data['causa'], self::CAUSAS) ? $data['causa'] : self::POR_OTRO;
                $lineas = [];

                foreach ((array) ($data['lineas'] ?? []) as $fila) {
                    if (! is_array($fila) || ! is_numeric($fila['id'] ?? null)) {
                        continue;
                    }

                    // CJ: en la presentación de la línea (la caja); UN: unidades sueltas (en una línea en unidades, lo mismo).
                    $cajas = is_numeric($fila['cj'] ?? null) ? (int) $fila['cj'] : 0;
                    $unidades = is_numeric($fila['un'] ?? null) ? (int) $fila['un'] : 0;

                    // Lo que regresó o le faltó es pérdida (dañado: en un cambio del camión, lo dañado
                    // del otro cliente regresa con el camión), salvo lo que no se subió: vuelve a la bodega.
                    $lineas[(int) $fila['id']] = $falto && $causa === self::NO_SALIO
                        ? ['buenas' => $cajas, 'buenas_un' => $unidades]
                        : ['danadas' => $cajas, 'danadas_un' => $unidades];
                }

                $tipo = self::tipo($data['tipo'] ?? null);
                $motivo = trim(is_string($data['motivo'] ?? null) ? $data['motivo'] : '');

                try {
                    $devolucion = app(RegistrarDevolucion::class)->ejecutar(
                        $record,
                        $tipo,
                        $lineas,
                        $usuario,
                        $motivo !== '' ? $motivo : ($falto ? 'Le faltó: '.self::CAUSAS[$causa] : null),
                        falto: $falto,
                    );
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                // La orden de cambio se imprime de una vez: así el conductor sabe qué llevarle.
                $orden = $devolucion->reposicion;
                $sinImprimir = null;

                if ($orden instanceof Reposicion) {
                    try {
                        if (app(OrdenesDeCambio::class)->imprimir([$orden->id], $usuario) !== []) {
                            $livewire->dispatch(ImprimirPedidoAction::EVENTO, url: route('cambios.imprimir', ['ids' => (string) $orden->id]));
                            $orden->refresh();
                        }
                    } catch (ReglaNegocioException $e) {
                        $sinImprimir = $e->getMessage();
                    }
                }

                Notification::make()
                    ->title(($falto ? 'Faltante ' : 'Devolución ').$devolucion->numero.' registrada')
                    ->body(match (true) {
                        $devolucion->conNota()                                => "Nota de crédito N° {$devolucion->nota_numero} por ".lempiras($devolucion->total).'.',
                        $devolucion->tipo === TipoDevolucion::Credito         => 'Crédito interno por '.lempiras($devolucion->total).'.',
                        $orden instanceof Reposicion && $sinImprimir !== null => "La orden de cambio {$orden->numero} no se imprimió: {$sinImprimir} Imprímala en Pedidos → Validado cuando haya.",
                        $orden instanceof Reposicion                          => "Orden de cambio {$orden->numero}".($falto ? ' con lo que le faltó' : '').' enviada a imprimir. Va con el manifiesto '.($orden->manifiesto === null ? 'de hoy' : $orden->manifiesto->codigo).' (sale en sus hojas); el cliente firma al recibir.',
                        default                                               => 'Registrada.',
                    })
                    ->success()
                    ->actions([
                        // Se imprime ahí mismo, sin abrir otra pestaña.
                        ImprimirDevolucionAction::enNotificacion($devolucion),
                    ])
                    ->persistent()
                    ->send();
            });
    }

    /**
     * La misma, para una factura de la carga (argumento "factura": su id):
     * en Ver carga y en Liquidar, al lado de cada factura. Solo de las
     * facturas que lleva esa carga.
     */
    public static function deLaCarga(Carga $carga): Action
    {
        return self::make()
            ->record(fn (array $arguments): ?Pedido => self::pedidoDe($carga, $arguments));
    }

    /**
     * El pedido de la factura (argumento "factura") que lleva la carga.
     *
     * @param array<string, mixed> $arguments
     */
    private static function pedidoDe(Carga $carga, array $arguments): ?Pedido
    {
        $renglon = is_numeric($arguments['factura'] ?? null)
            ? $carga->renglones()->where('factura_id', (int) $arguments['factura'])->with('factura.pedido')->first()
            : null;

        return $renglon instanceof CargaFactura ? $renglon->factura->pedido : null;
    }

    /**
     * Lo que se escogió en "Qué se le da al cliente": el campo entrega el
     * enum (TipoDevolucion), no el texto.
     */
    private static function tipo(mixed $valor): TipoDevolucion
    {
        if ($valor instanceof TipoDevolucion) {
            return $valor;
        }

        return TipoDevolucion::tryFrom(is_string($valor) ? $valor : '') ?? TipoDevolucion::Cambio;
    }

    /**
     * La etiqueta de un paso, con su número: "① ¿Qué pasó?".
     */
    private static function paso(int $numero, string $texto): HtmlString
    {
        return new HtmlString('<span class="dev-paso" aria-hidden="true">'.$numero.'</span>'.e($texto));
    }

    /**
     * La fila de la tabla donde está $get (las cantidades y los precios).
     *
     * @return array<string, mixed>
     */
    private static function fila(Get $get): array
    {
        return [
            'cj'      => $get('cj'),
            'un'      => $get('un'),
            'neto_cj' => $get('neto_cj'),
            'neto_un' => $get('neto_un'),
            'gravado' => $get('gravado'),
        ];
    }

    /**
     * Lo que vale lo anotado en una línea, como lo cobra RegistrarDevolucion:
     * el precio de la caja o de la unidad (con el descuento de la línea),
     * más el ISV si va gravado.
     *
     * @param array<string, mixed> $fila
     */
    private static function valor(array $fila): float
    {
        $tasa = CalculadoraPrecio::tasaIsv();
        $valor = 0.0;

        foreach (['cj' => 'neto_cj', 'un' => 'neto_un'] as $campo => $precio) {
            $cuantas = is_numeric($fila[$campo] ?? null) ? max(0, (int) $fila[$campo]) : 0;
            $subtotal = round((is_numeric($fila[$precio] ?? null) ? (float) $fila[$precio] : 0.0) * $cuantas, 2);
            $valor += $subtotal + (($fila['gravado'] ?? false) === true ? round($subtotal * $tasa, 2) : 0.0);
        }

        return round($valor, 2);
    }

    /**
     * Lo anotado en la tabla: [productos, unidades, valor].
     *
     * @return array{0: int, 1: int, 2: float}
     */
    private static function anotado(mixed $lineas): array
    {
        $productos = 0;
        $unidades = 0;
        $valor = 0.0;

        foreach (is_array($lineas) ? $lineas : [] as $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $cajas = is_numeric($fila['cj'] ?? null) ? max(0, (int) $fila['cj']) : 0;
            $sueltas = is_numeric($fila['un'] ?? null) ? max(0, (int) $fila['un']) : 0;
            $cuantas = $cajas * (is_numeric($fila['contenido'] ?? null) ? max(1, (int) $fila['contenido']) : 1) + $sueltas;

            if ($cuantas > 0) {
                $productos++;
                $unidades += $cuantas;
                $valor += self::valor($fila);
            }
        }

        return [$productos, $unidades, round($valor, 2)];
    }

    /**
     * "1 producto · 2 unidades · L. 24.18" (o "Nada anotado todavía").
     */
    private static function resumen(mixed $lineas): string
    {
        [$productos, $unidades, $valor] = self::anotado($lineas);

        if ($productos === 0) {
            return 'Nada anotado todavía';
        }

        return ($productos === 1 ? '1 producto' : "{$productos} productos")
            .' · '.($unidades === 1 ? '1 unidad' : number_format($unidades).' unidades')
            .' · '.lempiras($valor);
    }

    /**
     * Debajo del resumen: qué va a pasar con lo anotado.
     */
    private static function queVaAPasar(mixed $lineas, bool $falto, TipoDevolucion $tipo): string
    {
        [$productos, , $valor] = self::anotado($lineas);

        return match (true) {
            $productos === 0                  => 'Anote en CJ o UN lo que '.($falto ? 'le faltó.' : 'regresó.'),
            $tipo === TipoDevolucion::Credito => 'Se le acredita '.lempiras($valor).(Configuracion::actual()->notas_credito ? ' con nota de crédito.' : ' (crédito interno).'),
            default                           => 'Se le lleva en una orden de cambio: no cambia lo que pagó.',
        };
    }

    /**
     * "Registrar faltante" o "Registrar devolución" (sin nada anotado, "Registrar").
     *
     * @param array<string, mixed> $data
     */
    private static function textoDelBoton(array $data): string
    {
        if (self::anotado($data['lineas'] ?? [])[0] === 0) {
            return 'Registrar';
        }

        return ($data['que'] ?? null) === self::FALTO ? 'Registrar faltante' : 'Registrar devolución';
    }

    /**
     * Las líneas que salieron y todavía se pueden devolver, para el
     * formulario: el producto, en qué salió ("1 CJ12"), cuánto queda por
     * devolver ("son 12 UN"; "ya devolvió 3 UN · quedan 9 UN") y en qué se
     * anota: CJ si la línea es una caja (en su presentación) y UN si es en
     * unidades o la caja se puede abrir en sueltas.
     *
     * También lo que vale una caja y una unidad (neto_cj y neto_un, sin ISV,
     * con el descuento de la línea; como las cobra RegistrarDevolucion) y si
     * va gravado, para la columna Valor.
     *
     * @return list<array{id: int, producto: string, codigo: string, salio: string, puede: string, con_cj: bool, con_un: bool, contenido: int, neto_cj: float, neto_un: float, gravado: bool, cj: null, un: null}>
     */
    public static function lineas(Pedido $pedido): array
    {
        $devueltas = RegistrarDevolucion::devueltas($pedido);
        $filas = [];

        foreach ($pedido->items()->with(['producto.presentaciones.unidadMedida', 'presentacion.unidadMedida'])->orderBy('id')->get() as $item) {
            $puede = RegistrarDevolucion::puede($item, $devueltas);

            if ($puede <= 0) {
                continue;
            }

            $sigla = $item->presentacion->sigla();
            $sueltas = RegistrarDevolucion::sueltas($item);
            $contenido = max(1, $item->presentacion->contenido);
            $devuelto = $devueltas[$item->id] ?? 0;
            $cobradas = $item->cantidadFacturable();
            // Sin base (o en unidades), lo que queda se cuenta en la presentación de la línea.
            [$cuantas, $ya, $en] = $sueltas === null && $contenido > 1
                ? [intdiv($puede, $contenido), intdiv($devuelto, $contenido), $sigla]
                : [$puede, $devuelto, ($sueltas ?? $item->presentacion)->sigla()];

            $filas[] = [
                'id'        => $item->id,
                'producto'  => $item->producto->descripcion.($item->bonificacion ? ' (regalo)' : ''),
                'codigo'    => (string) $item->producto->codigo,
                'salio'     => number_format($cobradas).' '.$sigla,
                'puede'     => $ya > 0 ? "ya devolvió {$ya} {$en} · quedan {$cuantas} {$en}" : ($sueltas !== null ? "son {$cuantas} {$en}" : ''),
                'con_cj'    => $contenido > 1,
                'con_un'    => $contenido === 1 || $sueltas !== null,
                'contenido' => $contenido,
                'neto_cj'   => $cobradas > 0 ? round(($item->subtotal - $item->descuento) / $cobradas, 4) : 0.0,
                'neto_un'   => $cobradas > 0 ? round(($item->subtotal - $item->descuento) / $cobradas / ($sueltas !== null ? $contenido : 1), 4) : 0.0,
                'gravado'   => (bool) $item->gravado,
                'cj'        => null,
                'un'        => null,
            ];
        }

        return $filas;
    }

    /**
     * La cantidad de la línea en cajas (CJ) o en unidades (UN). Si la línea
     * no se cuenta así (una en unidades no tiene CJ; una caja que no se abre,
     * UN), la casilla sale apagada con una raya.
     */
    private static function cantidad(string $campo, string $aplica): TextInput
    {
        return TextInput::make($campo)
            ->hiddenLabel()
            ->numeric()
            ->integer()
            ->minValue(0)
            ->extraInputAttributes(['class' => 'dev-numero'])
            ->live(debounce: 500)
            ->disabled(fn (Get $get): bool => ! $get($aplica))
            ->placeholder(fn (Get $get): ?string => $get($aplica) ? null : '—');
    }
}
