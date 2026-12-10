{{--
    Las facturas que no se entregaron (anuladas al liquidar), dentro del
    reporte de devoluciones y pérdidas: en "Todo" al final, o solas en Ver:
    No entregadas. En pantalla y en la hoja de imprimir.
    Datos: $n = App\Domain\Reportes\NoEntregadasDelPeriodo::datos();
    $sola: si es lo único que se ve; $donde: "Este mes … en BODEGA …".
--}}
@php
    /** @var array<string, mixed> $n */
    $nt = $n['totales'];
    $primero = $n['motivos'][0] ?? null;
    $masVendedor = $n['vendedores'][0] ?? null;
    $nPlural = fn (int $cuantas): string => $cuantas === 1 ? '1 factura' : number_format($cuantas).' facturas';
@endphp

<style>
    .rp .tenue { color: var(--rp-tenue); }
</style>

<section class="rp-seccion">
    <h2>No se entregaron <small>facturas anuladas al liquidar: el cliente no recibió ni la factura ni el producto, y lo que llevaban regresó a la bodega</small></h2>

    @if ($nt['facturas'] === 0)
        <div class="rp-vacio">Ninguna factura se quedó sin entregar en los manifiestos liquidados del {{ $donde }}.</div>
    @else
        <div class="rp-kpis">
            <div class="rp-kpi principal">
                <span>No se entregaron</span>
                <strong class="neg">{{ lempiras($nt['total']) }}</strong>
                <small>{{ $nPlural($nt['facturas']) }} anulada{{ $nt['facturas'] === 1 ? '' : 's' }} al liquidar</small>
            </div>
            <div class="rp-kpi">
                <span>De lo que salió</span>
                <strong>{{ $nt['porcentaje'] === null ? '—' : number_format($nt['porcentaje'], 1).'%' }}</strong>
                <small>salieron {{ lempiras($nt['salio']) }} en {{ $nt['manifiestos'] === 1 ? '1 manifiesto' : number_format($nt['manifiestos']).' manifiestos' }}</small>
            </div>
            @if ($primero !== null && $primero['facturas'] > 0)
                <div class="rp-kpi">
                    <span>El motivo que más pesa</span>
                    <strong>{{ $primero['motivo'] }}</strong>
                    <small>{{ $primero['facturas'] }} de {{ $nt['facturas'] }} · {{ lempiras($primero['total']) }}</small>
                </div>
            @endif
            @if ($masVendedor !== null)
                <div class="rp-kpi">
                    <span>Vendedor con más</span>
                    <strong>{{ $masVendedor['vendedor'] }}</strong>
                    <small>{{ $nPlural($masVendedor['facturas']) }}{{ $masVendedor['rutas'] !== '' ? ' · ruta '.$masVendedor['rutas'] : '' }}</small>
                </div>
            @endif
        </div>

        <div class="rp-tabla">
            <table>
                <thead>
                    <tr>
                        <th>Por qué no se entregó</th>
                        <th class="n">Facturas</th>
                        <th class="n">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($n['motivos'] as $f)
                        <tr>
                            <td @class(['nombre', 'tenue' => $f['facturas'] === 0])>{{ $f['motivo'] }}</td>
                            <td class="n">{{ number_format($f['facturas']) }}</td>
                            <td class="n">{{ $f['facturas'] === 0 ? '—' : lempiras($f['total']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <div class="rp-tabla">
            <table>
                <thead>
                    <tr>
                        <th>Vendedor</th>
                        <th>Ruta</th>
                        <th class="n">Facturas</th>
                        <th class="n">No se entregó</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($n['vendedores'] as $f)
                        <tr>
                            <td class="nombre">{{ $f['vendedor'] }}</td>
                            <td>{{ $f['rutas'] !== '' ? $f['rutas'] : '—' }}</td>
                            <td class="n">{{ number_format($f['facturas']) }}</td>
                            <td class="n neg"><b>{{ lempiras($f['total']) }}</b></td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="2">Total</td>
                        <td class="n">{{ number_format($nt['facturas']) }}</td>
                        <td class="n">{{ lempiras($nt['total']) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>

        @if ($n['limite'] !== null && $n['cuantos'] > $n['limite'])
            <div class="rp-nota">Se muestran las {{ $n['limite'] }} primeras. El Excel y el PDF traen las {{ number_format($n['cuantos']) }}.</div>
        @endif
        <div class="rp-tabla">
            <table>
                <thead>
                    <tr>
                        <th>Liquidado</th>
                        <th>Factura</th>
                        <th>Cliente</th>
                        <th>Vendedor · ruta</th>
                        <th>Por qué</th>
                        <th class="n">Total</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($n['facturas'] as $f)
                        <tr>
                            <td class="dia">{{ $f['fecha'] }}<small class="cod">{{ $f['manifiesto'] }}</small></td>
                            <td class="n">{{ $f['factura'] }}</td>
                            <td class="nombre">
                                {{ $f['cliente'] }}
                                <small>{{ collect([$f['municipio'], $f['pedido'] !== null ? 'pedido '.$f['pedido'] : null])->filter()->implode(' · ') }}</small>
                            </td>
                            <td class="nombre">{{ $f['vendedor'] }}@if ($f['ruta'] !== null)<small>{{ $f['ruta'] }}</small>@endif</td>
                            <td class="nombre">{{ $f['motivo'] }}@if ($f['nota'] !== null)<small>{{ $f['nota'] }}</small>@endif</td>
                            <td class="n"><b>{{ lempiras($f['total']) }}</b></td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="5">Total</td>
                        <td class="n">{{ lempiras($nt['total']) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <div class="rp-nota">Por el día en que se liquidó el manifiesto. Los totales llevan ISV. El original de cada factura regresó con el camión y se guarda con las copias, marcado ANULADA.</div>
    @endif
</section>
