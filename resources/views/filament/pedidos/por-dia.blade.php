{{--
    Pendiente, Validado, Impreso y Liquidado de Pedidos (App\Filament\Resources\Pedidos\Pages\ListPedidos):
    arriba el cambio de vista (Por manifiesto / Uno por uno); por manifiesto, un
    cuadro por manifiesto (los pedidos de un día de una bodega, de todos sus
    vendedores, MAN-COP-00012; App\Domain\Facturacion\DiaDeFacturacion), del
    día más reciente al más viejo.
      - Pendiente: Ver (las tarjetas de ese manifiesto) · Hojas (la sublista
        de productos, la de facturas y el resumen de esos pedidos;
        ListPedidos::hojasManifiestoAction) · Validar los N (todos de un solo,
        del más viejo al más nuevo; ListPedidos::validarManifiestoAction).
      - Validado: Ver · Hojas (de esos pedidos) · Imprimir las N (modal con la
        vista previa).
      - Impreso (los manifiestos con facturas por liquidar): Ver · Hojas (la
        sublista de productos, la de facturas y el resumen para cuadrar, de
        las facturas) · Reimprimir (escoger cuáles salen otra vez, como copia,
        con la vista previa; ListPedidos::reimprimirManifiestoAction) ·
        Liquidar (abre su liquidación, un solo cuadre;
        ListPedidos::liquidarManifiestoAction). Si le faltan pedidos por
        validar o imprimir, lo dice y Liquidar no se puede.
      - Liquidado: lo que se entregó, cómo cuadró · Ver · Hojas · Ver liquidación.
    En las cuatro, las Hojas de administración y super admin traen además la
    bitácora del manifiesto (lo que se hizo en él y quién).
    Arriba se filtran los cuadros (ListPedidos::filtroDeCuadros), en todas las
    pestañas: la bodega (administración), la ruta (en Pendiente y Validado, la
    que el pedido va a llevar al facturar) y el vendedor. Son los selects de
    Filament (x-filament::input.select), con su ícono; el que está puesto se
    marca. Los cuadros cuentan solo eso, y Ver, Hojas, Imprimir, Reimprimir y
    Validar salen con eso; Liquidar es de todo el manifiesto.
    Por manifiesto la tabla no se dibuja y con ella no salen los modales de las
    acciones: aquí se ponen (x-filament-actions::modals).
    Datos: ListPedidos::datosPorManifiesto().
--}}
@php
    /** @var list<\App\Domain\Facturacion\DiaDeFacturacion> $dias */
    $dias ??= [];
    $porDia ??= true;
    $porValidar ??= false;
    $valida ??= false;
    $impresos ??= false;
    $liquidados ??= false;
    $hayMas ??= false;
    $veTodo ??= false;
    $imprime ??= false;
    $hojas ??= false;
    $liquida ??= false;
    $verLiquidacion ??= false;
    $filtros ??= null;
    $filtrando ??= false;
    $nombreDelFiltro ??= null;
    /** @var \App\Domain\Facturacion\FiltroDeCuadros|null $filtro */
    $filtro ??= null;
@endphp

<style>
    /* Mismos tonos que las tarjetas de pedidos: en oscuro el texto tenue usa gray-400. */
    .pd { --pd-tenue: var(--gray-500); --pd-borde: var(--gray-200); --pd-fondo: #fff; display: grid; gap: 1rem; min-width: 0; }
    .dark .pd { --pd-tenue: var(--gray-400); --pd-borde: rgb(255 255 255 / 0.1); --pd-fondo: var(--gray-900); }
    .pd-arriba { display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem 1rem; }
    .pd-vistas { display: inline-flex; gap: 0.25rem; padding: 0.25rem; border-radius: 0.75rem; border: 1px solid var(--pd-borde); background: var(--pd-fondo); }
    .pd-vista { display: inline-flex; align-items: center; gap: 0.4rem; padding: 0.4rem 0.85rem; border-radius: 0.5rem; font-size: 0.875rem; font-weight: 600; color: var(--pd-tenue); }
    .pd-vista:hover { color: inherit; }
    .pd-vista.activa { color: var(--primary-600); background: color-mix(in oklab, var(--primary-500) 12%, transparent); }
    .dark .pd-vista.activa { color: var(--primary-400); }
    .pd-icono { width: 1.1rem; height: 1.1rem; }
    .pd-ayuda { margin: 0; font-size: 0.875rem; color: var(--pd-tenue); }
    /* Filtro de los cuadros: los campos llenan el ancho, parejos; el que está puesto va en el color de la marca. */
    .pd-filtros { display: grid; gap: 0.9rem; padding: 1rem 1.15rem 1.1rem; border-radius: 0.75rem; border: 1px solid var(--pd-borde); background: var(--pd-fondo); }
    .pd-filtros-cabeza { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.5rem 1rem; min-height: 1.9rem; }
    .pd-filtros-titulo { display: inline-flex; align-items: center; gap: 0.5rem; font-size: 0.875rem; font-weight: 600; }
    .pd-filtros-titulo .pd-icono { color: var(--pd-tenue); }
    .pd-filtros-campos { display: grid; gap: 0.75rem 1rem; grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); }
    .pd-filtro { display: grid; gap: 0.4rem; min-width: 0; }
    .pd-filtro > label { font-size: 0.8125rem; font-weight: 500; color: var(--pd-tenue); }
    .pd-filtro.activo > label { color: var(--primary-600); }
    .dark .pd-filtro.activo > label { color: var(--primary-400); }
    .pd-filtro.activo .fi-input-wrp { --tw-ring-color: var(--primary-600); background-color: color-mix(in oklab, var(--primary-500) 6%, #fff); }
    .dark .pd-filtro.activo .fi-input-wrp { --tw-ring-color: var(--primary-500); background-color: color-mix(in oklab, var(--primary-500) 12%, transparent); }
    .pd-filtro.activo .fi-input-wrp-prefix .fi-icon { color: var(--primary-600); }
    .dark .pd-filtro.activo .fi-input-wrp-prefix .fi-icon { color: var(--primary-400); }
    .pd-quitar { display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.3rem 0.6rem; border-radius: 0.5rem; font-size: 0.85rem; font-weight: 600; color: var(--primary-600); }
    .dark .pd-quitar { color: var(--primary-400); }
    .pd-quitar:hover { background: color-mix(in oklab, var(--primary-500) 10%, transparent); }
    .pd-filtrado { display: flex; align-items: flex-start; gap: 0.45rem; margin: 0; padding-top: 0.8rem; border-top: 1px dashed var(--pd-borde); font-size: 0.85rem; color: var(--pd-tenue); }
    .pd-filtrado .pd-icono { flex: none; margin-top: 0.08rem; color: var(--primary-600); }
    .dark .pd-filtrado .pd-icono { color: var(--primary-400); }
    .pd-cuadros { display: grid; gap: 1rem; grid-template-columns: repeat(auto-fill, minmax(17rem, 1fr)); }
    /* El cuadro es una columna: los botones quedan siempre abajo, parejos entre cuadros. */
    .pd-cuadro { min-width: 0; display: flex; flex-direction: column; gap: 0.9rem; padding: 1.1rem 1.25rem 1.2rem; border-radius: 0.75rem; border: 1px solid var(--pd-borde); background: var(--pd-fondo); transition: border-color 0.15s, box-shadow 0.15s; }
    .pd-cuadro.hoy { border-color: color-mix(in oklab, var(--primary-500) 55%, transparent); }
    .pd-cabeza { display: flex; align-items: flex-start; gap: 0.65rem; min-width: 0; }
    .pd-titulos { display: grid; gap: 0.15rem; min-width: 0; }
    .pd-bodega { font-size: 0.68rem; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--primary-600); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .dark .pd-bodega { color: var(--primary-400); }
    .pd-dia { font-size: 1.05rem; font-weight: 700; line-height: 1.3; }
    .pd-manifiesto { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 1.02rem; font-weight: 700; letter-spacing: 0.01em; line-height: 1.3; }
    .pd-cuando { font-size: 0.8rem; font-weight: 500; color: var(--pd-tenue); font-variant-numeric: tabular-nums; }
    .pd-fecha { margin-inline-start: 0.35rem; font-size: 0.85rem; font-weight: 500; color: var(--pd-tenue); font-variant-numeric: tabular-nums; }
    .pd-hoy { margin-inline-start: auto; flex: none; font-size: 0.7rem; font-weight: 700; padding: 0.1rem 0.5rem; border-radius: 999px; color: var(--primary-600); background: color-mix(in oklab, var(--primary-500) 14%, transparent); }
    .dark .pd-hoy { color: var(--primary-400); }
    .pd-cifras { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 0.25rem 0.75rem; }
    .pd-cuantas strong { font-size: 1.75rem; font-weight: 700; line-height: 1; font-variant-numeric: tabular-nums; }
    .pd-cuantas span { margin-inline-start: 0.3rem; font-size: 0.85rem; color: var(--pd-tenue); }
    .pd-total { font-size: 1.15rem; font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .pd-datos { margin: 0; padding: 0.75rem 0 0; list-style: none; display: grid; gap: 0.3rem; font-size: 0.85rem; border-top: 1px solid var(--pd-borde); }
    .pd-datos li { display: flex; justify-content: space-between; gap: 0.75rem; }
    .pd-datos span { color: var(--pd-tenue); }
    .pd-datos b { font-weight: 600; text-align: end; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
    .pd-datos b.mal { color: var(--danger-600); }
    .dark .pd-datos b.mal { color: var(--danger-400); }
    .pd-botones { display: flex; flex-wrap: wrap; gap: 0.5rem; }
    /* Abajo: los secundarios en una fila, parejos; el principal a todo lo ancho. */
    .pd-pie { margin-top: auto; display: grid; gap: 0.5rem; padding-top: 0.9rem; border-top: 1px solid var(--pd-borde); }
    .pd-secundarios { display: flex; gap: 0.5rem; min-width: 0; }
    .pd-secundarios > .fi-btn { flex: 1 1 auto; justify-content: center; }
    .pd-pie > .fi-btn { width: 100%; justify-content: center; }
    .pd-vacio { padding: 3rem 1rem; text-align: center; color: var(--pd-tenue); border: 1px dashed var(--pd-borde); border-radius: 0.75rem; }
    .pd-mas { display: flex; justify-content: center; }
    .pd-aviso { display: grid; gap: 0.2rem; padding: 0.65rem 0.8rem; border-radius: 0.6rem; font-size: 0.8rem; border: 1px solid var(--pd-borde); background: color-mix(in oklab, var(--gray-400) 7%, transparent); }
    .pd-aviso b { font-weight: 600; }
    .pd-aviso span { color: var(--pd-tenue); }
    .pd-aviso.falta { border-color: color-mix(in oklab, var(--warning-500) 45%, transparent); background: color-mix(in oklab, var(--warning-500) 8%, transparent); }
    .pd-aviso.falta b { color: var(--warning-700); }
    .dark .pd-aviso.falta b { color: var(--warning-400); }
    .pd-aviso.bien b { color: var(--success-700); }
    .dark .pd-aviso.bien b { color: var(--success-400); }
    .pd-aviso.mal b { color: var(--danger-600); }
    .dark .pd-aviso.mal b { color: var(--danger-400); }
</style>

<div class="pd" @if ($porDia) wire:poll.30s @endif>
    <div class="pd-arriba">
        <div class="pd-vistas" role="group" aria-label="Cómo ver los pedidos">
            <button type="button" wire:click="$set('vista', null)" @class(['pd-vista', 'activa' => $porDia]) aria-pressed="{{ $porDia ? 'true' : 'false' }}">
                {{ svg('heroicon-o-clipboard-document-list', 'pd-icono') }}
                Por manifiesto
            </button>
            <button type="button" wire:click="$set('vista', 'lista')" @class(['pd-vista', 'activa' => ! $porDia]) aria-pressed="{{ $porDia ? 'false' : 'true' }}">
                {{ svg('heroicon-o-squares-2x2', 'pd-icono') }}
                Uno por uno
            </button>
        </div>
        @if ($porDia)
            <p class="pd-ayuda">
                {{ match (true) {
                    $liquidados => 'Los manifiestos ya liquidados: lo que se entregó y cómo cuadró el dinero.',
                    $impresos => 'Los manifiestos con facturas impresas que faltan de liquidar. Cuando regresa el camión, «Liquidar»: lo que se entregó, lo que no y el dinero, en un solo cuadre.',
                    $porValidar => 'Los pedidos por validar, por manifiesto (los de un día de cada bodega, de todos los vendedores): saque sus hojas y valídelos todos de un solo. Para revisar o cambiar uno, use Uno por uno.',
                    default => 'Los pedidos validados, por manifiesto: imprima todas las facturas de un manifiesto de un solo.',
                } }}
            </p>
        @endif
    </div>

    @if ($porDia && $filtros !== null)
        @php
            $campos = array_values(array_filter([
                $veTodo && $filtros['bodegas'] !== [] ? ['modelo' => 'bodegaDeCuadros', 'nombre' => 'Bodega', 'icono' => 'heroicon-m-building-storefront', 'todos' => 'Todas las bodegas', 'opciones' => $filtros['bodegas'], 'activo' => ($filtro->bodega ?? null) !== null] : null,
                $filtros['rutas'] !== [] ? ['modelo' => 'rutaDeCuadros', 'nombre' => 'Ruta', 'icono' => 'heroicon-m-map', 'todos' => 'Todas las rutas', 'opciones' => $filtros['rutas'], 'activo' => ($filtro->ruta ?? null) !== null] : null,
                $filtros['vendedores'] !== [] ? ['modelo' => 'vendedorDeCuadros', 'nombre' => 'Vendedor', 'icono' => 'heroicon-m-user', 'todos' => 'Todos los vendedores', 'opciones' => $filtros['vendedores'], 'activo' => ($filtro->vendedor ?? null) !== null] : null,
            ]));
        @endphp
        @if ($campos !== [])
            <section class="pd-filtros" aria-label="Filtrar los manifiestos">
                <header class="pd-filtros-cabeza">
                    <span class="pd-filtros-titulo">
                        {{ svg('heroicon-o-funnel', 'pd-icono') }}
                        Filtrar los manifiestos
                    </span>
                    @if ($filtrando)
                        <button type="button" class="pd-quitar" wire:click="quitarFiltroDeCuadros">
                            {{ svg('heroicon-m-x-mark', 'pd-icono') }}
                            Quitar filtros
                        </button>
                    @endif
                </header>
                <div class="pd-filtros-campos">
                    @foreach ($campos as $campo)
                        <div @class(['pd-filtro', 'activo' => $campo['activo']])>
                            <label for="pd-{{ $campo['modelo'] }}">{{ $campo['nombre'] }}</label>
                            <x-filament::input.wrapper :prefix-icon="$campo['icono']" inline-prefix wire:target="{{ $campo['modelo'] }}">
                                <x-filament::input.select id="pd-{{ $campo['modelo'] }}" wire:model.live="{{ $campo['modelo'] }}" inline-prefix>
                                    <option value="">{{ $campo['todos'] }}</option>
                                    @foreach ($campo['opciones'] as $id => $nombre)
                                        <option value="{{ $id }}">{{ $nombre }}</option>
                                    @endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>
                    @endforeach
                </div>
                @if ($filtrando && filled($nombreDelFiltro))
                    <p class="pd-filtrado">
                        {{ svg('heroicon-m-information-circle', 'pd-icono') }}
                        <span>Los cuadros cuentan solo lo de {{ $nombreDelFiltro }}.{{ $liquida ? ' «Liquidar» es de todo el manifiesto.' : '' }}</span>
                    </p>
                @endif
            </section>
        @endif
    @endif

    @if ($porDia)
        @if ($dias === [])
            <div class="pd-vacio">{{ match (true) {
                $filtrando => 'No hay nada con ese filtro en esta pestaña. Quítelo o escoja otro.',
                $liquidados => 'Todavía no se ha liquidado ningún manifiesto.',
                $impresos => 'No hay manifiestos por liquidar.',
                $porValidar => 'No hay pedidos por validar.',
                default => 'No hay pedidos validados por imprimir.',
            } }}</div>
        @else
            <div class="pd-cuadros">
                @foreach ($dias as $d)
                    @php
                        $argumentos = \Illuminate\Support\Js::from(['manifiesto' => $d->manifiestoId]);
                        $cuadre = $d->cuadre();
                        $verLaLiquidacion = $liquidados && $verLiquidacion && $d->cargaId !== null ? \App\Filament\Resources\Cargas\CargaResource::getUrl('view', ['record' => $d->cargaId]) : null;
                    @endphp
                    <article @class(['pd-cuadro', 'hoy' => $d->dia->isToday()]) wire:key="cuadro-{{ $d->clave() }}">
                        <header class="pd-cabeza">
                            <div class="pd-titulos">
                                @if ($veTodo)
                                    <span class="pd-bodega" title="{{ $d->bodega }}">{{ $d->bodega }}</span>
                                @endif
                                @if ($d->manifiesto !== null)
                                    <span class="pd-manifiesto">{{ $d->manifiesto }}</span>
                                    <span class="pd-cuando">{{ $d->nombre() }} · {{ $d->dia->format('d/m/Y') }}</span>
                                @else
                                    <span class="pd-dia">{{ $d->nombre() }}<span class="pd-fecha">{{ $d->dia->format('d/m/Y') }}</span></span>
                                @endif
                            </div>
                            @if ($d->dia->isToday())
                                <span class="pd-hoy">Hoy</span>
                            @endif
                        </header>

                        <div class="pd-cifras">
                            <div class="pd-cuantas">
                                <strong>{{ number_format($liquidados ? $d->liquidadas() : $d->cuantas) }}</strong>
                                <span>{{ match (true) {
                                    $liquidados => $d->liquidadas() === 1 ? 'entregada' : 'entregadas',
                                    $impresos => $d->cuantas === 1 ? 'factura' : 'facturas',
                                    $porValidar => 'por validar',
                                    default => $d->cuantas === 1 ? 'validado' : 'validados',
                                } }}</span>
                            </div>
                            <div class="pd-total">{{ lempiras($d->total) }}</div>
                        </div>

                        <ul class="pd-datos">
                            @if ($impresos)
                                @if ($d->numeros() !== null)
                                    <li title="Del {{ $d->desde }} al {{ $d->hasta }}"><span>Números</span><b>{{ $d->numeros() }}</b></li>
                                @endif
                                <li><span>Anuladas</span><b @class(['mal' => $d->anuladas > 0])>{{ number_format($d->anuladas) }}</b></li>
                                <li><span>Copias</span><b>{{ number_format($d->copias) }}</b></li>
                                @if ($d->sustituciones > 0)
                                    <li title="Facturas que sustituyen a una anulada (se corrigió el pedido)"><span>Sustituyen a anuladas</span><b>{{ number_format($d->sustituciones) }}</b></li>
                                @endif
                                @if ($d->cambios > 0)
                                    <li title="Órdenes de cambio que van con este manifiesto: salen en sus hojas y se marcan entregadas al liquidarlo"><span>Órdenes de cambio</span><b>{{ number_format($d->cambios) }}</b></li>
                                @endif
                            @else
                                <li><span>Vendedores</span><b>{{ number_format($d->vendedores) }}</b></li>
                                @if ($d->reimpresiones > 0)
                                    <li><span>Por reimprimir (corregidos)</span><b>{{ number_format($d->reimpresiones) }}</b></li>
                                @endif
                            @endif
                        </ul>

                        @if ($liquidados && $cuadre !== null)
                            <div @class(['pd-aviso', 'bien' => abs((float) $d->diferencia) < 0.005, 'mal' => (float) $d->diferencia <= -0.005, 'falta' => (float) $d->diferencia >= 0.005])>
                                <b>{{ $cuadre }}</b>
                                <span>Así cuadró el dinero al liquidarlo.</span>
                            </div>
                        @elseif ($impresos && ! $liquidados && $d->sinImprimir > 0)
                            <div class="pd-aviso falta">
                                <b>{{ $d->sinImprimir === 1 ? 'Falta 1 pedido' : 'Faltan '.number_format($d->sinImprimir).' pedidos' }} por validar o imprimir</b>
                                <span>Termínelos (o anúlelos) para poder liquidar.</span>
                            </div>
                        @elseif ($impresos && $d->liquidando)
                            <div class="pd-aviso">
                                <b>Liquidación empezada</b>
                                <span>Falta guardarla: «Seguir liquidando».</span>
                            </div>
                        @endif

                        <footer class="pd-pie">
                            <div class="pd-secundarios">
                                <x-filament::button size="sm" color="gray" outlined icon="heroicon-o-eye" wire:click="verManifiesto({{ $d->manifiestoId ?? 'null' }})">
                                    Ver
                                </x-filament::button>
                                @if ($hojas && $d->manifiestoId !== null)
                                    <x-filament::button size="sm" color="gray" outlined icon="heroicon-o-document-text" wire:click="mountAction('hojasManifiesto', {{ $argumentos }})" :title="'Sublista de productos, sublista de facturas y resumen del manifiesto'.($veTodo ? ', y su bitácora' : '')">
                                        Hojas
                                    </x-filament::button>
                                @endif
                            </div>
                            @if ($impresos && ! $liquidados && $imprime && $d->manifiestoId !== null && $d->cuantas > 0)
                                <x-filament::button size="sm" color="primary" outlined icon="heroicon-o-document-duplicate" wire:click="mountAction('reimprimirManifiesto', {{ $argumentos }})" title="Escoger cuáles facturas salen otra vez (como copia), viendo cómo van a salir">
                                    Reimprimir
                                </x-filament::button>
                            @endif
                            @if ($liquida)
                                @if ($d->sinImprimir > 0)
                                    <x-filament::button size="sm" icon="heroicon-o-banknotes" :disabled="true" title="Faltan pedidos de este manifiesto por validar o imprimir">
                                        Liquidar
                                    </x-filament::button>
                                @else
                                    <x-filament::button size="sm" icon="heroicon-o-banknotes" wire:click="mountAction('liquidarManifiesto', {{ $argumentos }})">
                                        {{ $d->liquidando ? 'Seguir liquidando' : 'Liquidar' }}
                                    </x-filament::button>
                                @endif
                            @elseif ($verLaLiquidacion !== null)
                                <x-filament::button size="sm" color="gray" icon="heroicon-o-banknotes" tag="a" :href="$verLaLiquidacion">
                                    Ver liquidación
                                </x-filament::button>
                            @elseif ($porValidar && $valida)
                                <x-filament::button size="sm" color="success" icon="heroicon-o-clipboard-document-check" wire:click="mountAction('validarManifiesto', {{ $argumentos }})">
                                    {{ $d->cuantas === 1 ? 'Validar' : 'Validar los '.number_format($d->cuantas) }}
                                </x-filament::button>
                            @elseif (! $impresos && ! $porValidar && $imprime)
                                <x-filament::button size="sm" icon="heroicon-o-printer" wire:click="mountAction('imprimirManifiesto', {{ $argumentos }})">
                                    {{ $d->cuantas === 1 ? 'Imprimir' : 'Imprimir las '.number_format($d->cuantas) }}
                                </x-filament::button>
                            @endif
                        </footer>
                    </article>
                @endforeach
            </div>

            @if ($hayMas)
                <div class="pd-mas">
                    <x-filament::button color="gray" outlined icon="heroicon-o-chevron-down" wire:click="masDias">
                        Ver más manifiestos
                    </x-filament::button>
                </div>
            @endif
        @endif

        {{-- Por manifiesto no se dibuja la tabla, que es la que trae los modales de las acciones (Hojas, Validar, Imprimir, Liquidar). --}}
        <x-filament-actions::modals />
    @endif
</div>
