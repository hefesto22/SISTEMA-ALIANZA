{{--
    Columna «Hay» de Productos y existencias (App\Filament\Pages\Existencias):
    cada presentación en su cajita (la más grande primero) y debajo en
    unidades; en rojo lo negativo. Con stock infinito: «∞ Sin límite» (desde
    cuándo, si es solo de esta bodega) y debajo lo que hay de verdad.
--}}
@php
    /** @var \App\Models\Producto $producto */
    $producto = $getRecord();
    $pagina = $getLivewire();
    $cajitas = \App\Filament\Pages\Existencias::cajitas($producto);
    $unidades = \App\Filament\Pages\Existencias::unidades($producto);
    $sinLimite = $pagina->sinLimiteAqui($producto);
    $texto = collect($cajitas)->map(fn (array $c): string => number_format($c['cantidad']).' '.$c['sigla'])->implode(' · ');
@endphp

<div class="ex-hay">
    @if ($sinLimite !== null)
        <span class="ex-cajita ex-cajita-inf">@include('filament.inventario.existencias.infinito')Sin límite @if ($sinLimite['desde'] !== null)<small>desde {{ $sinLimite['desde']->format('d/m') }}</small>@elseif ($sinLimite['de'] === 'producto')<small>en todas</small>@endif</span>
        <span class="ex-hay-abajo">hay {{ $texto === '' ? '0' : $texto }}</span>
    @elseif ($cajitas === [])
        <span class="ex-nada">Sin existencia</span>
    @else
        <span class="ex-cajitas">@foreach ($cajitas as $c)<span @class(['ex-cajita', 'ex-cajita-neg' => $c['cantidad'] < 0])>{{ number_format($c['cantidad']) }} <small>{{ $c['sigla'] }}</small></span> @endforeach</span>
        <span @class(['ex-hay-abajo', 'ex-hay-neg' => $unidades < 0])>{{ number_format($unidades) }} {{ abs($unidades) === 1 ? 'unidad' : 'unidades' }}</span>
    @endif
</div>
