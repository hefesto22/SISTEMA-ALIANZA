{{--
    Al final de las sublistas del manifiesto: las órdenes de cambio que van
    con él (lo que se le lleva a cada cliente por un cambio por cambio; la
    orden impresa va con la mercadería y el cliente la firma al recibir).
    Datos: $d['cambios'] de App\Domain\Reportes\Sublista::delManifiesto().
--}}
@php
    /** @var list<array{numero: string, cliente: string, ruta: string|null, lleva: string, devolucion: string}> $cambios */
    $cambios = $d['cambios'] ?? [];
@endphp

@if ($cambios !== [])
    <section class="regalos">
        <h2>Órdenes de cambio que van · {{ count($cambios) }} {{ count($cambios) === 1 ? 'orden' : 'órdenes' }}</h2>
        <table class="sl">
            <thead>
                <tr>
                    <th class="num">#</th>
                    <th>Orden</th>
                    <th>Cliente</th>
                    <th>Se le lleva</th>
                    <th class="c">&#10003;</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($cambios as $i => $c)
                    <tr>
                        <td class="num">{{ $i + 1 }}</td>
                        <td class="cod fuerte">{{ $c['numero'] }}</td>
                        <td class="desc">{{ $c['cliente'] }}@if (filled($c['ruta']))<small>{{ $c['ruta'] }}</small>@endif</td>
                        <td class="desc">{{ $c['lleva'] }}<small>Cambio de la devolución {{ $c['devolucion'] }}</small></td>
                        <td class="marca"><span class="casilla"></span></td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="nota"><b>No están sumadas arriba.</b> Cada una va con su orden de cambio impresa; el cliente firma «Recibió conforme».</p>
    </section>
@endif
