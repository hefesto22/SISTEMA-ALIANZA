{{--
    En la tabla de facturas de Ver liquidación, la columna «Pidió · salió»
    de un pedido: cuánto pidió y cuánto salió (o que no se entregó), y
    cuántos productos cambiaron y cuántas devoluciones tuvo.
    Datos: $p = App\Domain\Reportes\DetalleDePedidos (un pedido) o null.
--}}
@php
    /** @var array<string, mixed>|null $p */
    $p ??= null;
@endphp

@if ($p !== null)
    <div class="dp-resumen">
        @if ($p['estado'] === 'no_entregada')
            <b>No se entregó</b> · regresó a la bodega
        @else
            Pidió <b>{{ lempiras($p['pidio']) }}</b> · salió <b>{{ $p['salio'] === null ? '—' : lempiras($p['salio']) }}</b>
        @endif
        @if ($p['cambiados'] > 0 || $p['devoluciones'] !== [])
            <br>
            @if ($p['cambiados'] > 0)
                <span class="dp-chip cambio">{{ $p['cambiados'] === 1 ? '1 cambio' : $p['cambiados'].' cambios' }}</span>
            @endif
            @if ($p['devoluciones'] !== [])
                <span class="dp-chip dev">{{ count($p['devoluciones']) === 1 ? '1 devolución' : count($p['devoluciones']).' devoluciones' }}</span>
            @endif
        @endif
    </div>
@endif
