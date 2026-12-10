{{--
    Comisiones con 4 grupos o más (no caben como columnas): una fila por
    vendedor con lo que cuenta, cuántos grupos con venta y lo más
    importante (meta cumplida, subió de escalón o en qué vende más). Al
    abrirlo, una fila por grupo con venta; los demás, en una línea.
    "Abrir todos" los abre de una vez. Lo incluye partes/liquidacion, con
    sus variables ($columnas, $vendedores, $suma, $menos, $porciento…).
--}}
@php
    // Subió de escalón: ya gana más que el % del primero.
    $subio = fn ($f): bool => $f->escala->escalones !== [] && $f->porcentaje > $f->escala->escalones[0]['porcentaje'];
    $conMovimiento = fn ($f): bool => $f->baseMes() != 0.0 || $f->venta != 0.0 || $f->anulado != 0.0 || $f->devuelto != 0.0;
    $grupos = array_keys($columnas);
    $cuenta = fn ($v): float => round((float) collect($grupos)->sum(fn ($id) => $v->fila($id)?->baseMes() ?? 0.0), 2);
    $nColumnas = $conAnulado ? 8 : 7;
@endphp

<section class="rp-tabla cm-tabla">
    <header class="cm-tabla-cabeza">
        <strong>Por vendedor <small>· {{ count($columnas) }} grupos con productos: abra un vendedor para ver cada grupo</small></strong>
        <button type="button" class="cm-boton" x-data="{ todos: false }" x-on:click="todos = ! todos; $dispatch('cm-abrir-todos', { abrir: todos })" x-text="todos ? 'Cerrar todos' : 'Abrir todos'">Abrir todos</button>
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
                    <th class="n">{{ $conMes ? 'Cuenta en el mes' : 'Cuenta' }}</th>
                    <th>Grupos</th>
                    <th class="n">{{ $conMes ? 'A pagar' : 'Comisión' }}</th>
                    <th class="cm-acc"><span class="sr-only">Hoja en PDF</span></th>
                </tr>
            </thead>
            @foreach ($d['vendedores'] as $v)
                @php
                    /** @var \App\Domain\Comisiones\ResumenVendedor $v */
                    $anulado = $suma($v, 'anulado');
                    $devuelto = $suma($v, 'devuelto');
                    $adelanto = $suma($v, 'pagadoAntes');
                    $filas = collect($grupos)->map(fn ($id) => $v->fila($id))->filter()->values();
                    $conVenta = $filas->filter($conMovimiento)->values();
                    $sinVenta = $filas->reject($conMovimiento)->values();
                    $enMeta = $conVenta->first(fn ($f) => $f->llegoALaMeta());
                    $arriba = $conVenta->filter($subio)->sortByDesc(fn ($f) => $f->porcentaje)->first();
                    $mayor = $conVenta->sortByDesc(fn ($f) => $f->baseMes())->first();
                @endphp
                <tbody wire:key="cm-vendedor-{{ $v->id }}" x-data="{ abierto: false }" x-on:cm-abrir-todos.window="abierto = $event.detail.abrir" x-bind:class="{ 'cm-abierto': abierto }">
                    <tr>
                        <td class="nombre">
                            <button type="button" class="cm-abrir" x-on:click="abierto = ! abierto" x-bind:class="{ 'abierto': abierto }" x-bind:aria-expanded="abierto.toString()" aria-expanded="false">
                                <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M7.21 14.77a.75.75 0 0 1 .02-1.06L11.168 10 7.23 6.29a.75.75 0 1 1 1.04-1.08l4.5 4.25a.75.75 0 0 1 0 1.08l-4.5 4.25a.75.75 0 0 1-1.06-.02Z" clip-rule="evenodd"/></svg>
                                <span>
                                    <strong>{{ $v->etiqueta() }}</strong>
                                    <small>{{ $v->facturas === 1 ? '1 factura' : $v->facturas.' facturas' }}{{ $todas ? ' · '.($v->bodega ?? 'Sin bodega') : '' }}</small>
                                </span>
                            </button>
                        </td>
                        <td class="n">{{ lempiras($facturado($v)) }}</td>
                        @if ($conAnulado)
                            <td @class(['n', 'neg' => $anulado != 0.0])>{{ $menos($anulado) }}</td>
                        @endif
                        <td @class(['n', 'neg' => $devuelto != 0.0])>{{ $menos($devuelto) }}</td>
                        <td class="n"><strong>{{ lempiras($cuenta($v)) }}</strong></td>
                        <td class="cm-resumen">
                            <strong>{{ $conVenta->count() }} de {{ count($columnas) }} con venta</strong>
                            @if ($enMeta !== null)
                                <small class="subio">{{ $enMeta->grupo }}: meta cumplida</small>
                            @elseif ($arriba !== null)
                                <small class="subio">{{ $arriba->grupo }} ya va en {{ $porciento($arriba->porcentaje) }}</small>
                            @elseif ($mayor !== null)
                                <small>Más: {{ $mayor->grupo }} {{ lempiras($mayor->baseMes(), 0) }}</small>
                            @else
                                <small>sin venta en el periodo</small>
                            @endif
                        </td>
                        <td class="n cm-paga">
                            <strong @class(['neg' => $v->comision() < 0])>{{ lempiras($v->comision()) }}</strong>
                            @if ($adelanto != 0.0)
                                <small>del mes − <span class="cm-nw">{{ lempiras($adelanto) }}</span> {{ $porCerrar ? 'de adelanto' : 'adelantado' }}</small>
                            @endif
                        </td>
                        <td class="cm-acc">{{ ($this->pdfVendedorAction)(['vendedor' => $v->id]) }}</td>
                    </tr>
                    <tr class="cm-detalle" x-show="abierto" x-cloak>
                        <td colspan="{{ $nColumnas }}">
                            @if ($conVenta->isEmpty())
                                <div class="rp-nota">Sin venta en el periodo en ningún grupo.</div>
                            @else
                                <table>
                                    <thead>
                                        <tr>
                                            <th>Grupo · escala</th>
                                            <th class="n">{{ $conMes ? 'En el mes' : 'Cuenta' }}</th>
                                            <th>Avance a la meta del mes</th>
                                            <th class="n">%</th>
                                            <th class="n">Comisión</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach ($conVenta as $fila)
                                            @php
                                                /** @var \App\Domain\Comisiones\FilaComision $fila */
                                                $meta = $fila->meta;
                                                $avance = min(1.0, $fila->avance() ?? 0.0);
                                                $siguiente = $fila->siguiente();
                                            @endphp
                                            <tr>
                                                <td class="nombre">
                                                    <strong>{{ $fila->grupo }}</strong>
                                                    <small>{{ $fila->escala->corto() }}{{ $fila->propia ? ' · meta propia' : ($fila->deBodega ? ' · de bodega' : '') }}</small>
                                                </td>
                                                <td class="n">
                                                    <strong>{{ lempiras($fila->baseMes()) }}</strong>
                                                    @if ($fila->anulado != 0.0 || $fila->devuelto != 0.0)
                                                        <small>ya sin {{ $fila->devuelto != 0.0 ? lempiras($fila->devuelto).' devuelto' : '' }}{{ $fila->anulado != 0.0 && $fila->devuelto != 0.0 ? ' ni ' : '' }}{{ $fila->anulado != 0.0 ? lempiras($fila->anulado).' anulado' : '' }}</small>
                                                    @elseif ($fila->baseAntes != 0.0)
                                                        <small><span class="cm-nw">{{ lempiras($fila->baseAntes) }}</span> de la quincena anterior</small>
                                                    @endif
                                                </td>
                                                <td>
                                                    <div class="cm-avance-linea">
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
                                                            <small>Faltan {{ lempiras($fila->faltante() ?? 0) }} → {{ $porciento($siguiente['porcentaje']) }}</small>
                                                        @else
                                                            <small>{{ $porciento($fila->porcentaje) }} sobre todo</small>
                                                        @endif
                                                    </div>
                                                </td>
                                                <td class="n"><span @class(['cm-pct', 'llego' => $fila->llegoALaMeta(), 'subio' => ! $fila->llegoALaMeta() && $subio($fila)]) title="{{ $fila->escala->texto() }}">{{ $porciento($fila->porcentaje) }}</span></td>
                                                <td class="n">
                                                    <strong @class(['neg' => $fila->comision < 0])>{{ lempiras($fila->comision) }}</strong>
                                                    @if ($fila->pagadoAntes != 0.0)
                                                        <small><span class="cm-nw">{{ lempiras($fila->comisionMes()) }}</span> del mes − <span class="cm-nw">{{ lempiras($fila->pagadoAntes) }}</span></small>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                    <tfoot>
                                        <tr>
                                            <td>{{ $conVenta->count() === 1 ? '1 grupo con venta' : $conVenta->count().' grupos con venta' }}</td>
                                            <td class="n">{{ lempiras((float) $conVenta->sum(fn ($f) => $f->baseMes())) }}</td>
                                            <td class="cm-sin-venta">{{ $sinVenta->isEmpty() ? '' : 'Sin venta en el periodo: '.$sinVenta->map(fn ($f) => $f->grupo)->implode(', ') }}</td>
                                            <td></td>
                                            <td class="n">{{ lempiras($v->comision()) }}</td>
                                        </tr>
                                    </tfoot>
                                </table>
                            @endif
                        </td>
                    </tr>
                </tbody>
            @endforeach
            <tfoot>
                <tr>
                    <td>Total · {{ $vendedores->count() === 1 ? '1 vendedor' : $vendedores->count().' vendedores' }}</td>
                    <td class="n">{{ lempiras((float) $vendedores->sum(fn ($v) => $facturado($v))) }}</td>
                    @if ($conAnulado)
                        <td class="n">{{ $menos((float) $vendedores->sum(fn ($v) => $suma($v, 'anulado'))) }}</td>
                    @endif
                    <td class="n">{{ $menos(round((float) $d['devuelto'], 2)) }}</td>
                    <td class="n">{{ lempiras((float) $vendedores->sum(fn ($v) => $cuenta($v))) }}</td>
                    <td>{{ count($columnas) }} grupos</td>
                    <td class="n cm-paga"><strong>{{ lempiras($t['comision']) }}</strong></td>
                    <td></td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>
