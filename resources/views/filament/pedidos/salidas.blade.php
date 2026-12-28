{{--
    Salidas en ruta, arriba de Pedidos → Impreso
    (App\Filament\Resources\Pedidos\Pages\Concerns\ConSalidas; App\Domain\Cargas\Salidas):
    lo que va en el camión, una tarjeta por salida con de qué manifiestos son
    sus facturas, las rutas, cuántos vendedores, cuántas facturas y por cuánto.
    Botones: Hojas (tabulado, sublista de facturas y hoja de cobro), Imprimir
    facturas (escoger cuáles salen otra vez, con vista previa), Cambiar
    facturas (agregar durante el día o quitar la que no salió) y Liquidar
    (Seguir liquidando si ya se empezó).
    Datos: $salidas (list: id, nombre, bodega, salio, empezada, facturas,
    total, credito, manifiestos [codigo => cuántas], rutas, vendedores,
    cambios), $cambia, $imprime y $veTodo.
--}}
@php
    /** @var list<array<string, mixed>> $salidas */
@endphp

<style>
    .sa { --sa-tenue: var(--gray-500); --sa-borde: var(--gray-200); --sa-fondo: #fff; display: grid; gap: 0.75rem; }
    .dark .sa { --sa-tenue: var(--gray-400); --sa-borde: rgb(255 255 255 / 0.1); --sa-fondo: var(--gray-900); }
    .sa-arriba { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 0.35rem 1rem; }
    .sa-arriba h3 { margin: 0; font-size: 1rem; font-weight: 700; }
    .sa-arriba p { margin: 0; font-size: 0.85rem; color: var(--sa-tenue); }
    .sa-tarjeta { display: flex; flex-wrap: wrap; align-items: center; gap: 0.85rem 1.25rem; padding: 1rem 1.15rem; border-radius: 0.75rem; border: 1px solid color-mix(in oklab, var(--primary-500) 35%, var(--sa-borde)); background: var(--sa-fondo); }
    .sa-info { flex: 1; min-width: 16rem; display: grid; gap: 0.45rem; }
    .sa-linea { display: flex; flex-wrap: wrap; align-items: center; gap: 0.4rem 0.6rem; }
    .sa-nombre { font-family: ui-monospace, Menlo, monospace; font-size: 1rem; font-weight: 700; }
    .sa-marca { padding: 0.1rem 0.5rem; border-radius: 0.4rem; font-size: 0.75rem; font-weight: 700; color: var(--primary-700); background: color-mix(in oklab, var(--primary-500) 14%, transparent); }
    .dark .sa-marca { color: var(--primary-300); }
    .sa-marca.empezada { color: var(--warning-700); background: color-mix(in oklab, var(--warning-500) 16%, transparent); }
    .dark .sa-marca.empezada { color: var(--warning-400); }
    .sa-tenue { font-size: 0.82rem; color: var(--sa-tenue); }
    .sa-chip { padding: 0.1rem 0.5rem; border-radius: 0.4rem; border: 1px solid var(--sa-borde); font-size: 0.78rem; font-weight: 600; }
    .sa-cifras { display: grid; justify-items: end; gap: 0.1rem; min-width: 8.5rem; }
    .sa-cifras b { font-size: 1.4rem; font-weight: 800; font-variant-numeric: tabular-nums; }
    .sa-cifras b small { font-size: 0.8rem; font-weight: 600; color: var(--sa-tenue); }
    .sa-cifras span { font-weight: 700; font-variant-numeric: tabular-nums; }
    .sa-botones { display: flex; flex-wrap: wrap; gap: 0.5rem; }
</style>

<section class="sa" aria-labelledby="sa-titulo">
    <div class="sa-arriba">
        <h3 id="sa-titulo">Salidas en ruta</h3>
        <p>Lo que va en el camión. Cuando regrese, «Liquidar»: un solo cuadre por salida.</p>
    </div>

    @foreach ($salidas as $s)
        @php
            $argumentos = \Illuminate\Support\Js::from(['salida' => $s['id']]);
            $vendedores = $s['vendedores'] === 1 ? '1 vendedor' : $s['vendedores'].' vendedores';
        @endphp
        <div class="sa-tarjeta" wire:key="salida-{{ $s['id'] }}">
            <div class="sa-info">
                <div class="sa-linea">
                    <span class="sa-nombre">{{ $s['nombre'] }}</span>
                    @if ($s['empezada'])
                        <span class="sa-marca empezada">Liquidación empezada</span>
                    @else
                        <span class="sa-marca">En ruta desde {{ $s['salio']->isToday() ? 'las '.$s['salio']->format('g:i a') : 'el '.$s['salio']->format('d/m/Y g:i a') }}</span>
                    @endif
                    @if ($veTodo)
                        <span class="sa-tenue">{{ $s['bodega'] }}</span>
                    @endif
                </div>
                <div class="sa-linea">
                    <span class="sa-tenue">De</span>
                    @foreach ($s['manifiestos'] as $codigo => $cuantas)
                        <span class="sa-chip">{{ $codigo }} · {{ $cuantas }}</span>
                    @endforeach
                    <span class="sa-tenue">
                        · {{ $s['rutas'] === [] ? 'Sin ruta' : (count($s['rutas']) === 1 ? 'Ruta ' : 'Rutas ').implode(', ', $s['rutas']) }} · {{ $vendedores }}{{ $s['credito'] > 0 ? ' · '.$s['credito'].' a crédito' : '' }}{{ $s['cambios'] > 0 ? ' · '.($s['cambios'] === 1 ? '1 orden de cambio' : $s['cambios'].' órdenes de cambio') : '' }}
                    </span>
                </div>
            </div>

            <div class="sa-cifras">
                <b>{{ number_format($s['facturas']) }} <small>{{ $s['facturas'] === 1 ? 'factura' : 'facturas' }}</small></b>
                <span>{{ lempiras($s['total']) }}</span>
            </div>

            <div class="sa-botones">
                <x-filament::button size="sm" color="gray" outlined icon="heroicon-o-document-text" wire:click="mountAction('hojasSalida', {{ $argumentos }})" title="Tabulado, sublista de facturas y hoja de cobro de lo que va en esta salida">
                    Hojas
                </x-filament::button>
                @if ($imprime ?? false)
                    <x-filament::button size="sm" color="primary" outlined icon="heroicon-o-printer" wire:click="mountAction('imprimirSalida', {{ $argumentos }})" title="Escoger cuáles facturas de esta salida se imprimen (una, varias o todas), viendo cómo van a salir">
                        Imprimir facturas
                    </x-filament::button>
                @endif
                @if ($cambia)
                    <x-filament::button size="sm" color="primary" outlined icon="heroicon-o-pencil-square" wire:click="mountAction('cambiarSalida', {{ $argumentos }})" title="Agregar las que salen después o quitar la que no salió">
                        Cambiar facturas
                    </x-filament::button>
                    <x-filament::button size="sm" icon="heroicon-o-banknotes" wire:click="mountAction('liquidarSalida', {{ $argumentos }})">
                        {{ $s['empezada'] ? 'Seguir liquidando' : 'Liquidar' }}
                    </x-filament::button>
                @endif
            </div>
        </div>
    @endforeach
</section>
