{{--
    Sublista de facturas: por ruta (una barra con la ruta y cuántas lleva),
    cada factura con el cliente, el vendedor y el total, y BONIF. si lleva
    regalos de promoción; al final de cada ruta su subtotal y abajo el total
    general. En papel, una casilla por factura para ir marcando.
    En Pendiente y Validado (todavía sin factura) van los pedidos, con su
    número y la ruta que van a llevar ($d['dePedidos']).
    Hoja: resources/views/reportes/sublista.blade.php (ManifiestoController, hoja facturas).
    Datos: $d = App\Domain\Reportes\Sublista::delManifiesto() o ::dePedidos().
--}}
@php
    /** @var array<string, mixed> $d */
    $rutas = $d['rutas'];
    $n = 0;
    $dePedidos = $d['dePedidos'] ?? false;
    // "1 factura", "3 pedidos".
    $cuantas = fn (int $cuantas): string => number_format($cuantas).' '.($dePedidos ? 'pedido' : 'factura').($cuantas === 1 ? '' : 's');
@endphp

@php
    // Una salida (SAL-COP-0003, o su vista previa antes de crearla) lleva facturas de varios manifiestos.
    $esSalida = str_starts_with((string) $d['manifiesto'], 'SAL-') || $d['manifiesto'] === 'Vista previa';
    $enEste = $esSalida ? 'en esta salida' : 'en este manifiesto';
@endphp

<section class="seccion">
    <h2>
        {{ $dePedidos ? 'Pedidos' : 'Facturas' }}
        @if ($dePedidos)
            <small>Los {{ \App\Domain\Reportes\Sublista::estado($d['estado']) }} que van en el camión, todavía sin factura, por la ruta que van a llevar{{ $d['enBodega'] > 0 ? ' · las ventas en bodega ('.$d['enBodega'].') no van' : '' }}</small>
        @else
            <small>Las que van en el camión, por ruta{{ $d['anuladas'] > 0 ? ' · las anuladas ('.$d['anuladas'].') no van' : '' }}{{ $d['enBodega'] > 0 ? ' · ni las ventas en bodega ('.$d['enBodega'].')' : '' }}</small>
        @endif
    </h2>

    @if ($rutas === [])
        <div class="vacio">{{ $dePedidos ? 'No hay pedidos '.\App\Domain\Reportes\Sublista::estado($d['estado']) : 'No hay facturas vigentes' }} para el camión {{ $d['filtro'] === null ? $enEste : 'de '.$d['filtroNombre'].' '.$enEste }}.</div>
    @else
        <div class="sl-ancha">
            <table class="sl">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>{{ $dePedidos ? 'Pedido' : 'Factura' }}</th>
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
                                {{ $ruta['ruta'] }} · {{ $cuantas(count($ruta['facturas'])) }}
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
                                <td colspan="4">Subtotal {{ $ruta['ruta'] }} · {{ $cuantas(count($ruta['facturas'])) }}</td>
                                <td class="n">L {{ number_format($ruta['total'], 2) }}</td>
                                <td colspan="2"></td>
                            </tr>
                        @endif
                    </tbody>
                @endforeach
                <tfoot>
                    <tr>
                        <td colspan="4">Total general · {{ $cuantas($d['facturas']) }}</td>
                        <td class="n">L {{ number_format($d['total'], 2) }}</td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        @if ($d['conRegalo'] > 0)
            <p class="nota"><span class="sello">BONIF.</span> {{ $dePedidos ? 'el pedido' : 'la factura' }} lleva regalos de promoción (L 0.00): {{ $d['conRegalo'] }} de {{ $d['facturas'] }}. El detalle de lo que se regala está en la sublista de productos.</p>
        @endif
    @endif
</section>

@include('reportes.sublistas.cambios', ['d' => $d])
