<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pedidos\Pages;

use App\Domain\Cargas\HojaDeCarga;
use App\Domain\Cargas\LiquidacionDelManifiesto;
use App\Domain\Devoluciones\OrdenesDeCambio;
use App\Domain\Devoluciones\Reposiciones;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Facturacion\DiasDeFacturacion;
use App\Domain\Facturacion\FiltroDeCuadros;
use App\Domain\Facturacion\ResumenDelDia;
use App\Domain\Pedidos\SalenHoy;
use App\Domain\Reportes\Sublista;
use App\Enums\EstadoPedido;
use App\Enums\FormatoFactura;
use App\Enums\ModoImpresion;
use App\Filament\Resources\Cargas\CargaResource;
use App\Filament\Resources\Pedidos\Actions\ImprimirPedidoAction;
use App\Filament\Resources\Pedidos\Actions\ReimprimirAction;
use App\Filament\Resources\Pedidos\Actions\ValidarVariosAction;
use App\Filament\Resources\Pedidos\Pages\Concerns\ConSalidas;
use App\Filament\Resources\Pedidos\PedidoResource;
use App\Filament\Support\Acceso;
use App\Filament\Support\HojasDelManifiesto;
use App\Filament\Support\VistaImpresion;
use App\Http\Controllers\ManifiestoController;
use App\Models\Bodega;
use App\Models\Carga;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\Ruta;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View as Hoja;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

/**
 * Pedidos en tarjetas, con una pestaña por paso: Pendiente · Validado ·
 * Impreso · Liquidado (Impreso, los que faltan de liquidar; Liquidado, los
 * que ya se entregaron) · Anulado · Todos. Las cuatro primeras se ven de
 * entrada por manifiesto (resources/views/filament/pedidos/por-dia.blade.php):
 * un cuadro por manifiesto (los pedidos de un día de una bodega,
 * MAN-COP-00012, DiasDeFacturacion):
 *
 *  - Pendiente: sus hojas (hojasManifiesto: las sublistas y el resumen de
 *    esos pedidos) y Validar los N (validarManifiesto).
 *  - Validado: sus hojas (de esos pedidos) e Imprimir las N
 *    (imprimirManifiesto).
 *  - Impreso: cuántas facturas, con qué números y por cuánto, sus hojas
 *    (sublistas y resumen de las facturas), Reimprimir (reimprimirManifiesto:
 *    escoger cuáles, con la vista previa; salen como copia) y Liquidar
 *    (liquidarManifiesto: abre su liquidación, un solo cuadre para todo el
 *    manifiesto; ya no se carga el camión en el sistema).
 *  - Liquidado: el cuadre de cada uno, sus hojas, Reimprimir (lo mismo que
 *    en Impreso, con las facturas que se entregaron; 2026-12-10) y Ver
 *    liquidación.
 *
 * En las cuatro, administración y super admin ven además la bitácora del
 * manifiesto (lo que se hizo en él y quién; App\Models\Bitacora).
 *
 * En Pendiente y Validado, «Salen hoy» (2026-12-19): el encargado marca lo
 * que sale hoy en el camión (lo levantado hoy y lo atrasado, de cualquier
 * vendedor) y pasa al manifiesto que sale hoy, para liquidarlo junto
 * (App\Domain\Pedidos\SalenHoy).
 *
 * En Impreso, las salidas (2026-12-19, ConSalidas): «Nueva salida» escoge
 * las facturas impresas que van en el camión (de uno o varios manifiestos)
 * y cada salida en ruta trae Hojas, Cambiar facturas y Liquidar.
 *
 * "Uno por uno" vuelve a las tarjetas de cada pedido (?vista=lista); en
 * Impreso y en Liquidado trae arriba Reimprimir, con las que se ven.
 */
class ListPedidos extends ListRecords
{
    use ConSalidas;

    /** Pestañas que se ven por manifiesto. */
    private const POR_MANIFIESTO = [EstadoPedido::Pendiente->value, EstadoPedido::PorImprimir->value, EstadoPedido::Impreso->value, self::LIQUIDADO];

    /**
     * Pestaña de los impresos que ya se entregaron (su manifiesto se
     * liquidó). En Impreso quedan los que faltan de liquidar. El pedido sigue
     * Impreso: es solo para verlos aparte.
     */
    public const LIQUIDADO = 'liquidado';

    /** Cuadros que se ven de entrada; "Ver más" suma otros tantos. */
    private const CUADROS = 12;

    protected static string $resource = PedidoResource::class;

    /** Pendiente, Validado, Impreso y Liquidado: null = por manifiesto; 'lista' = una tarjeta por pedido. */
    #[Url(as: 'vista')]
    public ?string $vista = null;

    /** Filtro de los cuadros (FiltroDeCuadros): la bodega, solo administración. */
    #[Url(as: 'bodega')]
    public ?string $bodegaDeCuadros = null;

    /**
     * Las rutas, una o varias (en Pendiente y Validado, la que cada pedido va
     * a llevar al facturar). Ninguna = todas.
     *
     * @var list<string>|string|null
     */
    #[Url(as: 'ruta')]
    public array|string|null $rutaDeCuadros = [];

    /**
     * Los vendedores, uno o varios. Ninguno = todos.
     *
     * @var list<string>|string|null
     */
    #[Url(as: 'vendedor')]
    public array|string|null $vendedorDeCuadros = [];

    public int $cuadros = self::CUADROS;

    /** @var list<int>|null */
    private ?array $idsPorImprimir = null;

    /** @var list<int>|null */
    private ?array $idsPendientes = null;

    /** @var list<int>|null */
    private ?array $idsImpresos = null;

    /** @var array{cuales: string, ordenes: list<array<string, mixed>>, imprime: bool}|null */
    private ?array $ordenes = null;

    /**
     * Los manifiestos ya buscados en esta petición (los modales los piden varias veces).
     *
     * @var array<int, Manifiesto|null>
     */
    private array $manifiestos = [];

    /** @var array{bodegas: array<int, string>, rutas: array<int, string>, vendedores: array<int, string>}|null */
    private ?array $opcionesDeCuadros = null;

    /** @var Collection<int, Pedido>|null */
    private ?Collection $paraSalirHoy = null;

    protected function getHeaderActions(): array
    {
        return [
            // En la pestaña Validado: todos los que se ven (con filtros y búsqueda), uno por página.
            Action::make('imprimirTodos')
                ->label(fn (): string => 'Imprimir todos ('.count($this->idsPorImprimir()).')')
                ->icon(Heroicon::OutlinedPrinter)
                ->color('info')
                ->requiresConfirmation()
                ->modalIcon(Heroicon::OutlinedPrinter)
                ->modalHeading(fn (): string => 'Imprimir '.count($this->idsPorImprimir()).' factura(s)')
                ->modalDescription('Salen como original, una por página, con los filtros y la búsqueda que tiene puestos. Si otra persona ya imprimió alguno, se salta.')
                ->modalSubmitActionLabel('Imprimir')
                ->fillForm(fn (): array => ['papel' => FormatoFactura::delUsuario(Acceso::usuario())->value])
                ->schema([ImprimirPedidoAction::campoPapel()])
                ->action(function (array $data): void {
                    ImprimirPedidoAction::ejecutar($this, $this->idsPorImprimir(), ModoImpresion::Originales, ImprimirPedidoAction::papel($data['papel'] ?? null));
                })
                ->visible(fn (): bool => $this->activeTab === EstadoPedido::PorImprimir->value && $this->idsPorImprimir() !== []),
            // En "Uno por uno" de Impreso y de Liquidado: escoger cuáles de las que se ven (con filtros y búsqueda) salen otra vez, como copia.
            ReimprimirAction::modal(Action::make('reimprimirTodos'), fn (): array => $this->idsImpresos())
                ->color('primary')
                ->outlined()
                ->modalHeading('Reimprimir facturas')
                ->modalDescription(fn (): string => 'Las que se ven, con los filtros y la búsqueda que tiene puestos · '.$this->facturasImpresas(count($this->idsImpresos())))
                ->visible(fn (): bool => in_array($this->activeTab, [EstadoPedido::Impreso->value, self::LIQUIDADO], true) && ! $this->esPorManifiesto() && $this->idsImpresos() !== []),
            // En Impreso: el encargado marca lo que sale hoy (lo de hoy y lo atrasado) y pasa al manifiesto que sale hoy.
            Action::make('salenHoy')
                ->label('Salen hoy')
                ->icon(Heroicon::OutlinedTruck)
                ->color('warning')
                ->modalIcon(Heroicon::OutlinedTruck)
                ->modalHeading('¿Qué sale hoy?')
                ->modalDescription(fn (): string => $this->descripcionDeSalenHoy())
                ->modalSubmitActionLabel('Salen hoy')
                ->modalWidth(Width::TwoExtraLarge)
                ->schema(fn (): array => $this->camposDeSalenHoy())
                ->action(function (array $data): void {
                    $this->mandarHoy($data);
                })
                ->visible(fn (): bool => $this->activeTab === EstadoPedido::Impreso->value
                    && Acceso::puede('Validar:Pedido')
                    && $this->paraSalirHoy()->isNotEmpty()),
            // En la pestaña Pendiente: todos los que se ven (con filtros y búsqueda), del más viejo al más nuevo.
            ValidarVariosAction::modal(Action::make('validarTodos'))
                ->label(fn (): string => 'Validar todos ('.count($this->idsPendientes()).')')
                ->icon(Heroicon::OutlinedClipboardDocumentCheck)
                ->color('success')
                ->modalHeading(fn (): string => 'Validar los '.count($this->idsPendientes()).' pendientes')
                ->modalDescription('Van los que se ven, con los filtros y la búsqueda que tiene puestos.')
                ->schema(fn (): array => ValidarVariosAction::schema($this->idsPendientes()))
                ->action(function (array $data): void {
                    ValidarVariosAction::ejecutar($this->idsPendientes(), $data);
                })
                ->visible(fn (): bool => $this->activeTab === EstadoPedido::Pendiente->value && $this->idsPendientes() !== []),
            // Lo que se regala aparte de las promociones: a nombre del vendedor de bonificaciones, todo en L 0.00.
            Action::make('bonificacionExtra')
                ->label('Bonificación extra')
                ->icon(Heroicon::OutlinedGift)
                ->color('gray')
                ->url(fn (): string => PedidoResource::getUrl('bonificacion-extra'))
                ->visible(fn (): bool => CreateBonificacionExtra::canAccess()),
            // En Impreso: escoger las facturas que van en el camión (ConSalidas).
            $this->nuevaSalidaAccion(),
            // En el celular, junto a otro botón, solo el + (filament/pedidos/estilos-movil).
            CreateAction::make()
                ->label('Nueva preventa')
                ->icon(Heroicon::OutlinedPlus)
                ->extraAttributes(['class' => 'pf-nueva']),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                // Las pestañas a todo lo ancho, parejas y con su ícono (filament/pedidos/pestanas).
                $this->getTabsContentComponent()->extraAttributes(['class' => 'pd-pestanas']),
                View::make('filament.pedidos.pestanas'),
                View::make('filament.pedidos.ordenes-de-cambio')
                    ->viewData(fn (): array => $this->ordenesDeCambio())
                    ->visible(fn (): bool => $this->ordenesDeCambio()['ordenes'] !== []),
                // En Impreso: las salidas que van en ruta (ConSalidas).
                View::make('filament.pedidos.salidas')
                    ->viewData(fn (): array => $this->datosDeSalidas())
                    ->visible(fn (): bool => $this->datosDeSalidas()['salidas'] !== []),
                // En "Uno por uno" el cambio de vista va en la barra de la lista (filament/pedidos/barra-lista).
                View::make('filament.pedidos.por-dia')
                    ->viewData(fn (): array => $this->datosPorManifiesto())
                    ->visible(fn (): bool => $this->esPorManifiesto()),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_BEFORE),
                EmbeddedTable::make()
                    ->hidden(fn (): bool => $this->esPorManifiesto()),
                RenderHook::make(PanelsRenderHook::RESOURCE_PAGES_LIST_RECORDS_TABLE_AFTER),
            ]);
    }

    /**
     * Al cambiar de pestaña vuelve a verse por manifiesto, con los primeros
     * cuadros, y se quitan los filtros de manifiesto y "Facturada el".
     */
    public function updatedActiveTab(): void
    {
        parent::updatedActiveTab();

        $this->vista = null;
        $this->cuadros = self::CUADROS;

        if (isset($this->tableFilters['facturada']) || isset($this->tableFilters['manifiesto'])) {
            unset($this->tableFilters['facturada'], $this->tableFilters['manifiesto']);
            $this->updatedTableFilters();
        }
    }

    /**
     * Al cambiar la bodega del filtro, la ruta y el vendedor (que son de una
     * bodega) se quitan; con cualquier cambio vuelven los primeros cuadros.
     */
    public function updatedBodegaDeCuadros(): void
    {
        $this->rutaDeCuadros = [];
        $this->vendedorDeCuadros = [];
        $this->cuadros = self::CUADROS;
    }

    public function updatedRutaDeCuadros(): void
    {
        $this->cuadros = self::CUADROS;
    }

    public function updatedVendedorDeCuadros(): void
    {
        $this->cuadros = self::CUADROS;
    }

    public function quitarFiltroDeCuadros(): void
    {
        $this->bodegaDeCuadros = null;
        $this->rutaDeCuadros = [];
        $this->vendedorDeCuadros = [];
        $this->cuadros = self::CUADROS;
    }

    /**
     * Marca o quita una ruta o un vendedor del filtro de los cuadros: se
     * pueden escoger varios.
     */
    public function alternarFiltroDeCuadros(string $cual, int|string $id): void
    {
        if (! is_numeric($id)) {
            return;
        }

        if ($cual === 'ruta') {
            $this->rutaDeCuadros = self::alternar(self::idsDelFiltro($this->rutaDeCuadros), (int) $id);
        } elseif ($cual === 'vendedor') {
            $this->vendedorDeCuadros = self::alternar(self::idsDelFiltro($this->vendedorDeCuadros), (int) $id);
        }

        $this->cuadros = self::CUADROS;
    }

    /**
     * "Todas las rutas" o "Todos los vendedores": quita ese filtro.
     */
    public function quitarUnFiltroDeCuadros(string $cual): void
    {
        if ($cual === 'ruta') {
            $this->rutaDeCuadros = [];
        } elseif ($cual === 'vendedor') {
            $this->vendedorDeCuadros = [];
        }

        $this->cuadros = self::CUADROS;
    }

    public function masDias(): void
    {
        $this->cuadros = min($this->cuadros + self::CUADROS, 366);
    }

    /**
     * "Ver" de un cuadro: las tarjetas de ese manifiesto, con los filtros de
     * siempre (Manifiesto, y lo escogido arriba de los cuadros).
     */
    public function verManifiesto(int|string $manifiesto): void
    {
        if (! is_numeric($manifiesto) || ! $this->tieneVistaPorManifiesto()) {
            return;
        }

        $filtros = $this->tableFilters ?? [];
        $filtros['manifiesto'] = ['value' => (string) $manifiesto];
        unset($filtros['fecha'], $filtros['facturada']);

        // Lo escogido arriba de los cuadros pasa a los filtros de la tabla.
        $filtro = $this->filtroDeCuadros();

        if ($filtro->vendedores !== []) {
            $filtros['vendedor_id'] = ['values' => array_map(strval(...), $filtro->vendedores)];
        }

        if ($filtro->rutas !== []) {
            $filtros['ruta'] = ['values' => array_map(strval(...), $filtro->rutas)];
        }

        $this->tableFilters = $filtros;
        $this->vista = 'lista';
        $this->updatedTableFilters();
    }

    /**
     * "Imprimir las N" de un cuadro de Validado: todos los de ese manifiesto,
     * como original, una por página, después de ver cómo van a salir.
     */
    public function imprimirManifiestoAction(): Action
    {
        return ImprimirPedidoAction::conVistaPreviaDeVarias(
            Action::make('imprimirManifiesto')
                ->visible(fn (): bool => Acceso::puede('Validar:Pedido'))
                ->modalHeading(fn (array $arguments): string => $this->tituloDeImprimir($arguments))
                ->fillForm(fn (array $arguments): array => [
                    'ids'   => implode(',', $this->porImprimirDelManifiesto($arguments)),
                    'papel' => FormatoFactura::para(null, $this->manifiesto($arguments)?->bodega)->value,
                ])
                ->action(function (array $data, array $arguments): void {
                    ImprimirPedidoAction::ejecutar($this, $this->porImprimirDelManifiesto($arguments), ModoImpresion::Originales, ImprimirPedidoAction::papel($data['papel'] ?? null));
                }),
        );
    }

    /**
     * "Reimprimir" de un cuadro de Impreso o de Liquidado: escoger cuáles
     * facturas de ese manifiesto salen otra vez (como copia), viendo cómo
     * van a salir. En uno liquidado son las que se entregaron (las que no se
     * entregaron se anularon).
     */
    public function reimprimirManifiestoAction(): Action
    {
        return ReimprimirAction::modal(Action::make('reimprimirManifiesto'), fn (array $arguments): array => $this->impresosDelManifiesto($arguments))
            ->visible(fn (): bool => Acceso::puede('Validar:Pedido'))
            ->modalHeading(fn (array $arguments): string => $this->tituloDeReimprimir($arguments))
            ->modalDescription(fn (array $arguments): string => $this->subtituloDelManifiesto($arguments).' · '.$this->facturasImpresas(count($this->impresosDelManifiesto($arguments))));
    }

    /**
     * "Validar los N" de un cuadro de Pendiente: todos los de ese manifiesto,
     * del más viejo al más nuevo, como si se validara cada uno sin cambiar
     * nada (ValidarVariosAction).
     */
    public function validarManifiestoAction(): Action
    {
        return ValidarVariosAction::modal(Action::make('validarManifiesto'))
            ->visible(fn (): bool => Acceso::puede('Validar:Pedido'))
            ->modalHeading(fn (array $arguments): string => $this->tituloDeValidar($arguments))
            ->modalDescription(fn (array $arguments): string => $this->subtituloDelManifiesto($arguments))
            ->schema(fn (array $arguments): array => ValidarVariosAction::schema($this->pendientesDelManifiesto($arguments)))
            ->action(function (array $data, array $arguments): void {
                ValidarVariosAction::ejecutar($this->pendientesDelManifiesto($arguments), $data);
            });
    }

    /**
     * "Liquidar" de un cuadro de Impreso: abre la liquidación del manifiesto
     * (un solo cuadre: lo entregado, lo que no y el dinero). Si le faltan
     * pedidos por validar o imprimir, igual la abre: al liquidarlo pasan
     * solos al manifiesto que sigue. La de solo un vendedor sí pide que
     * estén impresos los suyos.
     */
    public function liquidarManifiestoAction(): Action
    {
        return Action::make('liquidarManifiesto')
            ->visible(fn (): bool => Gate::allows('create', Carga::class))
            ->action(function (array $arguments): void {
                $usuario = Acceso::usuario();
                $manifiesto = $this->manifiesto($arguments);

                if ($usuario === null || $manifiesto === null) {
                    Notification::make()->title('No se encontró el manifiesto')->danger()->send();

                    return;
                }

                // Con un solo vendedor escogido arriba, solo sus facturas.
                try {
                    $liquidacion = app(LiquidacionDelManifiesto::class)->preparar($manifiesto, $usuario, $this->filtroDeCuadros()->vendedorParaLiquidar());
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title($e->getMessage())->warning()->send();

                    return;
                }

                $this->redirect(CargaResource::getUrl('liquidar', ['record' => $liquidacion]));
            });
    }

    /**
     * "Imprimir" de una orden de cambio (o "Imprimir las N", argumento ids):
     * las marca impresas (salen de la bodega y van con el manifiesto de hoy)
     * y se imprimen sin salir de la página. En Impreso, "Reimprimir" saca una
     * copia.
     */
    public function imprimirCambiosAction(): Action
    {
        return Action::make('imprimirCambios')
            ->visible(fn (): bool => Acceso::puede('Validar:Pedido'))
            ->action(function (array $arguments): void {
                $usuario = Acceso::usuario();
                $ids = array_values(array_filter(array_map(intval(...), (array) ($arguments['ids'] ?? []))));

                if ($usuario === null || $ids === []) {
                    return;
                }

                try {
                    $impresas = app(OrdenesDeCambio::class)->imprimir($ids, $usuario);
                } catch (ReglaNegocioException $e) {
                    Notification::make()->title('No se imprimió')->body($e->getMessage())->danger()->send();

                    return;
                }

                if ($impresas === []) {
                    Notification::make()->title('No se encontró la orden de cambio')->danger()->send();

                    return;
                }

                $this->ordenes = null;
                $this->dispatch(ImprimirPedidoAction::EVENTO, url: route('cambios.imprimir', ['ids' => implode(',', $impresas)]));

                Notification::make()
                    ->title(count($impresas) === 1 ? 'Orden de cambio enviada a imprimir' : count($impresas).' órdenes de cambio enviadas a imprimir')
                    ->body('Van con el manifiesto de hoy: salen en sus hojas y el cliente firma al recibir.')
                    ->success()
                    ->send();
            });
    }

    /**
     * "Hojas" de un cuadro (argumento manifiesto): la sublista de productos,
     * la de facturas (de todo el manifiesto, de una ruta o de un vendedor) y
     * el resumen, en un modal con la hoja como papel y "Imprimir o guardar
     * PDF". En Impreso y Liquidado salen de las facturas; en Pendiente y
     * Validado, de esos pedidos, que todavía no tienen factura
     * (ManifiestoController, ?de=). Administración y super admin ven además
     * la bitácora.
     */
    public function hojasManifiestoAction(): Action
    {
        return Action::make('hojasManifiesto')
            ->visible(fn (): bool => $this->veHojas())
            ->modalHeading(function (array $arguments): string {
                $de = $this->sinFacturar();

                return 'Manifiesto '.($this->manifiesto($arguments)?->codigo ?? '').($de === null ? '' : ' · pedidos '.Sublista::estado($de));
            })
            ->modalDescription(function (array $arguments): string {
                $manifiesto = $this->manifiesto($arguments);
                $de = $this->sinFacturar();

                return ($manifiesto === null ? '' : mb_ucfirst(ResumenDelDia::fechaLarga($manifiesto->fecha->toDateString())).' · '.$manifiesto->bodega->nombre.'. ')
                    .($de === null ? '' : 'Todavía sin factura: salen los pedidos, cada uno en la ruta que va a llevar. ')
                    .'Escoja la hoja y de qué sacarla: todo el manifiesto, una ruta o un vendedor.'
                    .(Acceso::veTodo() ? ' En la bitácora, todo lo que se hizo en él y quién.' : '')
                    .' Para el PDF, en la ventana de imprimir escoja «Guardar como PDF».';
            })
            ->modalIcon(Heroicon::OutlinedDocumentText)
            ->modalWidth(Width::SevenExtraLarge)
            ->modalContent(function (array $arguments): Hoja {
                $manifiesto = $this->manifiesto($arguments) ?? abort(404);
                $usuario = Acceso::usuario() ?? abort(403);
                $hojas = $this->hojasDe($usuario, $manifiesto);

                return view('filament.reportes.hojas', [
                    'hojas'    => $hojas,
                    'hoja'     => $hojas[0]['clave'] ?? 'productos',
                    'filtro'   => $this->filtroDeCuadros()->deHojas(),
                    'opciones' => Sublista::opcionesDelManifiesto($usuario, $manifiesto, $this->sinFacturar()),
                    'marco'    => VistaImpresion::MARCO,
                ]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Cerrar')
            ->extraModalFooterActions([HojasDelManifiesto::imprimir()]);
    }

    /**
     * El manifiesto de los argumentos de una acción, si el usuario lo ve.
     *
     * @param array<string, mixed> $arguments
     */
    private function manifiesto(array $arguments): ?Manifiesto
    {
        $usuario = Acceso::usuario();
        $id = $arguments['manifiesto'] ?? null;

        if ($usuario === null || ! is_numeric($id)) {
            return null;
        }

        return $this->manifiestos[(int) $id] ??= Manifiesto::query()->visiblesPara($usuario)->with('bodega')->find((int) $id);
    }

    /**
     * Bodega y administración no llevan texto: las pestañas ya dicen cuántos
     * hay de cada uno. El vendedor no tiene pestañas: cuántos tiene por
     * validar y por cuánto, corto para el celular (sin ninguno, lo explica la
     * lista vacía).
     */
    public function getSubheading(): ?string
    {
        if (! Acceso::esVendedor()) {
            return null;
        }

        $pendientes = PedidoResource::getEloquentQuery()->where('estado', EstadoPedido::Pendiente);
        $cuantos = (clone $pendientes)->count();

        if ($cuantos === 0) {
            return null;
        }

        $monto = (float) (clone $pendientes)->sum('total');

        return ($cuantos === 1 ? '1 pedido' : "{$cuantos} pedidos").' por validar · '.lempiras($monto);
    }

    /**
     * @return array<string|int, Tab>
     */
    public function getTabs(): array
    {
        // El vendedor solo tiene pendientes: sin pestañas.
        if (Acceso::esVendedor()) {
            return [];
        }

        $tabs = [];

        // Las órdenes de cambio cuentan con los pedidos: por imprimir (Validado) y por entregar (Impreso).
        $usuario = Acceso::usuario();
        $ordenes = fn (string $cuales): int => $usuario === null ? 0 : OrdenesDeCambio::de($usuario, $cuales)->count();

        foreach (EstadoPedido::cases() as $estado) {
            $filtro = fn (Builder $query): Builder => $estado === EstadoPedido::Impreso
                ? self::impresos($query, liquidados: false)
                : $query->where('estado', $estado);
            $cantidad = $filtro(PedidoResource::getEloquentQuery())->count() + match ($estado) {
                EstadoPedido::PorImprimir => $ordenes(OrdenesDeCambio::POR_IMPRIMIR),
                EstadoPedido::Impreso     => $ordenes(OrdenesDeCambio::POR_ENTREGAR),
                default                   => 0,
            };

            $tabs[$estado->value] = Tab::make($estado->getLabel())
                ->icon(match ($estado) {
                    EstadoPedido::Pendiente   => Heroicon::OutlinedClock,
                    EstadoPedido::PorImprimir => Heroicon::OutlinedCheckCircle,
                    EstadoPedido::Impreso     => Heroicon::OutlinedPrinter,
                    EstadoPedido::Anulado     => Heroicon::OutlinedXCircle,
                })
                ->badge($cantidad > 0 && $estado !== EstadoPedido::Anulado ? (string) $cantidad : null)
                ->badgeColor($estado->getColor())
                ->modifyQueryUsing($filtro);

            // Después de Impreso, los que ya se entregaron.
            if ($estado === EstadoPedido::Impreso) {
                $liquidados = self::impresos(PedidoResource::getEloquentQuery(), liquidados: true)->count();

                $tabs[self::LIQUIDADO] = Tab::make('Liquidado')
                    ->icon(Heroicon::OutlinedBanknotes)
                    ->badge($liquidados > 0 ? (string) $liquidados : null)
                    ->badgeColor('primary')
                    ->modifyQueryUsing(fn (Builder $query): Builder => self::impresos($query, liquidados: true));
            }
        }

        $tabs['todos'] = Tab::make('Todos')->icon(Heroicon::OutlinedQueueList);

        return $tabs;
    }

    /**
     * Los impresos que faltan de liquidar (Impreso) o los que ya se
     * entregaron (Liquidado: su manifiesto se liquidó, o una carga de
     * antes), con la misma regla de la liquidación
     * (LiquidacionDelManifiesto::porLiquidar). Las ventas en bodega que el
     * cliente se llevó no van en ninguna de las dos: no van en camión (se
     * ven en Todos, con "Se lo llevó").
     *
     * @param Builder<Pedido> $query
     *
     * @return Builder<Pedido>
     */
    public static function impresos(Builder $query, bool $liquidados): Builder
    {
        $porLiquidar = LiquidacionDelManifiesto::porLiquidar()->select('facturas.pedido_id');

        return $query
            ->where('pedidos.estado', EstadoPedido::Impreso)
            ->where('pedidos.se_lo_lleva', false)
            ->when(
                $liquidados,
                fn (Builder $q): Builder => $q->whereNotIn('pedidos.id', $porLiquidar),
                fn (Builder $q): Builder => $q->whereIn('pedidos.id', $porLiquidar),
            );
    }

    /**
     * Las pestañas cuentan pedidos y Filament las calcula al principio de cada
     * petición, antes de validar, corregir o imprimir. Se recalculan justo
     * antes de dibujar para que los números queden al día.
     */
    public function rendering(): void
    {
        unset($this->cachedTabs);
        $this->idsPorImprimir = null;
        $this->idsPendientes = null;
        $this->idsImpresos = null;
        $this->ordenes = null;
    }

    /**
     * Botones de los avisos ("Imprimir" al validar o corregir, "No salió").
     *
     * @param array<int|string, mixed> $ids
     */
    #[On(ImprimirPedidoAction::PEDIR)]
    public function imprimirPedidos(array $ids = [], string $modo = 'originales', ?string $papel = null): void
    {
        ImprimirPedidoAction::desdeAviso($this, $ids, $modo, $papel);
    }

    /**
     * Después de imprimir (resources/views/filament/imprimir-hoja.blade.php):
     * se vuelve a dibujar para que los impresos pasen a su pestaña.
     */
    #[On('hoja-impresa')]
    public function hojaImpresa(): void
    {
        $this->idsPorImprimir = null;
        $this->idsImpresos = null;
    }

    /**
     * Para resources/views/filament/pedidos/por-dia.blade.php.
     *
     * @return array<string, mixed>
     */
    private function datosPorManifiesto(): array
    {
        $usuario = Acceso::usuario();
        $porValidar = $this->activeTab === EstadoPedido::Pendiente->value;
        $liquidados = $this->activeTab === self::LIQUIDADO;
        $impresos = $liquidados || $this->activeTab === EstadoPedido::Impreso->value;
        $porManifiesto = $this->esPorManifiesto();
        $cuadros = ['dias' => [], 'hayMas' => false];

        $filtro = $this->filtroDeCuadros();

        if ($porManifiesto && $usuario !== null) {
            $cuadros = match (true) {
                $impresos   => DiasDeFacturacion::impresas($usuario, $this->cuadros, $liquidados, $filtro),
                $porValidar => DiasDeFacturacion::pendientes($usuario, $this->cuadros, $filtro),
                default     => DiasDeFacturacion::porImprimir($usuario, $this->cuadros, $filtro),
            };
        }

        return [
            'filtros'         => $porManifiesto ? $this->opcionesDeCuadros() : null,
            'filtro'          => $filtro,
            'filtrando'       => ! $filtro->vacio(),
            'nombreDelFiltro' => $this->nombreDelFiltro(),
            'porDia'          => $porManifiesto,
            'porValidar'      => $porValidar,
            'impresos'        => $impresos,
            'liquidados'      => $liquidados,
            'dias'            => $cuadros['dias'],
            'hayMas'          => $cuadros['hayMas'],
            'veTodo'          => Acceso::veTodo(),
            'imprime'         => Acceso::puede('Validar:Pedido'),
            'hojas'           => $this->veHojas(),
            'liquida'         => $impresos && ! $liquidados && Gate::allows('create', Carga::class),
            'aparte'          => $impresos && ! $liquidados ? $this->quienSeLiquidaAparte() : null,
            'verLiquidacion'  => Gate::allows('viewAny', Carga::class),
            'valida'          => Acceso::puede('Validar:Pedido'),
        ];
    }

    /**
     * Lo escogido arriba de los cuadros: la bodega (administración), las
     * rutas y los vendedores.
     */
    private function filtroDeCuadros(): FiltroDeCuadros
    {
        $numero = fn (?string $valor): ?int => $valor !== null && ctype_digit($valor) ? (int) $valor : null;

        return new FiltroDeCuadros(
            bodega: Acceso::veTodo() ? $numero($this->bodegaDeCuadros) : null,
            ruta: self::idsDelFiltro($this->rutaDeCuadros),
            vendedor: self::idsDelFiltro($this->vendedorDeCuadros),
        );
    }

    /**
     * Los ids de un filtro de varios: ["3", "7"], o "3" / "3,7" (de un enlace).
     *
     * @param array<mixed>|string|null $valor
     *
     * @return list<int>
     */
    private static function idsDelFiltro(array|string|null $valor): array
    {
        $ids = [];

        foreach (is_array($valor) ? $valor : explode(',', (string) $valor) as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                $ids[] = (int) $id;
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Pone el id si no estaba, o lo quita si estaba.
     *
     * @param list<int> $ids
     *
     * @return list<string>
     */
    private static function alternar(array $ids, int $id): array
    {
        $ids = in_array($id, $ids, true) ? array_diff($ids, [$id]) : [...$ids, $id];

        return array_values(array_map(strval(...), $ids));
    }

    /**
     * Con un solo vendedor escogido (y sin ruta), "Liquidar" es de solo sus
     * facturas: su código ("HO48") o, sin código, su nombre. Si no, null.
     */
    private function quienSeLiquidaAparte(): ?string
    {
        $id = $this->filtroDeCuadros()->vendedorParaLiquidar();

        if ($id === null) {
            return null;
        }

        $vendedor = User::withTrashed()->find($id, ['id', 'name', 'codigo']);

        if ($vendedor === null) {
            return null;
        }

        return filled($vendedor->codigo) ? (string) $vendedor->codigo : $vendedor->name;
    }

    /**
     * "Ruta CO22, Ruta CO30, HO46 · MARLON …" (lo escogido, sin la bodega), o null.
     */
    private function nombreDelFiltro(): ?string
    {
        $filtro = $this->filtroDeCuadros();
        $opciones = $this->opcionesDeCuadros();
        $partes = [
            ...array_map(fn (int $id): ?string => $opciones['rutas'][$id] ?? null, $filtro->rutas),
            ...array_map(fn (int $id): ?string => $opciones['vendedores'][$id] ?? null, $filtro->vendedores),
        ];
        $partes = array_filter($partes);

        return $partes === [] ? null : implode(', ', $partes);
    }

    /**
     * Las opciones de arriba de los cuadros: las bodegas (administración) y,
     * de la bodega escogida (o de la suya), las rutas y los vendedores con
     * pedidos.
     *
     * @return array{bodegas: array<int, string>, rutas: array<int, string>, vendedores: array<int, string>}
     */
    private function opcionesDeCuadros(): array
    {
        if ($this->opcionesDeCuadros !== null) {
            return $this->opcionesDeCuadros;
        }

        $usuario = Acceso::usuario();

        if ($usuario === null) {
            return $this->opcionesDeCuadros = ['bodegas' => [], 'rutas' => [], 'vendedores' => []];
        }

        $veTodo = $usuario->veTodasLasBodegas();
        $bodega = $veTodo ? $this->filtroDeCuadros()->bodega : $usuario->bodega_id;
        $persona = fn (User $u): string => filled($u->codigo) ? $u->codigo.' · '.$u->name : $u->name;

        /** @var array<int, string> $bodegas */
        $bodegas = $veTodo ? Bodega::query()->orderBy('nombre')->pluck('nombre', 'id')->all() : [];

        return $this->opcionesDeCuadros = [
            'bodegas' => $bodegas,
            'rutas'   => Ruta::query()
                ->when($bodega !== null, fn (Builder $q): Builder => $q->where('bodega_id', $bodega))
                ->with('bodega:id,codigo,prefijo_ruta')
                ->orderBy('bodega_id')
                ->orderBy('numero')
                ->get(['id', 'bodega_id', 'numero', 'nombre'])
                ->mapWithKeys(fn (Ruta $ruta): array => [$ruta->id => 'Ruta '.$ruta->codigo()])
                ->all(),
            'vendedores' => User::query()
                ->whereIn('id', Pedido::query()->visiblePara($usuario)->when($bodega !== null, fn (Builder $q): Builder => $q->where('bodega_id', $bodega))->select('vendedor_id'))
                ->orderBy('name')
                ->get(['id', 'name', 'codigo'])
                ->mapWithKeys(fn (User $u): array => [$u->id => $persona($u)])
                ->all(),
        ];
    }

    private function tieneVistaPorManifiesto(): bool
    {
        return in_array($this->activeTab, self::POR_MANIFIESTO, true);
    }

    private function esPorManifiesto(): bool
    {
        return $this->tieneVistaPorManifiesto() && $this->vista !== 'lista';
    }

    /**
     * La barra de "Uno por uno", junto al buscador (filament/pedidos/barra-lista,
     * TablesRenderHook::TOOLBAR_START): el cambio de vista, en las pestañas que
     * tienen Por manifiesto, y cuántos pedidos se ven y cuánto suman, con los
     * filtros y la búsqueda puestos (al vendedor no: lo tiene arriba, en
     * getSubheading).
     *
     * @return array{vistas: bool, resumen: bool, cuantos: int, total: float}
     */
    public function barraDeLaLista(): array
    {
        $query = ($this->getFilteredTableQuery() ?? PedidoResource::getEloquentQuery())->reorder();

        return [
            'vistas'  => $this->tieneVistaPorManifiesto(),
            'resumen' => ! Acceso::esVendedor(),
            'cuantos' => (clone $query)->count(),
            'total'   => (float) (clone $query)->sum('pedidos.total'),
        ];
    }

    /**
     * Pendiente o Validado: las hojas salen de esos pedidos (todavía sin
     * factura). Impreso y Liquidado: null (de las facturas).
     */
    private function sinFacturar(): ?EstadoPedido
    {
        return ManifiestoController::sinFacturar((string) $this->activeTab);
    }

    /**
     * Si los cuadros llevan "Hojas": las ve quien ve las facturas.
     */
    private function veHojas(): bool
    {
        return Gate::allows('viewAny', Factura::class);
    }

    /**
     * Las hojas del modal de un manifiesto, en orden: las sublistas y el
     * resumen (de las facturas o, en Pendiente y Validado, de esos pedidos)
     * y, para administración y super admin, la bitácora.
     *
     * @return list<array{clave: string, nombre: string, url: string, filtra: bool}>
     */
    private function hojasDe(User $usuario, Manifiesto $manifiesto): array
    {
        return HojasDelManifiesto::de($usuario, $manifiesto, $this->sinFacturar());
    }

    /**
     * Los pedidos validados de un cuadro (argumento manifiesto).
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<int>
     */
    private function porImprimirDelManifiesto(array $arguments): array
    {
        $usuario = Acceso::usuario();
        $manifiesto = $this->manifiesto($arguments);

        if ($usuario === null || $manifiesto === null) {
            return [];
        }

        return DiasDeFacturacion::idsPorImprimir($usuario, $manifiesto->id, $this->filtroDeCuadros());
    }

    /**
     * "Imprimir las 12 facturas · MAN-COP-00012 · martes 18 de noviembre de
     * 2026" (y la bodega, para administración).
     *
     * @param array<string, mixed> $arguments
     */
    private function tituloDeImprimir(array $arguments): string
    {
        $cuantas = count($this->porImprimirDelManifiesto($arguments));

        return ($cuantas === 1 ? 'Imprimir la factura' : "Imprimir las {$cuantas} facturas").$this->delManifiesto($arguments);
    }

    /**
     * Los que están Validados en la tabla (con filtros y búsqueda). La tabla
     * ya muestra solo lo de su bodega (o todo a administración), así que
     * basta con que pueda validar/imprimir.
     *
     * @return list<int>
     */
    private function idsPorImprimir(): array
    {
        if (! Acceso::puede('Validar:Pedido')) {
            return $this->idsPorImprimir = [];
        }

        return $this->idsPorImprimir ??= array_values(array_map(
            intval(...),
            ($this->getFilteredTableQuery() ?? PedidoResource::getEloquentQuery())
                ->where('pedidos.estado', EstadoPedido::PorImprimir)
                ->reorder()
                ->orderBy('pedidos.id')
                ->pluck('pedidos.id')
                ->all(),
        ));
    }

    /**
     * Los impresos de la tabla (con filtros y búsqueda), para Reimprimir en
     * "Uno por uno" de Impreso o de Liquidado. Cada pestaña ya trae solo los
     * suyos (por liquidar o liquidados), sin las ventas en bodega que el
     * cliente se llevó.
     *
     * @return list<int>
     */
    private function idsImpresos(): array
    {
        if (! Acceso::puede('Validar:Pedido')) {
            return $this->idsImpresos = [];
        }

        return $this->idsImpresos ??= array_values(array_map(
            intval(...),
            ($this->getFilteredTableQuery() ?? PedidoResource::getEloquentQuery())
                ->where('pedidos.estado', EstadoPedido::Impreso)
                ->reorder()
                ->orderBy('pedidos.id')
                ->pluck('pedidos.id')
                ->all(),
        ));
    }

    /**
     * Los pendientes de la tabla (con filtros y búsqueda) que puede validar.
     *
     * @return list<int>
     */
    private function idsPendientes(): array
    {
        if (! Acceso::puede('Validar:Pedido')) {
            return $this->idsPendientes = [];
        }

        return $this->idsPendientes ??= array_values(array_map(
            intval(...),
            ($this->getFilteredTableQuery() ?? PedidoResource::getEloquentQuery())
                ->where('pedidos.estado', EstadoPedido::Pendiente)
                ->reorder()
                ->orderBy('pedidos.id')
                ->pluck('pedidos.id')
                ->all(),
        ));
    }

    /**
     * Lo que el usuario puede marcar en «Salen hoy» (con la bodega escogida
     * arriba de los cuadros, si es administración).
     *
     * @return Collection<int, Pedido>
     */
    private function paraSalirHoy(): Collection
    {
        $usuario = Acceso::usuario();

        if ($usuario === null || ! Acceso::puede('Validar:Pedido')) {
            /** @var Collection<int, Pedido> $ninguno */
            $ninguno = new Collection;

            return $this->paraSalirHoy = $ninguno;
        }

        return $this->paraSalirHoy ??= SalenHoy::pedidos($usuario, $this->filtroDeCuadros()->bodega);
    }

    /**
     * Las dos listas para marcar: lo atrasado (de días anteriores) y lo
     * levantado hoy, cada una con "marcar todos".
     *
     * @return list<CheckboxList>
     */
    private function camposDeSalenHoy(): array
    {
        [$atrasados, $deHoy] = $this->paraSalirHoy()->partition(fn (Pedido $pedido): bool => $pedido->fecha->lt(today()));

        return [
            self::listaParaSalirHoy('atrasados', 'Atrasados: de días anteriores, todavía no han salido', $atrasados),
            self::listaParaSalirHoy('de_hoy', 'Levantadas hoy', $deHoy),
        ];
    }

    /**
     * @param Collection<int, Pedido> $pedidos
     */
    private static function listaParaSalirHoy(string $campo, string $titulo, Collection $pedidos): CheckboxList
    {
        return CheckboxList::make($campo)
            ->label($titulo)
            ->options($pedidos->mapWithKeys(fn (Pedido $pedido): array => [$pedido->id => $pedido->numero.' · '.$pedido->cliente->nombre])->all())
            ->descriptions($pedidos->mapWithKeys(fn (Pedido $pedido): array => [$pedido->id => self::detalleParaSalirHoy($pedido)])->all())
            ->bulkToggleable()
            ->searchable($pedidos->count() > 8)
            ->visible($pedidos->isNotEmpty());
    }

    /**
     * "HO04 · HUMBERTO … · 17/12 · Validado · L 1,234.00 · en el MAN-SB-00011".
     */
    private static function detalleParaSalirHoy(Pedido $pedido): string
    {
        $vendedor = $pedido->vendedor;

        return implode(' · ', array_filter([
            filled($vendedor->codigo) ? ((string) $vendedor->codigo).' · '.$vendedor->name : $vendedor->name,
            $pedido->fecha->format('d/m'),
            $pedido->estado->getLabel(),
            lempiras($pedido->total),
            $pedido->manifiesto !== null ? 'en el '.$pedido->manifiesto->codigo : null,
        ]));
    }

    private function descripcionDeSalenHoy(): string
    {
        $bodegas = $this->paraSalirHoy()->pluck('bodega_id')->unique();
        $salida = $bodegas->count() === 1 ? Manifiesto::queSaleHoySinAbrir((int) $bodegas->first()) : null;
        $cual = match (true) {
            $bodegas->count() > 1 => 'Cada uno pasa al manifiesto que sale hoy de su bodega',
            $salida !== null      => "Pasan al {$salida->codigo} ({$salida->fecha->format('d/m')}), el que sale hoy,",
            default               => 'Pasan al manifiesto de hoy',
        };

        return "Marque los pedidos que salen hoy en el camión. {$cual} y se liquidan con él cuando regrese."
            // Lo levantado ayer ya va en él; si es el de hoy, lo de hoy sí hay que marcarlo.
            .($salida !== null && $salida->fecha->lt(today()) ? " Lo que ya va en el {$salida->codigo} no hace falta marcarlo." : '')
            .' Lo que no salga pasa solo al manifiesto siguiente al liquidar.';
    }

    /**
     * «Salen hoy»: pasa los marcados al manifiesto que sale hoy.
     *
     * @param array<string, mixed> $data
     */
    private function mandarHoy(array $data): void
    {
        $usuario = Acceso::usuario() ?? abort(403);
        $ids = array_values(array_unique([...self::marcadosDe($data, 'atrasados'), ...self::marcadosDe($data, 'de_hoy')]));

        if ($ids === []) {
            Notification::make()->title('No marcó ningún pedido.')->warning()->send();

            return;
        }

        $mandados = app(SalenHoy::class)->mandar($ids, $usuario);
        $this->paraSalirHoy = null;

        if ($mandados['pedidos'] === 0) {
            Notification::make()->title('Ya no se pudo: otra persona los imprimió o ya salen hoy.')->warning()->send();

            return;
        }

        Notification::make()
            ->title(($mandados['pedidos'] === 1 ? '1 pedido sale hoy' : "{$mandados['pedidos']} pedidos salen hoy").': van en el '.implode(', ', $mandados['manifiestos']).'.')
            ->body('Ya están en su cuadro, para validarlos e imprimirlos con lo demás.')
            ->success()
            ->send();
    }

    /**
     * Los ids marcados en una lista del modal.
     *
     * @param array<string, mixed> $data
     *
     * @return list<int>
     */
    private static function marcadosDe(array $data, string $campo): array
    {
        $valor = $data[$campo] ?? null;

        return is_array($valor) ? self::idsDelFiltro($valor) : [];
    }

    /**
     * Los pendientes de un cuadro (argumento manifiesto).
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<int>
     */
    private function pendientesDelManifiesto(array $arguments): array
    {
        $usuario = Acceso::usuario();
        $manifiesto = $this->manifiesto($arguments);

        if ($usuario === null || $manifiesto === null) {
            return [];
        }

        return DiasDeFacturacion::idsPendientes($usuario, $manifiesto->id, $this->filtroDeCuadros());
    }

    /**
     * Los impresos de un cuadro de Impreso o de Liquidado (argumento
     * manifiesto), para reimprimir sus facturas.
     *
     * @param array<string, mixed> $arguments
     *
     * @return list<int>
     */
    private function impresosDelManifiesto(array $arguments): array
    {
        $usuario = Acceso::usuario();
        $manifiesto = $this->manifiesto($arguments);

        if ($usuario === null || $manifiesto === null || ! Acceso::puede('Validar:Pedido')) {
            return [];
        }

        return DiasDeFacturacion::idsImpresos($usuario, $manifiesto->id, $this->filtroDeCuadros());
    }

    /**
     * "1 factura impresa" o "12 facturas impresas".
     */
    private function facturasImpresas(int $cuantas): string
    {
        return $cuantas === 1 ? '1 factura impresa' : number_format($cuantas).' facturas impresas';
    }

    /**
     * "Validar pedidos · MAN-COP-00012".
     *
     * @param array<string, mixed> $arguments
     */
    private function tituloDeValidar(array $arguments): string
    {
        $manifiesto = $this->manifiesto($arguments);

        return 'Validar pedidos'.($manifiesto !== null ? ' · '.$manifiesto->codigo : '');
    }

    /**
     * "Reimprimir facturas · MAN-COP-00012".
     *
     * @param array<string, mixed> $arguments
     */
    private function tituloDeReimprimir(array $arguments): string
    {
        $manifiesto = $this->manifiesto($arguments);

        return 'Reimprimir facturas'.($manifiesto !== null ? ' · '.$manifiesto->codigo : '');
    }

    /**
     * Debajo del título: "Jueves 26 de noviembre de 2026 · Santa Rosa de Copán".
     *
     * @param array<string, mixed> $arguments
     */
    private function subtituloDelManifiesto(array $arguments): string
    {
        $manifiesto = $this->manifiesto($arguments);

        if ($manifiesto === null) {
            return '';
        }

        $fecha = ResumenDelDia::fechaLarga($manifiesto->fecha->toDateString());

        return mb_strtoupper(mb_substr($fecha, 0, 1)).mb_substr($fecha, 1).' · '.$manifiesto->bodega->nombre;
    }

    /**
     * " · MAN-COP-00012 · jueves 26 de noviembre de 2026" (y la bodega, para
     * administración).
     *
     * @param array<string, mixed> $arguments
     */
    private function delManifiesto(array $arguments): string
    {
        $manifiesto = $this->manifiesto($arguments);

        if ($manifiesto === null) {
            return '';
        }

        return ' · '.$manifiesto->codigo.' · '.ResumenDelDia::fechaLarga($manifiesto->fecha->toDateString())
            .(Acceso::veTodo() ? ' · '.$manifiesto->bodega->nombre : '');
    }

    /**
     * Las órdenes de cambio de la pestaña (arriba de los pedidos): por
     * imprimir (Validado) o por entregar (Impreso), con su manifiesto.
     *
     * @return array{cuales: string, ordenes: list<array<string, mixed>>, imprime: bool}
     */
    private function ordenesDeCambio(): array
    {
        if ($this->ordenes !== null) {
            return $this->ordenes;
        }

        $usuario = Acceso::usuario();
        $cuales = match ($this->activeTab) {
            EstadoPedido::PorImprimir->value => OrdenesDeCambio::POR_IMPRIMIR,
            EstadoPedido::Impreso->value     => OrdenesDeCambio::POR_ENTREGAR,
            default                          => null,
        };
        $ordenes = [];

        if ($usuario !== null && $cuales !== null && ! Acceso::esVendedor()) {
            foreach (OrdenesDeCambio::de($usuario, $cuales)->with([...Reposiciones::DATOS, 'manifiesto:id,codigo'])->limit(60)->get() as $orden) {
                $factura = $orden->devolucion->factura;

                $ordenes[] = [
                    'id'         => $orden->id,
                    'numero'     => (string) $orden->numero,
                    'fecha'      => $orden->created_at?->format('d/m/Y') ?? '',
                    'manifiesto' => $orden->manifiesto?->codigo,
                    'cliente'    => $orden->cliente->nombre,
                    'municipio'  => $orden->cliente->municipio?->nombre,
                    'ruta'       => $orden->deRuta(),
                    'lleva'      => $orden->texto(),
                    'devolucion' => (string) $orden->devolucion->numero,
                    'factura'    => $factura !== null ? HojaDeCarga::corto($factura->numero) : null,
                    'nota'       => $orden->nota,
                ];
            }
        }

        return $this->ordenes = [
            'cuales'  => $cuales ?? OrdenesDeCambio::POR_IMPRIMIR,
            'ordenes' => $ordenes,
            'imprime' => Acceso::puede('Validar:Pedido'),
        ];
    }
}
