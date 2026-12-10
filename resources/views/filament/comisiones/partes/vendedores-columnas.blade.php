{{--
    Comisiones con hasta 3 grupos: una fila por vendedor y una columna por
    grupo (lo que lleva, el %, la barra y lo que le falta). Con más grupos
    no caben: partes/vendedores-abrir. Lo incluye partes/liquidacion, con
    sus variables ($columnas, $vendedores, $suma, $menos, $porciento…).
--}}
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
