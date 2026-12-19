{{--
    Una liquidación sin guardar, en el panel (ViewCarga, por ver.blade.php):
    arriba el resumen a simple vista (2026-12-03, pedido del cliente): la
    cuenta del dinero (total cargado − a crédito − devoluciones = debe
    traer, si todas se entregan) y lo que lleva (manifiesto, facturas,
    clientes, productos, devoluciones y órdenes de cambio); luego las facturas, con buscador (cliente, número, pedido,
    ruta o vendedor) y el botón Devolución de cada una (abre
    ViewCarga::devolucionAction con esa factura), y las órdenes de cambio
    que van.
    Lo que se subió al camión no va aquí: se revisa con las hojas del
    manifiesto (sublista de productos y de facturas; botón «Hojas del
    manifiesto»). Una carga de antes lo tiene en Imprimir → Hoja de carga.
    Cada factura trae «Pidió · salió» y «Ver detalle» (el pedido producto
    por producto, con quién lo cambió y a qué hora; filament/cargas/detalle-pedido).
    Datos: $d = App\Domain\Cargas\HojaDeCarga::datos(); $porTraer =
    App\Domain\Cargas\CuentaCarga::de() con todo entregado; $devolver;
    $detalles = App\Domain\Reportes\DetalleDePedidos::deLaCarga() (por pedido).
--}}
@php
    /** @var array<string, mixed> $d */
    /** @var array<string, mixed> $porTraer */
    $facturas = $d['facturas'];
    $cambios = $d['cambios'];
    $detalles ??= [];
    $conDetalle = $detalles !== [];
    $columnas = 4 + ($conDetalle ? 2 : 0) + ($devolver ? 1 : 0);
    $plural = fn (int $n, string $uno, string $varios): string => $n === 1 ? "1 {$uno}" : number_format($n)." {$varios}";
    // Lo que se busca de cada factura, sin tildes y en minúsculas (el buscador hace lo mismo con lo que se escribe).
    $buscable = fn (array $f): string => mb_strtolower(\Illuminate\Support\Str::ascii(implode(' ', array_filter([
        $f['corto'], $f['numero'], $f['cliente'], $f['municipio'], $f['pedido'], $f['ruta'], $f['vendio'],
    ]))));
    $boton = $d['carga']->empezada() ? 'Seguir liquidando' : 'Liquidar';
    $faltan = $d['carga']->manifiesto === null ? 0 : \App\Domain\Cargas\LiquidacionDelManifiesto::sinImprimir($d['carga']->manifiesto, $d['carga']->vendedor_id);

    // El resumen: solo las facturas vigentes (las anuladas no cuentan).
    $vigentes = array_values(array_filter($facturas, fn (array $f): bool => $f['vigente']));
    $aCredito = count(array_filter($vigentes, fn (array $f): bool => $f['credito']));
    $clientes = count(array_unique(array_map(fn (array $f): string => (string) $f['cliente'], $vigentes)));
    $rutas = array_values(array_unique(array_filter(array_map(fn (array $f): ?string => $f['ruta'], $vigentes))));
    $vendedores = count(array_unique(array_map(fn (array $f): string => (string) $f['vendio'], $vigentes)));
    $productos = $d['productos'];
    $cajas = array_sum(array_map(fn (array $p): int => array_sum(array_column($p['cajas'], 'cantidad')), $productos));
    $unidades = array_sum(array_map(fn (array $p): int => $p['unidades'], $productos));
    $devoluciones = $d['devoluciones'];
    $conCredito = count(array_filter($devoluciones, fn (array $dev): bool => $dev['credito']));
    $deCambio = count($devoluciones) - $conCredito;
    $devuelto = (float) $porTraer['devuelto'];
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

    /* Resumen: la cuenta del dinero en una franja y, abajo, lo que lleva. */
    .pl-resumen { display: grid; gap: 0.75rem; }
    .pl-cuenta { display: grid; grid-template-columns: 1fr auto 1fr auto 1fr auto 1.2fr; border: 1px solid var(--rp-borde); border-radius: 0.9rem; background: var(--rp-tarjeta); overflow: hidden; }
    .pl-cifra { min-width: 0; display: grid; align-content: start; gap: 0.2rem; padding: 1rem 1.1rem; }
    .pl-cifra span { font-size: 0.72rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; color: var(--rp-tenue); }
    .pl-cifra strong { font-size: 1.5rem; line-height: 1.15; font-weight: 700; font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
    .pl-cifra strong.menos { color: var(--rp-mal); }
    .pl-cifra small { font-size: 0.78rem; color: var(--rp-tenue); }
    .pl-cifra.principal { background: color-mix(in oklab, var(--rp-acento) 9%, transparent); box-shadow: inset 3px 0 0 var(--rp-acento); }
    .pl-cifra.principal strong { color: var(--rp-acento); font-size: 1.75rem; }
    .pl-signo { display: grid; place-items: center; padding: 0 0.15rem; font-size: 1.35rem; font-weight: 500; color: var(--rp-tenue); }
    .pl-datos { display: grid; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); gap: 0.75rem; }
    .pl-dato { min-width: 0; display: grid; grid-template-columns: auto 1fr; gap: 0.1rem 0.7rem; align-items: center; padding: 0.75rem 0.9rem; border: 1px solid var(--rp-borde); border-radius: 0.75rem; background: var(--rp-tarjeta); }
    .pl-dato svg { grid-row: span 3; width: 1.35rem; height: 1.35rem; padding: 0.45rem; box-sizing: content-box; border-radius: 0.6rem; color: var(--rp-acento); background: color-mix(in oklab, var(--rp-acento) 10%, transparent); }
    .pl-dato span { font-size: 0.7rem; font-weight: 600; letter-spacing: 0.04em; text-transform: uppercase; color: var(--rp-tenue); }
    .pl-dato b { font-size: 1.15rem; line-height: 1.2; font-weight: 700; overflow-wrap: anywhere; }
    .pl-dato small { font-size: 0.75rem; color: var(--rp-tenue); }
    @media (max-width: 900px) {
        .pl-cuenta { grid-template-columns: 1fr 1fr; }
        .pl-signo { display: none; }
        .pl-cifra { border-top: 1px solid var(--rp-borde); }
        .pl-cifra:nth-of-type(-n+2) { border-top: 0; }
        .pl-cifra strong, .pl-cifra.principal strong { font-size: 1.2rem; }
    }
</style>

<div class="rp">
    {{-- Resumen a simple vista: la cuenta del dinero y lo que lleva el camión. --}}
    <section class="pl-resumen" aria-label="Resumen de la liquidación">
        <div class="pl-cuenta">
            <div class="pl-cifra">
                <span>Total cargado</span>
                <strong>{{ lempiras((float) $porTraer['entregado']) }}</strong>
                <small>{{ $plural(count($vigentes), 'factura', 'facturas') }}{{ count($vigentes) !== $d['cuantas'] ? ' vigentes' : '' }}</small>
            </div>
            <div class="pl-signo" aria-hidden="true">−</div>
            <div class="pl-cifra">
                <span>A crédito</span>
                <strong @class(['menos' => (float) $porTraer['credito'] > 0])>{{ lempiras((float) $porTraer['credito']) }}</strong>
                <small>{{ $aCredito === 0 ? 'ninguna factura a crédito' : $plural($aCredito, 'factura', 'facturas').': no traen efectivo' }}</small>
            </div>
            <div class="pl-signo" aria-hidden="true">−</div>
            <div class="pl-cifra">
                <span>Devoluciones</span>
                <strong @class(['menos' => $devuelto > 0])>{{ lempiras($devuelto) }}</strong>
                <small>{{ $conCredito === 0 ? 'ninguna con nota de crédito' : $plural($conCredito, 'con nota de crédito', 'con nota de crédito') }}</small>
            </div>
            <div class="pl-signo" aria-hidden="true">=</div>
            <div class="pl-cifra principal">
                <span>Debe traer</span>
                <strong>{{ lempiras((float) $porTraer['debe_traer']) }}</strong>
                <small>en efectivo, cheques o transferencias, si se entregan todas</small>
            </div>
        </div>

        <div class="pl-datos">
            <div class="pl-dato">
                @svg('heroicon-o-truck')
                @if ($d['carga']->esSalida())
                    <span>Salida</span>
                    <b>{{ $d['numero'] }}</b>
                    <small>salió {{ ($d['carga']->created_at ?? $d['carga']->fecha)->format('d/m/Y g:i a') }}</small>
                @elseif ($d['manifiesto'] !== null)
                    <span>Manifiesto</span>
                    <b>{{ $d['manifiesto'] }}</b>
                    <small>pedidos del {{ mb_strtolower($d['fecha']) }}</small>
                @else
                    <span>Carga de antes</span>
                    <b>{{ $d['numero'] }}</b>
                    <small>{{ $d['sale'] !== null ? 'salió '.$d['sale'] : $d['fecha'] }}</small>
                @endif
            </div>
            <div class="pl-dato">
                @svg('heroicon-o-document-text')
                <span>Facturas</span>
                <b>{{ number_format(count($vigentes)) }}</b>
                <small>{{ number_format(count($vigentes) - $aCredito) }} de contado · {{ number_format($aCredito) }} a crédito</small>
            </div>
            <div class="pl-dato">
                @svg('heroicon-o-user-group')
                <span>Clientes</span>
                <b>{{ number_format($clientes) }}</b>
                <small>{{ $rutas === [] ? $plural($vendedores, 'vendedor', 'vendedores') : (count($rutas) === 1 ? 'ruta '.$rutas[0] : count($rutas).' rutas') }}</small>
            </div>
            <div class="pl-dato">
                @svg('heroicon-o-cube')
                <span>Productos</span>
                <b>{{ number_format(count($productos)) }}</b>
                <small>{{ implode(' · ', array_filter([$cajas > 0 ? $plural($cajas, 'caja', 'cajas') : null, $unidades > 0 ? $plural($unidades, 'unidad', 'unidades') : null])) ?: 'nada cargado' }}</small>
            </div>
            <div class="pl-dato">
                @svg('heroicon-o-arrow-uturn-left')
                <span>Devoluciones</span>
                <b>{{ number_format(count($devoluciones)) }}</b>
                <small>{{ count($devoluciones) === 0 ? 'ninguna' : number_format($conCredito).' con crédito · '.number_format($deCambio).' de cambio' }}</small>
            </div>
            @if ($cambios !== [])
                <div class="pl-dato">
                    @svg('heroicon-o-arrow-path')
                    <span>Órdenes de cambio</span>
                    <b>{{ number_format(count($cambios)) }}</b>
                    <small>van con {{ $d['carga']->esSalida() ? 'esta salida' : ($d['manifiesto'] !== null ? 'este manifiesto' : 'esta carga') }}</small>
                </div>
            @endif
        </div>
    </section>

    <div class="pl-guia">
        @svg('heroicon-o-information-circle')
        <div>
            @if ($d['carga']->esSalida())
                Lo que se subió al camión se revisa con las <b>hojas de la salida</b> (tabulado y sublista de facturas), en el botón «Hojas» de arriba.
                Aquí van las facturas para registrar devoluciones; lo que se entregó y el dinero se anotan en <b>{{ $boton }}</b>.
            @elseif ($d['manifiesto'] !== null)
                Lo que se subió al camión se revisa con las <b>hojas del manifiesto</b> (sublista de productos y sublista de facturas), en el botón «Hojas del manifiesto» de arriba.
                Aquí van las facturas para registrar devoluciones; lo que se entregó y el dinero se anotan en <b>{{ $boton }}</b>.
            @else
                Carga de antes: lo que llevaba el camión está en <b>Imprimir → Hoja de carga</b>.
                Aquí van las facturas para registrar devoluciones; lo que se entregó y el dinero se anotan en <b>{{ $boton }}</b>.
            @endif
            @if ($faltan > 0 && $d['carga']->vendedor_id !== null)
                <br><b class="pl-falta">{{ $faltan === 1 ? 'Falta 1 pedido' : 'Faltan '.$faltan.' pedidos' }} de este vendedor por validar o imprimir:</b> termínelos (o anúlelos) para poder liquidar.
            @elseif ($faltan > 0)
                {{-- La general sí se liquida: lo que no se imprimió no salió y pasa al manifiesto que sigue. --}}
                <br><b class="pl-falta">{{ $faltan === 1 ? '1 pedido' : $faltan.' pedidos' }} de este manifiesto sin imprimir:</b> no {{ $faltan === 1 ? 'salió' : 'salieron' }}; al liquidar {{ $faltan === 1 ? 'pasa solo' : 'pasan solos' }} al manifiesto que sigue.
            @endif
        </div>
    </div>

    <section
        class="rp-seccion"
        x-data="{
            buscar: '',
            abierto: null,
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
                            @if ($conDetalle)
                                <th>Pidió · salió</th>
                            @endif
                            <th class="n">Total</th>
                            @if ($conDetalle)
                                <th></th>
                            @endif
                            @if ($devolver)
                                <th></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($facturas as $f)
                            @php
                                $p = $detalles[$f['pedido_id']] ?? null;
                            @endphp
                            <tr
                                @class(['tenue' => ! $f['vigente']])
                                data-buscar="{{ $buscable($f) }}"
                                x-show="coincide($el.dataset.buscar)"
                                @if ($p !== null) x-bind:class="{ 'dp-fila-abierta': abierto === {{ $f['id'] }} }" @endif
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
                                @if ($conDetalle)
                                    <td>@include('filament.cargas.detalle-resumen', ['p' => $p])</td>
                                @endif
                                <td class="n monto">{{ number_format($f['total'], 2) }}</td>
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
                            @if ($p !== null)
                                <tr class="dp-fila-detalle" x-show="abierto === {{ $f['id'] }} && coincide($el.previousElementSibling.dataset.buscar)" x-cloak>
                                    <td colspan="{{ $columnas }}">@include('filament.cargas.detalle-pedido', ['p' => $p])</td>
                                </tr>
                            @endif
                        @endforeach
                        <tr x-show="ninguna" x-cloak>
                            <td colspan="{{ $columnas }}" class="pl-vacio">Ninguna factura con «<span x-text="buscar.trim()"></span>».</td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr>
                            <td colspan="{{ $conDetalle ? 4 : 3 }}">Facturado ({{ $plural($d['cuantas'], 'factura', 'facturas') }})</td>
                            <td class="n">{{ number_format($d['total'], 2) }}</td>
                            @if ($conDetalle)
                                <td></td>
                            @endif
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
