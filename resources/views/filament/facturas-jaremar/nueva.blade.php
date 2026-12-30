{{--
    Nueva factura a Jaremar
    (App\Filament\Resources\FacturasJaremar\Pages\CreateFacturaJaremar; diseño
    aprobado el 2026-12-30): el mes, la venta de cada sede en el orden de la
    hoja, el total de la hoja para comparar y "Ver factura". Los montos van
    llevando las comas de miles mientras se escriben; al salir de la casilla
    quedan con sus centavos.
--}}
@php
    $c = $this->cuentas();
    $cuadre = $this->cuadre($c['total']);
    $ya = $this->facturada ? null : $this->yaFacturada();
    $n = fn (float $monto): string => number_format($monto, 2);
@endphp

<x-filament-panels::page>
    <style>
        .jar { display: flex; flex-direction: column; gap: 1.25rem; }
        .jar-caja { border: 1px solid var(--gray-200); border-radius: 0.875rem; background: #fff; }
        .dark .jar-caja { border-color: rgb(255 255 255 / 0.1); background: var(--gray-900); }
        .jar-datos { display: flex; flex-wrap: wrap; gap: 1.1rem 1.75rem; padding: 1.1rem 1.25rem; }
        .jar-dato { display: flex; flex-direction: column; gap: 0.2rem; flex: 1 1 13rem; min-width: 0; }
        .jar-dato.ancho { flex: 2 1 19rem; }
        .jar-dato.corto { flex: 0 1 13rem; gap: 0.4rem; }
        .jar-dato > span, .jar-dato > small { font-size: 0.8125rem; color: var(--gray-500); }
        .dark .jar-dato > span, .dark .jar-dato > small { color: var(--gray-400); }
        .jar-dato > strong { font-size: 0.9375rem; font-weight: 600; }
        .jar label { font-size: 0.8125rem; font-weight: 600; }
        .jar-campo { height: 2.75rem; padding: 0 0.75rem; border: 1px solid var(--gray-300); border-radius: 0.5rem; background: #fff; color: var(--gray-950); font-size: 0.9375rem; outline: none; }
        .dark .jar-campo { border-color: rgb(255 255 255 / 0.18); background: rgb(255 255 255 / 0.04); color: #fff; }
        .dark .jar-campo option { background: var(--gray-900); color: #fff; }
        .jar-campo:focus { border-color: var(--primary-500); box-shadow: 0 0 0 1px var(--primary-500); }
        .jar-monto { width: 100%; max-width: 12rem; font-size: 1rem; font-weight: 600; text-align: right; font-variant-numeric: tabular-nums; }
        .jar-tarifa { width: 4.75rem; text-align: right; font-variant-numeric: tabular-nums; }
        .jar-aviso { padding: 0.85rem 1.1rem; border-radius: 0.75rem; border: 1px solid color-mix(in oklab, var(--warning-500) 45%, transparent); background: color-mix(in oklab, var(--warning-500) 12%, transparent); color: var(--warning-700); font-size: 0.875rem; font-weight: 500; }
        .dark .jar-aviso { color: var(--warning-300); }
        .jar-aviso a { font-weight: 700; text-decoration: underline; }

        .jar-tabla { overflow-x: auto; }
        .jar-tabla table { width: 100%; min-width: 48rem; border-collapse: collapse; font-size: 0.9375rem; font-variant-numeric: tabular-nums; }
        .jar-tabla th, .jar-tabla td { padding: 0.7rem 0.75rem; text-align: right; }
        .jar-tabla th:first-child { padding-left: 1.25rem; text-align: left; }
        .jar-tabla td:last-child, .jar-tabla th:last-child { padding-right: 1.25rem; }
        .jar-tabla thead th { font-size: 0.8125rem; font-weight: 600; color: var(--gray-500); border-bottom: 1px solid var(--gray-200); }
        .dark .jar-tabla thead th { color: var(--gray-400); border-bottom-color: rgb(255 255 255 / 0.1); }
        .jar-tabla thead th.escribe { color: var(--primary-600); }
        .dark .jar-tabla thead th.escribe { color: var(--primary-400); }
        .jar-tabla tbody tr + tr > * { border-top: 1px solid var(--gray-100); }
        .dark .jar-tabla tbody tr + tr > * { border-top-color: rgb(255 255 255 / 0.06); }
        .jar-tabla tbody th { font-weight: 600; }
        .jar-tabla td.sale { color: var(--gray-600); }
        .dark .jar-tabla td.sale { color: var(--gray-300); }
        .jar-tabla td.cobro { font-weight: 600; }
        .jar-tabla tfoot > tr > * { padding-block: 0.95rem; font-weight: 700; border-top: 1px solid var(--gray-300); background: var(--gray-50); }
        .dark .jar-tabla tfoot > tr > * { border-top-color: rgb(255 255 255 / 0.15); background: rgb(255 255 255 / 0.03); }
        .jar-tabla tfoot td.venta { padding-right: 1.5rem; }

        .jar-pie { display: grid; gap: 1.25rem; grid-template-columns: repeat(auto-fit, minmax(min(100%, 20rem), 1fr)); }
        .jar-pie > div { padding: 1.1rem 1.25rem; }
        .jar-hoja { display: flex; flex-direction: column; gap: 0.6rem; }
        .jar-hoja > div { display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem 1rem; }
        .jar-cuadre { font-size: 0.875rem; font-weight: 600; }
        .jar-cuadre.nada { font-weight: 500; color: var(--gray-500); }
        .dark .jar-cuadre.nada { color: var(--gray-400); }
        .jar-cuadre.si { color: var(--success-600); }
        .dark .jar-cuadre.si { color: var(--success-400); }
        .jar-cuadre.no { color: var(--danger-600); }
        .dark .jar-cuadre.no { color: var(--danger-400); }
        .jar-total { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 0.9rem 1.25rem; }
        .jar-total span { display: block; font-size: 0.875rem; color: var(--gray-500); }
        .dark .jar-total span { color: var(--gray-400); }
        .jar-total strong { font-size: 1.75rem; font-weight: 700; letter-spacing: -0.01em; font-variant-numeric: tabular-nums; }
    </style>

    {{-- acomodar: "3,113,349" queda "3,113,349.00" al salir de la casilla. --}}
    <div
        class="jar"
        x-data="{
            acomodar(casilla) {
                const n = parseFloat(casilla.value.replace(/[^\d.]/g, ''));
                const valor = isNaN(n) ? '' : n.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

                if (valor !== casilla.value) {
                    casilla.value = valor;
                    casilla.dispatchEvent(new Event('input', { bubbles: true }));
                }
            },
        }"
    >
        <div class="jar-caja jar-datos">
            <div class="jar-dato corto">
                <label for="jar-mes">Mes del servicio</label>
                <select id="jar-mes" class="jar-campo" wire:model.live="mes" @disabled($this->facturada)>
                    @foreach (\App\Domain\Jaremar\ServicioJaremar::meses() as $clave => $nombre)
                        <option value="{{ $clave }}">{{ $nombre }}</option>
                    @endforeach
                </select>
            </div>
            <div class="jar-dato ancho">
                <span>Cliente</span>
                <strong>{{ \App\Domain\Jaremar\ServicioJaremar::CLIENTE }}</strong>
                <small>RTN {{ \App\Domain\Jaremar\ServicioJaremar::CLIENTE_RTN }} · Villanueva, Cortés</small>
            </div>
            <div class="jar-dato">
                <span>Vendedor y pago</span>
                <strong>{{ \App\Domain\Jaremar\ServicioJaremar::VENDEDOR }}</strong>
                <small>Contado</small>
            </div>
        </div>

        @if ($ya)
            <div class="jar-aviso" role="alert">
                {{ \App\Domain\Jaremar\ServicioJaremar::nombreDelMes($ya->mes) }} ya tiene factura: {{ $ya->numero }}. Si está mala, anúlela en
                <a href="{{ \App\Filament\Resources\FacturasJaremar\FacturaJaremarResource::getUrl() }}">el listado</a> antes de hacer otra.
            </div>
        @endif

        <div class="jar-caja jar-tabla">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Sede</th>
                        <th scope="col" class="escribe">Venta para pago</th>
                        <th scope="col">Tarifa %</th>
                        <th scope="col">Subtotal</th>
                        <th scope="col">ISV 15 %</th>
                        <th scope="col">Cobro</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($c['sedes'] as $codigo => $s)
                        <tr wire:key="sede-{{ $codigo }}">
                            <th scope="row">{{ $s['sede'] }}</th>
                            <td>
                                <input
                                    type="text"
                                    inputmode="decimal"
                                    autocomplete="off"
                                    class="jar-campo jar-monto"
                                    aria-label="Venta para pago de {{ $s['sede'] }}"
                                    placeholder="0.00"
                                    wire:model.live.debounce.350ms="ventas.{{ $codigo }}"
                                    x-mask:dynamic="$money($input)"
                                    x-on:blur="acomodar($el)"
                                    @disabled($this->facturada)
                                    @if ($loop->first) autofocus @endif
                                >
                            </td>
                            <td>
                                <input
                                    type="text"
                                    inputmode="decimal"
                                    autocomplete="off"
                                    class="jar-campo jar-tarifa"
                                    aria-label="Tarifa de {{ $s['sede'] }}, por ciento"
                                    wire:model.live.debounce.350ms="tarifas.{{ $codigo }}"
                                    @disabled($this->facturada)
                                >
                            </td>
                            <td class="sale">{{ $n($s['subtotal']) }}</td>
                            <td class="sale">{{ $n($s['isv']) }}</td>
                            <td class="cobro">{{ $n($s['total']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row">TOTAL</th>
                        <td class="venta">{{ $n($c['venta']) }}</td>
                        <td></td>
                        <td>{{ $n($c['subtotal']) }}</td>
                        <td>{{ $n($c['isv']) }}</td>
                        <td>{{ $n($c['total']) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <div class="jar-pie">
            <div class="jar-caja jar-hoja">
                <label for="jar-hoja">Total Pago que dice la hoja</label>
                <div>
                    <input
                        id="jar-hoja"
                        type="text"
                        inputmode="decimal"
                        autocomplete="off"
                        class="jar-campo jar-monto"
                        placeholder="0.00"
                        wire:model.live.debounce.350ms="hoja"
                        x-mask:dynamic="$money($input)"
                        x-on:blur="acomodar($el)"
                        @disabled($this->facturada)
                    >
                    <span class="jar-cuadre {{ $cuadre['clase'] }}" role="status">{{ $cuadre['texto'] }}</span>
                </div>
            </div>
            <div class="jar-caja jar-total">
                <div>
                    <span>Total a facturar</span>
                    <strong>{{ lempiras($c['total']) }}</strong>
                </div>
                {{ $this->facturarAction }}
            </div>
        </div>
    </div>
</x-filament-panels::page>
