{{--
    Arriba de las facturas al liquidar (App\Filament\Resources\Cargas\Pages\Liquidacion):
    cuántas van entregadas, cuántas no se entregaron y cuántas tienen devolución.
    Datos: $entregadas, $no, $conDevolucion.
--}}
<style>
    .lq-resumen { display: flex; flex-wrap: wrap; gap: 0.5rem; }
    .lq-resumen span { padding: 0.15rem 0.65rem; border-radius: 9999px; font-size: 0.8rem; font-weight: 600; color: var(--lq-color); background: color-mix(in oklab, var(--lq-color) 14%, transparent); }
    .lq-resumen .bien { --lq-color: var(--success-700); }
    .lq-resumen .no { --lq-color: var(--danger-700); }
    .lq-resumen .dev { --lq-color: var(--info-700); }
    .dark .lq-resumen .bien { --lq-color: var(--success-400); }
    .dark .lq-resumen .no { --lq-color: var(--danger-400); }
    .dark .lq-resumen .dev { --lq-color: var(--info-400); }
</style>

<div class="lq-resumen" aria-live="polite">
    <span class="bien">{{ $entregadas === 1 ? '1 entregada' : $entregadas.' entregadas' }}</span>
    @if ($no > 0)
        <span class="no">{{ $no === 1 ? '1 no se entregó' : $no.' no se entregaron' }}</span>
    @endif
    @if ($conDevolucion > 0)
        <span class="dev">{{ $conDevolucion === 1 ? '1 con devolución' : $conDevolucion.' con devolución' }}</span>
    @endif
</div>
