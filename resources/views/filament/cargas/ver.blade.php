{{--
    La liquidación en el panel (App\Filament\Resources\Cargas\Pages\ViewCarga):
    sin guardar, lo que debe traer, las facturas (con buscador y el botón
    Devolución de cada una) y las órdenes de cambio que van
    (filament/cargas/por-liquidar); liquidada, el cuadre
    (resources/views/reportes/partes/carga-liquidacion, la misma hoja de
    imprimir sin firmas).
    Datos: $d = App\Domain\Cargas\HojaDeCarga::datos(); $porTraer =
    App\Domain\Cargas\CuentaCarga::de() con todo entregado (null si ya se liquidó).
--}}
@php
    /** @var array<string, mixed> $d */
    $porTraer ??= null;
    $devolver = ! $d['liquidada'] && (\App\Filament\Support\Acceso::usuario()?->can('create', \App\Models\Devolucion::class) ?? false);
@endphp

<div>
    @include('filament.reportes.pantalla')

    @if ($d['liquidada'] || $porTraer === null)
        @include('reportes.partes.carga-liquidacion', ['d' => $d, 'pantalla' => true])
    @else
        @include('filament.cargas.por-liquidar', ['d' => $d, 'porTraer' => $porTraer, 'devolver' => $devolver])
    @endif
</div>
