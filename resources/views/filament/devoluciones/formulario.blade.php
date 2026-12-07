{{--
    Estilo del formulario de devolución o faltante, compacto
    (App\Filament\Resources\Pedidos\Actions\DevolucionAction; diseño aprobado
    del 2026-12-07): las preguntas con la etiqueta a la izquierda (con su
    número: 1, 2, 3) y los botones a la derecha; la tabla de productos
    (filament/devoluciones/productos.blade.php) con casillas claras para CJ y
    UN; y abajo el resumen en un recuadro. Sirve en claro y en oscuro.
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
    .dev-fila { display: grid; grid-template-columns: minmax(0, 1fr) 13rem 5.25rem 5.25rem 6.5rem; gap: 0.75rem; align-items: center; padding: 0.5rem 0.875rem; }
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
    .dev-salio-movil { display: none; font-family: var(--font-family, ui-sans-serif, system-ui, sans-serif); }
    .dev-salio { display: flex; flex-direction: column; font-size: 0.875rem; line-height: 1.25rem; color: var(--gray-950); }
    .dark .dev-salio { color: var(--gray-200); }
    .dev-puede { font-size: 0.75rem; line-height: 1rem; color: var(--gray-500); }
    .dark .dev-puede { color: var(--gray-400); }

    .dev-cantidad { display: block; width: 100%; height: 2.125rem; padding: 0 0.5rem; border: 1px solid var(--gray-300); border-radius: 0.5rem; background: #fff; color: var(--gray-950); font-size: 0.875rem; text-align: center; font-variant-numeric: tabular-nums; box-shadow: 0 1px 2px rgb(0 0 0 / 0.04); outline: none; transition: border-color 0.12s, box-shadow 0.12s; }
    .dark .dev-cantidad { border-color: rgb(255 255 255 / 0.15); background: rgb(255 255 255 / 0.05); color: #fff; }
    .dev-cantidad::placeholder { color: var(--gray-400); }
    .dark .dev-cantidad::placeholder { color: var(--gray-500); }
    .dev-cantidad:focus, .dark .dev-cantidad:focus { border-color: var(--primary-500); box-shadow: 0 0 0 1px var(--primary-500); }
    .dev-cantidad.dev-lleno, .dark .dev-cantidad.dev-lleno { border-color: var(--primary-500); font-weight: 600; }
    .dev-no-aplica { display: block; text-align: center; color: var(--gray-300); }
    .dark .dev-no-aplica { color: var(--gray-600); }

    .dev-valor { font-size: 0.875rem; text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; color: var(--gray-400); }
    .dark .dev-valor { color: var(--gray-500); }
    .dev-con-algo .dev-valor { font-weight: 600; color: var(--gray-950); }
    .dark .dev-con-algo .dev-valor { color: #fff; }
    .dev-vacio { padding: 1rem 0.875rem; font-size: 0.875rem; color: var(--gray-500); }

    /* En pantallas angostas: sin Salió ni Valor en columnas (Salió va debajo del producto). */
    @media (max-width: 639px) {
        .dev-fila { grid-template-columns: minmax(0, 1fr) 4.25rem 4.25rem; gap: 0.5rem; padding-inline: 0.625rem; }
        .dev-col-salio, .dev-col-valor { display: none; }
        .dev-salio-movil { display: inline; }
    }

    /* Abajo, el resumen en un recuadro. */
    .dev-resumen { padding: 0.75rem 1rem; border: 1px solid var(--gray-200); border-radius: 0.75rem; background: var(--gray-50); font-variant-numeric: tabular-nums; }
    .dark .dev-resumen { border-color: rgb(255 255 255 / 0.08); background: rgb(255 255 255 / 0.03); }
</style>
