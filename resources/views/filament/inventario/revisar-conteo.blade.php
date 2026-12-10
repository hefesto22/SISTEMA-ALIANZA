{{--
    Lo que cambia con un conteo antes de guardarlo (Kardex::confirmarConteoAction):
    cuántas cambian (suben o bajan) y cuántas ya estaban así; la lista, de la
    que más cambia a la que menos; los costos y precios nuevos de la bodega
    (con ISV, de la caja o de la unidad), si el archivo trae; y, si es el
    inventario completo, qué productos ya no se venderán en la bodega y
    cuáles vuelven a venderse.
    Datos: $bodega, $revision = App\Domain\Inventario\ConteoDeInventario::revisar(),
    $cambiaPrecios (el usuario puede cambiar costos y precios).
--}}
@php
    /** @var array{cambios: list<array{codigo: string, producto: string, sigla: string, sistema: int, contado: int, diferencia: int}>, iguales: int, entran: int, salen: int, precios: list<array{codigo: string, producto: string, sigla: string, costo: float, costoNuevo: float|null, precio: float, precioNuevo: float|null}>, completo: bool, fuera: list<string>, vuelven: list<string>} $revision */
    $cambios = $revision['cambios'];
    $precios = $revision['precios'];
    $fuera = $revision['fuera'];
    $vuelven = $revision['vuelven'];
    $nombres = 60;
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
        .rc-venta { display: grid; gap: 0.6rem; grid-template-columns: repeat(auto-fit, minmax(16rem, 1fr)); }
        .rc-venta > div { padding: 0.65rem 0.85rem; border-radius: 0.6rem; border: 1px solid var(--gray-200); font-size: 0.85rem; }
        .dark .rc-venta > div { border-color: rgb(255 255 255 / 0.1); }
        .rc-venta strong { display: block; margin-bottom: 0.25rem; }
        .rc-venta .fuera strong { color: var(--danger-600); }
        .rc-venta .vuelven strong { color: var(--success-600); }
        .dark .rc-venta .fuera strong { color: var(--danger-400); }
        .dark .rc-venta .vuelven strong { color: var(--success-400); }
        .rc-venta p { margin: 0; max-height: 9rem; overflow: auto; color: var(--gray-600); line-height: 1.45; }
        .dark .rc-venta p { color: var(--gray-300); }
    </style>

    <div class="rc-cifras">
        <div class="rc-cifra"><span>Cambian</span><strong>{{ number_format(count($cambios)) }}</strong></div>
        <div class="rc-cifra sube"><span>Suben</span><strong>{{ number_format($revision['entran']) }}</strong></div>
        <div class="rc-cifra baja"><span>Bajan</span><strong>{{ number_format($revision['salen']) }}</strong></div>
        <div class="rc-cifra"><span>Ya estaban así</span><strong>{{ number_format($revision['iguales']) }}</strong></div>
    </div>

    @if ($bodega->stock_infinito)
        <p class="rc-nota">{{ $bodega->nombre }} está con stock infinito: el conteo queda guardado, pero sus ventas no lo descuentan hasta que se lo quite a sus productos en Productos y existencias (con el interruptor de cada uno o marcando varios).</p>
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

    @if ($revision['completo'])
        <h3 class="rc-titulo">Lo que se vende en {{ $bodega->nombre }}</h3>
        <div class="rc-venta">
            <div class="fuera">
                <strong>Ya no se venderán aquí · {{ number_format(count($fuera)) }}</strong>
                <p>
                    @if ($fuera === [])
                        Ninguno: todos los productos activos vienen en el archivo.
                    @else
                        {{ implode(' · ', array_slice($fuera, 0, $nombres)) }}{{ count($fuera) > $nombres ? ' · y '.number_format(count($fuera) - $nombres).' más' : '' }}
                    @endif
                </p>
            </div>
            <div class="vuelven">
                <strong>Vuelven a venderse · {{ number_format(count($vuelven)) }}</strong>
                <p>
                    @if ($vuelven === [])
                        Ninguno.
                    @else
                        {{ implode(' · ', array_slice($vuelven, 0, $nombres)) }}{{ count($vuelven) > $nombres ? ' · y '.number_format(count($vuelven) - $nombres).' más' : '' }}
                    @endif
                </p>
            </div>
        </div>
        <p class="rc-nota">Los productos del archivo quedan en esta bodega con sus costos y precios: los de la plantilla o el «Nuevo…» que se escribió. Los que no vienen se pueden volver a vender desde Productos y precios.</p>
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
        <p class="rc-nota">De esta bodega, con ISV (los exentos, sin ISV). El costo es uno por unidad: con el nuevo, todas las presentaciones del producto quedan con ese por unidad × lo que traen y su precio se recalcula con su % (salvo las de precio fijo). Un precio nuevo es el de esa presentación y queda fijo. Todo queda en el historial de precios.</p>
    @endif
</div>
