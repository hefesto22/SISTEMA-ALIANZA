{{--
    Lo que comparten las hojas de la liquidación con el diseño de las
    sublistas (reportes.sublista): los recuadros de cuentas (Al regresar,
    Para el cuadre, Lo que debía traer, Lo que trajo), la casilla de "a
    crédito" y la nota.
    Lo incluyen reportes/sublistas/liquidacion-{carga,cobro,liquidacion}.
--}}
<style>
    .sl td.credito { text-align: center; vertical-align: middle; font-size: 9.5px; font-weight: 800; letter-spacing: 0.04em; color: #92400e; background: #fef3c7 !important; }
    .sl td.escribir.ancha { width: 0.9in; }
    .sl tr.anulada td { color: var(--suave); }
    .sl tr.anulada td.dinero { text-decoration: line-through; }
    .sl td.termino { width: 1%; white-space: nowrap; font-size: 10px; }
    .cuentas { display: grid; grid-template-columns: 1fr 1fr; gap: 14px; margin-top: 16px; break-inside: avoid; }
    .seccion + .cuentas, .cuentas + .seccion, .nota-liq + .seccion, .cuentas + .nota-liq { margin-top: 16px; }
    .cuenta { border: 1px solid var(--linea); border-radius: 7px; overflow: hidden; }
    .cuenta h3 { margin: 0; padding: 6px 10px; font-size: 9.5px; font-weight: 800; letter-spacing: 0.1em; text-transform: uppercase; color: #fff; background: var(--azul); }
    .cuenta table { width: 100%; border-collapse: collapse; font-size: 11px; }
    .cuenta td { padding: 7px 10px; border-bottom: 1px solid var(--linea); }
    .cuenta td:last-child { text-align: right; white-space: nowrap; font-weight: 700; }
    .cuenta tr.suma td { font-weight: 800; color: var(--azul); background: var(--azul-claro); border-bottom: 0; }
    .cuenta tr.bien td:last-child { color: var(--verde); }
    .cuenta tr.mal td:last-child { color: var(--rojo); }
    .cuenta .raya { display: inline-block; width: 1.15in; border-bottom: 1px solid #334155; }
    .nota-liq { padding: 9px 12px; font-size: 11px; border: 1px solid #fde68a; border-left: 4px solid var(--oro); border-radius: 7px; background: #fffbeb; break-inside: avoid; }
    .nota-liq b { display: block; margin-bottom: 2px; font-size: 8.5px; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; color: #92400e; }
    @media screen and (max-width: 860px) { .cuentas { grid-template-columns: 1fr; } }
</style>
