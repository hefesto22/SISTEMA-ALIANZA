{{--
    Tarjeta de un grupo de comisión en Grupos de comisión: nombre y si paga
    (verde), no paga porque no tiene productos en la bodega que se ve (ámbar)
    o está apagado (gris), la escala del mes en escalones (el último es la
    meta), los montos de cada bodega que puso los suyos y cuántos productos
    tiene en la bodega (los primeros 3 y "y N más").
    Columna: App\Filament\Resources\ComisionGrupos\ComisionGrupoResource (ViewColumn "tarjeta", con $bodegaId).
    Datos: ComisionGrupoResource::tarjeta().
--}}
@php
    /** @var \App\Models\ComisionGrupo $grupo */
    $grupo = $getRecord();
    $t = \App\Filament\Resources\ComisionGrupos\ComisionGrupoResource::tarjeta($grupo, $bodegaId ?? null);
    $porciento = fn (float $p): string => \App\Domain\Comisiones\Escala::porciento($p);
@endphp

@once
    <style>
        .gc { --gc-tenue: var(--gray-500); --gc-borde: var(--gray-200); --gc-suave: var(--gray-50); --gc-bien: var(--success-600); --gc-acento: var(--primary-600); --gc-falta: var(--warning-600);
            display: grid; grid-template-columns: minmax(0, 1fr); gap: 0.55rem; width: 100%; min-width: 0; text-align: start; white-space: normal; }
        .dark .gc { --gc-tenue: var(--gray-400); --gc-borde: rgb(255 255 255 / 0.1); --gc-suave: rgb(255 255 255 / 0.05); --gc-bien: var(--success-400); --gc-acento: var(--primary-400); --gc-falta: var(--warning-400); }
        .gc.apagado { opacity: 0.6; }

        .gc-cabeza { display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; }
        .gc-nombre { font-size: 0.95rem; font-weight: 700; line-height: 1.25; letter-spacing: 0.01em; overflow-wrap: anywhere; }
        .gc-desc { margin-top: 0.05rem; font-size: 0.76rem; line-height: 1.35; color: var(--gc-tenue); }
        .gc-pill { flex-shrink: 0; font-size: 0.7rem; font-weight: 600; line-height: 1.4; padding: 0.05rem 0.5rem; border-radius: 999px; border: 1px solid var(--gc-borde); color: var(--gc-tenue); white-space: nowrap; }
        /* El estado se lee de un vistazo: verde paga, ámbar le falta algo, gris apagado. */
        .gc-pill.paga { color: var(--gc-bien); border-color: color-mix(in oklab, var(--gc-bien) 45%, transparent); background: color-mix(in oklab, var(--gc-bien) 10%, transparent); }
        .gc-pill.falta { color: var(--gc-falta); border-color: color-mix(in oklab, var(--gc-falta) 45%, transparent); background: color-mix(in oklab, var(--gc-falta) 12%, transparent); }
        .gc.falta { box-shadow: inset 3px 0 0 var(--gc-falta); padding-left: 0.6rem; }
        .gc-vacio.falta { color: var(--gc-falta); font-weight: 600; }

        .gc-titulo { margin-bottom: 0.2rem; font-size: 0.64rem; font-weight: 600; letter-spacing: 0.05em; text-transform: uppercase; color: var(--gc-tenue); }
        .gc-vacio { font-size: 0.76rem; color: var(--gc-tenue); }

        /* La escala en una fila: cada escalón con su % arriba y desde cuánto abajo; la meta en verde. */
        .gc-escala { display: grid; grid-template-columns: repeat(auto-fit, minmax(6rem, 1fr)); gap: 0.25rem; margin: 0; padding: 0; list-style: none; font-variant-numeric: tabular-nums; }
        .gc-escala li { display: grid; gap: 0; padding: 0.22rem 0.5rem; border-radius: 0.45rem; background: var(--gc-suave); border: 1px solid transparent; }
        .gc-escala li b { display: flex; align-items: baseline; justify-content: space-between; gap: 0.3rem; font-size: 0.92rem; font-weight: 700; line-height: 1.25; }
        .gc-escala li b small { font-size: 0.6rem; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; }
        .gc-escala li span { font-size: 0.68rem; line-height: 1.25; color: var(--gc-tenue); white-space: nowrap; }
        .gc-escala li.meta { border-color: color-mix(in oklab, var(--gc-bien) 40%, transparent); background: color-mix(in oklab, var(--gc-bien) 10%, transparent); }
        .gc-escala li.meta b { color: var(--gc-bien); }
        .gc-escala li.meta span { color: var(--gc-bien); }

        /* Por bodega: una línea si ninguna puso sus montos. */
        .gc-linea { display: flex; flex-wrap: wrap; align-items: baseline; gap: 0.1rem 0.5rem; }
        .gc-linea .gc-titulo { margin: 0; }
        .gc-bodegas { display: grid; gap: 0.2rem; }
        .gc-bodega { display: flex; flex-wrap: wrap; align-items: baseline; gap: 0.1rem 0.45rem; font-size: 0.76rem; }
        .gc-bodega span { font-weight: 600; }
        .gc-bodega em { font-style: normal; color: var(--gc-tenue); font-variant-numeric: tabular-nums; }

        /* Productos: los primeros como etiquetas y "y N más". */
        .gc-prods { display: flex; flex-wrap: wrap; align-items: center; gap: 0.25rem; margin: 0; padding: 0; list-style: none; }
        .gc-prods li { max-width: 100%; padding: 0.05rem 0.45rem; font-size: 0.7rem; line-height: 1.6; border-radius: 0.35rem; background: var(--gc-suave); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .dark .gc-prods li { background: rgb(255 255 255 / 0.07); }
        .gc-prods li.mas { padding: 0 0.2rem; background: transparent; color: var(--gc-tenue); }

        .gc-pie { padding-top: 0.55rem; border-top: 1px solid var(--gc-borde); font-size: 0.76rem; color: var(--gc-tenue); }

        /* Las tarjetas no se estiran con los textos largos. */
        .grupos-tarjetas .fi-ta-content-grid .fi-ta-record,
        .grupos-tarjetas .fi-ta-content-grid .fi-ta-record-content-ctn,
        .grupos-tarjetas .fi-ta-content-grid .fi-ta-record-content-ctn > div,
        .grupos-tarjetas .fi-ta-content-grid .fi-ta-record-content,
        .grupos-tarjetas .fi-ta-content-grid .fi-ta-col { min-width: 0; max-width: 100%; }

        /* Botones de abajo, en una sola línea: Productos (el principal), Por bodega y Editar
           (secundarios, del mismo estilo) y Borrar como ícono al final, a la derecha.
           Si la tarjeta es angosta, bajan a la siguiente línea en vez de partir el texto. */
        .grupos-tarjetas .fi-ta-content-grid .fi-ta-actions { width: 100%; display: flex; flex-wrap: wrap; align-items: center; justify-content: flex-start; gap: 0.5rem; padding-top: 0.75rem; border-top: 1px solid var(--gray-200); }
        .dark .grupos-tarjetas .fi-ta-content-grid .fi-ta-actions { border-top-color: rgb(255 255 255 / 0.1); }
        .grupos-tarjetas .fi-ta-content-grid .fi-ta-actions > .fi-btn { flex: 0 0 auto; justify-content: center; white-space: nowrap; }
        .grupos-tarjetas .fi-ta-content-grid .fi-ta-actions > .fi-icon-btn { flex: 0 0 auto; margin-left: auto; }
    </style>
@endonce

<div @class(['gc', 'apagado' => $t['estado'] === 'apagado', 'falta' => $t['estado'] === 'sin-productos'])>
    <div>
        <div class="gc-cabeza">
            <div class="gc-nombre">{{ $grupo->nombre }}</div>
            @switch ($t['estado'])
                @case ('paga')
                    <span class="gc-pill paga" title="Lo que se vende de sus productos paga comisión con esta escala">Paga comisión</span>
                    @break
                @case ('sin-productos')
                    <span class="gc-pill falta" title="Sin productos no paga nada: se escogen en «Productos»">No paga: sin productos</span>
                    @break
                @default
                    <span class="gc-pill" title="Apagado: lo que se vende de sus productos no paga comisión">Apagado: no paga</span>
            @endswitch
        </div>
        @if (filled($grupo->descripcion))
            <div class="gc-desc">{{ $grupo->descripcion }}</div>
        @endif
    </div>

    <div>
        <div class="gc-titulo">Escala del mes{{ $t['todas'] ? ' · para todas las bodegas' : '' }}</div>
        @if ($t['escalones'] === [])
            <div class="gc-vacio">Sin escala.</div>
        @else
            <ol class="gc-escala">
                @foreach ($t['escalones'] as $escalon)
                    <li @class(['meta' => $escalon['meta']]) title="{{ $porciento($escalon['porcentaje']) }} {{ $escalon['desde'] > 0 ? 'desde '.lempiras($escalon['desde'], 0) : 'desde el primer lempira' }}">
                        <b>
                            {{ $porciento($escalon['porcentaje']) }}
                            @if ($escalon['meta'])
                                <small>Meta</small>
                            @endif
                        </b>
                        <span>{{ $escalon['desde'] > 0 ? 'desde '.lempiras($escalon['desde'], 0) : 'desde 0' }}</span>
                    </li>
                @endforeach
            </ol>
        @endif
    </div>

    @if ($t['bodegas'] === [])
        <div class="gc-linea">
            <span class="gc-titulo">{{ $t['todas'] ? 'Por bodega' : 'Su bodega' }}</span>
            <span class="gc-vacio">{{ $t['todas'] ? 'todas usan esta escala' : 'usa esta escala' }}</span>
        </div>
    @else
        <div>
            <div class="gc-titulo">{{ $t['todas'] ? 'Montos propios por bodega' : 'En su bodega' }}</div>
            <div class="gc-bodegas">
                @foreach ($t['bodegas'] as $bodega)
                    <div class="gc-bodega">
                        <span>{{ $t['todas'] ? $bodega['nombre'] : 'Su bodega' }}</span>
                        <em>{{ $bodega['escala'] }}</em>
                    </div>
                @endforeach
            </div>
        </div>
    @endif

    <div>
        <div class="gc-titulo">{{ \App\Filament\Resources\ComisionGrupos\ComisionGrupoResource::cuantosProductos($t['cuantos']) }}{{ $t['bodega'] !== '' ? ' en '.$t['bodega'] : '' }}</div>
        @if ($t['productos'] === [])
            <div class="gc-vacio falta">Sin productos: no paga nada. Escójalos en «Productos».</div>
        @else
            <ul class="gc-prods">
                @foreach ($t['productos'] as $nombre)
                    <li title="{{ $nombre }}">{{ $nombre }}</li>
                @endforeach
                @if ($t['cuantos'] > count($t['productos']))
                    <li class="mas">y {{ number_format($t['cuantos'] - count($t['productos'])) }} más</li>
                @endif
            </ul>
        @endif
    </div>

    @if ($t['metas'] > 0)
        <div class="gc-pie">{{ $t['metas'] === 1 ? '1 vendedor tiene' : $t['metas'].' vendedores tienen' }} meta propia en este grupo.</div>
    @endif
</div>
