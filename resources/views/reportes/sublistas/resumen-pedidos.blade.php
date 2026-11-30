{{--
    Resumen de un manifiesto que todavía no tiene factura (Pendiente o
    Validado de Pedidos): sus pedidos de ese estado, del más viejo al más
    nuevo, con lo exento, lo gravado, el ISV y el total que va a llevar cada
    factura, la ruta que va a llevar y sus notas (a crédito, venta en bodega,
    fuera de ruta). Al final, lo que se va a facturar.
    Hoja: resources/views/reportes/sublista.blade.php (ManifiestoController, hoja resumen con ?de=).
    Datos: $d = App\Domain\Facturacion\ResumenDelDia::dePedidos().
--}}
@php
    /** @var array<string, mixed> $d */
    $pedidos = $d['pedidos'];
    $cuales = \App\Domain\Reportes\Sublista::estado($d['estado'], count($pedidos));
@endphp

<style>
    .sl td.cliente { min-width: 1.9in; }
    .sl td.que { width: 1.3in; font-size: 9px; line-height: 1.4; color: #475569; }
    .sl td.que span { display: block; }
    .sl td.pedido b { display: block; font-family: var(--mono); font-size: 9.5px; font-weight: 700; color: var(--texto); white-space: nowrap; }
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
        Pedidos
        <small>Los {{ \App\Domain\Reportes\Sublista::estado($d['estado']) }} de este manifiesto, del más viejo al más nuevo; todavía sin factura</small>
    </h2>

    @if ($pedidos === [])
        <div class="vacio">Este manifiesto no tiene pedidos {{ \App\Domain\Reportes\Sublista::estado($d['estado']) }}.</div>
    @else
        <div class="sl-ancha">
            <table class="sl">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Pedido</th>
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
                    @foreach ($pedidos as $i => $p)
                        <tr class="fila">
                            <td class="num">{{ $i + 1 }}</td>
                            <td class="pedido"><b>{{ $p['numero'] }}</b></td>
                            <td class="desc cliente">
                                {{ $p['cliente'] }}
                                <small>{{ $p['ruta'] === null ? 'Sin ruta' : 'Ruta '.$p['ruta'] }}</small>
                            </td>
                            <td class="tenue" title="{{ $p['vendedorNombre'] }}">{{ $p['vendedor'] }}</td>
                            <td class="n">{{ number_format($p['exento'], 2) }}</td>
                            <td class="n">{{ number_format($p['gravado'], 2) }}</td>
                            <td class="n">{{ number_format($p['isv'], 2) }}</td>
                            <td class="dinero">{{ number_format($p['total'], 2) }}</td>
                            <td class="que">
                                @foreach ($p['notas'] as $nota)
                                    <span>{{ $nota }}</span>
                                @endforeach
                            </td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="4">Total de {{ count($pedidos) === 1 ? 'el pedido' : 'los '.number_format(count($pedidos)).' pedidos' }}</td>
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

@if ($pedidos !== [])
    <section class="seccion cuadre">
        <div class="cuadre-notas">
            <h2>Lo que se va a facturar</h2>
            <p>{{ number_format(count($pedidos)) }} {{ count($pedidos) === 1 ? 'pedido' : 'pedidos' }} {{ $cuales }}{{ $d['credito'] > 0 ? ', '.number_format($d['credito']).' a crédito' : '' }}{{ $d['enBodega'] > 0 ? ', '.number_format($d['enBodega']).' de venta en bodega (el cliente se lo llevó)' : '' }}.</p>
            <p>Los números de factura salen al imprimir.{{ $d['estado'] === \App\Enums\EstadoPedido::Pendiente ? ' Si al validar falta producto, el pedido sale con menos y estos totales bajan.' : '' }}</p>
        </div>
        <table>
            <tr><td>Importe exento</td><td>L {{ number_format($d['exento'], 2) }}</td></tr>
            <tr><td>Importe gravado 15 %</td><td>L {{ number_format($d['gravado'], 2) }}</td></tr>
            <tr><td>ISV 15 %</td><td>L {{ number_format($d['isv'], 2) }}</td></tr>
            <tr><td>Total por facturar</td><td>L {{ number_format($d['total'], 2) }}</td></tr>
        </table>
    </section>
@endif
