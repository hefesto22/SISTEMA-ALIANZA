{{--
    Liquidación de un manifiesto (o de una carga de antes), en el panel (Ver
    liquidación, ya guardada): el cuadre que se guardó al liquidar (lo que
    debía traer y lo que trajo), qué pasó con cada factura y cada cambio que
    llevaba, los cheques, las transferencias, las devoluciones y la nota (si
    faltó o sobró L 1.00 o más, el motivo con su explicación).
    La hoja para imprimir es otra, con el diseño de las sublistas
    (reportes/sublistas/liquidacion-liquidacion; ImprimirCargaController).
    En la pantalla, cada factura trae «Pidió · salió» y «Ver detalle» (el
    pedido producto por producto, con quién lo cambió y a qué hora;
    filament/cargas/detalle-pedido).
    Datos: $d = App\Domain\Cargas\HojaDeCarga::datos() de una carga liquidada; $pantalla;
    $detalles = App\Domain\Reportes\DetalleDePedidos::deLaCarga() (por pedido).
--}}
@php
    /** @var array<string, mixed> $d */
    $pantalla ??= false;
    $detalles = $pantalla ? ($detalles ?? []) : [];
    $conDetalle = $detalles !== [];
    $c = $d['cuenta'];
    $creditos = array_values(array_filter($d['devoluciones'], fn (array $dev): bool => $dev['credito']));
    $pagos = ['Cheques' => $d['cheques'], 'Transferencias' => $d['transferencias']];
@endphp

<div class="rp">
    @include('reportes.partes.carga-datos', ['d' => $d, 'pantalla' => $pantalla])

    @if ($c !== null)
        <section class="cg-cuadre">
            <div class="cg-cuenta">
                <h3>Lo que debía traer</h3>
                <ul>
                    <li><span>Salió con</span><b>{{ lempiras($c['salio']) }}</b></li>
                    <li><span>Menos lo que no se entregó</span><b>{{ $c['no_entregado'] > 0 ? '− '.lempiras($c['no_entregado']) : lempiras(0) }}</b></li>
                    @if ($c['credito'] > 0)
                        <li><span>Menos lo entregado a crédito (no se cobra)</span><b>− {{ lempiras($c['credito']) }}</b></li>
                    @endif
                    <li><span>Menos las devoluciones con crédito</span><b>{{ $c['devuelto'] > 0 ? '− '.lempiras($c['devuelto']) : lempiras(0) }}</b></li>
                    <li class="suma"><span>Debía traer</span><b>{{ lempiras($c['debe_traer']) }}</b></li>
                </ul>
            </div>
            <div class="cg-cuenta">
                <h3>Lo que trajo</h3>
                <ul>
                    <li><span>Efectivo</span><b>{{ lempiras($c['efectivo']) }}</b></li>
                    <li><span>Cheques{{ count($d['cheques']) > 0 ? ' ('.count($d['cheques']).')' : '' }}</span><b>{{ lempiras($c['cheques']) }}</b></li>
                    <li><span>Transferencias{{ count($d['transferencias']) > 0 ? ' ('.count($d['transferencias']).')' : '' }}</span><b>{{ lempiras($c['transferencias']) }}</b></li>
                    <li class="suma"><span>Trajo</span><b>{{ lempiras($c['trajo']) }}</b></li>
                </ul>
            </div>
        </section>
    @endif

    @if ($d['motivo'] !== null)
        {{-- Faltó o sobró L 1.00 o más: por qué y la explicación. --}}
        <div class="cg-nota"><b>Por qué {{ ($c['diferencia'] ?? 0) < 0 ? 'faltó' : 'sobró' }}</b>{{ $d['motivo'] }}@if (filled($d['nota'])) · {{ $d['nota'] }}@endif</div>
    @elseif (filled($d['nota']))
        <div class="cg-nota"><b>Nota</b>{{ $d['nota'] }}</div>
    @endif

    <section class="rp-seccion" @if ($conDetalle) x-data="{ abierto: null }" @endif>
        <h2>Cada factura @if ($conDetalle)<small>«Ver detalle»: lo que pidió, lo que salió, lo que se entregó y quién lo cambió</small>@endif</h2>
        <div class="rp-tabla">
            <table>
                <thead>
                    <tr>
                        <th>Factura</th>
                        <th>Cliente</th>
                        <th>Ruta · vendió</th>
                        @if ($conDetalle)
                            <th>Pidió · salió</th>
                        @endif
                        <th class="n">Total</th>
                        <th>Cómo terminó</th>
                        @if ($conDetalle)
                            <th></th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($d['facturas'] as $f)
                        @php
                            $p = $detalles[$f['pedido_id']] ?? null;
                        @endphp
                        <tr
                            @class(['tenue' => $f['estado'] !== \App\Enums\EntregaFactura::Entregada])
                            @if ($p !== null) x-bind:class="{ 'dp-fila-abierta': abierto === {{ $f['id'] }} }" @endif
                        >
                            <td class="dia">{{ $f['corto'] }}</td>
                            <td class="nombre">{{ $f['cliente'] }}<small>{{ $f['municipio'] !== null ? $f['municipio'].' · ' : '' }}Pedido {{ $f['pedido'] }}</small></td>
                            <td>@if ($f['ruta'] !== null)<b>{{ $f['ruta'] }}</b> · @endif{{ $f['vendio'] }}</td>
                            @if ($conDetalle)
                                <td>@include('filament.cargas.detalle-resumen', ['p' => $p])</td>
                            @endif
                            <td class="n monto">{{ number_format($f['total'], 2) }}</td>
                            <td>
                                @if ($f['estado'] === \App\Enums\EntregaFactura::Entregada)
                                    <span class="bien">Entregada</span>
                                @else
                                    {{ $f['nota'] ?? $f['estado']->getLabel() }}
                                @endif
                            </td>
                            @if ($conDetalle)
                                <td class="n">
                                    @if ($p !== null)
                                        <button
                                            type="button"
                                            class="dp-ver"
                                            x-on:click="abierto = abierto === {{ $f['id'] }} ? null : {{ $f['id'] }}"
                                            x-bind:class="{ 'abierto': abierto === {{ $f['id'] }} }"
                                            x-bind:aria-expanded="abierto === {{ $f['id'] }}"
                                        >
                                            <span x-text="abierto === {{ $f['id'] }} ? 'Ocultar detalle' : 'Ver detalle'">Ver detalle</span>
                                            {{ svg('heroicon-m-chevron-down') }}
                                        </button>
                                    @endif
                                </td>
                            @endif
                        </tr>
                        @if ($p !== null)
                            <tr class="dp-fila-detalle" x-show="abierto === {{ $f['id'] }}" x-cloak>
                                <td colspan="7">@include('filament.cargas.detalle-pedido', ['p' => $p])</td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    </section>

    @if ($d['cambios'] !== [])
        <section class="rp-seccion">
            <h2>Órdenes de cambio que iban <small>{{ ($d['manifiesto'] ?? null) !== null ? 'las que no se entregaron pasaron al manifiesto siguiente' : 'las que no se entregaron regresaron a la bodega' }}</small></h2>
            <div class="rp-tabla">
                <table>
                    <thead>
                        <tr>
                            <th>Cliente</th>
                            <th>Qué se le llevaba</th>
                            <th>Orden · devolución</th>
                            <th>Cómo terminó</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($d['cambios'] as $cambio)
                            <tr @class(['tenue' => $cambio['estado'] !== \App\Enums\EntregaFactura::Entregada])>
                                <td class="nombre">{{ $cambio['cliente'] }}<small>{{ collect([$cambio['municipio'], $cambio['ruta']])->filter()->implode(' · ') }}</small></td>
                                <td>{{ implode(', ', $cambio['lleva']) }}</td>
                                <td class="dia">{{ $cambio['devolucion'] }}</td>
                                <td>
                                    @if ($cambio['estado'] === \App\Enums\EntregaFactura::Entregada)
                                        <span class="bien">Entregado</span>
                                    @else
                                        {{ ($d['manifiesto'] ?? null) !== null ? 'No se entregó: pasó al manifiesto siguiente' : 'No se entregó: regresó a la bodega' }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    @foreach ($pagos as $titulo => $lista)
        @if ($lista !== [])
            @php
                // Desde el 2026-12-07 solo se anota cuánto fue cada uno; los de antes pueden traer factura, banco y número.
                $conDetalle = collect($lista)->contains(fn (array $pago): bool => filled($pago['factura'] ?? null) || filled($pago['banco'] ?? null) || filled($pago['referencia'] ?? null));
            @endphp
            <section class="rp-seccion">
                <h2>{{ $titulo }}</h2>
                <div class="rp-tabla">
                    <table>
                        <thead>
                            <tr>
                                @if ($conDetalle)
                                    <th>Factura</th>
                                    <th>Banco</th>
                                    <th>{{ $titulo === 'Cheques' ? 'Número' : 'Referencia' }}</th>
                                @else
                                    <th>#</th>
                                @endif
                                <th class="n">Monto</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($lista as $pago)
                                <tr>
                                    @if ($conDetalle)
                                        <td class="dia">{{ $pago['factura'] ?? '—' }}</td>
                                        <td>{{ $pago['banco'] ?? '—' }}</td>
                                        <td class="dia">{{ $pago['referencia'] ?? '—' }}</td>
                                    @else
                                        <td class="dia">{{ $loop->iteration }}</td>
                                    @endif
                                    <td class="n">{{ number_format($pago['monto'], 2) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr>
                                <td colspan="{{ $conDetalle ? 3 : 1 }}">Total</td>
                                <td class="n">{{ number_format(array_sum(array_column($lista, 'monto')), 2) }}</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </section>
        @endif
    @endforeach

    @if ($d['devoluciones'] !== [])
        <section class="rp-seccion">
            <h2>Devoluciones en la ruta <small>{{ $creditos === [] ? 'solo cambios: no descuentan' : 'las de crédito se descuentan de lo que debía traer' }}</small></h2>
            <div class="rp-tabla">
                <table>
                    <thead>
                        <tr>
                            <th>Devolución</th>
                            <th>Factura</th>
                            <th>Cliente</th>
                            <th>Tipo</th>
                            <th class="n">Total</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($d['devoluciones'] as $dev)
                            <tr @class(['tenue' => ! $dev['credito']])>
                                <td class="dia">{{ $dev['numero'] }}</td>
                                <td class="dia">{{ $dev['factura'] ?? '—' }}</td>
                                <td class="nombre">{{ $dev['cliente'] }}</td>
                                <td>{{ $dev['tipo'] }}</td>
                                <td class="n">{{ number_format($dev['total'], 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <p class="rp-nota">Liquidó {{ $d['liquido'] ?? '—' }} el {{ $d['liquidada_el'] ?? '—' }}. Las facturas que no se entregaron se anularon y lo que llevaban regresó a la bodega.</p>

    @unless ($pantalla)
        <div class="cg-firmas">
            <div class="cg-firma"><b>Entregó el dinero</b>{{ $d['sale'] ?? 'Nombre' }} · firma</div>
            <div class="cg-firma"><b>Recibió el dinero</b>{{ $d['liquido'] ?? 'Bodega' }} · firma</div>
        </div>
    @endunless
</div>
