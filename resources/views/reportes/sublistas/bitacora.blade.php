{{--
    Bitácora de un manifiesto (solo administración y super admin): todo lo
    que se hizo en él, por día y del más viejo al más nuevo, con la hora,
    quién lo hizo, qué hizo (marcado: anular en rojo, imprimir en azul,
    liquidar en verde) y sobre qué; al final, por persona, cuántas cosas
    hizo y cuáles.
    Hoja: resources/views/reportes/sublista.blade.php (ManifiestoController, hoja bitacora).
    Datos: $d = App\Domain\Reportes\BitacoraDelManifiesto::datos().
--}}
@php
    /** @var array<string, mixed> $d */
    $dias = $d['dias'];
    $n = 0;
@endphp

<style>
    .sl td.hora { width: 1%; white-space: nowrap; font-family: var(--mono); font-size: 10px; color: #475569; }
    .sl td.quien { width: 1.7in; font-size: 10px; font-weight: 600; color: var(--texto); }
    .sl td.que { width: 1%; white-space: nowrap; }
    .accion { display: inline-block; padding: 1px 6px; border: 1px solid #cbd5e1; border-radius: 4px; font-size: 9px; font-weight: 700; color: #334155; background: #f8fafc; }
    .accion.imprime { border-color: #b9cde4; color: var(--azul-2); background: var(--azul-claro); }
    .accion.alerta { border-color: #fda29b; color: var(--rojo); background: var(--rojo-claro); }
    .accion.bien { border-color: #86d3a4; color: var(--verde); background: var(--verde-claro); }
    .sl td.detalle { font-size: 10.5px; line-height: 1.4; overflow-wrap: anywhere; }
    .personas { margin-top: 16px; break-inside: avoid; }
</style>

<section class="seccion">
    <h2>
        Lo que se hizo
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
                                <td class="detalle">{{ $f['detalle'] }}</td>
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
            Por persona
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
