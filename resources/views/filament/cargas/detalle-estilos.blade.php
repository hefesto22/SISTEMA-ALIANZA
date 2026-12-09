{{--
    Estilos del detalle de cada pedido en Ver liquidación
    (filament/cargas/detalle-pedido y la columna «Pidió · salió» con su botón
    «Ver detalle»). Van una vez por página.
--}}
<style>
    .dp-resumen { font-size: 0.8rem; line-height: 1.5; color: var(--gray-500); }
    .dp-resumen b { font-weight: 600; color: var(--gray-800); }
    .dark .dp-resumen b { color: var(--gray-200); }
    .dp-chip { display: inline-block; margin: 0.15rem 0.25rem 0 0; padding: 0 0.45rem; border-radius: 999px; font-size: 0.7rem; font-weight: 600; }
    .dp-chip.cambio { color: var(--info-700); background: color-mix(in oklab, var(--info-500) 14%, transparent); }
    .dark .dp-chip.cambio { color: var(--info-300); }
    .dp-chip.dev { color: var(--danger-700); background: color-mix(in oklab, var(--danger-500) 13%, transparent); }
    .dark .dp-chip.dev { color: var(--danger-300); }
    .dp-ver { display: inline-flex; align-items: center; gap: 0.3rem; height: 2rem; padding: 0 0.7rem; border-radius: 0.5rem; border: 1px solid var(--gray-300); background: transparent; color: inherit; font: inherit; font-size: 0.8rem; font-weight: 600; white-space: nowrap; cursor: pointer; }
    .dark .dp-ver { border-color: rgb(255 255 255 / 0.14); }
    .dp-ver.abierto { color: var(--primary-700); border-color: color-mix(in oklab, var(--primary-500) 55%, transparent); background: color-mix(in oklab, var(--primary-500) 12%, transparent); }
    .dark .dp-ver.abierto { color: var(--primary-300); }
    .dp-ver svg { width: 1rem; height: 1rem; transition: transform 0.15s; }
    .dp-ver.abierto svg { transform: rotate(180deg); }
    tr.dp-fila-abierta > td { background: color-mix(in oklab, var(--primary-500) 6%, transparent); }
    tr.dp-fila-detalle > td { padding: 0 0.75rem 0.85rem !important; background: color-mix(in oklab, var(--primary-500) 6%, transparent); }

    .dp { border: 1px solid color-mix(in oklab, var(--primary-500) 30%, transparent); border-radius: 0.75rem; background: #fff; overflow: hidden; text-align: left; white-space: normal; }
    .dark .dp { background: rgb(0 0 0 / 0.25); }
    .dp-cabeza { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 0.25rem 1rem; padding: 0.7rem 1rem; border-bottom: 1px solid var(--gray-200); font-size: 0.875rem; }
    .dark .dp-cabeza { border-color: rgb(255 255 255 / 0.08); }
    .dp-cabeza span { font-size: 0.8rem; color: var(--gray-500); }
    .dp-pasos { display: flex; margin: 0; padding: 0.9rem 1rem 0.8rem; list-style: none; overflow-x: auto; border-bottom: 1px solid var(--gray-200); }
    .dark .dp-pasos { border-color: rgb(255 255 255 / 0.08); }
    .dp-paso { position: relative; flex: 1 0 7.5rem; min-width: 0; padding: 1.35rem 0.5rem 0 0; }
    .dp-paso::before { content: ''; position: absolute; top: 0.4rem; left: 0; right: 0; height: 2px; background: var(--gray-200); }
    .dark .dp-paso::before { background: rgb(255 255 255 / 0.12); }
    .dp-paso:first-child::before { left: 0.5rem; }
    .dp-paso:last-child::before { right: calc(100% - 0.5rem); }
    .dp-punto { position: absolute; top: 0; left: 0; width: 0.9rem; height: 0.9rem; border-radius: 50%; border: 3px solid #fff; background: var(--gray-400); box-shadow: 0 0 0 1px var(--gray-400); }
    .dark .dp-punto { border-color: #18181b; }
    .dp-paso b { display: block; font-size: 0.78rem; font-weight: 600; line-height: 1.3; }
    .dp-paso small { display: block; margin-top: 0.15rem; font-size: 0.72rem; line-height: 1.35; color: var(--gray-500); }
    .dp-paso.dp-sube .dp-punto { background: var(--info-500); box-shadow: 0 0 0 1px var(--info-500); }
    .dp-paso.dp-baja .dp-punto { background: var(--warning-500); box-shadow: 0 0 0 1px var(--warning-500); }
    .dp-paso.dp-imprime .dp-punto { background: var(--primary-500); box-shadow: 0 0 0 1px var(--primary-500); }
    .dp-paso.dp-dev .dp-punto, .dp-paso.dp-alerta .dp-punto { background: var(--danger-500); box-shadow: 0 0 0 1px var(--danger-500); }
    .dp-paso.dp-bien .dp-punto { background: var(--success-500); box-shadow: 0 0 0 1px var(--success-500); }

    .dp-tabla { overflow-x: auto; }
    .dp-tabla table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
    .dp-tabla th { padding: 0.5rem 0.75rem; text-align: left; white-space: nowrap; font-size: 0.68rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; color: var(--gray-500); border-bottom: 1px solid var(--gray-200); }
    .dp-tabla td { padding: 0.55rem 0.75rem; vertical-align: middle; border-bottom: 1px solid var(--gray-100); }
    .dark .dp-tabla th { border-color: rgb(255 255 255 / 0.08); }
    .dark .dp-tabla td { border-color: rgb(255 255 255 / 0.05); }
    .dp-tabla .c { width: 4.5rem; text-align: center; font-variant-numeric: tabular-nums; }
    .dp-tabla th.c { text-align: center; }
    .dp-tabla td.fuerte { font-weight: 700; }
    .dp-tabla td:last-child { width: 19rem; }
    .dp-producto { display: flex; align-items: center; gap: 0.5rem; min-width: 14rem; }
    .dp-medida { flex: none; display: inline-flex; align-items: center; justify-content: center; min-width: 2.6rem; height: 1.3rem; padding: 0 0.35rem; border-radius: 0.375rem; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace; font-size: 0.7rem; font-weight: 700; color: var(--primary-700); background: color-mix(in oklab, var(--primary-500) 12%, transparent); }
    .dark .dp-medida { color: var(--primary-300); }
    .dp-m-cj { color: #1d4ed8; background: rgb(59 130 246 / 0.13); }
    .dark .dp-m-cj { color: #93c5fd; }
    .dp-m-fb { color: #b45309; background: rgb(245 158 11 / 0.16); }
    .dark .dp-m-fb { color: #fcd34d; }
    .dp-m-sq { color: #15803d; background: rgb(34 197 94 / 0.14); }
    .dark .dp-m-sq { color: #86efac; }
    .dp-m-bt { color: #0f766e; background: rgb(20 184 166 / 0.15); }
    .dark .dp-m-bt { color: #5eead4; }
    .dp-m-un { color: var(--gray-700); background: var(--gray-100); }
    .dark .dp-m-un { color: var(--gray-300); background: rgb(255 255 255 / 0.08); }
    td.dp-baja { color: var(--warning-600); font-weight: 700; }
    td.dp-sube { color: var(--info-600); font-weight: 700; }
    td.dp-dev { color: var(--danger-600); font-weight: 700; }
    .dark td.dp-baja { color: var(--warning-400); }
    .dark td.dp-sube { color: var(--info-400); }
    .dark td.dp-dev { color: var(--danger-400); }
    td.dp-cero { color: var(--gray-400); }
    .dark td.dp-cero { color: var(--gray-600); }
    .dp-cambio { margin: 0.15rem 0; padding: 0.25rem 0.5rem; border-left: 3px solid; border-radius: 0.4rem; font-size: 0.78rem; line-height: 1.35; }
    .dp-cambio small { display: block; font-size: 0.7rem; color: var(--gray-500); }
    .dp-cambio.dp-sube { border-color: var(--info-500); color: var(--info-700); background: color-mix(in oklab, var(--info-500) 9%, transparent); }
    .dp-cambio.dp-baja { border-color: var(--warning-500); color: var(--warning-700); background: color-mix(in oklab, var(--warning-500) 10%, transparent); }
    .dp-cambio.dp-dev { border-color: var(--danger-500); color: var(--danger-700); background: color-mix(in oklab, var(--danger-500) 9%, transparent); }
    .dark .dp-cambio.dp-sube { color: var(--info-200); }
    .dark .dp-cambio.dp-baja { color: var(--warning-200); }
    .dark .dp-cambio.dp-dev { color: var(--danger-200); }
    .dp-sin { font-size: 0.78rem; color: var(--gray-400); }
    .dark .dp-sin { color: var(--gray-600); }
    .dp-regalos { padding: 0.55rem 1rem; font-size: 0.8rem; color: var(--gray-600); border-bottom: 1px solid var(--gray-100); }
    .dark .dp-regalos { color: var(--gray-300); border-color: rgb(255 255 255 / 0.05); }
    .dp-regalos b { margin-right: 0.35rem; color: var(--success-700); }
    .dark .dp-regalos b { color: var(--success-400); }
    .dp-totales { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); margin: 0; }
    .dp-totales div { padding: 0.65rem 1rem; border-left: 1px solid var(--gray-200); }
    .dark .dp-totales div { border-color: rgb(255 255 255 / 0.07); }
    .dp-totales div:first-child { border-left: 0; }
    .dp-totales dt { font-size: 0.68rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; color: var(--gray-500); }
    .dp-totales dd { margin: 0.1rem 0 0; font-size: 1rem; font-weight: 700; font-variant-numeric: tabular-nums; }
    .dp-totales small { display: block; font-size: 0.72rem; color: var(--gray-500); }
    .dp-rojo { color: var(--danger-600); }
    .dark .dp-rojo { color: var(--danger-400); }
    .dp-verde { color: var(--success-600); }
    .dark .dp-verde { color: var(--success-400); }
    @media (max-width: 640px) {
        .dp-totales { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .dp-totales div:nth-child(3) { border-left: 0; }
    }
</style>
