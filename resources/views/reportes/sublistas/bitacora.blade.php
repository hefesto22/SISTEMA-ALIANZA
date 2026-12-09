{{--
    Bitácora de un manifiesto (solo administración y super admin; Hojas del
    manifiesto → Bitácora, e Imprimir bitácora en Ver liquidación):
      1. Cada pedido: sus pasos (quién y a qué hora) y cada producto en su
         medida con lo que pidió el vendedor, lo que salió en la factura, lo
         que devolvió y lo que se entregó, y qué cambió, quién y a qué hora
         (bajó en ámbar, subió en azul, devolvió en rojo); el total del
         manifiesto.
      2. Lo que se hizo, hora por hora: por día y del más viejo al más
         nuevo, quién, qué hizo (marcado: anular en rojo, imprimir en azul,
         liquidar en verde) y sobre qué, con lo que cambió de cada producto.
      3. Por persona: cuántas cosas hizo cada quien y cuáles.
    Hoja: resources/views/reportes/sublista.blade.php (ManifiestoController, hoja bitacora).
    Datos: $d = App\Domain\Reportes\BitacoraDelManifiesto::datos().
--}}
@php
    /** @var array<string, mixed> $d */
    $dias = $d['dias'];
    $pedidos = $d['pedidos'];
    $n = 0;
    $total = ['pidio' => 0.0, 'salio' => 0.0, 'no' => 0.0, 'devolvio' => 0.0, 'entrego' => 0.0];

    foreach ($pedidos as $p) {
        $total['pidio'] += $p['pidio'];
        $total['salio'] += $p['salio'] ?? 0.0;
        $total['no'] += $p['estado'] === 'no_entregada' ? ($p['salio'] ?? 0.0) : 0.0;
        $total['devolvio'] += $p['devolvio'];
        $total['entrego'] += $p['entrego'] ?? 0.0;
    }

    $sello = fn (string $estado): string => match ($estado) {
        'entregada', 'se_lo_llevo' => 'sello',
        'no_entregada', 'anulado'  => 'sello anulada',
        default                    => 'sello pendiente',
    };
    $cantidad = fn (?int $n): string => $n === null ? '—' : (string) $n;
    // "2"; con sueltas de una caja, "2 UN" (o "1 + 2 UN").
    $devuelto = fn (array $l): string => $l['devolvioOtra'] === [] ? (string) $l['devolvio'] : ($l['devolvio'] > 0 ? $l['devolvio'].' + ' : '').implode(' + ', $l['devolvioOtra']);
@endphp

<style>
    .kpi.cambio { border-color: #bfdbfe; background: #eff6ff; box-shadow: inset 0 3px 0 #1d4ed8; }
    .kpi.cambio strong { color: #1d4ed8; }
    .seccion h2 small { display: block; margin-top: 1px; }
    .sl td.hora { width: 1%; white-space: nowrap; font-family: var(--mono); font-size: 10px; color: #475569; }
    .sl td.quien { width: 1.7in; font-size: 10px; font-weight: 600; color: var(--texto); }
    .sl td.que { width: 1%; white-space: nowrap; }
    .accion { display: inline-block; padding: 1px 6px; border: 1px solid #cbd5e1; border-radius: 4px; font-size: 9px; font-weight: 700; color: #334155; background: #f8fafc; }
    .accion.imprime { border-color: #b9cde4; color: var(--azul-2); background: var(--azul-claro); }
    .accion.alerta { border-color: #fda29b; color: var(--rojo); background: var(--rojo-claro); }
    .accion.bien { border-color: #86d3a4; color: var(--verde); background: var(--verde-claro); }
    .sl td.detalle { font-size: 10.5px; line-height: 1.4; overflow-wrap: anywhere; }
    .sl td.detalle small { display: block; margin-top: 1px; font-size: 9.5px; color: #1d4ed8; }
    .personas { margin-top: 16px; break-inside: avoid; }

    /* Cada pedido */
    .bp .cant { width: 0.5in; text-align: center; font-size: 11.5px; font-weight: 700; white-space: nowrap; }
    .bp thead th.cant, .bp thead th.udc { text-align: center; font-size: 8px; letter-spacing: 0.04em; color: #fff; }
    .bp .cant.baja { color: #b45309; background: #fffaeb !important; }
    .bp .cant.sube { color: #1d4ed8; background: #eff6ff !important; }
    .bp .cant.dev { color: var(--rojo); background: var(--rojo-claro) !important; }
    .bp .cant.cero { color: #cbd5e1; font-weight: 400; }
    .bp td.cambios { width: 1.95in; }
    .bp tbody.pedido { break-inside: avoid; }
    .bp tbody.pedido tr.grupo td { border-top: 10px solid #fff; }
    .bp tr.grupo td > span { float: right; font-weight: 700; }
    .bp tr.pasos td { padding: 5px 9px 6px; font-size: 9.5px; line-height: 1.5; color: var(--tenue); background: #fbfcfe; border-left: 4px solid #c9d8ea; }
    .bp tr.pasos b { font-weight: 700; color: #334155; }
    .bp tr.subtotal td .st, .bp tfoot td .st { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 2px 12px; }
    .bp tr.subtotal td { font-size: 10px; }
    .bp td.aviso { font-size: 10px; font-weight: 600; color: var(--rojo); background: var(--rojo-claro) !important; }
    .bp td.regalos-pedido { font-size: 9.5px; color: #166534; background: #f6fcf8 !important; }
    .cb { margin-bottom: 2px; padding: 2px 6px; border-left: 3px solid; border-radius: 3px; font-size: 9.5px; font-weight: 600; line-height: 1.3; }
    .cb small { display: block; font-size: 8.5px; font-weight: 400; color: var(--tenue); }
    .cb.baja { border-color: #f59e0b; color: #b45309; background: #fffaeb; }
    .cb.sube { border-color: #3b82f6; color: #1d4ed8; background: #eff6ff; }
    .cb.dev { border-color: #ef4444; color: var(--rojo); background: var(--rojo-claro); }
    .sinc { color: #cbd5e1; }
    .sello.pendiente { border-color: #fcd34d; color: #b45309; background: #fffaeb; }
    .marcas { display: inline-block; padding: 0 5px; border-radius: 3px; font-weight: 700; }
    .marcas.baja { color: #b45309; background: #fffaeb; }
    .marcas.sube { color: #1d4ed8; background: #eff6ff; }
    .marcas.dev { color: var(--rojo); background: var(--rojo-claro); }
</style>

<section class="seccion">
    <h2>
        1 · Cada pedido
        <small>Lo que pidió el vendedor, lo que salió en la factura, lo que devolvió y lo que se entregó; cada cambio con quién y a qué hora</small>
    </h2>

    @if ($pedidos === [])
        <div class="vacio">Este manifiesto no tiene pedidos.</div>
    @else
        <div class="sl-ancha">
            <table class="sl bp">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Producto</th>
                        <th class="udc">U.M.</th>
                        <th class="cant">Pidió</th>
                        <th class="cant">Salió</th>
                        <th class="cant">Devolvió</th>
                        <th class="cant">Entregó</th>
                        <th>Qué cambió · quién · hora</th>
                    </tr>
                </thead>
                @foreach ($pedidos as $p)
                    <tbody class="pedido">
                        <tr class="grupo">
                            <td colspan="8">
                                {{ $p['numero'] }} · {{ $p['cliente'] }}{{ $p['municipio'] !== null ? ' · '.$p['municipio'] : '' }}
                                <span>{{ $p['factura'] !== null ? 'Factura '.$p['factura'] : 'Sin factura' }} &nbsp;<span class="{{ $sello($p['estado']) }}">{{ mb_strtoupper($p['como']) }}</span></span>
                            </td>
                        </tr>
                        <tr class="pasos">
                            <td colspan="8">
                                {{ $p['ruta'] !== null ? 'Ruta '.$p['ruta'].' · ' : '' }}vendió {{ $p['vendedor'] }}
                                @if ($p['pasos'] !== [])
                                    <br>
                                    @foreach ($p['pasos'] as $paso)
                                        <b>{{ $paso['que'] }}</b> {{ $paso['quien'] }} {{ $paso['hora'] }}@if (! $loop->last) · @endif
                                    @endforeach
                                @endif
                            </td>
                        </tr>
                        @foreach ($p['lineas'] as $l)
                            <tr class="fila">
                                <td class="num">{{ $loop->iteration }}</td>
                                <td class="desc">{{ $l['producto'] }}</td>
                                <td class="udc">{{ $l['sigla'] }}</td>
                                <td class="cant">{{ $l['pidio'] }}</td>
                                <td @class(['cant', 'baja' => $l['salio'] !== null && $l['salio'] < $l['pidio'], 'sube' => $l['salio'] !== null && $l['salio'] > $l['pidio']])>{{ $cantidad($l['salio']) }}</td>
                                <td @class(['cant', 'dev' => $l['devolvio'] > 0 || $l['devolvioOtra'] !== [], 'cero' => $l['devolvio'] === 0 && $l['devolvioOtra'] === []])>{{ $devuelto($l) }}</td>
                                <td class="cant fuerte">{{ $l['entregoTexto'] ?? $cantidad($l['entrego']) }}</td>
                                <td class="cambios">
                                    @forelse ($l['cambios'] as $cambio)
                                        <div class="cb {{ $cambio['tipo'] }}">{{ $cambio['texto'] }}<small>{{ $cambio['quien'] }} · {{ $cambio['hora'] }}</small></div>
                                    @empty
                                        <span class="sinc">—</span>
                                    @endforelse
                                </td>
                            </tr>
                        @endforeach
                        @if ($p['regalos'] !== [])
                            <tr>
                                <td colspan="8" class="regalos-pedido"><b>Regalos:</b> {{ implode(' · ', $p['regalos']) }}</td>
                            </tr>
                        @endif
                        @if ($p['estado'] === 'no_entregada')
                            <tr>
                                <td colspan="8" class="aviso">No se entregó: la factura {{ $p['factura'] }} se anuló al liquidar y lo que llevaba regresó a la bodega.</td>
                            </tr>
                        @endif
                        <tr class="subtotal">
                            <td colspan="8">
                                <div class="st">
                                    <span>Pidió {{ lempiras($p['pidio']) }} &nbsp;→&nbsp; salió {{ $p['salio'] === null ? '—' : lempiras($p['salio']) }}</span>
                                    <span>Devolvió {{ lempiras($p['devolvio']) }} &nbsp;·&nbsp; se entregó <b>{{ $p['entrego'] === null ? '—' : lempiras($p['entrego']) }}</b></span>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                @endforeach
                <tfoot>
                    <tr>
                        <td colspan="8">
                            <div class="st">
                                <span>Total del manifiesto</span>
                                <span>Pidieron {{ lempiras($total['pidio']) }} &nbsp;→&nbsp; salió {{ lempiras($total['salio']) }}@if ($total['no'] > 0) &nbsp;·&nbsp; no se entregó {{ lempiras($total['no']) }}@endif &nbsp;·&nbsp; devolvieron {{ lempiras($total['devolvio']) }} &nbsp;·&nbsp; se entregó {{ lempiras($total['entrego']) }}</span>
                            </div>
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <p class="nota">
            <span class="marcas baja">bajó</span> <span class="marcas sube">subió</span> <span class="marcas dev">devolvió</span>
            · «Pidió» es lo que levantó el vendedor (antes de cambiar la preventa); «Salió», lo de la factura. Lo que cambió de cada producto se anota desde el 08/12/2026.
        </p>
    @endif
</section>

<section class="seccion">
    <h2>
        2 · Lo que se hizo, hora por hora
        <small>Del más viejo al más nuevo, con quién lo hizo</small>
    </h2>

    @if ($dias === [])
        <div class="vacio">Todavía no hay nada anotado en este manifiesto.</div>
    @else
        <div class="sl-ancha">
            <table class="sl">
                <thead>
                    <tr>
                        <th class="num">#</th>
                        <th>Hora</th>
                        <th>Quién</th>
                        <th>Qué hizo</th>
                        <th>Detalle</th>
                    </tr>
                </thead>
                @foreach ($dias as $dia => $filas)
                    <tbody>
                        <tr class="grupo">
                            <td colspan="5">
                                {{ $dia }}
                                <span>{{ count($filas) === 1 ? '1 movimiento' : count($filas).' movimientos' }}</span>
                            </td>
                        </tr>
                        @foreach ($filas as $f)
                            @php($n++)
                            <tr class="fila">
                                <td class="num">{{ $n }}</td>
                                <td class="hora">{{ $f['hora'] }}</td>
                                <td class="quien">{{ $f['quien'] }}</td>
                                <td class="que"><span @class(['accion', $f['tono'] => $f['tono'] !== ''])>{{ $f['accion'] }}</span></td>
                                <td class="detalle">
                                    {{ $f['detalle'] }}
                                    @foreach ($f['cambios'] as $cambio)
                                        <small>{{ $cambio }}</small>
                                    @endforeach
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                @endforeach
            </table>
        </div>
    @endif
</section>

@if ($d['personas'] !== [])
    <section class="seccion personas">
        <h2>
            3 · Por persona
            <small>Cuántas cosas hizo cada quien en este manifiesto</small>
        </h2>
        <table class="sl">
            <thead>
                <tr>
                    <th>Quién</th>
                    <th class="n">Movimientos</th>
                    <th>Qué hizo</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($d['personas'] as $p)
                    <tr class="fila">
                        <td class="quien">{{ $p['quien'] }}</td>
                        <td class="n fuerte">{{ number_format($p['cuantas']) }}</td>
                        <td class="detalle">{{ $p['que'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>
@endif
