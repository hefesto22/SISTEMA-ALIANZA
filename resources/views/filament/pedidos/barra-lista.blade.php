{{--
    Pedidos, "Uno por uno": al inicio de la barra de la lista, junto al
    buscador y al botón Filtros (TablesRenderHook::TOOLBAR_START, solo en
    App\Filament\Resources\Pedidos\Pages\ListPedidos; AppServiceProvider).
    El cambio de vista (Por manifiesto / Uno por uno), en las pestañas que
    tienen Por manifiesto, y cuántos pedidos se ven y cuánto suman, con los
    filtros y la búsqueda puestos (ListPedidos::barraDeLaLista). Diseño
    compacto del 2026-12-09, canvas «Pedidos compacto». Los estilos van
    adentro del div: la barra de Filament le pone display:flex a cada hijo, y
    un <style> suelto se veía como texto.
--}}
@php
    $pagina = \Livewire\Livewire::current();
    $barra = $pagina instanceof \App\Filament\Resources\Pedidos\Pages\ListPedidos ? $pagina->barraDeLaLista() : null;
@endphp

@if ($barra !== null)
    {{-- Sin nada que mostrar (el vendedor) va escondida, solo por los estilos. --}}
    <div class="pl-barra" @if (! $barra['vistas'] && ! $barra['resumen']) style="display: none" @endif>
        @once
            <style>
                .pl-barra { --pl-borde: var(--gray-200); --pl-fondo: var(--gray-50); --pl-tenue: var(--gray-500); display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem 0.75rem; min-width: 0; }
                .dark .pl-barra { --pl-borde: rgb(255 255 255 / 0.1); --pl-fondo: rgb(255 255 255 / 0.04); --pl-tenue: var(--gray-400); }
                .pl-vistas { display: inline-flex; gap: 0.15rem; padding: 0.2rem; border-radius: 0.6rem; border: 1px solid var(--pl-borde); background: var(--pl-fondo); }
                .pl-vista { display: inline-flex; align-items: center; gap: 0.35rem; height: 1.8rem; padding: 0 0.65rem; border-radius: 0.45rem; font-size: 0.8rem; font-weight: 600; color: var(--pl-tenue); }
                .pl-vista:hover { color: inherit; }
                .pl-vista.activa { color: var(--primary-600); background: color-mix(in oklab, var(--primary-500) 14%, transparent); cursor: default; }
                .dark .pl-vista.activa { color: var(--primary-400); }
                .pl-icono { width: 1rem; height: 1rem; flex: none; }
                .pl-resumen { font-size: 0.8rem; color: var(--pl-tenue); white-space: nowrap; font-variant-numeric: tabular-nums; }
                .pl-resumen b { font-weight: 600; color: var(--gray-950); }
                .dark .pl-resumen b { color: var(--gray-100); }
                /* El botón Filtros sin el 0 cuando no hay ninguno puesto (PedidosTable::filtersTriggerAction). */
                .pf-sin-filtros .fi-btn-badge-ctn { display: none; }

                /* Celular (canvas «Pedidos · en el celular»): el cambio de vista a todo lo ancho; el buscador
                   a todo lo ancho y Filtros solo con el embudo. */
                @media (max-width: 767px) {
                    .pedidos-filas .fi-ta-header-toolbar { gap: 0.625rem; padding: 0.75rem; }
                    .pedidos-filas .fi-ta-header-toolbar > .pl-barra { width: 100%; }
                    .pedidos-filas .fi-ta-header-toolbar > div:last-child { width: 100%; flex-wrap: nowrap; gap: 0.5rem; }
                    .pedidos-filas .fi-ta-header-toolbar .fi-ta-search-field { flex: 1 1 auto; min-width: 0; }
                    .pl-vistas { display: grid; grid-template-columns: 1fr 1fr; width: 100%; }
                    .pl-vista { justify-content: center; height: 2rem; }
                    .pedidos-filas .pf-filtros { flex: none; width: 2.5rem; height: 2.5rem; padding: 0; gap: 0; font-size: 0; justify-content: center; }
                }
            </style>
        @endonce

        @if ($barra['vistas'])
            <div class="pl-vistas" role="group" aria-label="Cómo ver los pedidos">
                <button type="button" wire:click="$set('vista', null)" class="pl-vista" aria-pressed="false">
                    {{ svg('heroicon-o-clipboard-document-list', 'pl-icono') }}
                    Por manifiesto
                </button>
                <button type="button" class="pl-vista activa" aria-pressed="true">
                    {{ svg('heroicon-o-queue-list', 'pl-icono') }}
                    Uno por uno
                </button>
            </div>
        @endif

        {{-- Al vendedor ya se lo dice arriba, debajo de Pedidos (ListPedidos::getSubheading). --}}
        @if ($barra['resumen'])
            <span class="pl-resumen">
                {{ $barra['cuantos'] === 1 ? '1 pedido' : number_format($barra['cuantos']).' pedidos' }} · <b>{{ lempiras($barra['total']) }}</b>
            </span>
        @endif
    </div>
@endif
