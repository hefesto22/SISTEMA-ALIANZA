{{--
    Columna «Stock ∞» de Productos y existencias: el interruptor del stock
    infinito del producto en esta bodega (al tocarlo abre el modal
    stockInfinito). El de todas las bodegas sale encendido y desteñido:
    aquí no se cambia. El de la bodega entera sí se quita aquí, producto por
    producto. Sin texto adentro (el tema de
    Filament no trae «sr-only»): lo dice el aria-label.
--}}
@php
    $sinLimite = $getLivewire()->sinLimiteAqui($getRecord());
    $encendido = $sinLimite !== null;
    $fijo = $encendido && $sinLimite['de'] === 'producto';
@endphp

<span @class(['ex-switch', 'ex-switch-on' => $encendido, 'ex-switch-fijo' => $fijo]) role="switch" aria-checked="{{ $encendido ? 'true' : 'false' }}" aria-label="Stock infinito {{ $encendido ? 'encendido' : 'apagado' }}"></span>
