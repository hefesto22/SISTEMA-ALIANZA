{{--
    Pendiente, Por imprimir, Impreso y Cargado de Pedidos (App\Filament\Resources\Pedidos\Pages\ListPedidos):
    arriba el cambio de vista (Por día / Uno por uno); por día, un cuadro por día y
    bodega (App\Domain\Facturacion\DiaDeFacturacion), del más reciente al más viejo.
      - Pendiente: Ver (las tarjetas de ese día) · Hoja de alisto (lo que se saca
        de la bodega para apartarlo; ListPedidos::alistoDiaAction) · Validar los N
        (todos de un solo, del más viejo al más nuevo; ListPedidos::validarDiaAction).
      - Por imprimir: Ver (las tarjetas de ese día) · Imprimir las N (modal con la vista previa).
      - Impreso (los manifiestos con facturas por cargar; cada cuadro es el
        manifiesto de un día de una bodega, MAN-COP-00012): Ver · Hojas (la
        sublista de productos, la de facturas y el resumen para cuadrar;
        ListPedidos::hojasManifiestoAction) · Cargar camión (las facturas del
        manifiesto que todavía se pueden cargar; ListPedidos::cargarDiasAction).
        Cada cuadro dice cuántas van cargadas y cuántas faltan, y trae una
        casilla: se marcan varios manifiestos de una bodega y la barra de abajo
        carga el camión con todos.
      - Cargado (los manifiestos con facturas que ya van en una carga): Ver · Hojas.
    Arriba, junto a Por día / Uno por uno, se filtran los cuadros
    (ListPedidos::filtroDeCuadros): la bodega (administración), el vendedor,
    la ruta (Impreso y Cargado) y el conductor (Cargado). Los cuadros cuentan
    solo eso, y Ver, Hojas, Cargar camión, Imprimir y Validar salen con eso.
    Por día la tabla no se dibuja y con ella no salen los modales de las
    acciones: aquí se ponen (x-filament-actions::modals).
    Datos: ListPedidos::datosPorDia().
--}}
@php
    /** @var list<\App\Domain\Facturacion\DiaDeFacturacion> $dias */
    $dias ??= [];
    $porDia ??= true;
    $porValidar ??= false;
    $valida ??= false;
    $impresos ??= false;
    $hayMas ??= false;
    $veTodo ??= false;
    $imprime ??= false;
    $resumen ??= false;
    $cargar ??= false;
    $cargados ??= false;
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
    /* Filtro de los cuadros */
    .pd-filtros { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 0.6rem 0.75rem; padding: 0.75rem 0.9rem; border-radius: 0.75rem; border: 1px solid var(--pd-borde); background: var(--pd-fondo); }
    .pd-filtro { display: grid; gap: 0.25rem; min-width: 0; flex: 1 1 11rem; max-width: 18rem; }
    .pd-filtro > span { font-size: 0.7rem; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--pd-tenue); }
    .pd-filtro select { width: 100%; padding: 0.45rem 2rem 0.45rem 0.65rem; border-radius: 0.5rem; border: 1px solid var(--gray-300); font-size: 0.875rem; color: var(--gray-950); background-color: #fff; }
    .dark .pd-filtro select { border-color: rgb(255 255 255 / 0.15); color: #fff; background-color: var(--gray-900); }
    .pd-filtro.activo select { border-color: var(--primary-500); box-shadow: 0 0 0 1px var(--primary-500); }
    .pd-quitar { display: inline-flex; align-items: center; gap: 0.3rem; padding: 0.45rem 0.6rem; border-radius: 0.5rem; font-size: 0.85rem; font-weight: 600; color: var(--primary-600); }
    .dark .pd-quitar { color: var(--primary-400); }
    .pd-quitar:hover { background: color-mix(in oklab, var(--primary-500) 10%, transparent); }
    .pd-filtrado { margin: 0; font-size: 0.85rem; font-weight: 600; color: var(--primary-600); }
    .dark .pd-filtrado { color: var(--primary-400); }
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
    /* Cuánto del día ya va en el camión. */
    .pd-avance { display: grid; gap: 0.45rem; padding: 0.7rem 0.8rem; border-radius: 0.6rem; border: 1px solid var(--pd-borde); background: color-mix(in oklab, var(--gray-400) 7%, transparent); }
    .pd-avance-texto { display: flex; align-items: baseline; justify-content: space-between; gap: 0.75rem; font-size: 0.8rem; }
    .pd-avance-texto span { color: var(--pd-tenue); }
    .pd-avance-texto b { font-weight: 600; font-variant-numeric: tabular-nums; }
    .pd-avance-barra { height: 0.4rem; border-radius: 999px; overflow: hidden; background: color-mix(in oklab, var(--gray-400) 28%, transparent); }
    .pd-avance-barra span { display: block; height: 100%; width: var(--avance, 0%); border-radius: inherit; background: var(--primary-500); }
    .pd-avance.completo .pd-avance-barra span { background: var(--success-500); }
    .pd-avance small { font-size: 0.75rem; font-weight: 600; color: var(--primary-600); }
    .pd-avance.completo small { color: var(--success-600); }
    .dark .pd-avance small { color: var(--primary-400); }
    .dark .pd-avance.completo small { color: var(--success-400); }
    /* Abajo: los secundarios en una fila, parejos; el principal a todo lo ancho. */
    .pd-pie { margin-top: auto; display: grid; gap: 0.5rem; padding-top: 0.9rem; border-top: 1px solid var(--pd-borde); }
    .pd-secundarios { display: flex; gap: 0.5rem; min-width: 0; }
    .pd-secundarios > .fi-btn { flex: 1 1 auto; justify-content: center; }
    .pd-pie > .fi-btn { width: 100%; justify-content: center; }
    .pd-vacio { padding: 3rem 1rem; text-align: center; color: var(--pd-tenue); border: 1px dashed var(--pd-borde); border-radius: 0.75rem; }
    .pd-mas { display: flex; justify-content: center; }
    /* Escoger días para cargar el camión. */
    .pd-titulo { display: flex; align-items: center; gap: 0.65rem; min-width: 0; cursor: pointer; }
    .pd-titulo:has(.pd-escoger:disabled) { cursor: default; }
    .pd-escoger { flex: none; }
    .pd-cuadro:has(.pd-escoger:checked) { border-color: var(--primary-500); box-shadow: 0 0 0 1px var(--primary-500); background: color-mix(in oklab, var(--primary-500) 5%, var(--pd-fondo)); }
    .pd-barra { position: sticky; bottom: 1rem; z-index: 10; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem 1rem; padding: 0.75rem 1rem; border-radius: 0.75rem; border: 1px solid color-mix(in oklab, var(--primary-500) 50%, transparent); background: var(--pd-fondo); box-shadow: 0 12px 28px -12px rgb(0 0 0 / 0.45); }
    .pd-barra-texto { display: grid; gap: 0.1rem; min-width: 0; }
    .pd-barra-texto b { font-size: 0.95rem; font-weight: 700; }
    .pd-barra-texto span { font-size: 0.8rem; color: var(--pd-tenue); overflow-wrap: anywhere; }
</style>

<div
    class="pd"
    @if ($porDia) wire:poll.30s @endif
    @if ($cargar)
        x-data="{
            escogidos: [],
            marcados() {
                const escogidos = this.escogidos;

                return [...this.$root.querySelectorAll('input.pd-escoger')].filter((i) => escogidos.includes(i.value));
            },
            otra(bodega) {
                return this.escogidos.length > 0 && this.escogidos[0].split('|')[1] !== String(bodega);
            },
            resumen() {
                const dias = this.escogidos.length;
                const facturas = this.marcados().reduce((suma, i) => suma + Number(i.dataset.cuantas), 0);

                return (dias === 1 ? '1 manifiesto' : dias + ' manifiestos') + ' · ' + (facturas === 1 ? '1 factura' : facturas.toLocaleString('es-HN') + ' facturas') + ' para cargar';
            },
            detalle() {
                const marcados = this.marcados().sort((a, b) => a.value.localeCompare(b.value));

                return [marcados[0]?.dataset.bodega, marcados.map((i) => i.dataset.corto).join(', ')].filter(Boolean).join(' · ');
            },
            cargar() {
                this.$wire.mountAction('cargarDias', { dias: this.escogidos.map((v) => v.split('|')[0]), bodega: Number(this.escogidos[0].split('|')[1]) });
            },
        }"
    @endif
>
    <div class="pd-arriba">
        <div class="pd-vistas" role="group" aria-label="Cómo ver los pedidos">
            <button type="button" wire:click="$set('vista', null)" @class(['pd-vista', 'activa' => $porDia]) aria-pressed="{{ $porDia ? 'true' : 'false' }}">
                {{ svg('heroicon-o-calendar-days', 'pd-icono') }}
                Por día
            </button>
            <button type="button" wire:click="$set('vista', 'lista')" @class(['pd-vista', 'activa' => ! $porDia]) aria-pressed="{{ $porDia ? 'false' : 'true' }}">
                {{ svg('heroicon-o-squares-2x2', 'pd-icono') }}
                Uno por uno
            </button>
        </div>
        @if ($porDia)
            <p class="pd-ayuda">
                {{ match (true) {
                    $cargados => 'Los manifiestos que ya tienen facturas en una carga del camión (o ya entregadas). Cada bodega abre uno por día, solo, con su número.',
                    $impresos => 'Un manifiesto por día y bodega con las facturas que se imprimieron: cuántas, por cuánto, con qué números y cuántas faltan de cargar en el camión.'.($cargar ? ' Marque uno o varios para cargar el camión de un solo.' : ''),
                    $porValidar => 'Los pedidos por validar, por el día del pedido: saque la hoja de alisto para apartar lo de un día y valídelos todos de un solo. Para revisar o cambiar uno, use Uno por uno.',
                    default => 'Los pedidos listos para imprimir, por el día del pedido: imprima todas las de un día de un solo.',
                } }}
            </p>
        @endif
    </div>

    @if ($porDia && $filtros !== null)
        @php
            $hayOpciones = $filtros['bodegas'] !== [] || $filtros['vendedores'] !== [] || ($impresos && $filtros['rutas'] !== []) || ($cargados && $filtros['conductores'] !== []);
        @endphp
        @if ($hayOpciones)
            <div class="pd-filtros" role="group" aria-label="Filtrar los cuadros">
                @if ($veTodo && $filtros['bodegas'] !== [])
                    <label @class(['pd-filtro', 'activo' => ($filtro->bodega ?? null) !== null])>
                        <span>Bodega</span>
                        <select wire:model.live="bodegaDeCuadros">
                            <option value="">Todas las bodegas</option>
                            @foreach ($filtros['bodegas'] as $id => $nombre)
                                <option value="{{ $id }}">{{ $nombre }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                @if ($impresos && $filtros['rutas'] !== [])
                    <label @class(['pd-filtro', 'activo' => ($filtro->ruta ?? null) !== null])>
                        <span>Ruta</span>
                        <select wire:model.live="rutaDeCuadros">
                            <option value="">Todas las rutas</option>
                            @foreach ($filtros['rutas'] as $id => $nombre)
                                <option value="{{ $id }}">{{ $nombre }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                @if ($filtros['vendedores'] !== [])
                    <label @class(['pd-filtro', 'activo' => ($filtro->vendedor ?? null) !== null])>
                        <span>Vendedor</span>
                        <select wire:model.live="vendedorDeCuadros">
                            <option value="">Todos los vendedores</option>
                            @foreach ($filtros['vendedores'] as $id => $nombre)
                                <option value="{{ $id }}">{{ $nombre }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                @if ($cargados && $filtros['conductores'] !== [])
                    <label @class(['pd-filtro', 'activo' => ($filtro->conductor ?? null) !== null])>
                        <span>Conductor</span>
                        <select wire:model.live="conductorDeCuadros">
                            <option value="">Todos los conductores</option>
                            @foreach ($filtros['conductores'] as $id => $nombre)
                                <option value="{{ $id }}">{{ $nombre }}</option>
                            @endforeach
                        </select>
                    </label>
                @endif
                @if ($filtrando)
                    <button type="button" class="pd-quitar" wire:click="quitarFiltroDeCuadros">
                        {{ svg('heroicon-o-x-mark', 'pd-icono') }}
                        Quitar filtro
                    </button>
                @endif
            </div>
            @if ($filtrando && filled($nombreDelFiltro))
                <p class="pd-filtrado">Los cuadros cuentan solo lo de {{ $nombreDelFiltro }}.</p>
            @endif
        @endif
    @endif

    @if ($porDia)
        @if ($dias === [])
            <div class="pd-vacio">{{ match (true) {
                $filtrando => 'No hay nada con ese filtro en esta pestaña. Quítelo o escoja otro.',
                $cargados => 'Todavía no hay facturas en una carga del camión.',
                $impresos => 'No hay facturas por cargar: todas las impresas ya van en una carga.',
                $porValidar => 'No hay pedidos por validar.',
                default => 'No hay pedidos por imprimir.',
            } }}</div>
        @else
            <div class="pd-cuadros">
                @foreach ($dias as $d)
                    @php
                        $argumentos = \Illuminate\Support\Js::from(['dia' => $d->dia->format('Y-m-d'), 'bodega' => $d->bodegaId]);
                        $valor = $d->dia->format('Y-m-d').'|'.$d->bodegaId;
                        $pendientes = $d->sinCargar;
                        $conManifiesto = $impresos && $d->manifiesto !== null;
                    @endphp
                    <article @class(['pd-cuadro', 'hoy' => $d->dia->isToday()]) wire:key="cuadro-{{ $d->clave() }}">
                        <header class="pd-cabeza">
                            @if ($cargar)
                                <label class="pd-titulo">
                                    <input
                                        type="checkbox"
                                        class="fi-checkbox-input pd-escoger"
                                        value="{{ $valor }}"
                                        x-model="escogidos"
                                        data-cuantas="{{ $pendientes }}"
                                        data-corto="{{ $d->manifiesto ?? $d->dia->format('d/m') }}"
                                        data-bodega="{{ $veTodo ? $d->bodega : '' }}"
                                        @if ($pendientes === 0)
                                            disabled
                                            title="Ya no quedan facturas de este manifiesto para cargar"
                                        @else
                                            x-bind:disabled="otra({{ $d->bodegaId }})"
                                            x-bind:title="otra({{ $d->bodegaId }}) ? 'Una carga lleva facturas de una sola bodega' : 'Escoger este manifiesto para cargar el camión'"
                                        @endif
                                    >
                                    <span class="pd-titulos">
                                        @if ($veTodo)
                                            <span class="pd-bodega" title="{{ $d->bodega }}">{{ $d->bodega }}</span>
                                        @endif
                                        @if ($conManifiesto)
                                            <span class="pd-manifiesto">{{ $d->manifiesto }}</span>
                                            <span class="pd-cuando">{{ $d->nombre() }} · {{ $d->dia->format('d/m/Y') }}</span>
                                        @else
                                            @if ($conManifiesto)
                                        <span class="pd-manifiesto">{{ $d->manifiesto }}</span>
                                        <span class="pd-cuando">{{ $d->nombre() }} · {{ $d->dia->format('d/m/Y') }}</span>
                                    @else
                                        <span class="pd-dia">{{ $d->nombre() }}<span class="pd-fecha">{{ $d->dia->format('d/m/Y') }}</span></span>
                                    @endif
                                        @endif
                                    </span>
                                </label>
                            @else
                                <div class="pd-titulos">
                                    @if ($veTodo)
                                        <span class="pd-bodega" title="{{ $d->bodega }}">{{ $d->bodega }}</span>
                                    @endif
                                    <span class="pd-dia">{{ $d->nombre() }}<span class="pd-fecha">{{ $d->dia->format('d/m/Y') }}</span></span>
                                </div>
                            @endif
                            @if ($d->dia->isToday())
                                <span class="pd-hoy">Hoy</span>
                            @endif
                        </header>

                        <div class="pd-cifras">
                            <div class="pd-cuantas">
                                <strong>{{ number_format($d->cuantas) }}</strong>
                                <span>{{ match (true) {
                                    $impresos => $d->cuantas === 1 ? 'factura' : 'facturas',
                                    $porValidar => 'por validar',
                                    default => 'por imprimir',
                                } }}</span>
                            </div>
                            <div class="pd-total">{{ lempiras($d->total) }}</div>
                        </div>

                        <ul class="pd-datos">
                            @if ($impresos)
                                <li title="Del {{ $d->desde }} al {{ $d->hasta }}"><span>Números</span><b>{{ $d->numeros() }}</b></li>
                                <li><span>Anuladas</span><b @class(['mal' => $d->anuladas > 0])>{{ number_format($d->anuladas) }}</b></li>
                                <li><span>Copias</span><b>{{ number_format($d->copias) }}</b></li>
                                @if ($d->sustituciones > 0)
                                    <li title="Facturas de este día que sustituyen a una anulada (de este día o de antes)"><span>Sustituyen a anuladas</span><b>{{ number_format($d->sustituciones) }}</b></li>
                                @endif
                            @else
                                <li><span>Vendedores</span><b>{{ number_format($d->vendedores) }}</b></li>
                                @if ($d->reimpresiones > 0)
                                    <li><span>Por reimprimir (corregidos)</span><b>{{ number_format($d->reimpresiones) }}</b></li>
                                @endif
                            @endif
                        </ul>

                        @if ($impresos)
                            @php
                                $avance = $d->cuantas > 0 ? (int) round($d->cargadas() * 100 / $d->cuantas) : 0;
                            @endphp
                            <div @class(['pd-avance', 'completo' => $pendientes === 0]) title="Las que ya van en una carga, ya se entregaron o su día ya salió en su ruta">
                                <div class="pd-avance-texto">
                                    <span>En el camión</span>
                                    <b>{{ number_format($d->cargadas()) }} de {{ number_format($d->cuantas) }}</b>
                                </div>
                                <div class="pd-avance-barra" style="--avance: {{ $avance }}%"><span></span></div>
                                <small>{{ $pendientes === 0 ? 'Todas cargadas' : ($pendientes === 1 ? 'Falta 1 por cargar' : 'Faltan '.number_format($pendientes).' por cargar') }}</small>
                            </div>
                        @endif

                        <footer class="pd-pie">
                            <div class="pd-secundarios">
                                <x-filament::button size="sm" color="gray" outlined icon="heroicon-o-eye" wire:click="verDia('{{ $d->dia->format('Y-m-d') }}', {{ $d->bodegaId }}, {{ $d->manifiestoId ?? 'null' }})">
                                    Ver
                                </x-filament::button>
                                @if ($conManifiesto && $resumen)
                                    <x-filament::button size="sm" color="gray" outlined icon="heroicon-o-document-text" wire:click="mountAction('hojasManifiesto', {{ \Illuminate\Support\Js::from(['manifiesto' => $d->manifiestoId]) }})" title="Sublista de productos, sublista de facturas y resumen del manifiesto">
                                        Hojas
                                    </x-filament::button>
                                @elseif ($porValidar && $valida)
                                    <x-filament::button size="sm" color="gray" outlined icon="heroicon-o-clipboard-document-list" wire:click="mountAction('alistoDia', {{ $argumentos }})">
                                        Hoja de alisto
                                    </x-filament::button>
                                @endif
                            </div>
                            @if ($cargar && $pendientes > 0)
                                <x-filament::button size="sm" icon="heroicon-o-truck" wire:click="mountAction('cargarDias', {{ \Illuminate\Support\Js::from(['dias' => [$d->dia->format('Y-m-d')], 'bodega' => $d->bodegaId]) }})">
                                    Cargar camión
                                </x-filament::button>
                            @elseif ($porValidar && $valida)
                                <x-filament::button size="sm" color="success" icon="heroicon-o-clipboard-document-check" wire:click="mountAction('validarDia', {{ $argumentos }})">
                                    {{ $d->cuantas === 1 ? 'Validar' : 'Validar los '.number_format($d->cuantas) }}
                                </x-filament::button>
                            @elseif (! $impresos && ! $porValidar && $imprime)
                                <x-filament::button size="sm" icon="heroicon-o-printer" wire:click="mountAction('imprimirDia', {{ $argumentos }})">
                                    {{ $d->cuantas === 1 ? 'Imprimir' : 'Imprimir las '.number_format($d->cuantas) }}
                                </x-filament::button>
                            @endif
                        </footer>
                    </article>
                @endforeach
            </div>

            @if ($cargar)
                <div class="pd-barra" x-show="escogidos.length > 0" x-cloak x-transition.opacity>
                    <div class="pd-barra-texto">
                        <b x-text="resumen()"></b>
                        <span x-text="detalle()"></span>
                    </div>
                    <div class="pd-botones">
                        <x-filament::button size="sm" color="gray" outlined x-on:click="escogidos = []">
                            Quitar
                        </x-filament::button>
                        <x-filament::button size="sm" icon="heroicon-o-truck" x-on:click="cargar()">
                            Cargar camión
                        </x-filament::button>
                    </div>
                </div>
            @endif

            @if ($hayMas)
                <div class="pd-mas">
                    <x-filament::button color="gray" outlined icon="heroicon-o-chevron-down" wire:click="masDias">
                        {{ $impresos ? 'Ver más manifiestos' : 'Ver más días' }}
                    </x-filament::button>
                </div>
            @endif
        @endif

        {{-- Por día no se dibuja la tabla, que es la que trae los modales de las acciones (Hoja de alisto, Validar, Imprimir, Hojas). --}}
        <x-filament-actions::modals />
    @endif
</div>
