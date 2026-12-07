{{--
    Abajo del formulario de devolución
    (App\Filament\Resources\Pedidos\Actions\DevolucionAction; diseño aprobado
    del 2026-12-07): lo que se le devuelve en efectivo, cuántos productos y
    unidades, qué sale al registrar, de cuántos productos regresa a stock y
    de cuántos es pérdida, y cuántos no tienen motivo todavía. Los estilos están en
    filament/devoluciones/formulario.blade.php.
--}}
@php
    $anotado = \App\Filament\Resources\Pedidos\Actions\DevolucionAction::anotado($get('lineas'));
    $conNota = \App\Models\Configuracion::actual()->notas_credito;
    // "2 productos · 26 unidades · sale la nota de crédito al registrar".
    $detalle = implode(' · ', [
        $anotado['productos'] === 1 ? '1 producto' : $anotado['productos'].' productos',
        $anotado['unidades'] === 1 ? '1 unidad' : number_format($anotado['unidades']).' unidades',
        $conNota ? 'sale la nota de crédito al registrar' : 'crédito interno: sale la constancia al registrar',
    ]);
@endphp

<div class="dev-resumen">
    @if ($anotado['productos'] === 0)
        <div class="dev-resumen-titulo">Nada anotado todavía</div>
        <div class="dev-resumen-sub">Anote cuánto regresó o no recibió de cada producto.</div>
    @else
        <div class="dev-resumen-fila">
            <div>
                <div class="dev-resumen-titulo">Se le devuelve {{ lempiras($anotado['valor']) }} en efectivo</div>
                <div class="dev-resumen-sub">{{ $detalle }}</div>
            </div>
            <div class="dev-chips">
                @if ($anotado['a_stock'] > 0)
                    <span class="dev-chip dev-chip-si">{{ $anotado['a_stock'] === 1 ? '1 regresa a stock' : $anotado['a_stock'].' regresan a stock' }}</span>
                @endif
                @if ($anotado['perdida'] > 0)
                    <span class="dev-chip dev-chip-no">{{ $anotado['perdida'] === 1 ? '1 es pérdida' : $anotado['perdida'].' son pérdida' }}</span>
                @endif
                @if ($anotado['sin_motivo'] > 0)
                    <span class="dev-chip dev-chip-falta">{{ $anotado['sin_motivo'].' sin motivo' }}</span>
                @endif
            </div>
        </div>
    @endif
</div>
