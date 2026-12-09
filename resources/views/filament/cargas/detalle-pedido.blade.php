{{--
    El detalle de un pedido en Ver liquidación (botón «Ver detalle» de cada
    factura): sus pasos (levantó, cambió, validó, imprimió, devolución,
    entregada) con quién y a qué hora; cada producto en su medida con lo que
    pidió, lo que salió, lo que devolvió y lo que se entregó, y qué cambió,
    quién y a qué hora; abajo los totales y los regalos. Los estilos van en
    filament/cargas/detalle-estilos (una vez por página).
    Datos: $p = App\Domain\Reportes\DetalleDePedidos (un pedido).
--}}
@php
    /** @var array<string, mixed> $p */
    $corto = fn (string $nombre): string => \App\Domain\Reportes\DetalleDePedidos::corto($nombre);
    $cantidad = fn (?int $n): string => $n === null ? '—' : (string) $n;
    // "2"; con sueltas de una caja, "2 UN" (o "1 + 2 UN").
    $devuelto = fn (array $l): string => $l['devolvioOtra'] === [] ? (string) $l['devolvio'] : ($l['devolvio'] > 0 ? $l['devolvio'].' + ' : '').implode(' + ', $l['devolvioOtra']);
@endphp

<div class="dp">
    <div class="dp-cabeza">
        <b>Pedido {{ $p['numero'] }}{{ $p['factura'] !== null ? ' · factura '.$p['factura'] : '' }} · lo que pidió, lo que salió y lo que se entregó</b>
        <span>Del más viejo al más nuevo</span>
    </div>

    @if ($p['pasos'] !== [])
        <ol class="dp-pasos">
            @foreach ($p['pasos'] as $paso)
                <li @class(['dp-paso', 'dp-'.$paso['tono'] => $paso['tono'] !== ''])>
                    <span class="dp-punto" aria-hidden="true"></span>
                    <b>{{ $paso['que'] }}</b>
                    <small>{{ $corto($paso['quien']) }}<br>{{ $paso['hora'] }}</small>
                </li>
            @endforeach
        </ol>
    @endif

    <div class="dp-tabla">
        <table>
            <thead>
                <tr>
                    <th>Producto</th>
                    <th class="c">Pidió</th>
                    <th class="c">Salió</th>
                    <th class="c">Devolvió</th>
                    <th class="c">Se entregó</th>
                    <th>Qué cambió · quién · a qué hora</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($p['lineas'] as $l)
                    <tr>
                        <td class="dp-producto"><span class="dp-medida dp-m-{{ $l['codigo'] }}">{{ $l['sigla'] }}</span><span>{{ $l['producto'] }}</span></td>
                        <td class="c">{{ $l['pidio'] }}</td>
                        <td @class(['c', 'dp-baja' => $l['salio'] !== null && $l['salio'] < $l['pidio'], 'dp-sube' => $l['salio'] !== null && $l['salio'] > $l['pidio']])>{{ $cantidad($l['salio']) }}</td>
                        <td @class(['c', 'dp-dev' => $l['devolvio'] > 0 || $l['devolvioOtra'] !== [], 'dp-cero' => $l['devolvio'] === 0 && $l['devolvioOtra'] === []])>{{ $devuelto($l) }}</td>
                        <td class="c fuerte">{{ $l['entregoTexto'] ?? $cantidad($l['entrego']) }}</td>
                        <td>
                            @forelse ($l['cambios'] as $cambio)
                                <div class="dp-cambio dp-{{ $cambio['tipo'] }}">{{ $cambio['texto'] }}<small>{{ $cambio['quien'] }} · {{ $cambio['hora'] }}</small></div>
                            @empty
                                <span class="dp-sin">Sin cambios</span>
                            @endforelse
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>

    @if ($p['regalos'] !== [])
        <div class="dp-regalos"><b>Regalos</b> {{ implode(' · ', $p['regalos']) }}</div>
    @endif

    <dl class="dp-totales">
        <div><dt>Pidió</dt><dd>{{ lempiras($p['pidio']) }}</dd><small>lo que levantó el vendedor</small></div>
        <div><dt>Salió</dt><dd>{{ $p['salio'] === null ? '—' : lempiras($p['salio']) }}</dd><small>{{ $p['factura'] !== null ? 'la factura '.$p['factura'] : 'todavía sin factura' }}</small></div>
        <div><dt>Devolvió</dt><dd @class(['dp-rojo' => $p['devolvio'] > 0])>{{ $p['devolvio'] > 0 ? '− '.lempiras($p['devolvio']) : lempiras(0) }}</dd><small>{{ $p['devoluciones'] === [] ? 'sin devoluciones' : implode(' · ', $p['devoluciones']) }}</small></div>
        <div><dt>Se entregó</dt><dd @class(['dp-verde' => ($p['entrego'] ?? 0) > 0])>{{ $p['entrego'] === null ? '—' : lempiras($p['entrego']) }}</dd><small>{{ $p['como'] }}</small></div>
    </dl>
</div>
