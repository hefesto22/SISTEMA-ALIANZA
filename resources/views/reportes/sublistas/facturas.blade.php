{{--
    Sublista de facturas: por ruta (una barra con la ruta y cuántas lleva),
    cada factura con el cliente, el vendedor y el total, y BONIF. si lleva
    regalos de promoción; al final de cada ruta su subtotal y abajo el total
    general. En papel, una casilla por factura para ir marcando.
    Hoja: resources/views/reportes/sublista.blade.php (ManifiestoController, hoja facturas).
    Datos: $d = App\Domain\Reportes\Sublista::delManifiesto().
--}}
@php
    /** @var array<string, mixed> $d */
    $rutas = $d['rutas'];
    $n = 0;
@endphp

<section class="seccion">
    <h2>
        Facturas
        <small>Las que van en el camión, por ruta{{ $d['anuladas'] > 0 ? ' · las anuladas ('.$d['anuladas'].') no van' : '' }}{{ $d['enBodega'] > 0 ? ' · ni las ventas en bodega ('.$d['enBodega'].')' : '' }}</small>
    </h2>

    @if ($rutas === [])
        <div class="vacio">No hay facturas vigentes para el camión {{ $d['filtro'] === null ? 'en este manifiesto' : 'de '.$d['filtroNombre'].' en este manifiesto' }}.</div>
    @else
        <div class="sl-ancha">
            <table class="sl">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Factura</th>
                        <th>Cliente</th>
                        <th>Vendedor</th>
                        <th class="n">Total (L)</th>
                        <th class="c">Bonif.</th>
                        <th class="c">&#10003;</th>
                    </tr>
                </thead>
                @foreach ($rutas as $ruta)
                    <tbody>
                        <tr class="grupo">
                            <td colspan="7">
                                {{ $ruta['ruta'] }} · {{ count($ruta['facturas']) }} {{ count($ruta['facturas']) === 1 ? 'factura' : 'facturas' }}
                                <span>Subtotal: L {{ number_format($ruta['total'], 2) }}</span>
                            </td>
                        </tr>
                        @foreach ($ruta['facturas'] as $f)
                            @php($n++)
                            <tr class="fila">
                                <td class="num">{{ $n }}</td>
                                <td class="cod fuerte">{{ $f['numero'] }}</td>
                                <td class="desc">{{ $f['cliente'] }}@if (filled($f['codigo']))<small>{{ $f['codigo'] }}</small>@endif</td>
                                <td class="tenue">{{ $f['vendedor'] }}</td>
                                <td class="dinero">{{ number_format($f['total'], 2) }}</td>
                                <td class="c">@if ($f['regalo'])<span class="sello">BONIF.</span>@endif</td>
                                <td class="marca"><span class="casilla"></span></td>
                            </tr>
                        @endforeach
                        @if (count($rutas) > 1)
                            <tr class="subtotal">
                                <td colspan="4">Subtotal {{ $ruta['ruta'] }} · {{ count($ruta['facturas']) }} {{ count($ruta['facturas']) === 1 ? 'factura' : 'facturas' }}</td>
                                <td class="n">L {{ number_format($ruta['total'], 2) }}</td>
                                <td colspan="2"></td>
                            </tr>
                        @endif
                    </tbody>
                @endforeach
                <tfoot>
                    <tr>
                        <td colspan="4">Total general · {{ number_format($d['facturas']) }} {{ $d['facturas'] === 1 ? 'factura' : 'facturas' }}</td>
                        <td class="n">L {{ number_format($d['total'], 2) }}</td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        @if ($d['conRegalo'] > 0)
            <p class="nota"><span class="sello">BONIF.</span> la factura lleva regalos de promoción (L 0.00): {{ $d['conRegalo'] }} de {{ $d['facturas'] }}. El detalle de lo que se regala está en la sublista de productos.</p>
        @endif
    @endif
</section>

@include('reportes.sublistas.cambios', ['d' => $d])
