{{--
    Modal «Poner stock infinito» de Productos y existencias: qué pasa
    mientras esté encendido y lo que hay ahora (se queda igual).
--}}
<div class="ex-quepasa">
    <ul class="ex-quepasa-lista">
        <li class="ex-quepasa-si">@include('filament.inventario.existencias.infinito')<span>Se vende y se despacha <b>sin límite</b>, aunque no haya.</span></li>
        <li class="ex-quepasa-si">@include('filament.inventario.existencias.infinito')<span>Ventas, devoluciones y cambios <b>no le suben ni le bajan</b>.</span></li>
        <li class="ex-quepasa-mueve">{{ svg('heroicon-o-arrows-up-down') }}<span>Compras, entradas, bajas y conteos <b>sí lo mueven</b>.</span></li>
    </ul>
    <div class="ex-quepasa-hay"><span>Hay ahora</span><b>{{ $hay }} <span>· se queda igual</span></b></div>
</div>
