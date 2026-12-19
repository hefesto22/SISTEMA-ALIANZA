{{--
    Marca del panel cuando no hay logo cargado en Configuración: las
    iniciales en un cuadrito del color del tema y el nombre.
--}}
@php
    $nombre = trim(strip_tags((string) filament()->getBrandName()));
    // Las mismas del ícono de la pestaña (MarcaDelPanel): "DH", "DA".
    $iniciales = \App\Support\MarcaDelPanel::iniciales($nombre);
@endphp

<span class="mn-marca">
    <span class="mn-marca-sello" aria-hidden="true">{{ $iniciales }}</span>
    <span class="mn-marca-nombre">{{ $nombre }}</span>
</span>
