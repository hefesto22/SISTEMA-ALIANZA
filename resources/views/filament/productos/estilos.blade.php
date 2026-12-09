{{--
    Productos y precios, compacta (diseño del 2026-12-09, canvas «Pedidos
    compacto», «Productos y precios · compacto»; App\Filament\Resources\
    Productos\Tables\ProductosTable, clase pp-tabla). Va al inicio de la
    página (PanelsRenderHook::PAGE_START; AppServiceProvider).
      - Filas más bajas y celdas más angostas, para que quepa sin barra de lado.
      - Debajo del nombre: el código en monoespaciada y el ISV (G/E) como
        etiqueta chica.
      - La existencia de cada presentación: verde si hay, rojo si no, gris
        con stock infinito.
--}}
<style>
    .pp-tabla .fi-ta-text:not(.fi-inline),
    .pp-tabla .fi-ta-toggle:not(.fi-inline),
    .pp-tabla .fi-ta-cell:has(.fi-ta-actions),
    .pp-tabla .fi-ta-cell:has(.fi-ta-record-checkbox),
    .pp-tabla .fi-ta-selection-cell { padding-top: 0.55rem; padding-bottom: 0.55rem; }

    /* Que quepa sin barra de lado (2026-12-09): celdas más angostas y, en pantallas angostas,
       "Actualizar" solo con el ícono (el nombre sale al pasar el mouse). */
    .pp-tabla .fi-ta-header-cell,
    .pp-tabla .fi-ta-text:not(.fi-inline),
    .pp-tabla .fi-ta-toggle:not(.fi-inline),
    .pp-tabla .fi-ta-cell:has(.fi-ta-actions) { padding-left: 0.5rem; padding-right: 0.5rem; }
    .pp-tabla .fi-ta-cell:last-child { padding-right: 1rem; }
    @media (max-width: 1279px) {
        .pp-tabla .pp-actualizar { width: 2rem; padding-left: 0; padding-right: 0; gap: 0; font-size: 0; justify-content: center; }
    }

    .pp-codigo { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace; font-weight: 600; color: var(--gray-700); }
    .dark .pp-codigo { color: var(--gray-300); }
    .pp-isv { display: inline-block; padding: 0 0.3rem; border: 1px solid var(--gray-300); border-radius: 0.3rem; font-size: 0.68rem; font-weight: 700; line-height: 1.05rem; color: var(--gray-500); }
    .dark .pp-isv { border-color: rgb(255 255 255 / 0.15); color: var(--gray-400); }
    .pp-isv.pp-gravado { color: var(--info-600); border-color: color-mix(in oklab, var(--info-500) 45%, transparent); background: color-mix(in oklab, var(--info-500) 12%, transparent); }
    .dark .pp-isv.pp-gravado { color: var(--info-400); }

    .pp-hay { color: var(--success-600); }
    .dark .pp-hay { color: var(--success-400); }
    .pp-falta { color: var(--danger-600); }
    .dark .pp-falta { color: var(--danger-400); }
    .pp-infinito { color: var(--gray-400); }
</style>
