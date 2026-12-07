{{--
    La liquidación guardada, con el diseño de las sublistas: el cuadre (lo
    que debía traer y lo que trajo), la nota, qué pasó con cada factura y
    con cada orden de cambio que iba, los cheques, las transferencias y las
    devoluciones de la ruta. La verificación y las firmas las pone la hoja.
    Hoja: resources/views/reportes/sublista.blade.php (ImprimirCargaController, ?hoja=liquidacion).
    Datos: $d = App\Domain\Cargas\HojaDeCarga::datos() de una liquidación guardada.
--}}
@php
    /** @var array<string, mixed> $d */
    $c = $d['cuenta'];
    $creditos = array_values(array_filter($d['devoluciones'], fn (array $dev): bool => $dev['credito']));
    $pagos = ['Cheques' => $d['cheques'], 'Transferencias' => $d['transferencias']];
    $deManifiesto = ($d['manifiesto'] ?? null) !== null;
    $entregada = \App\Enums\EntregaFactura::Entregada;
@endphp

@include('reportes.sublistas.liquidacion-estilos')

@if ($c !== null)
    <div class="cuentas">
        <div class="cuenta">
            <h3>Lo que debía traer</h3>
            <table>
                <tr><td>Salió con</td><td>L {{ number_format($c['salio'], 2) }}</td></tr>
                <tr><td>Menos lo que no se entregó</td><td>{{ $c['no_entregado'] > 0 ? '− ' : '' }}L {{ number_format($c['no_entregado'], 2) }}</td></tr>
                @if ($c['credito'] > 0)
                    <tr><td>Menos lo entregado a crédito (no se cobra)</td><td>− L {{ number_format($c['credito'], 2) }}</td></tr>
                @endif
                <tr><td>Menos las devoluciones con crédito</td><td>{{ $c['devuelto'] > 0 ? '− ' : '' }}L {{ number_format($c['devuelto'], 2) }}</td></tr>
                <tr class="suma"><td>Debía traer</td><td>L {{ number_format($c['debe_traer'], 2) }}</td></tr>
            </table>
        </div>
        <div class="cuenta">
            <h3>Lo que trajo</h3>
            <table>
                <tr><td>Efectivo</td><td>L {{ number_format($c['efectivo'], 2) }}</td></tr>
                <tr><td>Cheques{{ count($d['cheques']) > 0 ? ' ('.count($d['cheques']).')' : '' }}</td><td>L {{ number_format($c['cheques'], 2) }}</td></tr>
                <tr><td>Transferencias{{ count($d['transferencias']) > 0 ? ' ('.count($d['transferencias']).')' : '' }}</td><td>L {{ number_format($c['transferencias'], 2) }}</td></tr>
                <tr class="suma"><td>Trajo</td><td>L {{ number_format($c['trajo'], 2) }}</td></tr>
                <tr @class(['bien' => $c['color'] === 'success', 'mal' => $c['color'] !== 'success'])><td>Diferencia</td><td>{{ $c['texto'] }}</td></tr>
            </table>
        </div>
    </div>
@endif

@if ($d['motivo'] !== null)
    <div class="nota-liq"><b>Por qué {{ ($c['diferencia'] ?? 0) < 0 ? 'faltó' : 'sobró' }}</b>{{ $d['motivo'] }}@if (filled($d['nota'])) · {{ $d['nota'] }}@endif</div>
@elseif (filled($d['nota']))
    <div class="nota-liq"><b>Nota</b>{{ $d['nota'] }}</div>
@endif

<section class="seccion">
    <h2>Cada factura <small>cómo terminó: entregada o no se entregó (se anuló y lo que llevaba regresó a la bodega)</small></h2>
    <div class="sl-ancha">
        <table class="sl">
            <thead>
                <tr>
                    <th class="num">#</th>
                    <th>Factura</th>
                    <th>Cliente</th>
                    <th>Ruta · vendió</th>
                    <th class="n">Total (L)</th>
                    <th>Cómo terminó</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($d['facturas'] as $i => $f)
                    <tr @class(['fila', 'anulada' => $f['estado'] !== $entregada])>
                        <td class="num">{{ $i + 1 }}</td>
                        <td class="cod fuerte">{{ $f['corto'] }}</td>
                        <td class="desc">{{ $f['cliente'] }}<small>{{ $f['municipio'] !== null ? $f['municipio'].' · ' : '' }}Pedido {{ $f['pedido'] }}{{ $f['credito'] ? ' · a crédito' : '' }}</small></td>
                        <td class="tenue">{{ $f['ruta'] !== null ? $f['ruta'].' · ' : '' }}{{ $f['vendio'] }}</td>
                        <td class="dinero">{{ number_format($f['total'], 2) }}</td>
                        <td class="termino">
                            @if ($f['estado'] === $entregada)
                                <span class="sello">ENTREGADA</span>
                            @else
                                <span class="sello anulada">{{ mb_strtoupper($f['nota'] ?? $f['estado']->getLabel()) }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</section>

@if ($d['cambios'] !== [])
    <section class="seccion">
        <h2>Órdenes de cambio que iban <small>{{ $deManifiesto ? 'las que no se entregaron pasaron al manifiesto siguiente' : 'las que no se entregaron regresaron a la bodega' }}</small></h2>
        <div class="sl-ancha">
            <table class="sl">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Orden · devolución</th>
                        <th>Cliente</th>
                        <th>Qué se le llevaba</th>
                        <th>Cómo terminó</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($d['cambios'] as $i => $cambio)
                        <tr @class(['fila', 'anulada' => $cambio['estado'] !== $entregada])>
                            <td class="num">{{ $i + 1 }}</td>
                            <td class="cod fuerte">{{ $cambio['devolucion'] }}</td>
                            <td class="desc">{{ $cambio['cliente'] }}<small>{{ collect([$cambio['municipio'], $cambio['ruta']])->filter()->implode(' · ') }}</small></td>
                            <td class="desc">{{ implode(', ', $cambio['lleva']) }}</td>
                            <td class="termino">
                                @if ($cambio['estado'] === $entregada)
                                    <span class="sello">ENTREGADO</span>
                                @else
                                    {{ $deManifiesto ? 'No se entregó: pasó al manifiesto siguiente' : 'No se entregó: regresó a la bodega' }}
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif

@foreach ($pagos as $titulo => $lista)
    @if ($lista !== [])
        @php
            // Desde el 2026-12-07 solo se anota cuánto fue cada uno; los de antes pueden traer factura, banco y número.
            $conDetalle = collect($lista)->contains(fn (array $pago): bool => filled($pago['factura'] ?? null) || filled($pago['banco'] ?? null) || filled($pago['referencia'] ?? null));
        @endphp
        <section class="seccion">
            <h2>{{ $titulo }} <small>{{ count($lista) }}{{ $conDetalle ? ' · con el banco y el '.($titulo === 'Cheques' ? 'número' : 'número de referencia') : '' }}</small></h2>
            <div class="sl-ancha">
                <table class="sl">
                    <thead>
                        <tr>
                            <th class="num">#</th>
                            @if ($conDetalle)
                                <th>Factura</th>
                                <th>Banco</th>
                                <th>{{ $titulo === 'Cheques' ? 'Número' : 'Referencia' }}</th>
                            @endif
                            <th class="n">Monto (L)</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($lista as $i => $pago)
                            <tr class="fila">
                                <td class="num">{{ $i + 1 }}</td>
                                @if ($conDetalle)
                                    <td class="cod">{{ $pago['factura'] ?? '—' }}</td>
                                    <td>{{ $pago['banco'] ?? '—' }}</td>
                                    <td class="cod">{{ $pago['referencia'] ?? '—' }}</td>
                                @endif
                                <td class="dinero">{{ number_format($pago['monto'], 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="{{ $conDetalle ? 4 : 1 }}">Total</td>
                            <td class="n">L {{ number_format(array_sum(array_column($lista, 'monto')), 2) }}</td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>
    @endif
@endforeach

@if ($d['devoluciones'] !== [])
    <section class="seccion">
        <h2>Devoluciones en la ruta <small>{{ $creditos === [] ? 'solo cambios: no descuentan' : 'las de crédito se descuentan de lo que debía traer' }}</small></h2>
        <div class="sl-ancha">
            <table class="sl">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Devolución</th>
                        <th>Factura</th>
                        <th>Cliente</th>
                        <th>Tipo</th>
                        <th class="n">Total (L)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($d['devoluciones'] as $i => $dev)
                        <tr class="fila">
                            <td class="num">{{ $i + 1 }}</td>
                            <td class="cod fuerte">{{ $dev['numero'] }}</td>
                            <td class="cod">{{ $dev['factura'] ?? '—' }}</td>
                            <td class="desc">{{ $dev['cliente'] }}</td>
                            <td>{{ $dev['tipo'] }}</td>
                            <td class="dinero">{{ number_format($dev['total'], 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>
@endif

<p class="nota">Liquidó {{ $d['liquido'] ?? '—' }} el {{ $d['liquidada_el'] ?? '—' }}. Las facturas que no se entregaron se anularon y lo que llevaban regresó a la bodega.</p>
