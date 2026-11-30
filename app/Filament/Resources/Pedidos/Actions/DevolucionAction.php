<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Actions;

use App\Domain\Cargas\HojaDeCarga;
use App\Domain\Devoluciones\OrdenesDeCambio;
use App\Domain\Devoluciones\RegistrarDevolucion;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\EntregaFactura;
use App\Enums\EstadoPedido;
use App\Enums\TipoDevolucion;
use App\Filament\Resources\Cargas\Pages\ListCargas;
use App\Filament\Support\Acceso;
use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\Configuracion;
use App\Models\Devolucion;
use App\Models\Pedido;
use App\Models\Reposicion;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View as ViewContract;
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
 * Sale en Ver pedido; por cada factura, al liquidar el manifiesto y en Ver
 * liquidación (deLaCarga()); y en la lista de liquidaciones sin guardar
 * (enLaLista(): se escoge la factura y abre esta misma con deUnaCarga()):
 * lo que el cliente regresó o lo que le faltó.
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
            ->modalWidth(Width::FiveExtraLarge)
            ->modalSubmitActionLabel('Registrar')
            // Estilo de las opciones (tarjetas) y de las cantidades.
            ->modalContentFooter(fn (): ViewContract => view('filament.devoluciones.formulario'))
            ->fillForm(fn (Pedido $record): array => [
                'que'    => self::DEVOLVIO,
                'causa'  => self::POR_OTRO,
                'tipo'   => TipoDevolucion::Cambio->value,
                'lineas' => self::lineas($record),
            ])
            ->schema([
                // Qué pasó (y, si le faltó, por qué).
                Radio::make('que')
                    ->label('¿Qué pasó?')
                    ->options([
                        self::DEVOLVIO => 'Regresó producto dañado',
                        self::FALTO    => 'Le faltó producto',
                    ])
                    ->descriptions([
                        self::DEVOLVIO => 'Dañado o vencido: es pérdida para la empresa.',
                        self::FALTO    => 'No recibió todo lo que dice su factura.',
                    ])
                    ->extraAttributes(['class' => 'dev-tarjetas'])
                    ->required()
                    ->live(),
                Radio::make('causa')
                    ->label('¿Por qué le faltó?')
                    ->options([
                        self::POR_OTRO => 'Se le dio a otro cliente',
                        self::SE_DANO  => 'Se dañó en el camión',
                        self::NO_SALIO => 'No se subió al camión',
                    ])
                    ->descriptions([
                        self::POR_OTRO => 'Se usó en la ruta para cambiarle producto dañado a otro cliente. Es pérdida: lo dañado regresa con el camión.',
                        self::SE_DANO  => 'Es pérdida. Lo dañado regresa con el camión.',
                        self::NO_SALIO => 'Nunca salió: vuelve a contar en la bodega.',
                    ])
                    ->extraAttributes(['class' => 'dev-tarjetas'])
                    ->required(fn (Get $get): bool => $get('que') === self::FALTO)
                    ->visible(fn (Get $get): bool => $get('que') === self::FALTO),

                // Lo dañado o lo que le faltó, producto por producto, en cajas y en unidades (como en la factura).
                Repeater::make('lineas')
                    ->label(fn (Get $get): string => $get('que') === self::FALTO ? '¿Qué le faltó?' : '¿Qué regresó dañado?')
                    ->helperText(fn (Get $get): string => $get('que') === self::FALTO
                        ? 'Deje en blanco lo que sí recibió.'
                        : 'Deje en blanco lo que estaba bien.')
                    ->table([
                        TableColumn::make('Producto'),
                        TableColumn::make('Salió')->width('140px'),
                        TableColumn::make('CJ')->width('110px'),
                        TableColumn::make('UN')->width('110px'),
                    ])
                    ->schema([
                        Hidden::make('id'),
                        Hidden::make('producto')->dehydrated(false),
                        Hidden::make('codigo')->dehydrated(false),
                        Hidden::make('salio')->dehydrated(false),
                        Hidden::make('puede')->dehydrated(false),
                        Hidden::make('con_cj')->dehydrated(false),
                        Hidden::make('con_un')->dehydrated(false),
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
                    ])
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false),

                // Qué se le da: una sola decisión.
                Radio::make('tipo')
                    ->label('¿Qué se le da?')
                    ->options(fn (Get $get): array => [
                        TipoDevolucion::Cambio->value  => $get('que') === self::FALTO ? 'Se le lleva en el próximo viaje' : 'Lo mismo, en el próximo viaje',
                        TipoDevolucion::Credito->value => 'Su dinero',
                    ])
                    ->descriptions(fn (): array => [
                        TipoDevolucion::Cambio->value  => 'Se imprime una orden de cambio y va con el manifiesto de hoy: sale en sus hojas y el cliente firma al recibir. La factura no cambia.',
                        TipoDevolucion::Credito->value => Configuracion::actual()->notas_credito
                            ? 'Nota de crédito por lo que pagó: paga menos.'
                            : 'Crédito interno por lo que pagó: paga menos.',
                    ])
                    ->extraAttributes(['class' => 'dev-tarjetas'])
                    ->required()
                    ->live(),

                TextInput::make('motivo')
                    ->label('Motivo (opcional)')
                    ->placeholder(fn (Get $get): string => $get('que') === self::FALTO ? 'Si no escribe nada, queda el porqué de arriba' : 'Ej. venían golpeados')
                    ->maxLength(200),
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
                        Action::make('imprimirDevolucion')
                            ->label($devolucion->conNota() ? 'Imprimir nota de crédito' : 'Imprimir constancia')
                            ->url(route('devoluciones.imprimir', $devolucion), shouldOpenInNewTab: true),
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
     * La misma, desde la lista de cargas (argumentos "carga" y "factura"):
     * solo de una carga en ruta que el usuario ve y de una factura que lleva.
     */
    public static function deUnaCarga(): Action
    {
        return self::make()
            ->record(function (array $arguments): ?Pedido {
                $usuario = Acceso::usuario();
                $carga = $usuario !== null && is_numeric($arguments['carga'] ?? null)
                    ? Carga::query()->visiblesPara($usuario)->whereKey((int) $arguments['carga'])->first()
                    : null;

                return $carga instanceof Carga && $carga->enRuta() ? self::pedidoDe($carga, $arguments) : null;
            });
    }

    /**
     * "Devolución" en la lista de cargas, al lado de Liquidar (solo en ruta):
     * se escoge la factura del cliente que devolvió (si lleva una sola, va
     * directo) y se abre el formulario de la devolución de esa factura
     * ("devolucion" de la página, deUnaCarga()).
     */
    public static function enLaLista(): Action
    {
        return Action::make('devolver')
            ->label('Devolución')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->button()
            ->size('sm')
            ->visible(fn (Carga $record): bool => $record->enRuta()
                && (Acceso::usuario()?->can('create', Devolucion::class) ?? false)
                && self::facturasDe($record) !== [])
            ->modalHeading(fn (Carga $record): string => 'Devolución · '.$record->nombre())
            ->modalDescription('Escoja la factura del cliente que devolvió o al que le faltó: escriba el cliente o el número de factura.')
            ->modalWidth(Width::Large)
            ->modalSubmitActionLabel('Siguiente')
            ->modalHidden(fn (Carga $record): bool => count(self::facturasDe($record)) === 1)
            ->fillForm(function (Carga $record): array {
                $facturas = self::facturasDe($record);

                return ['factura' => count($facturas) === 1 ? array_key_first($facturas) : null];
            })
            ->schema([
                Select::make('factura')
                    ->label('Factura')
                    ->options(fn (Carga $record): array => self::facturasDe($record))
                    ->searchable()
                    ->required(),
            ])
            ->action(function (Carga $record, array $data, ListCargas $livewire): void {
                $factura = is_numeric($data['factura'] ?? null) ? (int) $data['factura'] : null;

                if ($factura === null || ! array_key_exists($factura, self::facturasDe($record))) {
                    Notification::make()->title('Esa factura ya no está por liquidar.')->warning()->send();

                    return;
                }

                $livewire->replaceMountedAction('devolucion', ['carga' => $record->id, 'factura' => $factura]);
            });
    }

    /**
     * Las facturas que lleva la carga y se pueden devolver (en ruta, vigentes,
     * de un pedido impreso): [factura_id => "PULPERIA LA ROCA · Fact. 1234 · L. 500.00"].
     *
     * @return array<int, string>
     */
    public static function facturasDe(Carga $carga): array
    {
        $opciones = [];

        foreach ($carga->renglones()->where('estado', EntregaFactura::EnRuta->value)->with('factura.pedido.cliente')->get() as $renglon) {
            $factura = $renglon->factura;

            if ($factura->estaAnulada() || $factura->pedido->estado !== EstadoPedido::Impreso) {
                continue;
            }

            $opciones[$factura->id] = implode(' · ', [$factura->pedido->cliente->nombre, 'Fact. '.HojaDeCarga::corto($factura->numero), lempiras($factura->total)]);
        }

        return $opciones;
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
     * Las líneas que salieron y todavía se pueden devolver, para el
     * formulario: el producto, en qué salió ("1 CJ12"), cuánto queda por
     * devolver ("son 12 UN"; "ya devolvió 3 UN · quedan 9 UN") y en qué se
     * anota: CJ si la línea es una caja (en su presentación) y UN si es en
     * unidades o la caja se puede abrir en sueltas.
     *
     * @return list<array{id: int, producto: string, codigo: string, salio: string, puede: string, con_cj: bool, con_un: bool, cj: null, un: null}>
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
            // Sin base (o en unidades), lo que queda se cuenta en la presentación de la línea.
            [$cuantas, $ya, $en] = $sueltas === null && $contenido > 1
                ? [intdiv($puede, $contenido), intdiv($devuelto, $contenido), $sigla]
                : [$puede, $devuelto, ($sueltas ?? $item->presentacion)->sigla()];

            $filas[] = [
                'id'       => $item->id,
                'producto' => $item->producto->descripcion.($item->bonificacion ? ' (regalo)' : ''),
                'codigo'   => (string) $item->producto->codigo,
                'salio'    => number_format($item->cantidadFacturable()).' '.$sigla,
                'puede'    => $ya > 0 ? "ya devolvió {$ya} {$en} · quedan {$cuantas} {$en}" : ($sueltas !== null ? "son {$cuantas} {$en}" : ''),
                'con_cj'   => $contenido > 1,
                'con_un'   => $contenido === 1 || $sueltas !== null,
                'cj'       => null,
                'un'       => null,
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
            ->disabled(fn (Get $get): bool => ! $get($aplica))
            ->placeholder(fn (Get $get): ?string => $get($aplica) ? null : '—');
    }
}
