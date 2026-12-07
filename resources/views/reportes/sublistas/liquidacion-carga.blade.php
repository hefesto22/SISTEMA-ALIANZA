{{--
    Hoja de carga de una carga de antes (las de un manifiesto se revisan con
    sus sublistas), con el diseño de las sublistas: lo que se sube al
    camión, un renglón por producto con cuántos bultos (Bulto: CJ, SQ, FB…)
    y cuántas unidades (Unid.), como en la factura (con los regalos y lo de los cambios
    sumados), los cambios que lleva y las facturas. Una casilla para ir
    marcando lo que se subió.
    Hoja: resources/views/reportes/sublista.blade.php (ImprimirCargaController, ?hoja=carga).
    Datos: $d = App\Domain\Cargas\HojaDeCarga::datos().
--}}
@php
    /** @var array<string, mixed> $d */
    $productos = $d['productos'];
    $cajas = array_sum(array_map(fn (array $p): int => array_sum(array_column($p['cajas'], 'cantidad')), $productos));
    $unidades = array_sum(array_column($productos, 'unidades'));
    $cambios = $d['cambios'];
    $facturas = array_values(array_filter($d['facturas'], fn (array $f): bool => $f['salio']));
@endphp

@include('reportes.sublistas.liquidacion-estilos')

<section class="seccion">
    <h2>Lo que se sube al camión <small>sumado de las facturas{{ $cambios === [] ? '' : ' y los cambios' }} que lleva</small></h2>

    @if ($productos === [])
        <div class="vacio">La carga no lleva facturas vigentes ni cambios.</div>
    @else
        <div class="sl-ancha">
            <table class="sl">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Código</th>
                        <th>Producto</th>
                        <th class="n">Bulto</th>
                        <th class="n">Unid.</th>
                        <th class="c">&#10003;</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($productos as $i => $p)
                        @php
                            // La sigla junto a la cantidad solo si no se sobreentiende (FB6, cajas de dos tamaños, BT).
                            $conSigla = count($p['cajas']) > 1 || ($p['cajas'] !== [] && ! str_starts_with($p['cajas'][0]['sigla'], 'CJ'));
                        @endphp
                        <tr class="fila">
                            <td class="num">{{ $i + 1 }}</td>
                            <td class="cod">{{ $p['codigo'] }}</td>
                            <td class="desc">
                                {{ $p['descripcion'] }}
                                @if ($p['regalo'] !== null)
                                    <small>Incluye de regalo: {{ $p['regalo'] }}</small>
                                @endif
                                @if ($p['cambio'] !== null)
                                    <small>Incluye de cambios: {{ $p['cambio'] }}</small>
                                @endif
                            </td>
                            <td class="cant">
                                @foreach ($p['cajas'] as $caja)
                                    {{ number_format($caja['cantidad']) }}@if ($conSigla)<small>{{ $caja['sigla'] }}</small>@endif
                                @endforeach
                            </td>
                            <td class="cant">
                                @if ($p['unidades'] > 0)
                                    {{ number_format($p['unidades']) }}@if ($p['suelta'] !== 'UN')<small>{{ $p['suelta'] }}</small>@endif
                                @endif
                            </td>
                            <td class="marca"><span class="casilla"></span></td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="3">Total · {{ count($productos) === 1 ? '1 producto' : number_format(count($productos)).' productos' }}</td>
                        <td class="n">{{ number_format($cajas) }}</td>
                        <td class="n">{{ number_format($unidades) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif
</section>

@if ($cambios !== [])
    <section class="regalos">
        <h2>Cambios que lleva · {{ count($cambios) }} {{ count($cambios) === 1 ? 'orden' : 'órdenes' }} (ya van sumados arriba)</h2>
        <table class="sl">
            <thead>
                <tr>
                    <th class="num">#</th>
                    <th>Orden · devolución</th>
                    <th>Cliente</th>
                    <th>Se le lleva</th>
                    <th class="c">&#10003;</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($cambios as $i => $c)
                    <tr>
                        <td class="num">{{ $i + 1 }}</td>
                        <td class="desc"><span class="cod fuerte">{{ $c['devolucion'] }}</span>@if ($c['factura'] !== null)<small>Factura {{ $c['factura'] }}</small>@endif</td>
                        <td class="desc">{{ $c['cliente'] }}<small>{{ collect([$c['municipio'], $c['ruta']])->filter()->implode(' · ') }}</small></td>
                        <td class="desc">{{ implode(', ', $c['lleva']) }}</td>
                        <td class="marca"><span class="casilla"></span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>
@endif

<section class="seccion">
    <h2>Facturas que lleva <small>en el orden en que se cargaron</small></h2>
    <div class="sl-ancha">
        <table class="sl">
            <thead>
                <tr>
                    <th class="num">#</th>
                    <th>Factura</th>
                    <th>Cliente</th>
                    <th>Ruta · vendió</th>
                    <th class="n">Total (L)</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($facturas as $i => $f)
                    <tr class="fila">
                        <td class="num">{{ $i + 1 }}</td>
                        <td class="cod fuerte">{{ $f['corto'] }}</td>
                        <td class="desc">{{ $f['cliente'] }}<small>{{ $f['municipio'] !== null ? $f['municipio'].' · ' : '' }}Pedido {{ $f['pedido'] }}</small></td>
                        <td class="tenue">{{ $f['ruta'] !== null ? $f['ruta'].' · ' : '' }}{{ $f['vendio'] }}</td>
                        <td class="dinero">{{ number_format($f['total'], 2) }}</td>
                    </tr>
                @endforeach
            </tbody>
            <tfoot>
                <tr>
                    <td colspan="4">Sale con · {{ count($facturas) === 1 ? '1 factura' : number_format(count($facturas)).' facturas' }}</td>
                    <td class="n">L {{ number_format($d['total'], 2) }}</td>
                </tr>
            </tfoot>
        </table>
    </div>
</section>
