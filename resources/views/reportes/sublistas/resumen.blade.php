{{--
    Resumen de un manifiesto, para cuadrar: todas las facturas que se
    emitieron ese día en esa bodega, en el orden de su número, con lo
    exento, lo gravado, el ISV y el total; las anuladas salen tachadas (su
    número se usó) y no suman. Cada una dice lo que pasó con ella (a cuál
    sustituye, cuál la sustituye, cuántas copias). Al final, el cuadre.
    Hoja: resources/views/reportes/sublista.blade.php (ManifiestoController, hoja resumen).
    Datos: $d = App\Domain\Facturacion\ResumenDelDia::delManifiesto().
--}}
@php
    /** @var array<string, mixed> $d */
    /** @var list<\App\Models\Factura> $facturas */
    $facturas = $d['facturas'];
    // " (MAN-COP-00011, 17/11)" si la otra factura es de otro manifiesto.
    // La otra factura (la que sustituye o la sustituida) va en el mismo manifiesto (el de su pedido); si es de otro, se dice cuál.
    $deOtro = function (\App\Models\Factura $otra) use ($d): string {
        if (($otra->manifiesto->codigo ?? null) === $d['manifiesto']) {
            return '';
        }

        return ' ('.trim(($otra->manifiesto->codigo ?? '').', '.$otra->fecha_emision->format('d/m'), ', ').')';
    };
    $vendedor = fn (\App\Models\Factura $factura): string => (string) ($factura->pedido->vendedor->codigo ?: \Illuminate\Support\Str::limit($factura->pedido->vendedor->name, 14, '…'));
@endphp

<style>
    .sl tr.anulada td { color: var(--suave); }
    .sl tr.anulada td.monto { text-decoration: line-through; }
    .sl td.cliente { min-width: 1.9in; }
    .sl td.que { width: 1.5in; font-size: 9px; line-height: 1.4; color: #475569; }
    .sl td.que span.numero { white-space: nowrap; }
    .sl td.que small { display: block; color: var(--suave); }
    .sl td.factura b { display: block; font-family: var(--mono); font-size: 9.5px; font-weight: 700; color: var(--texto); white-space: nowrap; }
    .sl td.factura small { font-size: 9px; color: var(--suave); }
    .cuadre { display: grid; grid-template-columns: 1fr 2.9in; gap: 18px; align-items: start; break-inside: avoid; }
    .cuadre-notas { font-size: 10px; line-height: 1.5; color: var(--tenue); }
    .cuadre-notas p { margin: 0 0 4px; }
    .cuadre table { width: 100%; border-collapse: separate; border-spacing: 0; font-size: 11px; border: 1px solid var(--linea); border-radius: 7px; overflow: hidden; }
    .cuadre td { padding: 5px 10px; border-bottom: 1px solid var(--linea); }
    .cuadre td:last-child { text-align: right; font-weight: 700; white-space: nowrap; }
    .cuadre tr:last-child td { border-bottom: 0; font-size: 13px; font-weight: 800; color: #fff; background: var(--azul); }
    .cuadre tr:last-child td:last-child { color: #fff; }
    @media screen and (max-width: 860px) { .cuadre { grid-template-columns: 1fr; } }
</style>

<section class="seccion">
    <h2>
        Facturas
        <small>Todas las de este manifiesto, en el orden de su número{{ $d['numeros'] === null ? '' : ' ('.$d['numeros'].')' }}</small>
    </h2>

    @if ($facturas === [])
        <div class="vacio">Este manifiesto no tiene facturas.</div>
    @else
        <div class="sl-ancha">
            <table class="sl">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Factura</th>
                        <th>Cliente</th>
                        <th>Vend.</th>
                        <th class="n">Exento</th>
                        <th class="n">Gravado</th>
                        <th class="n">ISV</th>
                        <th class="n">Total</th>
                        <th>Notas</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($facturas as $i => $factura)
                        <tr @class(['fila', 'anulada' => $factura->estaAnulada()])>
                            <td class="num">{{ $i + 1 }}</td>
                            <td class="factura">
                                <b>{{ $factura->numero }}</b>
                                <small>{{ $factura->fecha_emision->format('h:i a') }}</small>
                            </td>
                            <td class="desc cliente">
                                {{ $factura->cliente_nombre }}
                                <small>Pedido {{ $factura->pedido->numero }}</small>
                            </td>
                            <td class="tenue" title="{{ $factura->pedido->vendedor->name }}">{{ $vendedor($factura) }}</td>
                            <td class="n monto">{{ number_format($factura->importe_exento, 2) }}</td>
                            <td class="n monto">{{ number_format($factura->importe_gravado, 2) }}</td>
                            <td class="n monto">{{ number_format($factura->isv, 2) }}</td>
                            <td class="dinero monto">{{ number_format($factura->total, 2) }}</td>
                            <td class="que">
                                @if ($factura->estaAnulada())
                                    <span class="sello anulada">ANULADA</span>{{ $factura->anulada_at ? ' el '.$factura->anulada_at->format('d/m') : '' }}
                                    @if ($factura->reemplazo)
                                        <small>La sustituye <span class="numero">{{ $factura->reemplazo->numero }}</span>{{ $deOtro($factura->reemplazo) }}</small>
                                    @endif
                                    @if ($factura->motivo_anulacion)
                                        <small>{{ $factura->motivo_anulacion }}</small>
                                    @endif
                                @elseif ($factura->reemplazaA)
                                    Sustituye a <span class="numero">{{ $factura->reemplazaA->numero }}</span>{{ $deOtro($factura->reemplazaA) }}
                                @endif
                                @if ($factura->impresiones > 1)
                                    <small>{{ $factura->impresiones - 1 === 1 ? '1 copia' : ($factura->impresiones - 1).' copias' }}</small>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="4">Total de {{ $d['vigentes'] === 1 ? 'la vigente' : 'las '.number_format($d['vigentes']).' vigentes' }}</td>
                        <td class="n">{{ number_format($d['exento'], 2) }}</td>
                        <td class="n">{{ number_format($d['gravado'], 2) }}</td>
                        <td class="n">{{ number_format($d['isv'], 2) }}</td>
                        <td class="n">{{ number_format($d['total'], 2) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif
</section>

@if ($facturas !== [])
    <section class="seccion cuadre">
        <div class="cuadre-notas">
            <h2>Cuadre</h2>
            <p>{{ number_format(count($facturas)) }} números usados: {{ number_format($d['vigentes']) }} {{ $d['vigentes'] === 1 ? 'vigente' : 'vigentes' }} y {{ number_format($d['anuladas']) }} {{ $d['anuladas'] === 1 ? 'anulada' : 'anuladas' }}.{{ $d['sustituciones'] > 0 ? ' '.($d['sustituciones'] === 1 ? '1 sustituye' : $d['sustituciones'].' sustituyen').' a una anulada.' : '' }}</p>
            <p>Las anuladas salen en la lista porque su número se usó ese día, pero no suman. La que sustituye a una anulada va en el manifiesto del día en que se imprimió.</p>
        </div>
        <table>
            <tr><td>Importe exento</td><td>L {{ number_format($d['exento'], 2) }}</td></tr>
            <tr><td>Importe gravado 15 %</td><td>L {{ number_format($d['gravado'], 2) }}</td></tr>
            <tr><td>ISV 15 %</td><td>L {{ number_format($d['isv'], 2) }}</td></tr>
            <tr><td>Total facturado</td><td>L {{ number_format($d['total'], 2) }}</td></tr>
        </table>
    </section>
@endif
