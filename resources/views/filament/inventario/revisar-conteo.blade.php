{{--
    Lo que cambia con un conteo antes de guardarlo (Kardex::confirmarConteoAction):
    cuántas cambian (suben o bajan) y cuántas ya estaban así; la lista, de la
    que más cambia a la que menos; y los costos y precios nuevos (con ISV, de
    la caja o de la unidad), si el archivo trae.
    Datos: $bodega, $revision = App\Domain\Inventario\ConteoDeInventario::revisar(),
    $cambiaPrecios (el usuario puede cambiar costos y precios).
--}}
@php
    /** @var array{cambios: list<array{codigo: string, producto: string, sigla: string, sistema: int, contado: int, diferencia: int}>, iguales: int, entran: int, salen: int, precios: list<array{codigo: string, producto: string, sigla: string, costo: float, costoNuevo: float|null, precio: float, precioNuevo: float|null}>} $revision */
    $cambios = $revision['cambios'];
    $precios = $revision['precios'];
    $cambiaPrecios ??= false;
    $tope = 400;
@endphp

<div class="rc">
    <style>
        .rc { display: grid; gap: 0.9rem; }
        .rc-cifras { display: grid; gap: 0.6rem; grid-template-columns: repeat(auto-fit, minmax(9rem, 1fr)); }
        .rc-cifra { padding: 0.65rem 0.85rem; border-radius: 0.6rem; border: 1px solid var(--gray-200); }
        .dark .rc-cifra { border-color: rgb(255 255 255 / 0.1); }
        .rc-cifra span { display: block; font-size: 0.7rem; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--gray-500); }
        .rc-cifra strong { display: block; font-size: 1.3rem; font-weight: 700; font-variant-numeric: tabular-nums; }
        .rc-cifra.sube strong { color: var(--success-600); }
        .rc-cifra.baja strong { color: var(--danger-600); }
        .dark .rc-cifra.sube strong { color: var(--success-400); }
        .dark .rc-cifra.baja strong { color: var(--danger-400); }
        .rc-nota { margin: 0; font-size: 0.85rem; color: var(--gray-600); }
        .dark .rc-nota { color: var(--gray-300); }
        .rc-tabla { max-height: 50vh; overflow: auto; border-radius: 0.6rem; border: 1px solid var(--gray-200); }
        .dark .rc-tabla { border-color: rgb(255 255 255 / 0.1); }
        .rc-tabla table { width: 100%; border-collapse: collapse; font-size: 0.85rem; }
        .rc-tabla th { position: sticky; top: 0; padding: 0.5rem 0.75rem; text-align: left; font-size: 0.72rem; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; color: var(--gray-500); background: var(--gray-50); }
        .dark .rc-tabla th { background: var(--gray-800); color: var(--gray-400); }
        .rc-tabla td { padding: 0.45rem 0.75rem; border-top: 1px solid var(--gray-100); font-variant-numeric: tabular-nums; }
        .dark .rc-tabla td { border-top-color: rgb(255 255 255 / 0.06); }
        .rc-tabla .n { text-align: right; white-space: nowrap; }
        .rc-tabla .cod { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 0.78rem; color: var(--gray-500); }
        .rc-tabla .sube { color: var(--success-600); font-weight: 700; }
        .rc-tabla .baja { color: var(--danger-600); font-weight: 700; }
        .dark .rc-tabla .sube { color: var(--success-400); }
        .dark .rc-tabla .baja { color: var(--danger-400); }
        .rc-tabla .tenue { color: var(--gray-400); }
        .rc-titulo { margin: 0.4rem 0 0; font-size: 0.95rem; font-weight: 700; }
        .rc-aviso { margin: 0; padding: 0.6rem 0.85rem; border-radius: 0.6rem; font-size: 0.85rem; color: var(--danger-700); background: var(--danger-50); }
        .dark .rc-aviso { color: var(--danger-300); background: rgb(239 68 68 / 0.1); }
    </style>

    <div class="rc-cifras">
        <div class="rc-cifra"><span>Cambian</span><strong>{{ number_format(count($cambios)) }}</strong></div>
        <div class="rc-cifra sube"><span>Suben</span><strong>{{ number_format($revision['entran']) }}</strong></div>
        <div class="rc-cifra baja"><span>Bajan</span><strong>{{ number_format($revision['salen']) }}</strong></div>
        <div class="rc-cifra"><span>Ya estaban así</span><strong>{{ number_format($revision['iguales']) }}</strong></div>
    </div>

    @if ($bodega->stock_infinito)
        <p class="rc-nota">{{ $bodega->nombre }} está con stock infinito: el conteo queda guardado, pero sus ventas no lo descuentan hasta que lo apague en Administración → Bodegas.</p>
    @endif

    @if ($cambios === [])
        <p class="rc-nota">{{ $precios === [] ? 'Todo lo contado ya estaba así en el sistema: no cambia nada.' : 'Las cantidades no cambian.' }}</p>
    @else
        <div class="rc-tabla">
            <table>
                <thead>
                    <tr>
                        <th>Producto</th>
                        <th>Presentación</th>
                        <th class="n">En el sistema</th>
                        <th class="n">Contado</th>
                        <th class="n">Diferencia</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach (array_slice($cambios, 0, $tope) as $c)
                        <tr>
                            <td>{{ $c['producto'] }} <span class="cod">{{ $c['codigo'] }}</span></td>
                            <td>{{ $c['sigla'] }}</td>
                            <td class="n">{{ number_format($c['sistema']) }}</td>
                            <td class="n">{{ number_format($c['contado']) }}</td>
                            <td @class(['n', 'sube' => $c['diferencia'] > 0, 'baja' => $c['diferencia'] < 0])>{{ ($c['diferencia'] > 0 ? '+' : '').number_format($c['diferencia']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if (count($cambios) > $tope)
            <p class="rc-nota">Y {{ number_format(count($cambios) - $tope) }} más (se guardan todos).</p>
        @endif
    @endif

    @if ($precios !== [])
        <h3 class="rc-titulo">Costos y precios que cambian · {{ number_format(count($precios)) }} {{ count($precios) === 1 ? 'presentación' : 'presentaciones' }}</h3>
        @if (! $cambiaPrecios)
            <p class="rc-aviso">Usted no puede cambiar costos ni precios: al guardar no se sube nada. Deje vacías las columnas «Nuevo…», o que lo suba administración.</p>
        @endif
        <div class="rc-tabla">
            <table>
                <thead>
                    <tr>
                        <th>Producto</th>
                        <th>Presentación</th>
                        <th class="n">Costo con ISV</th>
                        <th class="n">Nuevo costo</th>
                        <th class="n">Precio con ISV</th>
                        <th class="n">Nuevo precio</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($precios as $p)
                        <tr>
                            <td>{{ $p['producto'] }} <span class="cod">{{ $p['codigo'] }}</span></td>
                            <td>{{ $p['sigla'] }}</td>
                            <td class="n">{{ number_format($p['costo'], 2) }}</td>
                            <td @class(['n', 'sube' => $p['costoNuevo'] !== null && $p['costoNuevo'] > $p['costo'], 'baja' => $p['costoNuevo'] !== null && $p['costoNuevo'] < $p['costo'], 'tenue' => $p['costoNuevo'] === null])>{{ $p['costoNuevo'] === null ? 'igual' : number_format($p['costoNuevo'], 2) }}</td>
                            <td class="n">{{ number_format($p['precio'], 2) }}</td>
                            <td @class(['n', 'sube' => $p['precioNuevo'] !== null && $p['precioNuevo'] > $p['precio'], 'baja' => $p['precioNuevo'] !== null && $p['precioNuevo'] < $p['precio'], 'tenue' => $p['precioNuevo'] === null])>{{ $p['precioNuevo'] === null ? 'igual' : number_format($p['precioNuevo'], 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="rc-nota">Con ISV (los exentos, sin ISV). El costo es uno por unidad: con el nuevo, todas las presentaciones del producto quedan con ese por unidad × lo que traen y su precio se recalcula con su % (salvo las de precio fijo). Un precio nuevo es el de esa presentación y queda fijo. Todo queda en el historial de precios.</p>
    @endif
</div>
