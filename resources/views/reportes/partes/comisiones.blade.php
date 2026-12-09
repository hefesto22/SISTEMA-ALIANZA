{{--
    Hojas de comisiones para pagarle a cada vendedor (una página por
    vendedor): lo que gana en cada grupo, las facturas que entran, lo que se
    le descuenta y las firmas. Abierto, así va hasta hoy; cerrado, lo pagado.
    $d = ['periodo' => PeriodoComision, 'cierre' => ?ComisionPeriodo, 'hojas' => list<HojaDeComision>]
    (App\Http\Controllers\ImprimirReporteController::comisiones).
--}}
@php
    /** @var \App\Domain\Comisiones\PeriodoComision $periodo */
    $periodo = $d['periodo'];
    /** @var \App\Models\ComisionPeriodo|null $cierre */
    $cierre = $d['cierre'];
    $porciento = fn (float $p): string => \App\Domain\Comisiones\Escala::porciento($p);
    $menos = fn (float $monto): string => $monto != 0.0 ? '− '.lempiras($monto) : '—';
    $monto = fn (float $monto): string => $monto != 0.0 ? lempiras($monto) : '—';
    $cuantas = fn (int $n, string $una, string $varias): string => $n === 1 ? '1 '.$una : $n.' '.$varias;
@endphp

<style>
    .ch-hoja .ch-vendedor { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-end; gap: 0.35rem 1.5rem; }
    .ch-vendedor strong { display: block; font-size: 1.15rem; font-weight: 700; }
    .ch-vendedor small { display: block; font-size: 0.8rem; color: var(--rp-tenue); }
    .ch-pago { font-size: 0.8rem; line-height: 1.45; text-align: right; color: var(--rp-tenue); }
    .ch-pago b { color: var(--rp-texto); }
    .ch-hoja + .ch-hoja { margin-top: 2rem; padding-top: 1.5rem; border-top: 2px dashed var(--rp-borde); }
    .ch-tag { display: inline-block; margin-inline-start: 0.35rem; padding: 0 0.3rem; font-size: 0.64rem; font-weight: 600; letter-spacing: 0.03em; text-transform: uppercase; color: var(--rp-tenue); border: 1px solid var(--rp-borde); border-radius: 0.25rem; vertical-align: middle; }
    .ch-hoja td small { display: block; font-size: 0.72rem; font-weight: 400; color: var(--rp-tenue); }
    .ch-avance { display: grid; gap: 0.2rem; min-width: 10rem; }
    .ch-barra { position: relative; height: 0.4rem; border-radius: 999px; background: var(--rp-borde); -webkit-print-color-adjust: exact; print-color-adjust: exact; }
    .ch-barra > i { position: absolute; inset-block: 0; inset-inline-start: 0; border-radius: 999px; background: var(--rp-acento); }
    .ch-barra > b { position: absolute; top: -0.15rem; bottom: -0.15rem; width: 1.5px; background: var(--rp-tenue); }
    .ch-firmas { display: grid; grid-template-columns: 1fr 1fr; gap: 3rem; margin-top: 2.25rem; }
    .ch-firmas div { padding-top: 0.3rem; border-top: 1px solid var(--rp-texto); font-size: 0.78rem; color: var(--rp-tenue); }
    .ch-firmas b { display: block; font-size: 0.85rem; color: var(--rp-texto); }

    @media print {
        .ch-hoja + .ch-hoja { break-before: page; margin-top: 0; padding-top: 0; border-top: 0; }
        .ch-vendedor, .ch-firmas, .rp-kpis { break-inside: avoid; }
        .ch-firmas { margin-top: 28px; }
    }
</style>

<div>
    @forelse ($d['hojas'] as $hoja)
        @php
            /** @var \App\Domain\Comisiones\HojaDeComision $hoja */
            $v = $hoja->vendedor;
            $filas = collect($v->filas);
            $conMes = $filas->contains(fn ($f) => $f->sumaElMes());
            $tablas = [
                ['titulo' => 'Facturas que entran', 'nota' => 'venta neta sin ISV, ya con descuentos', 'columna' => 'Factura', 'renglones' => $hoja->facturas, 'resta' => false],
                ['titulo' => 'Devoluciones con crédito que se descuentan', 'nota' => 'se le devolvió el dinero al cliente; sin ISV', 'columna' => 'Devolución', 'renglones' => $hoja->devoluciones, 'resta' => true],
                ['titulo' => 'Facturas ya pagadas que se anularon', 'nota' => 'se descuentan; al corregir el pedido sale otra factura, que entra en su fecha', 'columna' => 'Factura', 'renglones' => $hoja->anuladas, 'resta' => true],
            ];
        @endphp

        <section class="rp ch-hoja">
            <header class="ch-vendedor">
                <div>
                    <strong>{{ $v->etiqueta() }}</strong>
                    <small>{{ $v->bodega ?? 'Sin bodega' }} · {{ $periodo->texto() }}</small>
                </div>
                <div class="ch-pago">
                    @if ($cierre !== null)
                        <b>Cerrado el {{ $cierre->cerrado_at->format('d/m/Y') }}</b><br>
                    @elseif ($periodo->enCurso())
                        <b>En curso: así va hasta hoy</b><br>
                    @else
                        <b>Por cerrar</b><br>
                    @endif
                    Se paga {{ $periodo->cuandoSePaga() }}
                </div>
            </header>

            @if ($cierre === null)
                <div class="rp-aviso">Todavía no se cierra: puede cambiar con lo que se facture, se anule o se devuelva antes del cierre. Al cerrarlo queda lo que se paga.</div>
            @endif

            <section class="rp-kpis">
                <div class="rp-kpi">
                    <span>Venta facturada</span>
                    <strong>{{ lempiras($hoja->venta()) }}</strong>
                    <small>sin ISV · {{ $cuantas(count($hoja->facturas), 'factura', 'facturas') }}</small>
                </div>
                <div class="rp-kpi">
                    <span>Devoluciones</span>
                    <strong @class(['neg' => $hoja->devuelto() != 0.0])>{{ $menos($hoja->devuelto()) }}</strong>
                    <small>{{ $hoja->devoluciones === [] ? 'ninguna con crédito' : $cuantas(count($hoja->devoluciones), 'con crédito', 'con crédito') }}</small>
                </div>
                <div class="rp-kpi">
                    <span>Anuladas</span>
                    <strong @class(['neg' => $hoja->anulado() != 0.0])>{{ $menos($hoja->anulado()) }}</strong>
                    <small>{{ $hoja->anuladas === [] ? 'ninguna' : $cuantas(count($hoja->anuladas), 'ya pagada', 'ya pagadas') }}</small>
                </div>
                <div class="rp-kpi">
                    <span>Cuenta para la comisión</span>
                    <strong>{{ lempiras($v->ventaEnGrupos()) }}</strong>
                    <small>en grupos con comisión</small>
                </div>
                <div class="rp-kpi principal">
                    <span>{{ $cierre !== null ? 'Pagado' : 'A pagar' }}</span>
                    <strong>{{ lempiras($v->comision()) }}</strong>
                    <small>{{ $conMes ? 'lo del mes menos el adelanto' : 'comisión del '.($periodo->frecuencia === \App\Enums\FrecuenciaComision::Mensual ? 'mes' : 'periodo') }}</small>
                </div>
            </section>

            <section class="rp-seccion">
                <h2>Por grupo <small>el % del escalón alcanzado en el mes va sobre toda la venta del grupo</small></h2>
                @if ($v->filas === [])
                    <div class="rp-vacio">Sin grupos con comisión.</div>
                @else
                    <div class="rp-tabla">
                        <table>
                            <thead>
                                <tr>
                                    <th>Grupo</th>
                                    <th class="n">Venta</th>
                                    <th class="n">Anuladas</th>
                                    <th class="n">Devoluciones</th>
                                    <th class="n">{{ $conMes ? 'En el mes' : 'Cuenta' }}</th>
                                    <th>Avance a la meta del mes</th>
                                    <th class="n">%</th>
                                    <th class="n">Comisión</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($v->filas as $fila)
                                    @php
                                        /** @var \App\Domain\Comisiones\FilaComision $fila */
                                        $meta = $fila->meta;
                                        $avance = min(1.0, $fila->avance() ?? 0.0);
                                        $siguiente = $fila->siguiente();
                                    @endphp
                                    <tr>
                                        <td class="nombre">
                                            <b>{{ $fila->grupo }}</b>@if ($fila->propia)<span class="ch-tag">meta propia</span>@elseif ($fila->deBodega)<span class="ch-tag">escala de bodega</span>@endif
                                            <small>{{ $cuantas($fila->facturas, 'factura', 'facturas') }} · {{ $fila->escala->texto() }}</small>
                                        </td>
                                        <td class="n">{{ lempiras($fila->venta) }}</td>
                                        <td @class(['n', 'neg' => $fila->anulado != 0.0])>{{ $menos($fila->anulado) }}</td>
                                        <td @class(['n', 'neg' => $fila->devuelto != 0.0])>{{ $menos($fila->devuelto) }}</td>
                                        <td class="n">
                                            <b>{{ lempiras($fila->baseMes()) }}</b>
                                            @if ($fila->baseAntes != 0.0)
                                                <small>{{ lempiras($fila->baseAntes) }} de la quincena anterior</small>
                                            @endif
                                        </td>
                                        <td>
                                            <div class="ch-avance">
                                                @if ($meta !== null)
                                                    <div class="ch-barra">
                                                        <i style="width: {{ round($avance * 100, 1) }}%"></i>
                                                        @foreach ($fila->escala->escalones as $escalon)
                                                            @if ($escalon['desde'] > 0 && $escalon['desde'] < $meta)
                                                                <b style="inset-inline-start: {{ round($escalon['desde'] / $meta * 100, 1) }}%"></b>
                                                            @endif
                                                        @endforeach
                                                    </div>
                                                @endif
                                                @if ($fila->llegoALaMeta())
                                                    <small>Meta cumplida ({{ lempiras($meta, 0) }})</small>
                                                @elseif ($siguiente !== null)
                                                    <small>Le faltan {{ lempiras($fila->faltante() ?? 0) }} para el {{ $porciento($siguiente['porcentaje']) }} (desde {{ lempiras($siguiente['desde'], 0) }})</small>
                                                @else
                                                    <small>{{ $porciento($fila->porcentaje) }} sobre todo lo vendido</small>
                                                @endif
                                            </div>
                                        </td>
                                        <td class="n">{{ $porciento($fila->porcentaje) }}</td>
                                        <td class="n">
                                            <b @class(['neg' => $fila->comision < 0])>{{ lempiras($fila->comision) }}</b>
                                            @if ($fila->pagadoAntes != 0.0)
                                                <small>{{ lempiras($fila->comisionMes()) }} del mes − {{ lempiras($fila->pagadoAntes) }} adelantado</small>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                            <tfoot>
                                <tr>
                                    <td>Total</td>
                                    <td class="n">{{ lempiras($filas->sum(fn ($f) => $f->venta)) }}</td>
                                    <td class="n">{{ $menos((float) $filas->sum(fn ($f) => $f->anulado)) }}</td>
                                    <td class="n">{{ $menos((float) $filas->sum(fn ($f) => $f->devuelto)) }}</td>
                                    <td class="n">{{ lempiras($filas->sum(fn ($f) => $f->baseMes())) }}</td>
                                    <td></td>
                                    <td></td>
                                    <td class="n">{{ lempiras($v->comision()) }}</td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                @endif
            </section>

            @foreach ($tablas as $tabla)
                @continue ($tabla['renglones'] === [] && $tabla['resta'])
                <section class="rp-seccion">
                    <h2>{{ $tabla['titulo'] }} <small>{{ count($tabla['renglones']) }} · {{ $tabla['nota'] }}</small></h2>
                    @if ($tabla['renglones'] === [])
                        <div class="rp-vacio">Sin facturas en este periodo.</div>
                    @else
                        <div class="rp-tabla">
                            <table>
                                <thead>
                                    <tr>
                                        <th>Fecha</th>
                                        <th>{{ $tabla['columna'] }}</th>
                                        <th>Cliente</th>
                                        @foreach ($hoja->columnas as $nombre)
                                            <th class="n">{{ $nombre }}</th>
                                        @endforeach
                                        @if ($hoja->conOtros)
                                            <th class="n" title="Productos de categorías sin grupo: no pagan comisión">Sin comisión</th>
                                        @endif
                                        <th class="n">Total sin ISV</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($tabla['renglones'] as $r)
                                        @php /** @var \App\Domain\Comisiones\RenglonDeComision $r */ @endphp
                                        <tr>
                                            <td class="dia">{{ $r->fecha->format('d/m/Y') }}</td>
                                            <td class="dia">
                                                {{ $r->numero }}@if ($r->rezagada)<span class="ch-tag" title="Con fecha de un periodo ya cerrado: se emitió después de cerrarlo">rezagada</span>@endif
                                                @if ($r->factura !== null)
                                                    <small>Factura {{ $r->factura }}</small>
                                                @endif
                                            </td>
                                            <td>{{ $r->cliente }}</td>
                                            @foreach ($hoja->columnas as $id => $nombre)
                                                <td class="n">{{ $monto($r->grupos[$id] ?? 0.0) }}</td>
                                            @endforeach
                                            @if ($hoja->conOtros)
                                                <td class="n">{{ $monto($r->otros) }}</td>
                                            @endif
                                            <td @class(['n', 'neg' => $tabla['resta']])>{{ $tabla['resta'] ? $menos($r->total) : lempiras($r->total) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                                <tfoot>
                                    @php $lista = collect($tabla['renglones']); @endphp
                                    <tr>
                                        <td colspan="3">Total</td>
                                        @foreach ($hoja->columnas as $id => $nombre)
                                            <td class="n">{{ $monto((float) $lista->sum(fn ($r) => $r->grupos[$id] ?? 0.0)) }}</td>
                                        @endforeach
                                        @if ($hoja->conOtros)
                                            <td class="n">{{ $monto((float) $lista->sum(fn ($r) => $r->otros)) }}</td>
                                        @endif
                                        <td @class(['n', 'neg' => $tabla['resta']])>{{ $tabla['resta'] ? $menos((float) $lista->sum(fn ($r) => $r->total)) : lempiras($lista->sum(fn ($r) => $r->total)) }}</td>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    @endif
                </section>
            @endforeach

            <div class="rp-nota">
                Cuenta la venta FACTURADA sin ISV y ya con descuentos (las ventas en bodega no cuentan). Los productos sin grupo no pagan comisión.
                Se descuentan las devoluciones con crédito y las facturas ya pagadas que se anularon registradas antes del cierre; lo de después del cierre entra en el siguiente.
            </div>

            <div class="ch-firmas">
                <div><b>Recibí conforme</b>{{ $v->nombre }} · firma y fecha</div>
                <div><b>Entregó</b>Administración · nombre y firma</div>
            </div>
        </section>
    @empty
        <div class="rp">
            <div class="rp-vacio">No hay vendedores con ventas en este periodo.</div>
        </div>
    @endforelse
</div>
