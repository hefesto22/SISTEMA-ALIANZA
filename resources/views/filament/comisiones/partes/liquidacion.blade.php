{{--
    Cuerpo de Comisiones, compacto: el estado en una línea, los totales en
    una franja y una fila por vendedor. Los grupos (los que tienen productos
    o algo en el periodo) van como columnas si son hasta 3
    (partes/vendedores-columnas); con más, el vendedor se abre para verlos
    (partes/vendedores-abrir). El detalle de cada vendedor (facturas,
    devoluciones y firmas) sale en su PDF.
    $d = App\Filament\Pages\Comisiones::datos().
--}}
@php
    /** @var \App\Domain\Comisiones\PeriodoComision $periodo */
    $periodo = $d['periodo'];
    /** @var \App\Models\ComisionPeriodo|null $cierre */
    $cierre = $d['cierre'];
    $t = $d['totales'];
    $porciento = fn (float $p): string => \App\Domain\Comisiones\Escala::porciento($p);
    $menos = fn (float $monto): string => $monto != 0.0 ? '− '.lempiras($monto) : '—';
    /** @var array{periodo: \App\Domain\Comisiones\PeriodoComision, estado: string}|null $anterior */
    $anterior = $d['anterior'];
    // La primera quincena todavía no se cierra: su adelanto se paga al cerrarla.
    $porCerrar = $anterior !== null && $anterior['estado'] === \App\Domain\Comisiones\ComisionesDelPeriodo::ANTERIOR_POR_CERRAR;
    /** @var array<int, array{nombre: string, escala: string}> $columnas */
    $columnas = $d['columnas'];
    $vendedores = collect($d['vendedores']);
    $suma = fn ($v, string $campo): float => round((float) collect($v->filas)->sum(fn ($f) => $f->{$campo}), 2);
    $conAnulado = $vendedores->contains(fn ($v) => $suma($v, 'anulado') != 0.0);
    $conMes = $vendedores->contains(fn ($v) => collect($v->filas)->contains(fn ($f) => $f->sumaElMes()));
    $todas = str_starts_with($d['alcance'], 'Todas las bodegas');
    $facturado = fn ($v): float => round($v->ventaTotal + $suma($v, 'anulado') + $suma($v, 'devuelto'), 2);
@endphp

<div class="rp cm-compacto" wire:loading.delay.class="rp-cargando">
    <div class="cm-linea">
        @if ($cierre !== null)
            <span class="cm-chip cerrado"><i></i>Cerrado y pagado</span>
            <span>el {{ $cierre->cerrado_at->format('d/m/Y h:i A') }}{{ $cierre->cerradoPor ? ' por '.$cierre->cerradoPor->name : '' }} · esto es lo que se pagó, ya no cambia</span>
            @if (filled($cierre->nota))
                <span>· Nota: {{ $cierre->nota }}</span>
            @endif
        @elseif ($periodo->enCurso())
            <span class="cm-chip abierto"><i></i>En curso · día {{ $periodo->diasCorridos() }} de {{ $periodo->dias() }}</span>
            <span>Se cierra desde el {{ $periodo->cierraDesde()->format('d/m/Y') }} · se paga {{ $periodo->cuandoSePaga() }}</span>
        @elseif ($periodo->sePuedeCerrar())
            <span class="cm-chip pendiente"><i></i>Por cerrar</span>
            <span>Terminó el {{ $periodo->hasta->format('d/m/Y') }} · se paga {{ $periodo->cuandoSePaga() }}. Al cerrarlo queda lo que se paga y ya no cambia.</span>
        @else
            <span class="cm-chip"><i></i>Por venir</span>
            <span>Empieza el {{ $periodo->desde->format('d/m/Y') }}</span>
        @endif
    </div>

    @if ($anterior !== null && $d['hayGrupos'])
        @switch($anterior['estado'])
            @case(\App\Domain\Comisiones\ComisionesDelPeriodo::ANTERIOR_CERRADA)
                <div class="rp-nota">La meta es del mes: se suma la quincena del {{ $anterior['periodo']->texto() }}, ya pagada. Aquí se paga lo que gana en el mes menos lo que se le adelantó.</div>
                @break
            @case(\App\Domain\Comisiones\ComisionesDelPeriodo::ANTERIOR_POR_CERRAR)
                <div class="rp-aviso">La meta es del mes: se suma la quincena del {{ $anterior['periodo']->texto() }} así como va, porque todavía no se cierra. Ciérrela primero; después se cierra esta.</div>
                @break
            @default
                <div class="rp-aviso">La quincena del {{ $anterior['periodo']->texto() }} no se cerró y es de antes del primer cierre: no cuenta para la meta del mes. Si se debe pagar, ciérrela antes que esta.</div>
        @endswitch
    @endif

    @if (! $d['hayGrupos'] && $cierre === null)
        <div class="rp-vacio">
            Todavía no hay grupos de comisión.
            @if ($d['urlGrupos'] !== null)
                <a href="{{ $d['urlGrupos'] }}" class="cm-enlace">Cree el primero</a>
                (ej. Limpieza): escoja sus categorías y ponga desde cuánto vende y qué % gana.
            @endif
        </div>
    @else
        <section class="cm-franja">
            <div class="principal">
                <span>Comisiones {{ $cierre !== null ? 'pagadas' : 'a la fecha' }}</span>
                <strong>{{ lempiras($t['comision']) }}</strong>
                <small>{{ $t['vendedores'] === 1 ? '1 vendedor' : $t['vendedores'].' vendedores' }} con venta</small>
            </div>
            <div>
                <span>Venta neta</span>
                <strong>{{ lempiras($t['venta']) }}</strong>
                <small>sin ISV, ya con descuentos</small>
            </div>
            <div>
                <span>Cuenta para comisión</span>
                <strong>{{ lempiras($t['base']) }}</strong>
                <small>{{ $t['venta'] > 0 ? $porciento(round($t['base'] / $t['venta'] * 100, 1)).' en grupos con comisión' : 'en grupos con comisión' }}</small>
            </div>
            <div>
                <span>Devoluciones</span>
                <strong @class(['neg' => $d['devuelto'] != 0.0])>{{ $menos($d['devuelto']) }}</strong>
                <small>
                    @if ($cierre !== null)
                        con crédito, descontadas al cerrar
                    @elseif ($d['devoluciones'] === 0)
                        ninguna con crédito
                    @else
                        {{ $d['devoluciones'] === 1 ? '1 con crédito, ya descontada' : $d['devoluciones'].' con crédito, ya descontadas' }}
                    @endif
                </small>
            </div>
            @if ($d['adelantos'] != 0.0)
                <div>
                    <span>{{ $porCerrar ? 'Adelanto 1.ª quincena' : 'Ya adelantado' }}</span>
                    <strong>{{ lempiras($d['adelantos']) }}</strong>
                    <small>{{ $porCerrar ? 'se paga al cerrar esa quincena' : 'en la primera quincena' }}</small>
                </div>
            @endif
            <div>
                <span>Facturas</span>
                <strong>{{ number_format($t['facturas']) }}</strong>
                <small>vigentes del periodo</small>
            </div>
        </section>

        @if ($d['rezagadas'] > 0 || $d['anuladas'] > 0)
            <div class="rp-aviso">
                @if ($d['rezagadas'] > 0)
                    {{ $d['rezagadas'] === 1 ? 'Entra 1 factura' : 'Entran '.$d['rezagadas'].' facturas' }} con fecha de un periodo ya cerrado (se emitieron después del cierre).
                @endif
                @if ($d['anuladas'] > 0)
                    Se {{ $d['anuladas'] === 1 ? 'descuenta 1 factura que ya se había pagado y se anuló' : 'descuentan '.$d['anuladas'].' facturas que ya se habían pagado y se anularon' }} (al corregir el pedido sale otra, que cuenta en su fecha).
                @endif
            </div>
        @endif

        @if ($vendedores->isEmpty())
            <div class="rp-vacio">No hay vendedores {{ $todas ? '' : 'en '.$d['alcance'] }} con ventas en este periodo.</div>
        @else
            @if (count($columnas) > 3)
                @include('filament.comisiones.partes.vendedores-abrir')
            @else
                @include('filament.comisiones.partes.vendedores-columnas')
            @endif

            <div class="rp-nota">Cada fila es un vendedor{{ count($columnas) > 3 ? ' (ábralo para ver cada grupo)' : '' }}; el detalle de sus facturas, devoluciones y las firmas sale en su PDF. Los grupos sin productos no salen.</div>
        @endif
    @endif
</div>
