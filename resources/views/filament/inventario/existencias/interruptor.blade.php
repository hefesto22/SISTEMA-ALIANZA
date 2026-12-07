{{--
    Columna «Stock ∞» de Productos y existencias: el interruptor del stock
    infinito del producto en esta bodega (al tocarlo abre el modal
    stockInfinito). El de todas las bodegas o el de la bodega entera sale
    encendido y apagado de color: aquí no se cambia.
--}}
@php
    $sinLimite = $getLivewire()->sinLimiteAqui($getRecord());
    $encendido = $sinLimite !== null;
    $fijo = $encendido && $sinLimite['de'] !== 'aqui';
@endphp

<span @class(['ex-switch', 'ex-switch-on' => $encendido, 'ex-switch-fijo' => $fijo]) role="switch" aria-checked="{{ $encendido ? 'true' : 'false' }}">
    <span class="sr-only">Stock infinito {{ $encendido ? 'encendido' : 'apagado' }}</span>
</span>
