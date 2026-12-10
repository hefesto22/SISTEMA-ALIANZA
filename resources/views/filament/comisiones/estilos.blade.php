{{--
    Estilos de Comisiones, Mis metas y KPIs de ventas (además de los rp-* de
    los reportes): estado del periodo, tarjeta de cada vendedor y la barra de
    avance hacia la meta con una marca en cada escalón. Claro y oscuro.
--}}
<style>
    .fi-main .rp, .cm-widget { --cm-bien: var(--success-600); --cm-camino: var(--primary-600); --cm-pista: var(--gray-200); --cm-info: var(--info-600); }
    .dark .fi-main .rp, .dark .cm-widget { --cm-bien: var(--success-400); --cm-camino: var(--primary-400); --cm-pista: rgb(255 255 255 / 0.1); --cm-info: var(--info-400); }

    .cm-estado { display: flex; flex-wrap: wrap; align-items: center; gap: 0.35rem 0.75rem; padding: 0.7rem 0.95rem; border-radius: 0.75rem; font-size: 0.875rem; line-height: 1.45; border: 1px solid var(--rp-borde); background: var(--rp-tarjeta); }
    .cm-estado strong { font-weight: 700; }
    .cm-estado.abierto { border-color: color-mix(in oklab, var(--cm-info) 40%, transparent); background: color-mix(in oklab, var(--cm-info) 8%, var(--rp-tarjeta)); }
    .cm-estado.pendiente { border-color: color-mix(in oklab, var(--rp-aviso) 50%, transparent); background: color-mix(in oklab, var(--rp-aviso) 10%, var(--rp-tarjeta)); }
    .cm-estado.cerrado { border-color: color-mix(in oklab, var(--cm-bien) 45%, transparent); background: color-mix(in oklab, var(--cm-bien) 8%, var(--rp-tarjeta)); }
    .cm-estado small { color: var(--rp-tenue); }

    .cm-vendedores { display: grid; gap: 1rem; }
    .cm-vendedor { min-width: 0; display: grid; gap: 0.6rem; }
    .cm-vendedor > header { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; gap: 0.25rem 1rem; }
    .cm-vendedor > header strong { font-size: 1rem; font-weight: 700; }
    .cm-vendedor > header small { display: block; font-size: 0.8rem; color: var(--rp-tenue); }
    .cm-derecha { display: flex; align-items: flex-end; gap: 1rem; }
    .cm-total { text-align: right; }
    .cm-total span { display: block; font-size: 0.7rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; color: var(--rp-tenue); }
    .cm-total strong { font-size: 1.15rem !important; color: var(--rp-acento); }
    /* Debajo de un monto: "L 22.00 del mes − L 1.50 adelantado". */
    .rp td.n small .cm-nw { white-space: nowrap; }
    .rp td.n small { display: block; max-width: 12rem; margin-inline-start: auto; white-space: normal; font-size: 0.72rem; font-weight: 400; line-height: 1.3; color: var(--rp-tenue); }

    .cm-enlace { font-weight: 600; color: var(--primary-600); text-decoration: underline; text-underline-offset: 2px; }
    .dark .cm-enlace { color: var(--primary-400); }
    .cm-tag { display: inline-block; margin-inline-start: 0.35rem; padding: 0 0.35rem; font-size: 0.66rem; font-weight: 600; letter-spacing: 0.03em; text-transform: uppercase; color: var(--rp-tenue); border: 1px solid var(--rp-borde); border-radius: 0.25rem; vertical-align: middle; }
    .cm-pct { display: inline-block; min-width: 3rem; padding: 0.1rem 0.45rem; border-radius: 999px; text-align: center; font-weight: 700; font-size: 0.8rem; background: var(--rp-suave); border: 1px solid var(--rp-borde); }
    .cm-pct.llego { color: #fff; background: var(--cm-bien); border-color: transparent; }
    .dark .cm-pct.llego { color: var(--gray-950); }

    /* Barra de avance: lo vendido hasta la meta, con una marca en cada escalón. */
    .cm-avance { min-width: 13rem; display: grid; gap: 0.25rem; }
    .cm-barra { position: relative; height: 0.55rem; border-radius: 999px; background: var(--cm-pista); overflow: visible; }
    .cm-barra > i { position: absolute; inset-block: 0; inset-inline-start: 0; border-radius: 999px; background: var(--cm-camino); }
    .cm-barra.llego > i { background: var(--cm-bien); }
    .cm-barra > b { position: absolute; top: -0.2rem; bottom: -0.2rem; width: 2px; margin-inline-start: -1px; border-radius: 1px; background: var(--rp-tenue); opacity: 0.55; }
    .cm-avance small { font-size: 0.75rem; color: var(--rp-tenue); }
    .cm-avance small.llego { color: var(--cm-bien); font-weight: 600; }

    /* Mis metas: una tarjeta grande por grupo. */
    .cm-metas { display: grid; grid-template-columns: repeat(auto-fit, minmax(18rem, 1fr)); gap: 1rem; }
    .cm-meta { min-width: 0; display: grid; gap: 0.75rem; padding: 1rem 1.1rem; border: 1px solid var(--rp-borde); border-radius: 0.9rem; background: var(--rp-tarjeta); }
    .cm-meta h3 { margin: 0; display: flex; align-items: center; justify-content: space-between; gap: 0.5rem; font-size: 1rem; font-weight: 700; }
    .cm-meta .cm-cifra { display: flex; flex-wrap: wrap; align-items: baseline; gap: 0.25rem 0.5rem; }
    .cm-meta .cm-cifra strong { font-size: 1.5rem; line-height: 1.15; font-weight: 800; }
    .cm-meta .cm-cifra span { font-size: 0.85rem; color: var(--rp-tenue); }
    .cm-meta .cm-barra { height: 0.8rem; }
    .cm-escalones { display: grid; gap: 0.3rem; margin: 0; padding: 0; list-style: none; font-size: 0.82rem; }
    .cm-escalones li { display: flex; justify-content: space-between; gap: 0.5rem; padding: 0.3rem 0.55rem; border-radius: 0.45rem; color: var(--rp-tenue); }
    .cm-escalones li.alcanzado { color: var(--rp-texto); background: var(--rp-suave); }
    .cm-escalones li.actual { color: var(--cm-bien); font-weight: 700; background: color-mix(in oklab, var(--cm-bien) 10%, transparent); }
    .cm-falta { font-size: 0.85rem; line-height: 1.4; }
    .cm-falta strong { color: var(--rp-acento); }

    /* Barras de participación en los KPIs. */
    .cm-parte { position: relative; min-width: 7rem; height: 0.45rem; border-radius: 999px; background: var(--cm-pista); }
    .cm-parte > i { position: absolute; inset-block: 0; inset-inline-start: 0; border-radius: 999px; background: var(--cm-camino); }
    .cm-var { font-size: 0.78rem; font-weight: 600; }
    .cm-var.sube { color: var(--cm-bien); }
    .cm-var.baja { color: var(--rp-mal); }
    .cm-dias { display: flex; align-items: flex-end; gap: 2px; height: 6rem; padding: 0.75rem; border: 1px solid var(--rp-borde); border-radius: 0.75rem; background: var(--rp-tarjeta); }
    .cm-dias > i { flex: 1 1 0; min-width: 2px; border-radius: 2px 2px 0 0; background: var(--cm-camino); opacity: 0.85; }
    .cm-dias > i.cero { background: var(--cm-pista); }
    .cm-columnas { display: grid; grid-template-columns: repeat(auto-fit, minmax(22rem, 1fr)); gap: 1.25rem; }
    .cm-columnas > .rp-seccion { align-content: start; }
    @media (max-width: 640px) { .cm-columnas { grid-template-columns: 1fr; } .cm-avance { min-width: 10rem; } }

    /* Comisiones compacto: el estado en una línea, la franja de totales y una fila por vendedor. */
    .cm-compacto { gap: 0.85rem; }
    .cm-linea { display: flex; flex-wrap: wrap; align-items: center; gap: 0.35rem 0.6rem; font-size: 0.8rem; color: var(--rp-tenue); }
    .cm-chip { display: inline-flex; align-items: center; gap: 0.4rem; padding: 0.15rem 0.6rem; border-radius: 999px; font-size: 0.78rem; font-weight: 600; color: var(--rp-texto); border: 1px solid var(--rp-borde); background: var(--rp-tarjeta); }
    .cm-chip i { width: 0.45rem; height: 0.45rem; border-radius: 999px; background: var(--rp-tenue); }
    .cm-chip.abierto { color: var(--cm-info); border-color: color-mix(in oklab, var(--cm-info) 40%, transparent); background: color-mix(in oklab, var(--cm-info) 10%, var(--rp-tarjeta)); }
    .cm-chip.abierto i { background: var(--cm-info); }
    .cm-chip.pendiente { border-color: color-mix(in oklab, var(--rp-aviso) 50%, transparent); background: color-mix(in oklab, var(--rp-aviso) 12%, var(--rp-tarjeta)); }
    .cm-chip.pendiente i { background: var(--rp-aviso); }
    .cm-chip.cerrado { color: var(--cm-bien); border-color: color-mix(in oklab, var(--cm-bien) 45%, transparent); background: color-mix(in oklab, var(--cm-bien) 10%, var(--rp-tarjeta)); }
    .cm-chip.cerrado i { background: var(--cm-bien); }

    .cm-franja { display: grid; grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr)); border: 1px solid var(--rp-borde); border-radius: 0.75rem; background: var(--rp-tarjeta); overflow: hidden; }
    .cm-franja > div { min-width: 0; display: grid; align-content: start; gap: 0.1rem; padding: 0.65rem 1rem; box-shadow: 1px 0 0 var(--rp-borde), 0 1px 0 var(--rp-borde); }
    .cm-franja span { font-size: 0.68rem; font-weight: 600; letter-spacing: 0.05em; text-transform: uppercase; color: var(--rp-tenue); }
    .cm-franja strong { font-size: 1.15rem; line-height: 1.3; font-weight: 700; overflow-wrap: anywhere; }
    .cm-franja .principal strong { color: var(--rp-acento); }
    .cm-franja strong.neg { color: var(--rp-mal); }
    .cm-franja small { font-size: 0.75rem; color: var(--rp-tenue); }

    .cm-tabla { overflow: hidden; }
    .cm-tabla-cabeza { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.3rem 1rem; padding: 0.65rem 0.9rem; border-bottom: 1px solid var(--rp-borde); }
    .cm-tabla-cabeza strong { font-size: 0.9rem; font-weight: 700; }
    .cm-tabla-cabeza strong small { font-size: 0.8rem; font-weight: 400; color: var(--rp-tenue); }
    .cm-leyenda { display: inline-flex; align-items: center; gap: 0.5rem; font-size: 0.75rem; color: var(--rp-tenue); }
    .cm-leyenda .cm-barra { width: 2.75rem; height: 0.3rem; }
    .cm-scroll { overflow-x: auto; }
    .cm-tabla table { min-width: 52rem; }
    .cm-tabla th small { display: block; margin-top: 0.1rem; font-size: 0.68rem; font-weight: 500; letter-spacing: 0; text-transform: none; color: var(--rp-tenue); }
    .rp .cm-tabla td { vertical-align: top; }
    .cm-tabla td.nombre strong { display: block; font-weight: 700; white-space: nowrap; }
    .cm-tabla th.cm-grupo, .cm-tabla td.cm-grupo { min-width: 11rem; }
    .cm-grupo-arriba { display: flex; align-items: center; justify-content: space-between; gap: 0.4rem; }
    .cm-monto { font-weight: 600; white-space: nowrap; }
    .cm-monto.cero, .cm-nada { font-weight: 400; color: var(--rp-tenue); }
    .cm-tabla td.cm-grupo .cm-barra { height: 0.32rem; margin-top: 0.4rem; }
    .cm-tabla td.cm-grupo .cm-barra > b { top: -0.15rem; bottom: -0.15rem; }
    .cm-tabla td.cm-grupo small { display: block; margin-top: 0.3rem; font-size: 0.72rem; color: var(--rp-tenue); white-space: nowrap; }
    .cm-tabla td.cm-grupo small.llego { color: var(--cm-bien); font-weight: 600; }
    .cm-tabla .cm-pct { min-width: 0; padding: 0 0.4rem; font-size: 0.72rem; }
    .cm-tabla .cm-paga strong { font-size: 0.95rem; color: var(--rp-acento); }
    .cm-tabla .cm-paga strong.neg { color: var(--rp-mal); }
    .cm-tabla .cm-acc { width: 1%; white-space: nowrap; text-align: right; }

    /* Con 4 grupos o más: el vendedor se abre para ver cada grupo. */
    .cm-boton { height: 1.75rem; padding: 0 0.65rem; border: 1px solid var(--rp-borde); border-radius: 0.45rem; background: transparent; color: var(--rp-texto); font-size: 0.75rem; font-weight: 600; cursor: pointer; }
    .cm-boton:hover { background: var(--rp-suave); }
    .cm-abrir { display: flex; align-items: flex-start; gap: 0.45rem; width: 100%; padding: 0; border: 0; background: none; color: inherit; font: inherit; text-align: start; cursor: pointer; }
    .cm-abrir svg { flex: none; width: 1.1rem; height: 1.1rem; margin-top: 0.05rem; color: var(--rp-tenue); transition: transform 0.15s; }
    .cm-abrir.abierto svg { transform: rotate(90deg); color: var(--rp-acento); }
    .cm-abrir small { display: block; font-size: 0.75rem; color: var(--rp-tenue); }
    .cm-tabla tbody.cm-abierto > tr > td { background: color-mix(in oklab, var(--rp-acento) 7%, transparent); }
    .rp .cm-tabla tr.cm-detalle > td { padding: 0.15rem 0.9rem 0.85rem 2.4rem; }
    .cm-tabla tr.cm-detalle table { min-width: 0; border: 1px solid var(--rp-borde); border-radius: 0.6rem; border-collapse: separate; border-spacing: 0; overflow: hidden; background: var(--rp-tarjeta); font-size: 0.8rem; }
    .rp .cm-tabla tr.cm-detalle th, .rp .cm-tabla tr.cm-detalle td { padding: 0.4rem 0.65rem; background: none; }
    .rp .cm-tabla tr.cm-detalle thead th { background: var(--rp-suave); }
    .rp .cm-tabla tr.cm-detalle tfoot td { background: var(--rp-suave); }
    .cm-tabla tr.cm-detalle td.nombre small { font-size: 0.7rem; }
    .cm-avance-linea { display: flex; align-items: center; gap: 0.6rem; }
    .cm-avance-linea .cm-barra { flex: 0 0 8.5rem; height: 0.32rem; }
    .cm-avance-linea .cm-barra > b { top: -0.15rem; bottom: -0.15rem; }
    .cm-avance-linea small { font-size: 0.72rem; color: var(--rp-tenue); white-space: nowrap; }
    .cm-avance-linea small.llego { color: var(--cm-bien); font-weight: 600; }
    .cm-sin-venta { font-size: 0.72rem; font-weight: 400; color: var(--rp-tenue); }
    .cm-resumen strong { display: block; font-weight: 600; white-space: nowrap; }
    .cm-resumen small { display: block; font-size: 0.75rem; color: var(--rp-tenue); white-space: nowrap; }
    .cm-resumen small.subio { color: var(--cm-bien); font-weight: 600; }
    .cm-pct.subio { color: var(--cm-bien); border-color: color-mix(in oklab, var(--cm-bien) 50%, transparent); background: color-mix(in oklab, var(--cm-bien) 12%, transparent); }
</style>
