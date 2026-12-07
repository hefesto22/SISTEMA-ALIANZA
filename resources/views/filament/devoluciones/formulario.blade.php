{{--
    Estilo del formulario de devolución
    (App\Filament\Resources\Pedidos\Actions\DevolucionAction; diseño aprobado
    del 2026-12-07): el motivo y la nota con la etiqueta a la izquierda (con
    su número: 1, 3); la tabla de productos
    (filament/devoluciones/productos.blade.php) con casillas claras, cada una
    con su medida al lado (CJ24, FB6, UN, SQ…), y el interruptor ¿A stock? (verde: regresa; rojo: pérdida); y abajo el
    resumen en un recuadro (filament/devoluciones/resumen.blade.php). Sirve
    en claro y en oscuro.
--}}
<style>
    /* Preguntas: etiqueta a la izquierda, opciones a la derecha. */
    @media (min-width: 640px) {
        .dev-campo.fi-fo-field-has-inline-label { grid-template-columns: 10.5rem minmax(0, 1fr); column-gap: 1rem; }
        .dev-campo.fi-fo-field-has-inline-label .fi-fo-field-content-col { grid-column: auto; }
        .dev-campo.fi-in-entry-has-inline-label { grid-template-columns: 10.5rem minmax(0, 1fr); column-gap: 1rem; }
        .dev-campo.fi-in-entry-has-inline-label .fi-in-entry-content-col { grid-column: auto; }
    }
    .dev-paso { display: inline-flex; align-items: center; justify-content: center; flex: none; width: 1.25rem; height: 1.25rem; margin-right: 0.5rem; border-radius: 999px; font-size: 0.72rem; font-weight: 700; color: var(--primary-700); background: color-mix(in oklab, var(--primary-500) 16%, transparent); }
    .dark .dev-paso { color: var(--primary-300); }
    .dev-sin-paso .fi-fo-field-label-content { padding-left: 1.75rem; }

    /* La tabla de productos. */
    .dev-productos { display: flex; flex-direction: column; gap: 0.5rem; }
    .dev-productos-titulo { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: baseline; gap: 0.25rem 1rem; }
    .dev-titulo { display: inline-flex; align-items: center; font-size: 0.875rem; font-weight: 500; color: var(--gray-950); }
    .dark .dev-titulo { color: #fff; }
    .dev-ayuda { font-size: 0.8125rem; color: var(--gray-500); }
    .dark .dev-ayuda { color: var(--gray-400); }

    .dev-tabla { overflow: hidden; border: 1px solid var(--gray-200); border-radius: 0.75rem; background: #fff; }
    .dark .dev-tabla { border-color: rgb(255 255 255 / 0.1); background: rgb(255 255 255 / 0.02); }
    .dev-fila { display: grid; grid-template-columns: minmax(0, 1fr) 14.5rem 13.5rem 7rem 6.5rem; gap: 0.75rem; align-items: center; padding: 0.5rem 0.875rem; }
    .dev-fila + .dev-fila { border-top: 1px solid var(--gray-100); }
    .dark .dev-fila + .dev-fila { border-top-color: rgb(255 255 255 / 0.06); }
    .dev-cabeza { padding-block: 0.5rem; font-size: 0.75rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; color: var(--gray-500); background: var(--gray-50); }
    .dark .dev-cabeza { color: var(--gray-400); background: rgb(255 255 255 / 0.04); }
    .dev-con-algo { background: color-mix(in oklab, var(--primary-500) 7%, transparent); }
    .dev-centro { text-align: center; }
    .dev-derecha { text-align: right; }

    .dev-prod { display: flex; flex-direction: column; min-width: 0; }
    .dev-nombre { display: -webkit-box; overflow: hidden; -webkit-box-orient: vertical; -webkit-line-clamp: 2; font-size: 0.875rem; font-weight: 600; line-height: 1.25rem; color: var(--gray-950); }
    .dark .dev-nombre { color: #fff; }
    .dev-codigo { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 0.75rem; line-height: 1rem; color: var(--gray-500); }
    .dev-sub { margin-top: 0.125rem; font-size: 0.75rem; line-height: 1rem; color: var(--gray-500); }
    .dark .dev-sub { color: var(--gray-400); }

    .dev-cantidad { display: block; width: 100%; height: 2.125rem; padding: 0 0.5rem; border: 1px solid var(--gray-300); border-radius: 0.5rem; background: #fff; color: var(--gray-950); font-size: 0.875rem; text-align: center; font-variant-numeric: tabular-nums; box-shadow: 0 1px 2px rgb(0 0 0 / 0.04); outline: none; transition: border-color 0.12s, box-shadow 0.12s; }
    .dark .dev-cantidad { border-color: rgb(255 255 255 / 0.15); background: rgb(255 255 255 / 0.05); color: #fff; }
    .dev-cantidad::placeholder { color: var(--gray-400); }
    .dark .dev-cantidad::placeholder { color: var(--gray-500); }
    .dev-cantidad:focus, .dark .dev-cantidad:focus { border-color: var(--primary-500); box-shadow: 0 0 0 1px var(--primary-500); }
    .dev-cantidad.dev-lleno, .dark .dev-cantidad.dev-lleno { border-color: var(--primary-500); font-weight: 600; }
    .dev-cant { display: flex; align-items: center; gap: 0.625rem; }
    .dev-par { display: inline-flex; align-items: center; gap: 0.375rem; }
    .dev-par .dev-cantidad { width: 3.5rem; }
    .dev-sigla { min-width: 2.25rem; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 0.8125rem; font-weight: 600; color: var(--gray-700); }
    .dark .dev-sigla { color: var(--gray-300); }
    .dev-mas { font-size: 0.8125rem; color: var(--gray-400); }
    .dark .dev-mas { color: var(--gray-600); }

    .dev-valor { font-size: 0.875rem; text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; color: var(--gray-400); }
    .dark .dev-valor { color: var(--gray-500); }
    .dev-con-algo .dev-valor { font-weight: 600; color: var(--gray-950); }
    .dark .dev-con-algo .dev-valor { color: #fff; }
    .dev-vacio { padding: 1rem 0.875rem; font-size: 0.875rem; color: var(--gray-500); }
    .dev-error { font-size: 0.875rem; color: var(--danger-600); }
    .dark .dev-error { color: var(--danger-400); }

    /* Motivo: el de la lista, uno por producto; sin escoger, se marca. */
    .dev-select { display: block; width: 100%; height: 2.125rem; padding: 0 2rem 0 0.625rem; border: 1px solid var(--gray-300); border-radius: 0.5rem; background: #fff url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' viewBox='0 0 24 24' fill='none' stroke='%23a1a1aa' stroke-width='2'%3E%3Cpath d='m6 9 6 6 6-6'/%3E%3C/svg%3E") no-repeat right 0.5rem center; color: var(--gray-950); font-size: 0.8125rem; appearance: none; -webkit-appearance: none; outline: none; cursor: pointer; }
    .dark .dev-select { border-color: rgb(255 255 255 / 0.15); background-color: rgb(255 255 255 / 0.05); color: #fff; }
    .dark .dev-select option { background: var(--gray-900, #18181b); color: #fff; }
    .dev-select:focus { border-color: var(--primary-500); box-shadow: 0 0 0 1px var(--primary-500); }
    .dev-select.dev-sin-motivo, .dark .dev-select.dev-sin-motivo { border-color: var(--warning-500); color: var(--gray-500); }

    /* ¿A stock?: interruptor; marcado (verde) regresa, sin marcar (rojo) es pérdida. */
    .dev-stock { display: inline-flex; align-items: center; gap: 0.5rem; font-size: 0.8125rem; font-weight: 600; cursor: pointer; user-select: none; }
    .dev-switch { position: relative; flex: none; width: 2.25rem; height: 1.25rem; margin: 0; border-radius: 999px; background: var(--gray-300); cursor: pointer; appearance: none; -webkit-appearance: none; transition: background 0.15s; }
    .dark .dev-switch { background: rgb(255 255 255 / 0.15); }
    .dev-switch::after { position: absolute; top: 2px; left: 2px; width: 1rem; height: 1rem; border-radius: 999px; background: #fff; box-shadow: 0 1px 2px rgb(0 0 0 / 0.25); content: ''; transition: left 0.15s; }
    .dev-switch:checked, .dark .dev-switch:checked { background: var(--success-600); }
    .dev-switch:checked::after { left: 1.125rem; }
    .dev-switch:focus-visible { outline: 2px solid var(--primary-500); outline-offset: 2px; }
    .dev-stock-si { color: var(--success-600); }
    .dev-stock-no { color: var(--danger-600); }
    .dark .dev-stock-si { color: var(--success-400); }
    .dark .dev-stock-no { color: var(--danger-400); }
    .dev-switch:checked ~ .dev-stock-no, .dev-switch:not(:checked) ~ .dev-stock-si { display: none; }

    /* En pantallas angostas: el producto arriba, cuánto y ¿A stock? en medio y el motivo abajo; sin Valor. */
    @media (max-width: 639px) {
        .dev-cabeza { display: none; }
        .dev-fila { grid-template-columns: minmax(0, 1fr) auto; grid-template-areas: "prod prod" "cant stock" "motivo motivo"; gap: 0.5rem; padding-inline: 0.625rem; }
        .dev-prod { grid-area: prod; }
        .dev-cant { grid-area: cant; flex-wrap: wrap; }
        .dev-col-stock { grid-area: stock; }
        .dev-col-motivo { grid-area: motivo; }
        .dev-col-valor, .dev-stock-si, .dev-stock-no { display: none; }
    }

    /* Abajo, el resumen en un recuadro. */
    .dev-resumen { padding: 0.875rem 1rem; border: 1px solid var(--gray-200); border-radius: 0.75rem; background: var(--gray-50); font-variant-numeric: tabular-nums; }
    .dark .dev-resumen { border-color: rgb(255 255 255 / 0.08); background: rgb(255 255 255 / 0.03); }
    .dev-resumen-fila { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 0.75rem 1rem; }
    .dev-resumen-titulo { font-size: 0.9375rem; font-weight: 600; color: var(--gray-950); }
    .dark .dev-resumen-titulo { color: #fff; }
    .dev-resumen-sub { margin-top: 0.125rem; font-size: 0.8125rem; color: var(--gray-500); }
    .dark .dev-resumen-sub { color: var(--gray-400); }
    .dev-chips { display: flex; flex-wrap: wrap; gap: 0.5rem; }
    .dev-chip { display: inline-flex; align-items: center; gap: 0.375rem; padding: 0.125rem 0.625rem; border-radius: 999px; font-size: 0.75rem; font-weight: 600; }
    .dev-chip::before { width: 0.5rem; height: 0.5rem; border-radius: 999px; background: currentColor; content: ''; }
    .dev-chip-si { color: var(--success-700); background: color-mix(in oklab, var(--success-500) 14%, transparent); }
    .dev-chip-no { color: var(--danger-700); background: color-mix(in oklab, var(--danger-500) 14%, transparent); }
    .dark .dev-chip-si { color: var(--success-400); }
    .dark .dev-chip-no { color: var(--danger-400); }
    .dev-chip-falta { color: var(--warning-700); background: color-mix(in oklab, var(--warning-500) 16%, transparent); }
    .dark .dev-chip-falta { color: var(--warning-400); }
</style>
