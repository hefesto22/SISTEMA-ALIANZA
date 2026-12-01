{{--
    Hoja de cobro de una liquidación, con el diseño de las sublistas: las
    facturas que van en el camión con columnas en blanco para anotar, en la
    ruta, lo que se cobró en cada una (efectivo, cheque o transferencia) o
    que no se entregó; abajo, los recuadros para llenar al regresar y para
    el cuadre. Las anuladas al corregir el pedido no salen (va la que la
    sustituye). Las facturas a crédito dicen «A CRÉDITO · vence …»: no se
    cobran (quedan en Cuentas por cobrar) y no están en lo que debe traer.
    Hoja: resources/views/reportes/sublista.blade.php (ImprimirCargaController, ?hoja=cobro).
    Datos: $d = App\Domain\Cargas\HojaDeCarga::datos().
--}}
@php
    /** @var array<string, mixed> $d */
    $facturas = array_values(array_filter($d['facturas'], fn (array $f): bool => $f['salio']));
    $cuantas = count($facturas) === 1 ? '1 factura' : number_format(count($facturas)).' facturas';
@endphp

@include('reportes.sublistas.liquidacion-estilos')

<section class="seccion">
    <h2>Cobro factura por factura <small>anote lo que pagó cada cliente; los cheques y las transferencias, con el banco y el número</small></h2>

    @if ($facturas === [])
        <div class="vacio">La liquidación no lleva facturas para cobrar.</div>
    @else
        <div class="sl-ancha">
            <table class="sl">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Factura</th>
                        <th>Cliente</th>
                        <th class="n">Total (L)</th>
                        <th class="c">Efectivo</th>
                        <th class="c">Cheque</th>
                        <th class="c">Transferencia</th>
                        <th class="c">No se entregó</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($facturas as $i => $f)
                        <tr class="fila">
                            <td class="num">{{ $i + 1 }}</td>
                            <td class="cod fuerte">{{ $f['corto'] }}</td>
                            <td class="desc">
                                {{ $f['cliente'] }}
                                <small>{{ $f['ruta'] !== null ? $f['ruta'].' · ' : '' }}{{ $f['municipio'] !== null ? $f['municipio'].' · ' : '' }}vendió {{ $f['vendio'] }}</small>
                            </td>
                            <td class="dinero">{{ number_format($f['total'], 2) }}</td>
                            @if ($f['credito'])
                                <td class="credito" colspan="3">A CRÉDITO{{ $f['vence'] !== null ? ' · vence '.$f['vence'] : '' }} · no se cobra</td>
                            @else
                                <td class="escribir ancha"></td>
                                <td class="escribir ancha"></td>
                                <td class="escribir ancha"></td>
                            @endif
                            <td class="marca"><span class="casilla"></span></td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="3">Total · {{ $cuantas }}</td>
                        <td class="n">L {{ number_format($d['total'], 2) }}</td>
                        <td colspan="4"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif
</section>

<div class="cuentas">
    <div class="cuenta">
        <h3>Al regresar</h3>
        <table>
            <tr><td>Efectivo</td><td>L <span class="raya"></span></td></tr>
            <tr><td>Cheques (cuántos: ____ )</td><td>L <span class="raya"></span></td></tr>
            <tr><td>Transferencias (cuántas: ____ )</td><td>L <span class="raya"></span></td></tr>
            <tr class="suma"><td>Trajo en total</td><td>L <span class="raya"></span></td></tr>
        </table>
    </div>
    <div class="cuenta">
        <h3>Para el cuadre</h3>
        <table>
            <tr><td>Sale con</td><td>L {{ number_format($d['total'], 2) }}</td></tr>
            @if ($d['credito'] > 0)
                <tr><td>A crédito (no se cobra)</td><td>− L {{ number_format($d['credito'], 2) }}</td></tr>
            @endif
            <tr><td>No se entregó</td><td>− L <span class="raya"></span></td></tr>
            <tr><td>Devoluciones con crédito</td><td>− L <span class="raya"></span></td></tr>
            <tr class="suma"><td>Debe traer</td><td>L <span class="raya"></span></td></tr>
        </table>
    </div>
</div>
