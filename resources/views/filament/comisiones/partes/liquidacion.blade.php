{{--
    Cuerpo de Comisiones, compacto: el estado en una línea, los totales en
    una franja y una fila por vendedor con una columna por grupo (los que
    tienen productos o algo en el periodo). El detalle de cada vendedor
    (facturas, devoluciones y firmas) sale en su PDF.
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
            <section class="rp-tabla cm-tabla">
                <header class="cm-tabla-cabeza">
                    <strong>Por vendedor <small>· {{ $vendedores->count() === 1 ? '1 vendedor' : $vendedores->count().' vendedores' }} · solo los grupos con productos</small></strong>
                    <span class="cm-leyenda"><span class="cm-barra" aria-hidden="true"><i style="width: 30%"></i><b style="inset-inline-start: 66%"></b></span>avance a la meta del mes · cada marca es un escalón</span>
                </header>
                <div class="cm-scroll">
                    <table>
                        <thead>
                            <tr>
                                <th>Vendedor</th>
                                <th class="n">Facturado</th>
                                @if ($conAnulado)
                                    <th class="n">Anuladas</th>
                                @endif
                                <th class="n" title="Devoluciones con crédito">Devoluciones</th>
                                @foreach ($columnas as $col)
                                    <th class="cm-grupo">{{ $col['nombre'] }}<small>{{ $col['escala'] }}</small></th>
                                @endforeach
                                <th class="n">{{ $conMes ? 'A pagar' : 'Comisión' }}</th>
                                <th class="cm-acc"><span class="sr-only">Hoja en PDF</span></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($d['vendedores'] as $v)
                                @php
                                    /** @var \App\Domain\Comisiones\ResumenVendedor $v */
                                    $anulado = $suma($v, 'anulado');
                                    $devuelto = $suma($v, 'devuelto');
                                    $adelanto = $suma($v, 'pagadoAntes');
                                @endphp
                                <tr>
                                    <td class="nombre">
                                        <strong>{{ $v->etiqueta() }}</strong>
                                        <small>{{ $v->facturas === 1 ? '1 factura' : $v->facturas.' facturas' }}{{ $todas ? ' · '.($v->bodega ?? 'Sin bodega') : '' }}</small>
                                    </td>
                                    <td class="n">{{ lempiras($facturado($v)) }}</td>
                                    @if ($conAnulado)
                                        <td @class(['n', 'neg' => $anulado != 0.0])>{{ $menos($anulado) }}</td>
                                    @endif
                                    <td @class(['n', 'neg' => $devuelto != 0.0])>{{ $menos($devuelto) }}</td>
                                    @foreach ($columnas as $grupoId => $col)
                                        @php
                                            $fila = $v->fila($grupoId);
                                        @endphp
                                        <td class="cm-grupo">
                                            @if ($fila === null)
                                                <span class="cm-nada">—</span>
                                            @else
                                                @php
                                                    $meta = $fila->meta;
                                                    $avance = min(1.0, $fila->avance() ?? 0.0);
                                                    $siguiente = $fila->siguiente();
                                                @endphp
                                                <div class="cm-grupo-arriba">
                                                    <span @class(['cm-monto', 'cero' => $fila->baseMes() == 0.0])>{{ lempiras($fila->baseMes()) }}</span>
                                                    <span @class(['cm-pct', 'llego' => $fila->llegoALaMeta()]) title="{{ $fila->escala->texto() }}">{{ $porciento($fila->porcentaje) }}</span>
                                                </div>
                                                @if ($meta !== null)
                                                    <div @class(['cm-barra', 'llego' => $fila->llegoALaMeta()]) role="progressbar" aria-valuenow="{{ (int) round($avance * 100) }}" aria-valuemin="0" aria-valuemax="100" aria-label="Avance de {{ $v->nombre }} en {{ $fila->grupo }}">
                                                        <i style="width: {{ round($avance * 100, 1) }}%"></i>
                                                        @foreach ($fila->escala->escalones as $escalon)
                                                            @if ($escalon['desde'] > 0 && $escalon['desde'] < $meta)
                                                                <b style="inset-inline-start: {{ round($escalon['desde'] / $meta * 100, 1) }}%"></b>
                                                            @endif
                                                        @endforeach
                                                    </div>
                                                @endif
                                                @if ($fila->llegoALaMeta())
                                                    <small class="llego">Meta cumplida</small>
                                                @elseif ($siguiente !== null)
                                                    <small>Faltan {{ lempiras($fila->faltante() ?? 0) }} → {{ $porciento($siguiente['porcentaje']) }}{{ $fila->propia ? ' · meta propia' : ($fila->deBodega ? ' · de bodega' : '') }}</small>
                                                @else
                                                    <small>{{ $porciento($fila->porcentaje) }} sobre todo{{ $fila->propia ? ' · meta propia' : '' }}</small>
                                                @endif
                                            @endif
                                        </td>
                                    @endforeach
                                    <td class="n cm-paga">
                                        <strong @class(['neg' => $v->comision() < 0])>{{ lempiras($v->comision()) }}</strong>
                                        @if ($adelanto != 0.0)
                                            <small>del mes − <span class="cm-nw">{{ lempiras($adelanto) }}</span> {{ $porCerrar ? 'de adelanto' : 'adelantado' }}</small>
                                        @endif
                                    </td>
                                    <td class="cm-acc">{{ ($this->pdfVendedorAction)(['vendedor' => $v->id]) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <td>Total · {{ $vendedores->count() === 1 ? '1 vendedor' : $vendedores->count().' vendedores' }}</td>
                                <td class="n">{{ lempiras((float) $vendedores->sum(fn ($v) => $facturado($v))) }}</td>
                                @if ($conAnulado)
                                    <td class="n">{{ $menos((float) $vendedores->sum(fn ($v) => $suma($v, 'anulado'))) }}</td>
                                @endif
                                <td class="n">{{ $menos(round((float) $d['devuelto'], 2)) }}</td>
                                @foreach ($columnas as $grupoId => $col)
                                    <td>{{ lempiras((float) $vendedores->sum(fn ($v) => $v->fila($grupoId)?->baseMes() ?? 0.0)) }}</td>
                                @endforeach
                                <td class="n cm-paga"><strong>{{ lempiras($t['comision']) }}</strong></td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>

            <div class="rp-nota">Cada fila es un vendedor; el detalle de sus facturas, devoluciones y las firmas sale en su PDF. Los grupos sin productos no salen.</div>
        @endif
    @endif
</div>
