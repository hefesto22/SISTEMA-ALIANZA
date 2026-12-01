{{--
    Una liquidación sin guardar, en el panel (ViewCarga, por ver.blade.php):
    arriba el manifiesto, cuántas facturas y cuánto debe traer si todas se
    entregan; luego las facturas, con buscador (cliente, número, pedido,
    ruta o vendedor) y el botón Devolución de cada una (abre
    ViewCarga::devolucionAction con esa factura), y las órdenes de cambio
    que van.
    Lo que se subió al camión no va aquí: se revisa con las hojas del
    manifiesto (sublista de productos y de facturas; botón «Hojas del
    manifiesto»). Una carga de antes lo tiene en Imprimir → Hoja de carga.
    Datos: $d = App\Domain\Cargas\HojaDeCarga::datos(); $porTraer =
    App\Domain\Cargas\CuentaCarga::de() con todo entregado; $devolver.
--}}
@php
    /** @var array<string, mixed> $d */
    /** @var array<string, mixed> $porTraer */
    $facturas = $d['facturas'];
    $cambios = $d['cambios'];
    $conDevolucion = count(array_filter($facturas, fn (array $f): bool => $f['devoluciones'] !== []));
    $plural = fn (int $n, string $uno, string $varios): string => $n === 1 ? "1 {$uno}" : number_format($n)." {$varios}";
    // Lo que se busca de cada factura, sin tildes y en minúsculas (el buscador hace lo mismo con lo que se escribe).
    $buscable = fn (array $f): string => mb_strtolower(\Illuminate\Support\Str::ascii(implode(' ', array_filter([
        $f['corto'], $f['numero'], $f['cliente'], $f['municipio'], $f['pedido'], $f['ruta'], $f['vendio'],
    ]))));
    $boton = $d['carga']->empezada() ? 'Seguir liquidando' : 'Liquidar';
    $faltan = $d['carga']->manifiesto === null ? 0 : \App\Domain\Cargas\LiquidacionDelManifiesto::sinImprimir($d['carga']->manifiesto);
    $menos = array_filter([
        'a crédito'                   => (float) $porTraer['credito'],
        'en devoluciones con crédito' => (float) $porTraer['devuelto'],
    ], fn (float $monto): bool => $monto > 0);
@endphp

<style>
    .pl-guia { display: flex; gap: 0.6rem; align-items: flex-start; padding: 0.7rem 0.9rem; font-size: 0.85rem; border: 1px solid var(--rp-borde); border-radius: 0.75rem; background: var(--rp-suave); color: var(--rp-tenue); }
    .pl-guia b { color: var(--rp-texto); font-weight: 600; }
    .pl-guia b.pl-falta { color: var(--rp-mal); }
    .pl-guia svg { flex: none; width: 1.15rem; height: 1.15rem; margin-top: 0.05rem; color: var(--rp-acento); }
    .pl-cabeza { display: flex; flex-wrap: wrap; gap: 0.5rem 1rem; align-items: center; justify-content: space-between; }
    .pl-cabeza .pl-buscar { flex: 1 1 18rem; max-width: 26rem; }
    .rp tr.tenue td { color: var(--rp-tenue); }
    .rp tr.tenue td.monto { text-decoration: line-through; }
    .rp td.nombre small.aviso { color: var(--rp-mal); }
    .rp td.nombre small.dev { color: var(--rp-acento); font-weight: 500; }
    .rp td.pl-accion { width: 1%; white-space: nowrap; text-align: right; vertical-align: middle; }
    .rp td.pl-factura b { font-size: 0.95rem; font-weight: 700; }
    .rp td.pl-factura small { display: block; font-size: 0.72rem; color: var(--rp-tenue); }
    .rp .pl-cambios ul { margin: 0; padding: 0; list-style: none; }
    .rp .pl-cambios li + li { margin-top: 0.15rem; }
    .rp .pl-cambios td.dia small { display: block; }
    .rp td.pl-vacio { padding: 1.25rem; text-align: center; color: var(--rp-tenue); }
</style>

<div class="rp">
    <section class="rp-kpis">
        <div class="rp-kpi">
            @if ($d['manifiesto'] !== null)
                <span>Manifiesto</span>
                <strong>{{ $d['manifiesto'] }}</strong>
                <small>los pedidos del {{ mb_strtolower($d['fecha']) }}</small>
            @else
                <span>Carga de antes</span>
                <strong>{{ $d['numero'] }}</strong>
                <small>{{ $d['sale'] !== null ? 'salió '.$d['sale'] : $d['fecha'] }}</small>
            @endif
        </div>
        <div class="rp-kpi">
            <span>Facturas</span>
            <strong>{{ number_format($d['cuantas']) }}</strong>
            <small>{{ $conDevolucion > 0 ? $plural($conDevolucion, 'con devolución', 'con devolución') : $d['bodega'] }}</small>
        </div>
        @if ($cambios !== [])
            <div class="rp-kpi">
                <span>Órdenes de cambio</span>
                <strong>{{ number_format(count($cambios)) }}</strong>
                <small>van con {{ $d['manifiesto'] !== null ? 'este manifiesto' : 'esta carga' }}</small>
            </div>
        @endif
        <div class="rp-kpi principal">
            <span>Debe traer</span>
            <strong>{{ lempiras((float) $porTraer['debe_traer']) }}</strong>
            <small>
                si se entregan todas: facturado {{ lempiras((float) $porTraer['entregado']) }}@foreach ($menos as $que => $monto), menos {{ lempiras($monto) }} {{ $que }}@endforeach
            </small>
        </div>
    </section>

    <div class="pl-guia">
        @svg('heroicon-o-information-circle')
        <div>
            @if ($d['manifiesto'] !== null)
                Lo que se subió al camión se revisa con las <b>hojas del manifiesto</b> (sublista de productos y sublista de facturas), en el botón «Hojas del manifiesto» de arriba.
                Aquí van las facturas para registrar devoluciones; lo que se entregó y el dinero se anotan en <b>{{ $boton }}</b>.
            @else
                Carga de antes: lo que llevaba el camión está en <b>Imprimir → Hoja de carga</b>.
                Aquí van las facturas para registrar devoluciones; lo que se entregó y el dinero se anotan en <b>{{ $boton }}</b>.
            @endif
            @if ($faltan > 0)
                <br><b class="pl-falta">{{ $faltan === 1 ? 'Falta 1 pedido' : 'Faltan '.$faltan.' pedidos' }} de este manifiesto por validar o imprimir:</b> termínelos (o anúlelos) para poder liquidar.
            @endif
        </div>
    </div>

    <section
        class="rp-seccion"
        x-data="{
            buscar: '',
            normal(texto) {
                return (texto ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim();
            },
            coincide(texto) {
                const palabras = this.normal(this.buscar).split(/\s+/).filter((p) => p !== '');

                return palabras.every((p) => texto.includes(p));
            },
            get ninguna() {
                return this.buscar.trim() !== '' && ! [...this.$root.querySelectorAll('tr[data-buscar]')].some((tr) => this.coincide(tr.dataset.buscar));
            },
        }"
    >
        <div class="pl-cabeza">
            <h2>Las facturas <small>{{ $plural(count($facturas), 'factura', 'facturas') }}, por número{{ $devolver ? ' · Devolución: lo que el cliente regresó o lo que le faltó' : '' }}</small></h2>
            @if (count($facturas) > 1)
                <x-filament::input.wrapper class="pl-buscar" prefix-icon="heroicon-m-magnifying-glass">
                    <x-filament::input
                        type="search"
                        x-model.debounce.150ms="buscar"
                        placeholder="Buscar cliente, factura, pedido o ruta"
                        aria-label="Buscar factura"
                    />
                </x-filament::input.wrapper>
            @endif
        </div>

        @if ($facturas === [])
            <div class="rp-vacio">La liquidación no tiene facturas.</div>
        @else
            <div class="rp-tabla">
                <table>
                    <thead>
                        <tr>
                            <th>Factura</th>
                            <th>Cliente</th>
                            <th>Ruta · vendió</th>
                            <th class="n">Total</th>
                            @if ($devolver)
                                <th></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($facturas as $f)
                            <tr
                                @class(['tenue' => ! $f['vigente']])
                                data-buscar="{{ $buscable($f) }}"
                                x-show="coincide($el.dataset.buscar)"
                            >
                                <td class="dia pl-factura">
                                    <b>{{ $f['corto'] }}</b>
                                    @if ($f['credito'])
                                        <small>a crédito{{ $f['vence'] !== null ? ' · vence '.$f['vence'] : '' }}</small>
                                    @endif
                                </td>
                                <td class="nombre">
                                    {{ $f['cliente'] }}
                                    <small>{{ $f['municipio'] !== null ? $f['municipio'].' · ' : '' }}Pedido {{ $f['pedido'] }}</small>
                                    @if ($f['nota'] !== null)
                                        <small class="aviso">{{ $f['nota'] }}</small>
                                    @endif
                                    @if ($f['devoluciones'] !== [])
                                        <small class="dev">Devolución: {{ implode('; ', $f['devoluciones']) }}</small>
                                    @endif
                                </td>
                                <td>@if ($f['ruta'] !== null)<b>{{ $f['ruta'] }}</b> · @endif{{ $f['vendio'] }}</td>
                                <td class="n monto">{{ number_format($f['total'], 2) }}</td>
                                @if ($devolver)
                                    <td class="pl-accion">
                                        @if ($f['vigente'] && $f['salio'])
                                            <x-filament::button size="xs" color="gray" outlined icon="heroicon-o-arrow-uturn-left" wire:click="mountAction('devolucion', { factura: {{ $f['id'] }} })">
                                                Devolución
                                            </x-filament::button>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                        <tr x-show="ninguna" x-cloak>
                            <td colspan="{{ $devolver ? 5 : 4 }}" class="pl-vacio">Ninguna factura con «<span x-text="buscar.trim()"></span>».</td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="3">Facturado ({{ $plural($d['cuantas'], 'factura', 'facturas') }})</td>
                            <td class="n">{{ number_format($d['total'], 2) }}</td>
                            @if ($devolver)
                                <td></td>
                            @endif
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </section>

    @if ($cambios !== [])
        <section class="rp-seccion">
            <h2>Órdenes de cambio que van <small>{{ $plural(count($cambios), 'orden', 'órdenes') }} · cambio por cambio: a quién se le da cada una</small></h2>
            <div class="rp-tabla">
                <table class="pl-cambios">
                    <thead>
                        <tr>
                            <th>Cliente</th>
                            <th>Qué se le lleva</th>
                            <th>Orden · devolución</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($cambios as $c)
                            <tr>
                                <td class="nombre">
                                    {{ $c['cliente'] }}
                                    <small>{{ collect([$c['municipio'], $c['ruta']])->filter()->implode(' · ') }}</small>
                                    @if ($c['nota'] !== null)
                                        <small class="aviso">{{ $c['nota'] }}</small>
                                    @endif
                                </td>
                                <td>
                                    <ul>
                                        @foreach ($c['lleva'] as $lleva)
                                            <li>{{ $lleva }}</li>
                                        @endforeach
                                    </ul>
                                </td>
                                <td class="dia">{{ $c['devolucion'] }}@if ($c['factura'] !== null)<small class="cod">Factura {{ $c['factura'] }}</small>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif
</div>
