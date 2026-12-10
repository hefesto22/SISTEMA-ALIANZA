{{--
    Inventario → Productos y existencias (App\Filament\Pages\Existencias):
    arriba cinco tarjetas que también filtran (verSolo); si la bodega entera
    está con stock infinito, el aviso; abajo la lista, con «Entrada», «Baja»
    y «Contar» en cada renglón y el interruptor «Stock ∞». Las columnas
    «Hay» y «Stock ∞» y el modal de poner el stock infinito están en
    filament/inventario/existencias/.
--}}
@php
    $resumen = $this->resumen();
    $seVe = $this->seVe() ?? '';
    // [filtro, cuántos, título, ícono (null: ∞), tono, debajo]
    $tarjetas = [
        ['', $resumen['productos'], 'Productos', 'heroicon-o-cube', 'gris', 'activos'],
        ['con', $resumen['con'], 'Con existencia', 'heroicon-o-check-circle', 'ok', 'hay algo'],
        ['sin', $resumen['sin'], 'Sin existencia', 'heroicon-o-no-symbol', 'cero', 'en cero'],
        ['negativa', $resumen['negativa'], 'En negativo', 'heroicon-o-exclamation-triangle', 'neg', 'salió más de lo que había'],
        ['infinito', $resumen['infinito'], 'Stock infinito', null, 'inf', 'se venden sin límite'],
    ];
@endphp

<x-filament-panels::page>
    <style>
        .ex-bodega { display: inline-flex; align-items: center; gap: 0.35rem; margin-right: 0.5rem; padding: 0.15rem 0.6rem 0.15rem 0.45rem; border-radius: 999px; font-size: 0.75rem; font-weight: 600; letter-spacing: 0.02em; white-space: nowrap; vertical-align: middle; color: var(--primary-700); background: color-mix(in oklab, var(--primary-500) 12%, transparent); }
        .dark .ex-bodega { color: var(--primary-300); background: color-mix(in oklab, var(--primary-500) 18%, transparent); }
        .ex-bodega svg { width: 0.9rem; height: 0.9rem; }

        /* Tarjetas de arriba: cuántos hay y, al tocarlas, solo esos. */
        .ex-tarjetas { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.625rem; }
        @media (min-width: 768px) { .ex-tarjetas { grid-template-columns: repeat(5, minmax(0, 1fr)); } }
        .ex-tarjeta { display: flex; flex-direction: column; align-items: flex-start; gap: 0.15rem; padding: 0.8rem 0.9rem; border-radius: 0.875rem; text-align: start; background: #fff; box-shadow: 0 1px 2px rgb(0 0 0 / 0.05); outline: 1px solid rgb(3 7 18 / 0.08); transition: outline-color 0.15s, box-shadow 0.15s; cursor: pointer; }
        .dark .ex-tarjeta { background: var(--gray-900); outline-color: rgb(255 255 255 / 0.08); }
        .ex-tarjeta:hover { outline-color: color-mix(in oklab, var(--primary-500) 45%, transparent); }
        .ex-tarjeta-on, .dark .ex-tarjeta-on { outline: 2px solid var(--primary-500); box-shadow: 0 0 0 4px color-mix(in oklab, var(--primary-500) 15%, transparent); }
        .ex-tarjeta-titulo { display: flex; align-items: center; gap: 0.5rem; font-size: 0.8125rem; font-weight: 500; color: var(--gray-600); }
        .dark .ex-tarjeta-titulo { color: var(--gray-400); }
        .ex-tarjeta-icono { display: inline-flex; align-items: center; justify-content: center; width: 1.75rem; height: 1.75rem; border-radius: 0.5rem; }
        .ex-tarjeta-icono svg { width: 1rem; height: 1rem; }
        .ex-tarjeta-numero { margin-top: 0.4rem; font-size: 1.5rem; font-weight: 700; line-height: 1.2; letter-spacing: -0.02em; font-variant-numeric: tabular-nums; color: var(--gray-950); }
        .dark .ex-tarjeta-numero { color: #fff; }
        .ex-tarjeta-detalle { font-size: 0.75rem; color: var(--gray-500); }
        .ex-gris .ex-tarjeta-icono { color: var(--gray-600); background: var(--gray-100); }
        .dark .ex-gris .ex-tarjeta-icono { color: var(--gray-300); background: rgb(255 255 255 / 0.06); }
        .ex-ok .ex-tarjeta-icono { color: var(--success-600); background: color-mix(in oklab, var(--success-500) 12%, transparent); }
        .dark .ex-ok .ex-tarjeta-icono { color: var(--success-400); }
        .ex-cero .ex-tarjeta-icono { color: var(--gray-500); background: color-mix(in oklab, var(--gray-500) 12%, transparent); }
        .ex-neg .ex-tarjeta-icono { color: var(--danger-600); background: color-mix(in oklab, var(--danger-500) 12%, transparent); }
        .ex-neg .ex-tarjeta-numero, .dark .ex-neg .ex-tarjeta-numero { color: var(--danger-600); }
        .dark .ex-neg .ex-tarjeta-icono, .dark .ex-neg .ex-tarjeta-numero { color: var(--danger-400); }
        .ex-inf .ex-tarjeta-icono { color: var(--primary-600); background: color-mix(in oklab, var(--primary-500) 14%, transparent); }
        .ex-inf .ex-tarjeta-numero, .dark .ex-inf .ex-tarjeta-numero { color: var(--primary-600); }
        .dark .ex-inf .ex-tarjeta-icono, .dark .ex-inf .ex-tarjeta-numero { color: var(--primary-300); }

        .ex-aviso { display: flex; gap: 0.75rem; align-items: center; padding: 0.75rem 1rem; border-radius: 0.75rem; font-size: 0.875rem; border: 1px solid color-mix(in oklab, var(--primary-500) 35%, transparent); background: color-mix(in oklab, var(--primary-500) 7%, transparent); }
        .ex-aviso svg { flex: none; width: 1.25rem; height: 1.25rem; color: var(--primary-600); }
        .dark .ex-aviso svg { color: var(--primary-300); }
        .ex-aviso span { color: var(--gray-600); }
        .dark .ex-aviso span { color: var(--gray-300); }

        /* Columna «Hay»: cada presentación en su cajita y debajo en unidades. */
        .ex-hay { display: flex; flex-direction: column; align-items: flex-start; gap: 0.3rem; }
        .ex-cajitas { display: flex; flex-wrap: wrap; gap: 0.3rem; }
        .ex-cajita { display: inline-flex; align-items: center; gap: 0.25rem; padding: 0.15rem 0.5rem; border-radius: 0.45rem; font-size: 0.8125rem; font-weight: 600; white-space: nowrap; font-variant-numeric: tabular-nums; color: var(--gray-900); background: var(--gray-100); }
        .dark .ex-cajita { color: var(--gray-100); background: rgb(255 255 255 / 0.07); }
        .ex-cajita small { font-size: 0.7rem; font-weight: 600; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; color: var(--gray-500); }
        .dark .ex-cajita small { color: var(--gray-400); }
        .ex-cajita-neg, .dark .ex-cajita-neg { color: var(--danger-700); background: color-mix(in oklab, var(--danger-500) 12%, transparent); }
        .dark .ex-cajita-neg { color: var(--danger-300); }
        .ex-cajita-neg small, .dark .ex-cajita-neg small { color: var(--danger-500); }
        .ex-cajita-inf, .dark .ex-cajita-inf { color: var(--primary-700); background: color-mix(in oklab, var(--primary-500) 14%, transparent); }
        .dark .ex-cajita-inf { color: var(--primary-200); }
        .ex-cajita-inf small, .dark .ex-cajita-inf small { font-family: inherit; font-weight: 500; color: var(--primary-500); }
        .ex-ico-inf { width: 0.95rem; height: 0.95rem; flex: none; }
        .ex-hay-abajo { font-size: 0.75rem; color: var(--gray-500); white-space: nowrap; }
        .ex-hay-neg { color: var(--danger-600); }
        .dark .ex-hay-neg { color: var(--danger-400); }
        .ex-nada { font-size: 0.8125rem; color: var(--gray-400); }

        /* Columna «Stock ∞»: el interruptor (al tocarlo abre el modal). */
        .ex-switch { position: relative; display: inline-block; flex: none; width: 2.25rem; height: 1.25rem; overflow: hidden; border-radius: 999px; vertical-align: middle; background: var(--gray-200); transition: background 0.15s; }
        .dark .ex-switch { background: rgb(255 255 255 / 0.14); }
        .ex-switch::after { content: ""; position: absolute; top: 0.1875rem; left: 0.1875rem; width: 0.875rem; height: 0.875rem; border-radius: 999px; background: #fff; box-shadow: 0 1px 2px rgb(0 0 0 / 0.25); transition: left 0.15s; }
        .dark .ex-switch::after { background: var(--gray-300); }
        .ex-switch-on, .dark .ex-switch-on { background: var(--primary-600); }
        .ex-switch-on::after, .dark .ex-switch-on::after { left: 1.1875rem; background: #fff; }
        .ex-switch-fijo { opacity: 0.45; }

        /* Modal «Poner stock infinito». */
        .ex-quepasa { display: flex; flex-direction: column; gap: 0.75rem; }
        .ex-quepasa-lista { display: flex; flex-direction: column; gap: 0.55rem; margin: 0; padding: 0.75rem 0.9rem; list-style: none; border-radius: 0.75rem; font-size: 0.875rem; color: var(--gray-700); background: var(--gray-50); outline: 1px solid rgb(3 7 18 / 0.06); }
        .dark .ex-quepasa-lista { color: var(--gray-300); background: rgb(255 255 255 / 0.03); outline-color: rgb(255 255 255 / 0.07); }
        .ex-quepasa-lista li { display: flex; gap: 0.6rem; align-items: flex-start; line-height: 1.4; }
        .ex-quepasa-lista svg { flex: none; width: 1.05rem; height: 1.05rem; margin-top: 0.1rem; }
        .ex-quepasa-lista b { font-weight: 600; color: var(--gray-950); }
        .dark .ex-quepasa-lista b { color: #fff; }
        .ex-quepasa-si svg { color: var(--primary-600); }
        .dark .ex-quepasa-si svg { color: var(--primary-300); }
        .ex-quepasa-mueve svg { color: var(--success-600); }
        .dark .ex-quepasa-mueve svg { color: var(--success-400); }
        .ex-quepasa-hay { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 0.25rem 1rem; padding: 0.6rem 0.9rem; border-radius: 0.625rem; font-size: 0.875rem; background: var(--gray-100); }
        .dark .ex-quepasa-hay { background: rgb(255 255 255 / 0.05); }
        .ex-quepasa-hay > span { color: var(--gray-500); }
        .ex-quepasa-hay b { font-weight: 600; }
        .ex-quepasa-hay b span { font-weight: 400; color: var(--gray-500); }
    </style>

    <div class="ex-tarjetas">
        @foreach ($tarjetas as [$filtro, $cuantos, $titulo, $icono, $tono, $debajo])
            <button type="button" wire:click="verSolo('{{ $filtro }}')" @class(['ex-tarjeta', 'ex-'.$tono, 'ex-tarjeta-on' => $seVe === $filtro]) aria-pressed="{{ $seVe === $filtro ? 'true' : 'false' }}">
                <span class="ex-tarjeta-titulo">
                    <span class="ex-tarjeta-icono">
                        @if ($icono === null)
                            @include('filament.inventario.existencias.infinito')
                        @else
                            {{ svg($icono) }}
                        @endif
                    </span>
                    {{ $titulo }}
                </span>
                <span class="ex-tarjeta-numero">{{ number_format($cuantos) }}</span>
                <span class="ex-tarjeta-detalle">{{ $debajo }}</span>
            </button>
        @endforeach
    </div>

    @if ($this->bodegaEntera())
        <div class="ex-aviso" role="note">
            @include('filament.inventario.existencias.infinito')
            <div><b>Toda la bodega está con stock infinito.</b> <span>Se vende sin límite y las ventas no descuentan; las compras, entradas, bajas y conteos sí. Para que un producto empiece a descontar, quítele el stock infinito con su interruptor (o marque varios): se deja en lo que hay y los demás siguen sin límite.</span></div>
        </div>
    @endif

    {{ $this->table }}
</x-filament-panels::page>
