<?php

declare(strict_types=1);

namespace App\Filament\Resources\Cargas\Pages;

use App\Domain\Cargas\CuentaCarga;
use App\Domain\Cargas\HojaDeCarga;
use App\Domain\Cargas\LiquidacionDelManifiesto;
use App\Domain\Cargas\LiquidarCarga;
use App\Domain\Devoluciones\CambiosDelCamion;
use App\Domain\Devoluciones\Reposiciones;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Facturacion\ResumenDelDia;
use App\Enums\EntregaFactura;
use App\Enums\EstadoFactura;
use App\Enums\MotivoDiferencia;
use App\Enums\MotivoNoEntrega;
use App\Enums\TipoDevolucion;
use App\Filament\Resources\Cargas\CargaResource;
use App\Filament\Resources\Pedidos\Actions\DevolucionAction;
use App\Filament\Support\Acceso;
use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\CargaReposicion;
use App\Models\Devolucion;
use App\Models\Pedido;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\Concerns\InteractsWithRecord;
use Filament\Resources\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Support\RawJs;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;

/**
 * Liquidar un manifiesto completo (o una carga de antes) cuando el camión
 * regresa, con un solo cuadre. Al abrirla se pone al día lo que entra
 * (LiquidacionDelManifiesto::sincronizar).
 *
 * En tres pasos (2026-12-10, diseño aprobado: canvas "Modal Validar
 * pedidos", artboard "Liquidar: propuesta más fácil"): a la izquierda
 * ① las facturas; a la derecha, juntos, ② lo que trajo y ③ el cuadre con
 * el botón Liquidar.
 *
 *  - Cada factura viene como entregada; se cambian solo las que no se
 *    entregaron (la factura se anula y lo que llevaba regresa a la bodega)
 *    y se escoge por qué (MotivoNoEntrega, obligatorio desde el
 *    2026-12-10; "Otro" con la explicación). La que no se entregó sale
 *    tachada y su Devolución se apaga; la que tiene devolución (se entregó
 *    una parte) no se puede marcar «No se entregó». Arriba, cuántas van
 *    entregadas, cuántas no y cuántas con devolución.
 *  - Cada orden de cambio que iba viene como entregada; la que no se
 *    entregó pasa al manifiesto siguiente (en una carga de antes, regresa a
 *    la bodega).
 *  - Lo que trajo: el efectivo, y los cheques y las transferencias uno por
 *    uno, solo cuánto fue cada uno (2026-12-07, pedido del cliente; antes
 *    también de qué factura, el banco y el número o la referencia, que
 *    LiquidarCarga sigue aceptando).
 *    «Lo justo» llena el efectivo con lo que le toca traer. Los montos
 *    llevan separador de miles mientras se escriben (50,342.86).
 *  - Al lado, el cuadre en vivo (CuentaCarga): debía traer, trajo y la
 *    diferencia. Si es de centavos (menos de L 1.00), cuadra con redondeo:
 *    se liquida en número cerrado, sin motivo. Si falta o sobra L 1.00 o
 *    más, se escoge por qué (MotivoDiferencia) y se explica en la nota.
 *
 * "Liquidar" dice cómo queda ("Liquidar con faltante de L. 120.00"), pide
 * confirmar con el resultado y lo guarda LiquidarCarga.
 *
 * @property Schema $form
 */
class Liquidacion extends Page
{
    use InteractsWithRecord;

    protected static string $resource = CargaResource::class;

    protected string $view = 'filament.cargas.liquidar';

    protected Width|string|null $maxContentWidth = Width::Full;

    /** @var array<string, mixed> */
    public array $data = [];

    /**
     * El último cuadre y de qué datos salió (dentro de la misma petición se pide varias veces).
     *
     * @var array{facturas: int, entregadas: int, salio: float, entregado: float, credito: float, no_entregado: float, anuladas: float, devuelto: float, debe_traer: float, efectivo: float, cheques: float, transferencias: float, trajo: float, diferencia: float}|null
     */
    private ?array $cuenta = null;

    private ?string $cuentaDe = null;

    public function mount(int|string $record): void
    {
        $this->record = $this->resolveRecord($record);

        // Lo que se imprimió o se registró desde que se abrió (facturas, órdenes de cambio, devoluciones).
        app(LiquidacionDelManifiesto::class)->sincronizar($this->carga());

        $this->form->fill([
            'facturas'       => $this->filas(),
            'cambios'        => $this->filasDeCambios(),
            'efectivo'       => null,
            'cheques'        => [],
            'transferencias' => [],
            'motivo'         => null,
            'nota'           => null,
        ]);
    }

    /**
     * Solo la que va en ruta, y quien despacha en esa bodega (CargaPolicy::liquidar).
     *
     * @param array<string, mixed> $parameters
     */
    public static function canAccess(array $parameters = []): bool
    {
        $record = $parameters['record'] ?? null;

        return $record instanceof Carga && Gate::allows('liquidar', $record);
    }

    public function getTitle(): string|Htmlable
    {
        $carga = $this->carga();

        return match (true) {
            $carga->esSalida()             => 'Liquidar salida ',
            $carga->manifiesto_id === null => 'Liquidar carga ',
            default                        => 'Liquidar manifiesto ',
        }.$carga->nombre();
    }

    public function getSubheading(): string
    {
        $carga = $this->carga();
        $manifiesto = $carga->manifiesto;

        if ($carga->esSalida()) {
            return 'Salió '.($carga->created_at ?? $carga->fecha)->format('d/m/Y g:i a').' con '.lempiras($carga->total_carga).' · '.$carga->bodega->nombre;
        }

        if ($manifiesto === null) {
            return 'Salió '.$carga->fecha->format('d/m/Y').' con '.lempiras($carga->total_carga).($carga->repartidor === null ? '' : ' · '.$carga->repartidor->name);
        }

        return 'Pedidos del '.ResumenDelDia::fechaLarga($manifiesto->fecha->toDateString()).' · salió con '.lempiras($carga->total_carga).' · '.$carga->bodega->nombre;
    }

    public function getBreadcrumb(): string
    {
        return 'Liquidar';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->columns(['default' => 1, 'xl' => 3])
            ->components([
                Group::make([
                    Section::make(self::paso(1, 'Marque las que no se entregaron'))
                        ->description('Todas vienen como entregadas. La que no se entregó se anula: escoja por qué (lo que llevaba regresa a la bodega y el original se guarda con las copias, marcado ANULADA). Si devolvió una parte o le faltó producto, use Devolución: lo de crédito se descuenta del cuadre.')
                        ->compact()
                        ->schema([
                            // Cuántas van entregadas, cuántas no y cuántas con devolución.
                            View::make('filament.cargas.resumen-facturas')
                                ->viewData(fn (): array => $this->conteoFacturas()),
                            Repeater::make('facturas')
                                ->hiddenLabel()
                                ->addable(false)
                                ->deletable(false)
                                ->reorderable(false)
                                ->extraItemActions([
                                    // Lo que el cliente regresó: el modal de Devolución de esa factura.
                                    Action::make('devolver')
                                        ->label('Devolución')
                                        ->icon(Heroicon::OutlinedArrowUturnLeft)
                                        ->color('gray')
                                        ->button()
                                        ->outlined()
                                        ->visible(fn (): bool => Acceso::usuario()?->can('create', Devolucion::class) ?? false)
                                        // La que no se entregó se anula: no lleva devolución.
                                        ->disabled(fn (array $arguments, Repeater $component): bool => self::noSeEntrego($component->getRawItemState((string) ($arguments['item'] ?? ''))))
                                        ->tooltip(fn (array $arguments, Repeater $component): ?string => self::noSeEntrego($component->getRawItemState((string) ($arguments['item'] ?? ''))) ? 'No se entregó: la factura se anula, no lleva devolución.' : null)
                                        ->action(function (array $arguments, Repeater $component): void {
                                            $fila = $component->getRawItemState((string) ($arguments['item'] ?? ''));

                                            if (self::noSeEntrego($fila)) {
                                                Notification::make()->title('Esa factura está marcada como «No se entregó»: se anula y no lleva devolución.')->warning()->send();

                                                return;
                                            }

                                            $this->replaceMountedAction('devolucion', ['factura' => is_numeric($fila['id'] ?? null) ? (int) $fila['id'] : 0]);
                                        }),
                                ])
                                ->table([
                                    TableColumn::make('Factura')->width('5rem'),
                                    TableColumn::make('Cliente'),
                                    TableColumn::make('Total')->alignment(Alignment::End)->width('9rem'),
                                    // Ancho fijo: los botones van en un Group (con el porqué debajo); sin ancho, la columna se encoge y se montan sobre Devolución.
                                    TableColumn::make('Qué pasó')->width('17rem'),
                                ])
                                ->schema([
                                    Hidden::make('id'),
                                    Hidden::make('corto'),
                                    Hidden::make('cliente'),
                                    Hidden::make('detalle'),
                                    Hidden::make('devuelto'),
                                    Hidden::make('monto'),
                                    TextEntry::make('ver_numero')
                                        ->hiddenLabel()
                                        ->state(fn (Get $get): string => (string) $get('corto'))
                                        ->weight(FontWeight::SemiBold),
                                    TextEntry::make('ver_cliente')
                                        ->hiddenLabel()
                                        ->state(fn (Get $get): string => (string) $get('cliente'))
                                        ->helperText(fn (Get $get): string => trim((string) $get('detalle').' '.(string) $get('devuelto'))),
                                    TextEntry::make('ver_total')
                                        ->hiddenLabel()
                                        // Sin partirse en dos líneas ("L." arriba y el monto abajo).
                                        ->state(fn (Get $get): string => str_replace(' ', "\u{00A0}", lempiras((float) $get('monto'))))
                                        // La que no se entregó, tachada: no se cobra.
                                        ->extraAttributes(fn (Get $get): array => $get('entrega') === CuentaCarga::ANULAR ? ['style' => 'text-decoration: line-through; opacity: 0.55;'] : [])
                                        ->alignEnd(),
                                    // Qué pasó y, si no se entregó, por qué (obligatorio; "Otro" con la explicación).
                                    Group::make([
                                        ToggleButtons::make('entrega')
                                            ->hiddenLabel()
                                            ->options([
                                                CuentaCarga::ENTREGADA => 'Entregada',
                                                CuentaCarga::ANULAR    => 'No se entregó',
                                            ])
                                            ->colors([
                                                CuentaCarga::ENTREGADA => 'success',
                                                CuentaCarga::ANULAR    => 'danger',
                                            ])
                                            ->grouped()
                                            // Con devolución se entregó una parte: no se anula (AnularNoEntregado tampoco lo deja).
                                            ->disableOptionWhen(fn (string $value, Get $get): bool => $value === CuentaCarga::ANULAR && filled($get('devuelto')))
                                            ->helperText(fn (Get $get): ?string => filled($get('devuelto')) ? 'Tiene devolución: se entregó una parte, no se anula.' : null)
                                            ->required()
                                            ->live(),
                                        Select::make('motivo_no_entrega')
                                            ->label('¿Por qué no se entregó?')
                                            ->hiddenLabel()
                                            ->placeholder('¿Por qué no se entregó?')
                                            ->options(MotivoNoEntrega::opciones())
                                            ->visible(fn (Get $get): bool => $get('entrega') === CuentaCarga::ANULAR)
                                            ->required(fn (Get $get): bool => $get('entrega') === CuentaCarga::ANULAR)
                                            ->validationMessages(['required' => 'Escoja por qué no se entregó.'])
                                            ->live(),
                                        TextInput::make('nota_no_entrega')
                                            ->label('Explicación')
                                            ->hiddenLabel()
                                            ->placeholder('Explique por qué no se entregó')
                                            ->maxLength(150)
                                            ->visible(fn (Get $get): bool => self::pideExplicacion($get))
                                            ->required(fn (Get $get): bool => self::pideExplicacion($get))
                                            ->validationMessages(['required' => 'Explique por qué no se entregó.']),
                                    ]),
                                ]),
                            // Lo que se dio del camión en cambios tiene que haberle faltado a otro cliente.
                            View::make('filament.cargas.cambios-del-camion')
                                ->viewData(fn (): array => ['filas' => CambiosDelCamion::sinCuadrar($this->carga())]),
                        ]),

                    Section::make('Órdenes de cambio que iban')
                        ->description(fn (): string => 'Lo que se le debía a cada cliente por un cambio por cambio. Todas vienen como entregadas: cambie solo las que no se entregaron '.($this->carga()->manifiesto_id === null && ! $this->carga()->esSalida() ? '(regresan a la bodega y vuelven a Por imprimir).' : '(siguen apartadas y pasan al manifiesto de hoy).'))
                        ->icon(Heroicon::OutlinedArrowsRightLeft)
                        ->compact()
                        ->visible(fn (): bool => $this->carga()->cambios()->where('estado', EntregaFactura::EnRuta->value)->exists())
                        ->schema([
                            Repeater::make('cambios')
                                ->hiddenLabel()
                                ->addable(false)
                                ->deletable(false)
                                ->reorderable(false)
                                ->table([
                                    TableColumn::make('Cliente'),
                                    TableColumn::make('Qué se le llevaba'),
                                    TableColumn::make('Qué pasó'),
                                ])
                                ->schema([
                                    Hidden::make('id'),
                                    Hidden::make('cliente'),
                                    Hidden::make('detalle'),
                                    Hidden::make('lleva'),
                                    TextEntry::make('ver_cliente')
                                        ->hiddenLabel()
                                        ->state(fn (Get $get): string => (string) $get('cliente'))
                                        ->helperText(fn (Get $get): string => (string) $get('detalle'))
                                        ->weight(FontWeight::SemiBold),
                                    TextEntry::make('ver_lleva')
                                        ->hiddenLabel()
                                        ->state(fn (Get $get): string => (string) $get('lleva')),
                                    ToggleButtons::make('entrega')
                                        ->hiddenLabel()
                                        ->options([
                                            CuentaCarga::ENTREGADA  => 'Entregado',
                                            CuentaCarga::OTRA_CARGA => 'No se entregó',
                                        ])
                                        ->colors([
                                            CuentaCarga::ENTREGADA  => 'success',
                                            CuentaCarga::OTRA_CARGA => 'warning',
                                        ])
                                        ->grouped()
                                        ->required(),
                                ]),
                        ]),
                ])->columnSpan(['default' => 1, 'xl' => 2]),

                Group::make([
                    // Al lado de las facturas, todo lo del dinero (2026-12-10): ya no hay que bajar al final de la lista.
                    Section::make(self::paso(2, 'Lo que trajo'))
                        ->compact()
                        ->columns(['default' => 1, 'sm' => 2])
                        ->schema([
                            TextInput::make('efectivo')
                                ->label('Efectivo')
                                ->prefix('L')
                                // Con separador de miles mientras escribe (50,342.86).
                                ->mask(RawJs::make('$money($input)'))
                                ->stripCharacters(',')
                                ->numeric()
                                ->minValue(0)
                                ->placeholder('0.00')
                                ->required()
                                ->validationMessages(['required' => 'Anote el efectivo que trajo (0 si no trajo).'])
                                ->helperText('Lo que contó en caja.')
                                ->hintAction(
                                    Action::make('loJusto')
                                        ->label(fn (): string => 'Lo justo: '.lempiras($this->loJusto()))
                                        ->icon(Heroicon::OutlinedCheckCircle)
                                        ->tooltip('Pone lo que le toca traer en efectivo: lo que debía traer menos los cheques y las transferencias.')
                                        ->visible(fn (): bool => $this->loJusto() > 0)
                                        ->action(function (Set $set): void {
                                            $set('efectivo', number_format($this->loJusto(), 2));
                                        }),
                                )
                                ->columnSpanFull()
                                ->live(debounce: 600),
                            // Debajo del efectivo: solo cuánto fue cada cheque y cada transferencia.
                            $this->pagos('cheques', 'Cheques', 'Agregar cheque'),
                            $this->pagos('transferencias', 'Transferencias', 'Agregar transferencia'),
                        ]),

                    Section::make(self::paso(3, 'Cuadre y liquidar'))
                        ->compact()
                        ->schema([
                            View::make('filament.cargas.cuadre')
                                ->viewData(fn (): array => [
                                    'c'            => $this->cuenta(),
                                    'devoluciones' => $this->devoluciones(),
                                    'noEntregadas' => $this->conteoFacturas()['no'],
                                ]),
                            // Falta o sobra L 1.00 o más: por qué (queda en la liquidación y en la bitácora).
                            Radio::make('motivo')
                                ->label(fn (): string => $this->cuenta()['diferencia'] < 0 ? '¿Por qué falta?' : '¿Por qué sobra?')
                                ->options(fn (): array => MotivoDiferencia::opciones($this->cuenta()['diferencia']))
                                ->descriptions(fn (): array => MotivoDiferencia::descripciones($this->cuenta()['diferencia']))
                                ->visible(fn (): bool => $this->pideMotivo())
                                ->required(fn (): bool => $this->pideMotivo())
                                ->validationMessages([
                                    'required' => 'Escoja por qué falta o sobra.',
                                    'in'       => 'Escoja por qué falta o sobra.',
                                ]),
                            Textarea::make('nota')
                                ->label(fn (): string => $this->pideMotivo() ? 'Explíquelo' : 'Nota')
                                ->rows(2)
                                ->placeholder(fn (): string => $this->pideMotivo() ? 'Qué cliente, cuánto, cuándo lo paga…' : 'Opcional')
                                ->helperText(fn (): ?string => $this->pideMotivo() ? 'Queda en la liquidación y en la bitácora del manifiesto, con su nombre y la hora.' : null)
                                ->required(fn (): bool => $this->pideMotivo())
                                ->validationMessages(['required' => 'Explique qué pasó: queda en la liquidación.'])
                                ->maxLength(1000),
                            Actions::make([$this->accionLiquidar()])->fullWidth(),
                        ]),
                ])
                    // En pantalla ancha lo que trajo y el cuadre acompañan mientras se baja por las facturas
                    // (si no caben en la pantalla, se bajan aparte).
                    ->extraAttributes(['style' => 'position: sticky; top: 5rem; max-height: calc(100vh - 6rem); overflow-y: auto;'])
                    ->columnSpan(['default' => 1, 'xl' => 1]),
            ]);
    }

    /**
     * "Devolución" de una factura de la carga (el botón de su fila). Lo de
     * crédito se descuenta del cuadre y en la fila queda anotada.
     */
    public function devolucionAction(): Action
    {
        return DevolucionAction::deLaCarga($this->carga())
            // La que se marcó «No se entregó» se anula: no lleva devolución.
            ->disabled(fn (array $arguments): bool => $this->marcadaNoSeEntrego($arguments['factura'] ?? null))
            ->after(function (): void {
                $this->cuenta = null;
                $devueltas = $this->devueltas();
                $facturas = is_array($this->data['facturas'] ?? null) ? $this->data['facturas'] : [];

                foreach ($facturas as $clave => $fila) {
                    if (is_array($fila) && is_numeric($fila['id'] ?? null)) {
                        $this->data['facturas'][$clave]['devuelto'] = $devueltas[(int) $fila['id']] ?? '';
                    }
                }
            });
    }

    /**
     * "Liquidar": primero revisa el formulario; luego confirma con el resultado.
     */
    private function accionLiquidar(): Action
    {
        return Action::make('liquidar')
            ->label(fn (): string => $this->textoDelBoton())
            ->color(fn (): string => $this->colorDelBoton())
            ->icon(Heroicon::OutlinedCheckCircle)
            ->size('lg')
            ->mountUsing(fn () => $this->form->validate())
            ->requiresConfirmation()
            ->modalIcon(Heroicon::OutlinedBanknotes)
            ->modalHeading(fn (): string => 'Liquidar '.$this->carga()->nombre())
            ->modalDescription(fn (): string => $this->resumen())
            ->modalSubmitActionLabel('Sí, liquidar')
            ->action(fn () => $this->liquidar());
    }

    public function liquidar(): void
    {
        $carga = $this->carga();
        $usuario = Acceso::usuario() ?? abort(403);
        $this->form->validate();

        // Lo que se imprime del manifiesto entra solo a la liquidación: si entró algo mientras se liquidaba, que se vea antes de guardar.
        $nuevas = $carga->renglones()
            ->whereNotIn('factura_id', array_keys(self::decisiones($this->data['facturas'] ?? [])))
            ->whereHas('factura', fn (Builder $q): Builder => $q->where('estado', EstadoFactura::Vigente))
            ->count();

        if ($nuevas > 0) {
            Notification::make()
                ->title($nuevas === 1
                    ? 'Se imprimió 1 factura del manifiesto mientras liquidaba: vuelva a abrir la liquidación para que se vea.'
                    : "Se imprimieron {$nuevas} facturas del manifiesto mientras liquidaba: vuelva a abrir la liquidación para que se vean.")
                ->warning()
                ->send();

            return;
        }

        // Los pedidos que no se imprimieron (no salieron) pasan al manifiesto que sigue: se avisa a cuál.
        $manifiesto = $carga->esDeUnVendedor() ? null : $carga->manifiesto;
        $noSalieron = $manifiesto === null ? [] : LiquidacionDelManifiesto::pedidosSinImprimir($manifiesto)->pluck('id')->all();

        try {
            $carga = app(LiquidarCarga::class)->ejecutar($carga, $this->datos(), $usuario);
        } catch (ReglaNegocioException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        $pasaron = $noSalieron === [] ? null : Pedido::query()->whereKey($noSalieron)->with('manifiesto:id,codigo')->first()?->manifiesto?->codigo;

        Notification::make()
            ->title("{$carga->nombre()} liquidado: ".mb_strtolower($carga->diferenciaTexto()))
            ->body($noSalieron === [] ? null : (count($noSalieron) === 1 ? '1 pedido no se imprimió: pasa al ' : count($noSalieron).' pedidos no se imprimieron: pasan al ').($pasaron ?? 'manifiesto que sigue').'.')
            ->success()
            ->send();

        $this->redirect(CargaResource::getUrl('view', ['record' => $carga]));
    }

    /**
     * El cuadre con lo que va en el formulario.
     *
     * @return array{facturas: int, entregadas: int, salio: float, entregado: float, credito: float, no_entregado: float, anuladas: float, devuelto: float, debe_traer: float, efectivo: float, cheques: float, transferencias: float, trajo: float, diferencia: float}
     */
    public function cuenta(): array
    {
        $datos = $this->datos();
        $clave = serialize([$datos['entregas'], $datos['efectivo'], $datos['cheques'], $datos['transferencias']]);

        if ($this->cuentaDe !== $clave || $this->cuenta === null) {
            $this->cuentaDe = $clave;
            $this->cuenta = CuentaCarga::de(
                $this->carga(),
                $datos['entregas'],
                $datos['efectivo'],
                array_map(fn (array $pago): float => $pago['monto'], $datos['cheques']),
                array_map(fn (array $pago): float => $pago['monto'], $datos['transferencias']),
            );
        }

        return $this->cuenta;
    }

    /**
     * Si ya anotó el efectivo (aunque sea 0): antes, el cuadre todavía no dice nada.
     */
    private function conEfectivo(): bool
    {
        return self::monto($this->data['efectivo'] ?? null) !== null;
    }

    /**
     * Un monto del formulario, con o sin separador de miles ("50,342.86"); null si no es un número.
     */
    private static function monto(mixed $valor): ?float
    {
        if (is_string($valor)) {
            $valor = str_replace(',', '', trim($valor));
        }

        return is_numeric($valor) ? (float) $valor : null;
    }

    /**
     * Si la fila de la factura está marcada «No se entregó».
     *
     * @param array<mixed> $fila
     */
    private static function noSeEntrego(array $fila): bool
    {
        return ($fila['entrega'] ?? null) === CuentaCarga::ANULAR;
    }

    /**
     * Si esa factura está marcada «No se entregó» en el formulario.
     */
    private function marcadaNoSeEntrego(mixed $facturaId): bool
    {
        foreach (is_array($this->data['facturas'] ?? null) ? $this->data['facturas'] : [] as $fila) {
            if (is_array($fila) && is_numeric($fila['id'] ?? null) && is_numeric($facturaId) && (int) $fila['id'] === (int) $facturaId) {
                return self::noSeEntrego($fila);
            }
        }

        return false;
    }

    /**
     * Cuántas facturas van entregadas, cuántas no y cuántas tienen devolución.
     *
     * @return array{entregadas: int, no: int, conDevolucion: int}
     */
    private function conteoFacturas(): array
    {
        $conteo = ['entregadas' => 0, 'no' => 0, 'conDevolucion' => 0];

        foreach (is_array($this->data['facturas'] ?? null) ? $this->data['facturas'] : [] as $fila) {
            if (! is_array($fila)) {
                continue;
            }

            $conteo[self::noSeEntrego($fila) ? 'no' : 'entregadas']++;
            $conteo['conDevolucion'] += filled($fila['devuelto'] ?? null) ? 1 : 0;
        }

        return $conteo;
    }

    /**
     * El título de cada paso, con su número en un círculo: «① Lo que trajo».
     */
    private static function paso(int $numero, string $titulo): Htmlable
    {
        return new HtmlString(
            '<span aria-hidden="true" style="display: inline-flex; align-items: center; justify-content: center; width: 1.6rem; height: 1.6rem; margin-inline-end: 0.5rem; border-radius: 9999px; background: var(--primary-600); color: #fff; font-size: 0.85rem; font-weight: 700; vertical-align: middle;">'.$numero.'</span>'.e($titulo),
        );
    }

    /**
     * Con el efectivo anotado, falta o sobra L 1.00 o más: hay que decir por qué.
     */
    private function pideMotivo(): bool
    {
        return $this->conEfectivo() && CuentaCarga::pideMotivo($this->cuenta()['diferencia']);
    }

    /**
     * Lo que le toca traer en efectivo: lo que debía traer menos los cheques y las transferencias.
     */
    private function loJusto(): float
    {
        $c = $this->cuenta();

        return round(max(0.0, $c['debe_traer'] - $c['cheques'] - $c['transferencias']), 2);
    }

    /**
     * "Liquidar", "Liquidar con redondeo de 69 centavos", "Liquidar con
     * faltante de L. 120.00" o "Liquidar con sobrante de L. 50.00".
     */
    private function textoDelBoton(): string
    {
        $diferencia = $this->cuenta()['diferencia'];

        if (! $this->conEfectivo()) {
            return 'Liquidar';
        }

        return match (CuentaCarga::tipo($diferencia)) {
            CuentaCarga::CUADRA     => 'Liquidar',
            CuentaCarga::REDONDEADA => 'Liquidar con redondeo de '.CuentaCarga::centavos($diferencia),
            CuentaCarga::FALTA      => 'Liquidar con faltante de '.lempiras(abs($diferencia)),
            default                 => 'Liquidar con sobrante de '.lempiras($diferencia),
        };
    }

    /**
     * Rojo si se liquida con faltante, amarillo con sobrante.
     */
    private function colorDelBoton(): string
    {
        if (! $this->conEfectivo()) {
            return 'primary';
        }

        return match (CuentaCarga::tipo($this->cuenta()['diferencia'])) {
            CuentaCarga::FALTA => 'danger',
            CuentaCarga::SOBRA => 'warning',
            default            => 'primary',
        };
    }

    /**
     * Lo del formulario, como lo pide LiquidarCarga.
     *
     * @return array{entregas: array<int, string>, no_entregas: array<int, array{motivo: string|null, nota: string|null}>, cambios: array<int, string>, efectivo: float, cheques: list<array{factura_id: int|null, banco: string|null, referencia: string|null, monto: float}>, transferencias: list<array{factura_id: int|null, banco: string|null, referencia: string|null, monto: float}>, motivo: string|null, nota: string|null}
     */
    private function datos(): array
    {
        $entregas = self::decisiones($this->data['facturas'] ?? []);

        $efectivo = $this->data['efectivo'] ?? null;
        $motivo = $this->data['motivo'] ?? null;
        $nota = $this->data['nota'] ?? null;

        return [
            'entregas'       => $entregas,
            'no_entregas'    => self::noEntregas($this->data['facturas'] ?? []),
            'cambios'        => self::decisiones($this->data['cambios'] ?? []),
            'efectivo'       => self::monto($efectivo) ?? 0.0,
            'cheques'        => self::listaDePagos($this->data['cheques'] ?? []),
            'transferencias' => self::listaDePagos($this->data['transferencias'] ?? []),
            'motivo'         => is_string($motivo) ? $motivo : null,
            'nota'           => is_string($nota) ? $nota : null,
        ];
    }

    /**
     * Qué pasó con cada factura o cambio: [id => entregada | anular (factura) | otra_carga (cambio)].
     *
     * @return array<int, string>
     */
    private static function decisiones(mixed $filas): array
    {
        $decisiones = [];

        foreach (is_array($filas) ? $filas : [] as $fila) {
            if (is_array($fila) && is_numeric($fila['id'] ?? null)) {
                $decisiones[(int) $fila['id']] = is_string($fila['entrega'] ?? null) ? $fila['entrega'] : CuentaCarga::ENTREGADA;
            }
        }

        return $decisiones;
    }

    /**
     * Por qué no se entregó cada factura que se marcó así: [id => motivo y explicación].
     *
     * @return array<int, array{motivo: string|null, nota: string|null}>
     */
    private static function noEntregas(mixed $filas): array
    {
        $porQue = [];

        foreach (is_array($filas) ? $filas : [] as $fila) {
            if (is_array($fila) && is_numeric($fila['id'] ?? null) && ($fila['entrega'] ?? null) === CuentaCarga::ANULAR) {
                $porQue[(int) $fila['id']] = [
                    'motivo' => is_string($fila['motivo_no_entrega'] ?? null) ? $fila['motivo_no_entrega'] : null,
                    'nota'   => is_string($fila['nota_no_entrega'] ?? null) ? $fila['nota_no_entrega'] : null,
                ];
            }
        }

        return $porQue;
    }

    /**
     * La fila no se entregó por "Otro": hay que explicarlo.
     */
    private static function pideExplicacion(Get $get): bool
    {
        return $get('entrega') === CuentaCarga::ANULAR && $get('motivo_no_entrega') === MotivoNoEntrega::Otro->value;
    }

    /**
     * Los renglones de cheques o transferencias con monto.
     *
     * @return list<array{factura_id: int|null, banco: string|null, referencia: string|null, monto: float}>
     */
    private static function listaDePagos(mixed $filas): array
    {
        $pagos = [];

        foreach (is_array($filas) ? $filas : [] as $fila) {
            $monto = is_array($fila) ? self::monto($fila['monto'] ?? null) : null;

            if (! is_array($fila) || $monto === null) {
                continue;
            }

            $pagos[] = [
                'factura_id' => is_numeric($fila['factura_id'] ?? null) ? (int) $fila['factura_id'] : null,
                'banco'      => is_string($fila['banco'] ?? null) ? $fila['banco'] : null,
                'referencia' => is_string($fila['referencia'] ?? null) ? $fila['referencia'] : null,
                'monto'      => $monto,
            ];
        }

        return $pagos;
    }

    /**
     * "Debía traer L 1,250.00 y trajo L 1,250.00: cuadra. 1 factura no se
     * entregó y se anula (lo que llevaba regresa a la bodega). Después ya no
     * se puede cambiar."
     */
    private function resumen(): string
    {
        $c = $this->cuenta();
        $entregas = array_count_values($this->datos()['entregas']);
        $anular = $entregas[CuentaCarga::ANULAR] ?? 0;

        $partes = ['Debía traer '.lempiras($c['debe_traer']).' y trajo '.lempiras($c['trajo']).': '.mb_strtolower(CuentaCarga::texto($c['diferencia'])).'.'];
        $motivo = MotivoDiferencia::tryFrom((string) $this->datos()['motivo']);

        if ($this->pideMotivo() && $motivo !== null) {
            $partes[] = 'Motivo: '.mb_strtolower($motivo->getLabel()).'.';
        }

        if ($anular > 0) {
            $partes[] = ($anular === 1 ? '1 factura no se entregó y se anula' : "{$anular} facturas no se entregaron y se anulan").' (lo que llevaban regresa a la bodega).';
            $partes[] = 'Guarde el original y las copias '.($anular === 1 ? 'de esa factura' : 'de esas facturas').', marcados ANULADA.';
        }

        $cambios = array_count_values($this->datos()['cambios']);
        $sinEntregar = $cambios[CuentaCarga::OTRA_CARGA] ?? 0;
        $entregados = $cambios[CuentaCarga::ENTREGADA] ?? 0;

        if ($entregados + $sinEntregar > 0) {
            $siguiente = $this->carga()->manifiesto_id === null && ! $this->carga()->esSalida() ? 'regresa a la bodega' : 'pasa al manifiesto de hoy';
            $partes[] = ($entregados === 1 ? '1 orden de cambio entregada' : "{$entregados} órdenes de cambio entregadas")
                .($sinEntregar === 0 ? '.' : ($sinEntregar === 1 ? "; 1 no se entregó: {$siguiente}." : "; {$sinEntregar} no se entregaron: ".str_replace(['regresa', 'pasa'], ['regresan', 'pasan'], $siguiente).'.'));
        }

        if (CambiosDelCamion::sinCuadrar($this->carga()) !== []) {
            $partes[] = 'Ojo: lo que se dio del camión en cambios no cuadra con lo que se anotó que les faltó a otros clientes (vea el aviso debajo de las facturas).';
        }

        $partes[] = 'Después ya no se puede cambiar.';

        return implode(' ', $partes);
    }

    /**
     * Las devoluciones con crédito que se registraron en la ruta (se descuentan).
     *
     * @return list<string>
     */
    private function devoluciones(): array
    {
        return $this->carga()->devoluciones()
            ->where('tipo', TipoDevolucion::Credito->value)
            ->with('factura')
            ->orderBy('id')
            ->get()
            ->map(fn (Devolucion $devolucion): string => $devolucion->numero.($devolucion->factura !== null ? ' · factura '.HojaDeCarga::corto($devolucion->factura->numero) : '').' · '.lempiras($devolucion->total))
            ->values()
            ->all();
    }

    /**
     * Cheques o transferencias: una fila por cada uno, solo con cuánto fue
     * (2026-12-07, pedido del cliente: "solo que diga cuánto fue en cada una").
     */
    private function pagos(string $nombre, string $titulo, string $agregar): Repeater
    {
        return Repeater::make($nombre)
            ->label($titulo)
            ->table([
                TableColumn::make('Cuánto fue')->markAsRequired(),
            ])
            ->schema([
                TextInput::make('monto')
                    ->hiddenLabel()
                    ->prefix('L')
                    ->mask(RawJs::make('$money($input)'))
                    ->stripCharacters(',')
                    ->numeric()
                    ->minValue(0.01)
                    ->required()
                    ->live(debounce: 600),
            ])
            ->defaultItems(0)
            ->addActionLabel($agregar)
            ->addActionAlignment(Alignment::Start)
            ->reorderable(false)
            ->live();
    }

    /**
     * Una fila por cada factura vigente de la liquidación (las anuladas no
     * se cobran: al corregir el pedido va la que la sustituye).
     *
     * @return list<array<string, mixed>>
     */
    private function filas(): array
    {
        $carga = $this->carga();
        $carga->load(['renglones.factura.pedido.cliente.municipio', 'renglones.factura.pedido.vendedor', 'renglones.factura.pedido.ruta.bodega']);
        $devueltas = $this->devueltas();
        $filas = [];

        /** @var CargaFactura $renglon */
        foreach ($carga->renglones as $renglon) {
            $factura = $renglon->factura;

            if ($factura->estaAnulada()) {
                continue;
            }

            $municipio = $factura->pedido->cliente->municipio?->nombre;
            $ruta = $factura->pedido->ruta?->codigo();

            $filas[] = [
                'id'                => $factura->id,
                'corto'             => HojaDeCarga::corto($factura->numero),
                'cliente'           => $factura->cliente_nombre,
                'detalle'           => ($factura->a_credito ? 'A CRÉDITO (no se cobra) · ' : '').($ruta !== null ? $ruta.' · ' : '').($municipio !== null ? $municipio.' · ' : '').'vendió '.$factura->pedido->vendedor->name,
                'devuelto'          => $devueltas[$factura->id] ?? '',
                'monto'             => $factura->total,
                'entrega'           => CuentaCarga::ENTREGADA,
                'motivo_no_entrega' => null,
                'nota_no_entrega'   => null,
            ];
        }

        return $filas;
    }

    /**
     * Las devoluciones registradas de cada factura de la liquidación:
     * [factura_id => "· Devolución DEV-000012 (Crédito)"].
     *
     * @return array<int, string>
     */
    private function devueltas(): array
    {
        $porFactura = [];

        foreach ($this->carga()->devoluciones()->whereNotNull('factura_id')->orderBy('id')->get() as $devolucion) {
            $porFactura[(int) $devolucion->factura_id][] = $devolucion->numero.' ('.$devolucion->tipo->getLabel().')';
        }

        return array_map(fn (array $numeros): string => '· Devolución '.implode(', ', $numeros), $porFactura);
    }

    /**
     * Una fila por cada orden de cambio que va.
     *
     * @return list<array<string, mixed>>
     */
    private function filasDeCambios(): array
    {
        $filas = [];

        /** @var CargaReposicion $renglon */
        foreach ($this->carga()->cambios()->where('estado', EntregaFactura::EnRuta->value)->with(array_map(fn (string $relacion): string => 'reposicion.'.$relacion, Reposiciones::DATOS))->get() as $renglon) {
            $cambio = $renglon->reposicion;
            $municipio = $cambio->cliente->municipio?->nombre;

            $filas[] = [
                'id'      => $cambio->id,
                'cliente' => $cambio->cliente->nombre,
                'detalle' => implode(' · ', array_filter([$cambio->deRuta(), $municipio, $cambio->numero, $cambio->devolucion->numero])),
                'lleva'   => $cambio->texto(),
                'entrega' => CuentaCarga::ENTREGADA,
            ];
        }

        return $filas;
    }

    public function carga(): Carga
    {
        $carga = $this->getRecord();
        abort_unless($carga instanceof Carga, 404);

        return $carga;
    }
}
