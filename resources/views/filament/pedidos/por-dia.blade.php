{{--
    Pendiente, Validado, Impreso y Liquidado de Pedidos (App\Filament\Resources\Pedidos\Pages\ListPedidos):
    arriba, en una sola línea (diseño compacto del 2026-12-09, canvas «Pedidos
    por manifiesto compacto»): el cambio de vista (Por manifiesto / Uno por
    uno), los filtros, el resumen de lo que se ve y la ayuda (?). Por
    manifiesto, un renglón por manifiesto (los pedidos de un día de una
    bodega, de todos sus vendedores, MAN-COP-00012;
    App\Domain\Facturacion\DiaDeFacturacion), del día más reciente al más
    viejo: manifiesto y fecha, cuántos, total, el detalle de la pestaña y las
    acciones a la derecha. El de hoy va marcado. En el celular cada renglón
    se apila.
      - Pendiente: Ver (las tarjetas de ese manifiesto) · Hojas (la sublista
        de productos, la de facturas y el resumen de esos pedidos;
        ListPedidos::hojasManifiestoAction) · Validar los N (todos de un solo,
        del más viejo al más nuevo; ListPedidos::validarManifiestoAction).
      - Validado: Ver · Hojas (de esos pedidos) · Regresar a pendiente
        (escoger cuáles regresan tal cual se validaron, para corregirlos en
        Pendiente; ListPedidos::regresarManifiestoAction, 2026-12-28) ·
        Imprimir las N (modal con la vista previa).
      - Impreso (los manifiestos con facturas por liquidar): Ver · Hojas (la
        sublista de productos, la de facturas y el resumen para cuadrar, de
        las facturas) · Reimprimir (escoger cuáles salen otra vez, como copia,
        con la vista previa; ListPedidos::reimprimirManifiestoAction) ·
        Liquidar (abre su liquidación, un solo cuadre;
        ListPedidos::liquidarManifiestoAction). Si le faltan pedidos por
        validar o imprimir, lo dice: al liquidar pasan solos al manifiesto
        que sigue (2026-12-19). La de un solo vendedor sí pide impresos los
        suyos.
      - Liquidado: lo que se entregó, cómo cuadró · Ver · Hojas · Reimprimir
        (las que se entregaron; 2026-12-10) · Ver liquidación.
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
    /** Con un solo vendedor escogido, "Liquidar" es de solo sus facturas: su código. */
    $aparte ??= null;
    /** @var \App\Domain\Facturacion\FiltroDeCuadros|null $filtro */
    $filtro ??= null;
@endphp

<style>
    /* Mismos tonos que las tarjetas de pedidos: en oscuro el texto tenue usa gray-400. */
    .pd { --pd-tenue: var(--gray-500); --pd-borde: var(--gray-200); --pd-linea: var(--gray-100); --pd-fondo: #fff; --pd-cabeza: var(--gray-50); display: grid; gap: 0.75rem; min-width: 0; }
    .dark .pd { --pd-tenue: var(--gray-400); --pd-borde: rgb(255 255 255 / 0.1); --pd-linea: rgb(255 255 255 / 0.06); --pd-fondo: var(--gray-900); --pd-cabeza: rgb(255 255 255 / 0.02); }
    /* Arriba, en una línea: vistas · filtros · resumen · ayuda. */
    .pd-arriba { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem; }
    .pd-vistas { display: inline-flex; gap: 0.15rem; padding: 0.2rem; border-radius: 0.6rem; border: 1px solid var(--pd-borde); background: var(--pd-fondo); }
    .pd-vista { display: inline-flex; align-items: center; gap: 0.35rem; height: 1.9rem; padding: 0 0.65rem; border-radius: 0.45rem; font-size: 0.8rem; font-weight: 600; color: var(--pd-tenue); }
    .pd-vista:hover { color: inherit; }
    .pd-vista.activa { color: var(--primary-600); background: color-mix(in oklab, var(--primary-500) 14%, transparent); }
    .dark .pd-vista.activa { color: var(--primary-400); }
    .pd-icono { width: 1rem; height: 1rem; flex: none; }
    .pd-raya { width: 1px; height: 1.5rem; background: var(--pd-borde); }
    .pd-filtro { width: 12.5rem; min-width: 0; }
    .pd-filtro.ancho { width: 14rem; }
    .pd-filtro .fi-input-wrp { min-height: 2.25rem; }
    .pd-filtro .fi-select-input { font-size: 0.8125rem; }
    .pd-filtro.activo .fi-input-wrp { --tw-ring-color: var(--primary-600); background-color: color-mix(in oklab, var(--primary-500) 6%, #fff); }
    .dark .pd-filtro.activo .fi-input-wrp { --tw-ring-color: var(--primary-500); background-color: color-mix(in oklab, var(--primary-500) 12%, transparent); }
    .pd-filtro.activo .fi-input-wrp-prefix .fi-icon { color: var(--primary-600); }
    .dark .pd-filtro.activo .fi-input-wrp-prefix .fi-icon { color: var(--primary-400); }
    /* Rutas y vendedores: un botón como los selects que abre la lista con casillas (se escogen varios). */
    .pd-varios { position: relative; }
    .pd-varios-boton { display: flex; align-items: center; gap: 0.5rem; width: 100%; min-height: 2.25rem; padding: 0 0.6rem 0 0.75rem; border-radius: 0.5rem; background: #fff; box-shadow: 0 0 0 1px var(--gray-950-a10, rgba(3, 7, 18, 0.1)); font-size: 0.8125rem; color: var(--gray-950); text-align: start; }
    .dark .pd-varios-boton { background: rgba(255, 255, 255, 0.05); box-shadow: 0 0 0 1px rgba(255, 255, 255, 0.2); color: #fff; }
    .pd-varios-icono { width: 1.25rem; height: 1.25rem; flex: none; color: var(--gray-400); }
    .pd-varios-texto { flex: 1; min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .pd-varios-flecha { width: 1rem; height: 1rem; flex: none; color: var(--gray-400); }
    .pd-varios.activo .pd-varios-boton { box-shadow: 0 0 0 2px var(--primary-600); background-color: color-mix(in oklab, var(--primary-500) 6%, #fff); }
    .dark .pd-varios.activo .pd-varios-boton { box-shadow: 0 0 0 2px var(--primary-500); background-color: color-mix(in oklab, var(--primary-500) 12%, transparent); }
    .pd-varios.activo .pd-varios-icono { color: var(--primary-600); }
    .dark .pd-varios.activo .pd-varios-icono { color: var(--primary-400); }
    .pd-varios-menu { position: absolute; z-index: 30; inset-inline-start: 0; top: calc(100% + 0.35rem); min-width: 100%; width: max-content; max-width: 22rem; max-height: 20rem; overflow-y: auto; padding: 0.3rem; border-radius: 0.6rem; background: #fff; box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.15), 0 0 0 1px rgba(3, 7, 18, 0.08); }
    .dark .pd-varios-menu { background: var(--gray-900); box-shadow: 0 10px 25px -5px rgba(0, 0, 0, 0.5), 0 0 0 1px rgba(255, 255, 255, 0.1); }
    .pd-varios-op { display: flex; align-items: center; gap: 0.55rem; width: 100%; padding: 0.45rem 0.55rem; border-radius: 0.4rem; font-size: 0.8125rem; color: var(--gray-700); text-align: start; }
    .dark .pd-varios-op { color: var(--gray-200); }
    .pd-varios-op:hover { background: var(--gray-50); }
    .dark .pd-varios-op:hover { background: rgba(255, 255, 255, 0.05); }
    .pd-varios-op.marcada { font-weight: 600; color: var(--gray-950); }
    .dark .pd-varios-op.marcada { color: #fff; }
    .pd-varios-caja { display: inline-flex; align-items: center; justify-content: center; width: 1rem; height: 1rem; flex: none; border-radius: 0.25rem; box-shadow: 0 0 0 1px var(--gray-300); }
    .dark .pd-varios-caja { box-shadow: 0 0 0 1px var(--gray-600); }
    .pd-varios-op.marcada .pd-varios-caja { background: var(--primary-600); box-shadow: none; }
    .pd-varios-palomita { width: 0.8rem; height: 0.8rem; color: #fff; }
    .pd-quitar { display: inline-flex; align-items: center; gap: 0.25rem; height: 2.25rem; padding: 0 0.6rem; border-radius: 0.5rem; font-size: 0.8rem; font-weight: 600; color: var(--primary-600); }
    .dark .pd-quitar { color: var(--primary-400); }
    .pd-quitar:hover { background: color-mix(in oklab, var(--primary-500) 10%, transparent); }
    .pd-resumen { margin-inline-start: auto; font-size: 0.8rem; color: var(--pd-tenue); font-variant-numeric: tabular-nums; white-space: nowrap; }
    .pd-resumen b { font-weight: 600; color: var(--gray-950); }
    .dark .pd-resumen b { color: var(--gray-100); }
    .pd-ayuda { display: inline-grid; place-items: center; width: 2rem; height: 2rem; border-radius: 0.5rem; border: 1px solid var(--pd-borde); font-size: 0.8rem; font-weight: 700; color: var(--pd-tenue); cursor: help; }
    .pd-filtrado { display: flex; align-items: center; gap: 0.4rem; margin: -0.25rem 0 0; font-size: 0.8rem; color: var(--pd-tenue); }
    .pd-filtrado .pd-icono { color: var(--primary-600); }
    .dark .pd-filtrado .pd-icono { color: var(--primary-400); }
    /* Un renglón por manifiesto. */
    .pd-lista { border: 1px solid var(--pd-borde); border-radius: 0.75rem; background: var(--pd-fondo); overflow: hidden; }
    .pd-fila { display: grid; grid-template-columns: minmax(0, 1.4fr) 7rem 8.5rem minmax(0, 1.3fr) auto; gap: 0.9rem; align-items: center; padding: 0.7rem 1rem; }
    .pd-fila + .pd-fila { border-top: 1px solid var(--pd-linea); }
    .pd-fila.titulos { padding-block: 0.5rem; font-size: 0.66rem; font-weight: 600; letter-spacing: 0.06em; text-transform: uppercase; color: var(--pd-tenue); background: var(--pd-cabeza); border-bottom: 1px solid var(--pd-borde); }
    .pd-fila.titulos + .pd-fila { border-top: 0; }
    .pd-fila.hoy { background: color-mix(in oklab, var(--primary-500) 5%, transparent); box-shadow: inset 3px 0 0 var(--primary-500); }
    .pd-derecha { text-align: end; }
    .pd-manifiesto-celda { min-width: 0; }
    .pd-codigo { display: flex; align-items: center; gap: 0.5rem; min-width: 0; }
    .pd-manifiesto { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 0.92rem; font-weight: 700; letter-spacing: 0.01em; white-space: nowrap; }
    .pd-dia { font-size: 0.95rem; font-weight: 700; }
    .pd-cuando { display: block; margin-top: 0.1rem; font-size: 0.75rem; color: var(--pd-tenue); font-variant-numeric: tabular-nums; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .pd-hoy { flex: none; font-size: 0.68rem; font-weight: 700; padding: 0.05rem 0.45rem; border-radius: 999px; color: var(--primary-600); background: color-mix(in oklab, var(--primary-500) 16%, transparent); }
    .dark .pd-hoy { color: var(--primary-300); }
    .pd-cuantas { display: flex; align-items: baseline; gap: 0.35rem; white-space: nowrap; }
    .pd-cuantas strong { font-size: 1.25rem; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums; }
    .pd-cuantas span { font-size: 0.75rem; color: var(--pd-tenue); }
    .pd-cuantas.por-validar span { color: var(--warning-600); font-weight: 600; }
    .dark .pd-cuantas.por-validar span { color: var(--warning-400); }
    .pd-total { font-size: 0.95rem; font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .pd-detalle { min-width: 0; font-size: 0.8rem; line-height: 1.45; }
    .pd-detalle .tenue { color: var(--pd-tenue); }
    .pd-marcas { display: flex; flex-wrap: wrap; gap: 0.25rem; margin-top: 0.2rem; }
    .pd-marca { display: inline-block; max-width: 100%; padding: 0.05rem 0.45rem; border-radius: 0.4rem; font-size: 0.68rem; font-weight: 600; line-height: 1.45; color: var(--gray-700); background: color-mix(in oklab, var(--gray-400) 16%, transparent); }
    .dark .pd-marca { color: var(--gray-300); }
    .pd-marca.falta { color: var(--warning-700); background: color-mix(in oklab, var(--warning-500) 16%, transparent); }
    .dark .pd-marca.falta { color: var(--warning-300); }
    .pd-marca.mal { color: var(--danger-700); background: color-mix(in oklab, var(--danger-500) 14%, transparent); }
    .dark .pd-marca.mal { color: var(--danger-300); }
    .pd-marca.bien { color: var(--success-700); background: color-mix(in oklab, var(--success-500) 16%, transparent); }
    .dark .pd-marca.bien { color: var(--success-300); }
    .pd-marca.marca { color: var(--primary-700); background: color-mix(in oklab, var(--primary-500) 16%, transparent); }
    .dark .pd-marca.marca { color: var(--primary-300); }
    .pd-acciones { display: flex; flex-wrap: wrap; justify-content: flex-end; gap: 0.4rem; }
    .pd-vacio { padding: 2.25rem 1rem; text-align: center; color: var(--pd-tenue); border: 1px dashed var(--pd-borde); border-radius: 0.75rem; }
    .pd-mas { display: flex; justify-content: center; }
    @media (max-width: 1023px) {
        .pd-resumen { margin-inline-start: 0; flex-basis: 100%; }
    }
    @media (max-width: 767px) {
        .pd-filtro, .pd-filtro.ancho { width: 100%; }
        .pd-raya { display: none; }
        .pd-fila { grid-template-columns: minmax(0, 1fr) auto; gap: 0.4rem 0.75rem; }
        .pd-fila.titulos { display: none; }
        .pd-fila > .pd-detalle, .pd-fila > .pd-acciones { grid-column: 1 / -1; }
        .pd-fila > .pd-total { text-align: end; }
        .pd-acciones { justify-content: flex-start; }
    }
</style>

@php
    $suma = fn (string $campo): float => array_sum(array_map(fn (\App\Domain\Facturacion\DiaDeFacturacion $d): float => (float) $d->{$campo}, $dias));
    $cuantasEnPantalla = (int) array_sum(array_map(fn (\App\Domain\Facturacion\DiaDeFacturacion $d): int => $liquidados ? $d->liquidadas() : $d->cuantas, $dias));
    $queCuenta = match (true) {
        $liquidados => $cuantasEnPantalla === 1 ? 'entregada' : 'entregadas',
        $impresos => $cuantasEnPantalla === 1 ? 'factura' : 'facturas',
        $porValidar => 'por validar',
        default => $cuantasEnPantalla === 1 ? 'validado' : 'validados',
    };
    $columnas = match (true) {
        $liquidados => ['Entregadas', 'Cómo cuadró'],
        $impresos => ['Facturas', 'Números · copias'],
        $porValidar => ['Pedidos', 'Vendedores'],
        default => ['Validados', 'Vendedores'],
    };
    $ayuda = match (true) {
        $liquidados => 'Los manifiestos ya liquidados: lo que se entregó y cómo cuadró el dinero.',
        $impresos => 'Los manifiestos con facturas impresas que faltan de liquidar. Cuando regresa el camión, «Liquidar»: lo que se entregó, lo que no y el dinero, en un solo cuadre.',
        $porValidar => 'Los pedidos por validar, por manifiesto (los de un día de cada bodega, de todos los vendedores): saque sus hojas y valídelos todos de un solo. Para revisar o cambiar uno, use Uno por uno.',
        default => 'Los pedidos validados, por manifiesto: imprima todas las facturas de un manifiesto de un solo.',
    };
@endphp

<div class="pd" @if ($porDia) wire:poll.30s @endif>
    <div class="pd-arriba">
        <div class="pd-vistas" role="group" aria-label="Cómo ver los pedidos">
            <button type="button" wire:click="$set('vista', null)" @class(['pd-vista', 'activa' => $porDia]) aria-pressed="{{ $porDia ? 'true' : 'false' }}">
                {{ svg('heroicon-o-clipboard-document-list', 'pd-icono') }}
                Por manifiesto
            </button>
            <button type="button" wire:click="$set('vista', 'lista')" @class(['pd-vista', 'activa' => ! $porDia]) aria-pressed="{{ $porDia ? 'false' : 'true' }}">
                {{ svg('heroicon-o-queue-list', 'pd-icono') }}
                Uno por uno
            </button>
        </div>

        @if ($porDia)
            @if ($filtros !== null)
                @php
                    $conBodega = $veTodo && $filtros['bodegas'] !== [];
                    // Rutas, vendedores y zonas: se escogen uno o varios.
                    $varios = array_values(array_filter([
                        $filtros['rutas'] !== [] ? ['cual' => 'ruta', 'nombre' => 'Ruta', 'icono' => 'heroicon-m-map', 'todos' => 'Todas las rutas', 'plural' => 'rutas', 'opciones' => $filtros['rutas'], 'escogidos' => $filtro->rutas ?? []] : null,
                        $filtros['vendedores'] !== [] ? ['cual' => 'vendedor', 'nombre' => 'Vendedor', 'icono' => 'heroicon-m-user', 'todos' => 'Todos los vendedores', 'plural' => 'vendedores', 'opciones' => $filtros['vendedores'], 'escogidos' => $filtro->vendedores ?? []] : null,
                        // Zona: el municipio del cliente (2026-12-23).
                        ($filtros['zonas'] ?? []) !== [] ? ['cual' => 'zona', 'nombre' => 'Zona', 'icono' => 'heroicon-m-map-pin', 'todos' => 'Todas las zonas', 'plural' => 'zonas', 'opciones' => $filtros['zonas'], 'escogidos' => $filtro->zonas ?? []] : null,
                    ]));
                @endphp
                @if ($conBodega || $varios !== [])
                    <span class="pd-raya" aria-hidden="true"></span>
                    @if ($conBodega)
                        <div @class(['pd-filtro', 'activo' => ($filtro->bodega ?? null) !== null])>
                            <x-filament::input.wrapper prefix-icon="heroicon-m-building-storefront" inline-prefix wire:target="bodegaDeCuadros">
                                <x-filament::input.select id="pd-bodegaDeCuadros" wire:model.live="bodegaDeCuadros" inline-prefix aria-label="Filtrar por bodega" title="Bodega">
                                    <option value="">Todas las bodegas</option>
                                    @foreach ($filtros['bodegas'] as $id => $nombre)
                                        <option value="{{ $id }}">{{ $nombre }}</option>
                                    @endforeach
                                </x-filament::input.select>
                            </x-filament::input.wrapper>
                        </div>
                    @endif
                    @foreach ($varios as $campo)
                        @php
                            $escogidos = $campo['escogidos'];
                            $texto = match (count($escogidos)) {
                                0 => $campo['todos'],
                                1 => $campo['opciones'][$escogidos[0]] ?? $campo['todos'],
                                default => count($escogidos).' '.$campo['plural'],
                            };
                        @endphp
                        <div
                            @class(['pd-filtro', 'pd-varios', 'ancho' => $campo['cual'] === 'vendedor', 'activo' => $escogidos !== []])
                            wire:key="pd-varios-{{ $campo['cual'] }}"
                            x-data="{ abierto: false }"
                            x-on:click.outside="abierto = false"
                            x-on:keydown.escape.window="abierto = false"
                        >
                            <button type="button" class="pd-varios-boton" x-on:click="abierto = ! abierto" x-bind:aria-expanded="abierto ? 'true' : 'false'" aria-haspopup="true" title="{{ $campo['nombre'] }}: se pueden escoger varios">
                                {{ svg($campo['icono'], 'pd-varios-icono') }}
                                <span class="pd-varios-texto">{{ $texto }}</span>
                                {{ svg('heroicon-m-chevron-down', 'pd-varios-flecha') }}
                            </button>
                            <div class="pd-varios-menu" x-show="abierto" x-cloak x-transition.opacity role="menu" aria-label="{{ $campo['nombre'] }}">
                                <button type="button" @class(['pd-varios-op', 'marcada' => $escogidos === []]) role="menuitemcheckbox" aria-checked="{{ $escogidos === [] ? 'true' : 'false' }}" wire:click="quitarUnFiltroDeCuadros('{{ $campo['cual'] }}')">
                                    <span class="pd-varios-caja">@if ($escogidos === []){{ svg('heroicon-m-check', 'pd-varios-palomita') }}@endif</span>
                                    {{ $campo['todos'] }}
                                </button>
                                @foreach ($campo['opciones'] as $id => $nombre)
                                    @php $marcada = in_array((int) $id, $escogidos, true); @endphp
                                    <button type="button" @class(['pd-varios-op', 'marcada' => $marcada]) role="menuitemcheckbox" aria-checked="{{ $marcada ? 'true' : 'false' }}" wire:click="alternarFiltroDeCuadros('{{ $campo['cual'] }}', {{ (int) $id }})" wire:key="pd-varios-{{ $campo['cual'] }}-{{ $id }}">
                                        <span class="pd-varios-caja">@if ($marcada){{ svg('heroicon-m-check', 'pd-varios-palomita') }}@endif</span>
                                        {{ $nombre }}
                                    </button>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                    @if ($filtrando)
                        <button type="button" class="pd-quitar" wire:click="quitarFiltroDeCuadros">
                            {{ svg('heroicon-m-x-mark', 'pd-icono') }}
                            Quitar filtros
                        </button>
                    @endif
                @endif
            @endif

            @if ($dias !== [])
                <span class="pd-resumen">{{ number_format($cuantasEnPantalla) }} {{ $queCuenta }} · <b>{{ lempiras($suma('total')) }}</b></span>
            @endif
            <span class="pd-ayuda" title="{{ $ayuda }}" aria-label="{{ $ayuda }}" role="note" @if ($dias === []) style="margin-inline-start: auto" @endif>?</span>
        @endif
    </div>

    @if ($porDia && $filtrando && filled($nombreDelFiltro))
        <p class="pd-filtrado">
            {{ svg('heroicon-m-information-circle', 'pd-icono') }}
            <span>Se ve solo lo de {{ $nombreDelFiltro }}.{{ $liquida ? ($aparte !== null ? ' «Liquidar» liquida aparte solo las facturas de '.$aparte.', aunque falten las de los demás.' : ' «Liquidar» es de todo el manifiesto.') : '' }}</span>
        </p>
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
            <div class="pd-lista">
                <div class="pd-fila titulos" aria-hidden="true">
                    <span>Manifiesto</span>
                    <span>{{ $columnas[0] }}</span>
                    <span class="pd-derecha">Total</span>
                    <span>{{ $columnas[1] }}</span>
                    <span class="pd-derecha">Acciones</span>
                </div>

                @foreach ($dias as $d)
                    @php
                        $argumentos = \Illuminate\Support\Js::from(['manifiesto' => $d->manifiestoId]);
                        $cuadre = $d->cuadre();
                        $verLaLiquidacion = $liquidados && $verLiquidacion && $d->cargaId !== null ? \App\Filament\Resources\Cargas\CargaResource::getUrl('view', ['record' => $d->cargaId]) : null;
                        $hoy = $d->dia->isToday();
                        $cuando = ($hoy ? '' : $d->nombre().' · ').$d->dia->format('d/m/Y').($veTodo ? ' · '.$d->bodega : '');
                        $cuantas = $liquidados ? $d->liquidadas() : $d->cuantas;
                    @endphp
                    <article @class(['pd-fila', 'hoy' => $hoy]) wire:key="cuadro-{{ $d->clave() }}">
                        <div class="pd-manifiesto-celda">
                            <div class="pd-codigo">
                                @if ($d->manifiesto !== null)
                                    <span class="pd-manifiesto">{{ $d->manifiesto }}</span>
                                @else
                                    <span class="pd-dia">{{ $d->nombre() }}</span>
                                @endif
                                @if ($hoy)
                                    <span class="pd-hoy">Hoy</span>
                                @endif
                            </div>
                            <span class="pd-cuando" title="{{ $cuando }}">{{ $cuando }}</span>
                        </div>

                        <div @class(['pd-cuantas', 'por-validar' => $porValidar])>
                            <strong>{{ number_format($cuantas) }}</strong>
                            <span>{{ match (true) {
                                $liquidados => 'de '.number_format($d->cuantas),
                                $impresos => $d->cuantas === 1 ? 'factura' : 'facturas',
                                $porValidar => 'por validar',
                                default => $d->cuantas === 1 ? 'validado' : 'validados',
                            } }}</span>
                        </div>

                        <div class="pd-total pd-derecha">{{ lempiras($d->total) }}</div>

                        <div class="pd-detalle">
                            @if ($impresos)
                                @if ($liquidados && $cuadre !== null)
                                    <span @class(['pd-marca', 'bien' => abs((float) $d->diferencia) < 0.005, 'mal' => (float) $d->diferencia <= -0.005, 'falta' => (float) $d->diferencia >= 0.005]) title="Así cuadró el dinero al liquidarlo">{{ $cuadre }}</span>
                                    <br>
                                @endif
                                @if ($d->numeros() !== null)
                                    <span title="Del {{ $d->desde }} al {{ $d->hasta }}">N.º {{ $d->numeros() }}</span>
                                @endif
                                <span class="tenue">· {{ $d->copias === 1 ? '1 copia' : number_format($d->copias).' copias' }}</span>
                                @php
                                    $marcas = array_values(array_filter([
                                        $d->anuladas > 0 ? ['mal', $d->anuladas === 1 ? '1 anulada' : number_format($d->anuladas).' anuladas', null] : null,
                                        $d->sustituciones > 0 ? ['', number_format($d->sustituciones).' sustituye'.($d->sustituciones === 1 ? '' : 'n').' a anuladas', 'Facturas que sustituyen a una anulada (se corrigió el pedido)'] : null,
                                        $d->cambios > 0 ? ['', 'Órdenes de cambio: '.number_format($d->cambios), 'Órdenes de cambio que van con este manifiesto: salen en sus hojas y se marcan entregadas al liquidarlo'] : null,
                                        ! $liquidados && $d->sinImprimir > 0 && $aparte !== null ? ['falta', ($d->sinImprimir === 1 ? 'Falta 1 pedido' : 'Faltan '.number_format($d->sinImprimir).' pedidos').' por validar o imprimir', 'Termínelos (o anúlelos) para poder liquidar las de '.$aparte] : null,
                                        ! $liquidados && $d->sinImprimir > 0 && $aparte === null ? ['falta', ($d->sinImprimir === 1 ? '1 pedido sin imprimir' : number_format($d->sinImprimir).' pedidos sin imprimir'), 'No salieron: al liquidar pasan solos al manifiesto que sigue'] : null,
                                        ! $liquidados && $d->liquidando && ($d->sinImprimir === 0 || $aparte === null) ? ['marca', 'Liquidación empezada', 'Falta guardarla: «Seguir liquidando»'] : null,
                                    ]));
                                @endphp
                                @if ($marcas !== [])
                                    <div class="pd-marcas">
                                        @foreach ($marcas as [$tono, $texto, $titulo])
                                            <span @class(['pd-marca', $tono => $tono !== '']) @if ($titulo !== null) title="{{ $titulo }}" @endif>{{ $texto }}</span>
                                        @endforeach
                                    </div>
                                @endif
                            @else
                                <span>{{ $d->vendedores === 1 ? '1 vendedor' : number_format($d->vendedores).' vendedores' }}</span>
                                @if ($d->reimpresiones > 0)
                                    <div class="pd-marcas">
                                        <span class="pd-marca falta">Por reimprimir (corregidos): {{ number_format($d->reimpresiones) }}</span>
                                    </div>
                                @endif
                            @endif
                        </div>

                        <div class="pd-acciones">
                            <x-filament::button size="sm" color="gray" outlined icon="heroicon-o-eye" wire:click="verManifiesto({{ $d->manifiestoId ?? 'null' }})">
                                Ver
                            </x-filament::button>
                            @if ($hojas && $d->manifiestoId !== null)
                                <x-filament::button size="sm" color="gray" outlined icon="heroicon-o-document-text" wire:click="mountAction('hojasManifiesto', {{ $argumentos }})" :title="'Sublista de productos, sublista de facturas y resumen del manifiesto'.($veTodo ? ', y su bitácora' : '')">
                                    Hojas
                                </x-filament::button>
                            @endif
                            @if ($impresos && $imprime && $d->manifiestoId !== null && ($liquidados ? $d->liquidadas() : $d->cuantas) > 0)
                                <x-filament::button size="sm" color="primary" outlined icon="heroicon-o-document-duplicate" wire:click="mountAction('reimprimirManifiesto', {{ $argumentos }})" title="Escoger cuáles facturas salen otra vez (como copia), viendo cómo van a salir">
                                    Reimprimir
                                </x-filament::button>
                            @endif
                            @if ($liquida)
                                @if ($d->sinImprimir > 0 && $aparte !== null)
                                    <x-filament::button size="sm" icon="heroicon-o-banknotes" :disabled="true" :title="'Faltan pedidos de '.$aparte.' por validar o imprimir'">
                                        Liquidar las de {{ $aparte }}
                                    </x-filament::button>
                                @else
                                    <x-filament::button size="sm" icon="heroicon-o-banknotes" wire:click="mountAction('liquidarManifiesto', {{ $argumentos }})" :title="$aparte !== null ? 'Solo las facturas de '.$aparte.', con su propio cuadre; el resto del manifiesto se liquida después' : null">
                                        {{ $aparte !== null ? ($d->liquidando ? 'Seguir con las de '.$aparte : 'Liquidar las de '.$aparte) : ($d->liquidando ? 'Seguir liquidando' : 'Liquidar') }}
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
                                @if ($d->manifiestoId !== null)
                                    <x-filament::button size="sm" color="warning" outlined icon="heroicon-o-arrow-uturn-left" wire:click="mountAction('regresarManifiesto', {{ $argumentos }})" title="Escoger cuáles regresan a Pendiente tal cual se validaron, para corregirlos ahí y volverlos a validar">
                                        Regresar a pendiente
                                    </x-filament::button>
                                @endif
                                <x-filament::button size="sm" icon="heroicon-o-printer" wire:click="mountAction('imprimirManifiesto', {{ $argumentos }})">
                                    {{ $d->cuantas === 1 ? 'Imprimir' : 'Imprimir las '.number_format($d->cuantas) }}
                                </x-filament::button>
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>

            @if ($hayMas)
                <div class="pd-mas">
                    <x-filament::button color="gray" outlined size="sm" icon="heroicon-o-chevron-down" wire:click="masDias">
                        Ver más manifiestos
                    </x-filament::button>
                </div>
            @endif
        @endif

        {{-- Por manifiesto no se dibuja la tabla, que es la que trae los modales de las acciones (Hojas, Validar, Imprimir, Liquidar). --}}
        <x-filament-actions::modals />
    @endif
</div>
