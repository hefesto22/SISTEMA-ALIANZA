{{--
    Sublista de productos: un renglón por producto con lo que se cobra en
    bultos (con su presentación si no es una sola caja: "2 FB6", "1 CJ48 ·
    2 CJ24") y en unidades sueltas, cada una en su
    columna, y el total con ISV; abajo el total general. En papel lleva una
    columna «Faltó» para anotar lo que no hubo (cuántas cajas o unidades;
    desde el 18/12/2026, antes decía «Recib.») y una casilla para ir
    marcando lo que sí está completo. Lo que faltó se baja después en Hay,
    en la vista Productos del modal de validar (mismo orden que esta hoja).
    Van por grupo, con un renglón de título: su tipo ("GALLETAS", sea del
    proveedor que sea; se pone en Productos y precios), y dentro de cada
    grupo por descripción; los que todavía no tienen tipo, al final, en "SIN
    TIPO" (2026-12-19, pedido del cliente: que lo del mismo tipo vaya
    seguido y que no salga el proveedor).
    Los regalos de las promociones van sumados en la fila de su producto (en
    L 0.00); abajo, «Bonificaciones» dice cuáles llevan regalo y cuánto, solo
    para saberlo (2026-12-23; antes iban aparte, sin sumar).
    En Pendiente y Validado (todavía sin factura) es lo que se va a cobrar
    en esos pedidos ($d['dePedidos']).
    Hoja: resources/views/reportes/sublista.blade.php (ManifiestoController, hoja productos).
    Datos: $d = App\Domain\Reportes\Sublista::delManifiesto() o ::dePedidos().
--}}
@php
    /** @var array<string, mixed> $d */
    $productos = $d['productos'];
    $regalos = $d['regalos'];
    $dePedidos = $d['dePedidos'] ?? false;
    $cuantos = $d['facturas'];
    // "las 3 facturas" o "los 3 pedidos por validar".
    $en = $dePedidos
        ? ($cuantos === 1 ? 'el pedido' : 'los '.number_format($cuantos).' pedidos').' '.\App\Domain\Reportes\Sublista::estado($d['estado'], $cuantos)
        : ($cuantos === 1 ? 'la factura' : 'las '.number_format($cuantos).' facturas');
    // Una salida (SAL-COP-0003, o su vista previa antes de crearla) lleva facturas de varios manifiestos.
    $esSalida = str_starts_with((string) $d['manifiesto'], 'SAL-') || $d['manifiesto'] === 'Vista previa';
    $deLa = $esSalida ? 'de la salida' : 'del manifiesto';
    $enEste = $esSalida ? 'en esta salida' : 'en este manifiesto';
    $vacio = ($dePedidos ? 'No hay pedidos '.\App\Domain\Reportes\Sublista::estado($d['estado']) : 'No hay facturas vigentes').' para el camión '.($d['filtro'] === null ? $enEste : 'de '.$d['filtroNombre'].' '.$enEste).'.';
    // Una sola caja (CJ) va sin sigla; un fardo, un saco o dos cajas distintas, con ella.
    $cajas = function (array $fila): string {
        if (count($fila['cajas']) === 1 && str_starts_with($fila['cajas'][0]['sigla'], 'CJ')) {
            return number_format($fila['cajas'][0]['cantidad']);
        }

        return implode(' · ', array_map(fn (array $caja): string => number_format($caja['cantidad']).' '.$caja['sigla'], $fila['cajas']));
    };
@endphp

<section class="seccion">
    <h2>
        Productos
        <small>Lo que se {{ $dePedidos ? 'va a cobrar' : 'cobra' }} en {{ $en }} {{ $deLa }}{{ $regalos === [] ? '' : '; las bonificaciones van aparte, abajo' }}</small>
    </h2>

    @if ($productos === [])
        <div class="vacio">{{ $vacio }}</div>
    @else
        <div class="sl-ancha">
            <table class="sl">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Código</th>
                        <th>Descripción</th>
                        <th class="udc">UDC</th>
                        <th class="n">Bultos</th>
                        <th class="n">Unid.</th>
                        <th class="n">Total (L)</th>
                        <th class="c">Faltó</th>
                        <th class="c">&#10003;</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($productos as $i => $p)
                        @if ($i === 0 || $p['grupo'] !== $productos[$i - 1]['grupo'])
                            <tr class="grupo"><td colspan="9">{{ $p['grupo'] }}</td></tr>
                        @endif
                        <tr class="fila">
                            <td class="num">{{ $i + 1 }}</td>
                            <td class="cod">{{ $p['codigo'] }}</td>
                            <td class="desc">{{ $p['descripcion'] }}</td>
                            <td class="udc">{{ $p['udc'] }}</td>
                            <td class="cant">{{ $p['cajas'] === [] ? '' : $cajas($p) }}</td>
                            <td class="cant">{{ $p['unidades'] > 0 ? number_format($p['unidades']) : '' }}</td>
                            <td class="dinero">{{ number_format($p['total'], 2) }}</td>
                            <td class="escribir"></td>
                            <td class="marca"><span class="casilla"></span></td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="4">Total general · {{ number_format(count($productos)) }} {{ count($productos) === 1 ? 'producto' : 'productos' }}</td>
                        <td class="n">{{ number_format($d['cajas']) }}</td>
                        <td class="n">{{ number_format($d['unidades']) }}</td>
                        <td class="n">L {{ number_format($d['total'], 2) }}</td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endif
    @if ($d['enBodega'] > 0 || $d['anuladas'] > 0)
        <p class="nota">Fuera de esta hoja: {{ implode(' y ', array_filter([
            $d['anuladas'] > 0 ? ($d['anuladas'] === 1 ? '1 anulada' : $d['anuladas'].' anuladas') : null,
            $d['enBodega'] > 0 ? ($d['enBodega'] === 1 ? '1 venta en bodega (el cliente se la llevó)' : $d['enBodega'].' ventas en bodega (el cliente se las llevó)') : null,
        ])) }}.</p>
    @endif
</section>

@if ($regalos !== [])
    <section class="regalos">
        <h2>Bonificaciones incluidas arriba · regalos de promoción · {{ count($regalos) }} {{ count($regalos) === 1 ? 'producto' : 'productos' }}</h2>
        <table class="sl">
            <thead>
                <tr>
                    <th class="num">#</th>
                    <th>Código</th>
                    <th>Descripción</th>
                    <th class="udc">UDC</th>
                    <th class="n">Bultos</th>
                    <th class="n">Unid.</th>
                    <th class="n">{{ $dePedidos ? 'Pedidos' : 'Facturas' }}</th>
                    <th class="c">&#10003;</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($regalos as $i => $p)
                    @if ($i === 0 || $p['grupo'] !== $regalos[$i - 1]['grupo'])
                        <tr class="grupo"><td colspan="8">{{ $p['grupo'] }}</td></tr>
                    @endif
                    <tr>
                        <td class="num">{{ $i + 1 }}</td>
                        <td class="cod">{{ $p['codigo'] }}</td>
                        <td class="desc">{{ $p['descripcion'] }}</td>
                        <td class="udc">{{ $p['udc'] }}</td>
                        <td class="cant">{{ $p['cajas'] === [] ? '' : $cajas($p) }}</td>
                        <td class="cant">{{ $p['unidades'] > 0 ? number_format($p['unidades']) : '' }}</td>
                        <td class="n">{{ number_format($p['facturas']) }}</td>
                        <td class="marca"><span class="casilla"></span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="nota"><b>Estas cantidades ya están sumadas en las filas y totales de arriba</b> y van sin costo (L 0.00): esta lista solo dice qué productos llevan bonificación, para identificarla al cargar. No cambia el total general. Cada una va con su {{ $dePedidos ? 'pedido (en la sublista de facturas, los' : 'factura (en la sublista de facturas, las' }} que dicen BONIF.).</p>
    </section>
@endif

@include('reportes.sublistas.cambios', ['d' => $d])
