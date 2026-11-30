{{--
    Cuentas por cobrar (App\Filament\Pages\CuentasPorCobrar): arriba lo que se
    debe en total, lo vencido y cuántos clientes deben; abajo la lista, con
    Abonar y Estado de cuenta.
--}}
@php
    $t = $this->totales();
@endphp

<x-filament-panels::page>
    <style>
        .cc-kpis { display: grid; gap: 0.75rem; grid-template-columns: repeat(auto-fit, minmax(13rem, 1fr)); }
        .cc-kpi { padding: 0.9rem 1.1rem; border-radius: 0.75rem; border: 1px solid var(--gray-200); background: #fff; }
        .dark .cc-kpi { border-color: rgb(255 255 255 / 0.1); background: var(--gray-900); }
        .cc-kpi span { display: block; font-size: 0.72rem; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--gray-500); }
        .dark .cc-kpi span { color: var(--gray-400); }
        .cc-kpi strong { display: block; margin-top: 0.2rem; font-size: 1.45rem; font-weight: 700; font-variant-numeric: tabular-nums; }
        .cc-kpi small { display: block; margin-top: 0.1rem; font-size: 0.8rem; color: var(--gray-500); }
        .cc-kpi.debe strong { color: var(--warning-600); }
        .cc-kpi.vencido strong { color: var(--danger-600); }
        .dark .cc-kpi.debe strong { color: var(--warning-400); }
        .dark .cc-kpi.vencido strong { color: var(--danger-400); }
    </style>

    <div class="cc-kpis">
        <div class="cc-kpi debe">
            <span>Por cobrar</span>
            <strong>{{ lempiras($t['debe']) }}</strong>
            <small>{{ $t['clientes'] === 1 ? '1 cliente debe' : number_format($t['clientes']).' clientes deben' }}</small>
        </div>
        <div class="cc-kpi vencido">
            <span>Vencido</span>
            <strong>{{ lempiras($t['vencido']) }}</strong>
            <small>pasó de los {{ \App\Domain\Creditos\CuentaDelCliente::PLAZO }} días</small>
        </div>
    </div>

    {{ $this->table }}
</x-filament-panels::page>
