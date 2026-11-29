{{--
    Hoja de alisto con el diseño de las sublistas: lo que se saca de la
    bodega para unos pedidos pendientes (los de un día o los marcados, de
    todos o de una ruta o un vendedor), para apartarlo antes de validar. Por
    bodega, un renglón por producto con lo que se cobra en cajas y en
    unidades sueltas (cada una en su columna) y, debajo del nombre, a qué
    pedido va cada parte; una casilla «Apartado» y un espacio «Faltó» para
    anotar lo que no se encontró en físico (al validar se pone en "¿Faltó
    algo?" y a los últimos pedidos les sale menos). Los regalos de las
    promociones van aparte, en su propio cuadro, con a quién va cada uno y de
    qué promoción (salen solos con lo que se cobra). No lleva lo que dice el
    sistema: se revisa en físico. Abajo, los pedidos.
    Hoja: resources/views/reportes/sublista.blade.php (App\Http\Controllers\HojaDeAlistoController).
    Datos: $d['bodegas'] = App\Domain\Pedidos\HojaDeAlisto::datos().
--}}
@php
    /** @var array<string, mixed> $d */
    $bodegas = $d['bodegas'];
    $plural = fn (int $n, string $uno, string $varios): string => $n === 1 ? "1 {$uno}" : number_format($n)." {$varios}";
    // Lo de cada renglón en cajas (las que no son la base) y en unidades sueltas.
    $partes = function (array $renglon): array {
        $cajas = [];
        $unidades = 0;
        $udc = [];
        $base = null;

        foreach ($renglon['sale'] as $sale) {
            if ($sale['base']) {
                $unidades += $sale['cantidad'];
                $base = $sale['sigla'];
            } else {
                $cajas[] = $sale;
                $udc[] = $sale['sigla'];
            }
        }

        if ($base !== null) {
            $udc[] = $base;
        }

        $textoCajas = count($cajas) === 1
            ? number_format($cajas[0]['cantidad'])
            : implode(' · ', array_map(fn (array $caja): string => number_format($caja['cantidad']).' '.$caja['sigla'], $cajas));

        return [$textoCajas, $unidades > 0 ? number_format($unidades) : '', implode('/', $udc)];
    };
@endphp

<style>
    .sl .al-para { display: block; margin-top: 3px; font-size: 9.5px; font-weight: 400; line-height: 1.45; color: var(--tenue); }
    .sl .al-para span + span::before { content: " · "; color: #cbd5e1; }
    .sl td.al-falto { width: 4.2rem; }
    .bodega { margin: 18px 0 8px; padding: 6px 10px; font-size: 13px; font-weight: 800; letter-spacing: 0.04em; text-transform: uppercase; color: #fff; background: var(--azul); border-radius: 4px; }
</style>

@forelse ($bodegas as $b)
    @php
        $productos = $b['productos'];
        $regalos = $b['regalos'];
    @endphp

    @if (count($bodegas) > 1)
        <div class="bodega">{{ $b['bodega'] }}</div>
    @endif

    <section class="seccion">
        <h2>
            Lo que se saca de la bodega
            <small>{{ $plural(count($productos), 'producto', 'productos') }} para {{ $plural(count($b['pedidos']), 'pedido', 'pedidos') }}{{ $regalos === [] ? '' : ', sin los regalos (van abajo)' }} · marque «Apartado» al separarlo y anote en «Faltó» lo que no encontró</small>
        </h2>

        @if ($productos === [])
            <div class="vacio">Esos pedidos solo llevan regalos.</div>
        @else
            <div class="sl-ancha">
                <table class="sl">
                    <thead>
                        <tr>
                            <th class="num">#</th>
                            <th>Código</th>
                            <th>Producto · para quién</th>
                            <th class="udc">UDC</th>
                            <th class="n">Cajas</th>
                            <th class="n">Unid.</th>
                            <th class="c">Apartado</th>
                            <th class="c">Faltó</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($productos as $i => $p)
                            @php([$cajas, $unidades, $udc] = $partes($p))
                            <tr class="fila">
                                <td class="num">{{ $i + 1 }}</td>
                                <td class="cod">{{ $p['codigo'] }}</td>
                                <td class="desc">
                                    {{ $p['descripcion'] }}
                                    <span class="al-para">@foreach ($p['para'] as $para)<span>{{ $para }}</span>@endforeach</span>
                                </td>
                                <td class="udc">{{ $udc }}</td>
                                <td class="cant">{{ $cajas }}</td>
                                <td class="cant">{{ $unidades }}</td>
                                <td class="marca"><span class="casilla"></span></td>
                                <td class="escribir al-falto"></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </section>

    @if ($regalos !== [])
        <section class="regalos">
            <h2>Regalos de promoción · {{ $plural(count($regalos), 'producto', 'productos') }}</h2>
            <table class="sl">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Código</th>
                        <th>Regalo · para quién (promoción)</th>
                        <th class="udc">UDC</th>
                        <th class="n">Cajas</th>
                        <th class="n">Unid.</th>
                        <th class="c">Apartado</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($regalos as $i => $p)
                        @php([$cajas, $unidades, $udc] = $partes($p))
                        <tr>
                            <td class="num">{{ $i + 1 }}</td>
                            <td class="cod">{{ $p['codigo'] }}</td>
                            <td class="desc">
                                {{ $p['descripcion'] }}
                                <span class="al-para">@foreach ($p['para'] as $para)<span>{{ $para }}</span>@endforeach</span>
                            </td>
                            <td class="udc">{{ $udc }}</td>
                            <td class="cant">{{ $cajas }}</td>
                            <td class="cant">{{ $unidades }}</td>
                            <td class="marca"><span class="casilla"></span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <p class="nota"><b>No se cobran y no están sumados arriba.</b> Sepárelos aparte, cada uno con su pedido; salen solos con lo que se cobra.</p>
        </section>
    @endif

    <section class="seccion">
        <h2>
            Pedidos
            <small>{{ $plural(count($b['pedidos']), 'pedido', 'pedidos') }} · del más viejo al más nuevo, como se validan</small>
        </h2>
        <div class="sl-ancha">
            <table class="sl">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Pedido</th>
                        <th>Cliente</th>
                        <th>Vendedor</th>
                        <th>Fecha</th>
                        <th class="n">Total (L)</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($b['pedidos'] as $i => $pedido)
                        <tr class="fila">
                            <td class="num">{{ $i + 1 }}</td>
                            <td class="cod fuerte">{{ $pedido['numero'] }}</td>
                            <td class="desc">{{ $pedido['cliente'] }}</td>
                            <td class="tenue">{{ $pedido['vendedor'] }}</td>
                            <td class="tenue">{{ $pedido['fecha'] }}</td>
                            <td class="dinero">{{ number_format($pedido['total'], 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot>
                    <tr>
                        <td colspan="5">Total · {{ $plural(count($b['pedidos']), 'pedido', 'pedidos') }}</td>
                        <td class="n">L {{ number_format($b['total'], 2) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </section>
@empty
    <div class="vacio">Esos pedidos ya no están pendientes: no hay nada que alistar.</div>
@endforelse
