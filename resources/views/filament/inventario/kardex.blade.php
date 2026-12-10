{{--
    Inventario → Kárdex (App\Filament\Pages\Kardex): arriba, si hay bodegas
    o productos con stock infinito, el aviso; abajo, cada entrada y salida.
    "Descargar plantilla" y "Subir conteo" van arriba a la derecha.
--}}
@php
    $infinitas = $this->conStockInfinito();
    $productos = $this->productosConStockInfinito();
@endphp

<x-filament-panels::page>
    <style>
        .kx-aviso { display: flex; gap: 0.75rem; align-items: flex-start; padding: 0.85rem 1rem; border-radius: 0.75rem; border: 1px solid color-mix(in oklab, var(--warning-500) 45%, transparent); background: color-mix(in oklab, var(--warning-500) 8%, transparent); font-size: 0.875rem; }
        .kx-aviso svg { flex: none; width: 1.25rem; height: 1.25rem; margin-top: 0.05rem; color: var(--warning-600); }
        .dark .kx-aviso svg { color: var(--warning-400); }
        .kx-aviso b { font-weight: 600; }
        .kx-aviso span { color: var(--gray-600); }
        .dark .kx-aviso span { color: var(--gray-300); }
    </style>

    @if ($infinitas !== [] || $productos > 0)
        <div class="kx-aviso" role="note">
            {{ svg('heroicon-o-exclamation-triangle') }}
            <div>
                <b>
                    Con stock infinito:
                    {{ implode(' · ', array_filter([
                        $infinitas === [] ? '' : (count($infinitas) === 1 ? 'la bodega ' : 'las bodegas ').implode(', ', $infinitas),
                        $productos === 0 ? '' : ($productos === 1 ? '1 producto' : number_format($productos).' productos'),
                    ])) }}.
                </b>
                <span>Se vende sin límite y sus ventas no mueven la existencia; las compras y los conteos sí. Cuando suba el conteo, apáguelo en Productos y existencias: con el interruptor de cada producto o marcando varios, también si es toda la bodega. El de todas las bodegas, en Productos y precios.</span>
            </div>
        </div>
    @endif

    {{ $this->table }}
</x-filament-panels::page>
