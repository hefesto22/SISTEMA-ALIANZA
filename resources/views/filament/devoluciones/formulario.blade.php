{{--
    Estilo del formulario de devolución o faltante, compacto
    (App\Filament\Resources\Pedidos\Actions\DevolucionAction; diseño del
    2026-12-07): las preguntas con la etiqueta a la izquierda (con su número:
    1, 2, 3) y los botones a la derecha, la tabla de productos más baja, las
    cantidades al centro y el resumen de abajo separado con una raya.
--}}
<style>
    @media (min-width: 640px) {
        .dev-campo.fi-fo-field-has-inline-label { grid-template-columns: 10.5rem minmax(0, 1fr); }
        .dev-campo.fi-fo-field-has-inline-label .fi-fo-field-content-col { grid-column: auto; }
    }
    .dev-campo .fi-fo-field-wrp-helper-text { margin-top: -0.15rem; }
    .dev-paso { display: inline-flex; align-items: center; justify-content: center; flex: none; width: 1.25rem; height: 1.25rem; margin-right: 0.5rem; border-radius: 999px; font-size: 0.72rem; font-weight: 700; color: var(--primary-700); background: color-mix(in oklab, var(--primary-500) 16%, transparent); }
    .dark .dev-paso { color: var(--primary-300); }
    .dev-sin-paso .fi-fo-field-label-content { padding-left: 1.75rem; }
    .dev-numero { text-align: center; font-variant-numeric: tabular-nums; }
    .dev-resumen { padding-top: 0.85rem; border-top: 1px solid var(--gray-200); font-variant-numeric: tabular-nums; }
    .dark .dev-resumen { border-top-color: rgb(255 255 255 / 0.1); }
</style>
