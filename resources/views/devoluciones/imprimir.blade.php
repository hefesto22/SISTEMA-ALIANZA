{{--
    Hoja de una devolución (ImprimirDevolucionController), con el diseño de
    la factura (pedidos/imprimir) y en el papel de la bodega: continuo media
    carta (LX-350, por la ventana de imprimir) o carta.

    Con nota de crédito sale como NOTA DE CRÉDITO con lo que pide el Acuerdo
    481-2017:
    - Art. 25 (formato): datos del emisor (razón social, nombre comercial,
      RTN, casa matriz, establecimiento, teléfono y correo), "Nota de
      Crédito", CAI, número (…-06-…), rango autorizado, fecha límite de
      emisión y "Original: Cliente - Copia: Emisor".
    - Art. 26 (llenado): adquirente y su RTN (los mismos de la factura,
      App\Domain\Facturacion\Receptor), la factura que la origina (CAI,
      número y fecha de emisión), el motivo, las unidades (Bulto y Unid.), el
      detalle con el ISV por tarifa, el total en números y en letras, en
      lempiras, la fecha de emisión y nombre, identidad y firma de quien la
      recibe.
    Sin nota sale como CONSTANCIA DE DEVOLUCIÓN (o DE FALTANTE, si le faltó
    producto de su factura), sin valor fiscal.

    Desde el panel se ve en el modal de Imprimir (previa=1) y se imprime en
    la misma página (filament/imprimir-hoja: iframe oculto).

    Datos: $devolucion (con sus relaciones), $fiscales (DatosFiscales),
    $renglones (App\Domain\Devoluciones\RenglonNota), $formato
    (FormatoFactura), $previa y $enlaces (la misma hoja en cada papel).
--}}
@php
    /** @var \App\Models\Devolucion $devolucion */
    /** @var \App\Models\DatosFiscales $fiscales */
    /** @var list<\App\Domain\Devoluciones\RenglonNota> $renglones */
    $previa ??= false;
    $enlaces ??= [];
    $nota = $devolucion->conNota();
    $factura = $devolucion->factura;
    $pedido = $devolucion->pedido;
    $cliente = $devolucion->cliente;
    $credito = $devolucion->tipo === \App\Enums\TipoDevolucion::Credito;

    $documento = match (true) {
        $nota               => 'NOTA DE CRÉDITO',
        $devolucion->falto  => 'CONSTANCIA DE FALTANTE',
        default             => 'CONSTANCIA DE DEVOLUCIÓN',
    };
    $titulo = $nota ? "Nota de crédito {$devolucion->nota_numero}" : ($devolucion->falto ? 'Faltante ' : 'Devolución ').$devolucion->numero;

    $razon = $fiscales->razon_social ?: $fiscales->nombreParaMostrar();
    $comercial = $fiscales->nombre_comercial && $fiscales->nombre_comercial !== $razon ? $fiscales->nombre_comercial : null;
    $bodega = $devolucion->bodega;
    $municipioBodega = $bodega->municipio && ! str_contains(mb_strtoupper($bodega->nombre), mb_strtoupper($bodega->municipio->nombre)) ? $bodega->municipio->etiqueta() : null;
    $establecimiento = collect([$bodega->nombre, $bodega->direccion, $municipioBodega])->filter()->implode(', ');

    // El adquirente es el mismo de la factura (consumidor final, RTN o DNI).
    $receptor = $factura
        ? \App\Domain\Facturacion\Receptor::deFactura($factura)
        : new \App\Domain\Facturacion\Receptor($devolucion->cliente_nombre ?? $cliente->nombre, $devolucion->cliente_rtn ?? $cliente->rtn, false, null);
    $direccion = collect([$cliente->direccion, $cliente->municipio?->nombre, $cliente->municipio?->departamento?->nombre])->filter()->implode(', ');
    $emitida = ($devolucion->created_at ?? $devolucion->fecha)->copy()->locale('es')->isoFormat('DD/MM/YYYY hh:mm:ss a');

    $danado = $devolucion->items->every(fn (\App\Models\DevolucionItem $item): bool => $item->danado);
    $motivo = $devolucion->motivo ?? match (true) {
        $devolucion->falto => 'Le faltó producto de su factura',
        $danado            => 'Devolución de producto dañado',
        default            => 'Devolución de producto',
    };
    $queSeLeDa = $credito ? 'Se le acredita lo que pagó' : 'Se le repone lo mismo en el próximo viaje (orden de cambio)';

    $descuento = round(array_sum(array_map(fn (\App\Domain\Devoluciones\RenglonNota $r): float => $r->descuento(), $renglones)), 2);
    // "CJ = caja, SQ = saco, UN = unidad": las medidas que salen, junto a G / E.
    $medidas = \App\Domain\Devoluciones\RenglonNota::leyenda($renglones);
    $exento = $devolucion->importe_exento;
    $gravado = $devolucion->importe_gravado;
@endphp
<!DOCTYPE html>
<html lang="es" translate="no">
<head>
    <meta charset="utf-8">
    <meta name="google" content="notranslate">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $titulo }}</title>
    <link rel="icon" href="{{ \App\Support\MarcaDelPanel::urlDelFavicon() }}">
    <style>
        @page { size: {{ $formato->pagina() }}; margin: 0; }
        * { box-sizing: border-box; }

        /* Papel continuo media carta (LX-350). */
        body {
            --alto: 5.5in; --margen-arriba: 0.25in; --margen-abajo: 0.2in; --margen-lado: 0.35in;
            --letra: 8.6pt; --chica: 7.8pt; --nota: 7.6pt; --titulo: 13.5pt; --numero: 9.6pt; --cai: 8.2pt; --total: 10pt; --firma: 0.3in; --sello: 1.55in;
        }
        /* Carta (impresora normal). */
        body.carta {
            --alto: 11in; --margen-arriba: 0.5in; --margen-abajo: 0.45in; --margen-lado: 0.45in;
            --letra: 9.4pt; --chica: 8.2pt; --nota: 8pt; --titulo: 15pt; --numero: 10.6pt; --cai: 8.8pt; --total: 11pt; --firma: 0.5in; --sello: 1.7in;
        }

        body { font-family: Arial, "Helvetica Neue", Helvetica, sans-serif; color: #000; margin: 0; background: #e5e7eb; font-size: var(--letra); line-height: 1.2; }
        .barra { max-width: 8.5in; margin: 16px auto 0; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; font-size: 14px; line-height: 1.3; }
        .barra .cuantos { margin-right: auto; color: #4b5563; }
        .barra button { font: inherit; padding: 8px 14px; border-radius: 6px; border: 1px solid #d1d5db; background: #fff; cursor: pointer; }
        .barra .principal { background: #111; color: #fff; border-color: #111; }
        .papel { display: inline-flex; align-items: center; margin-right: 8px; }
        .papel .que { color: #4b5563; margin-right: 8px; }
        .papel a { padding: 8px 12px; border: 1px solid #d1d5db; background: #fff; color: #111; text-decoration: none; }
        .papel a:first-of-type { border-radius: 6px 0 0 6px; }
        .papel a:last-of-type { border-radius: 0 6px 6px 0; border-left: 0; }
        .papel a.elegido { background: #111; color: #fff; border-color: #111; }
        body.previa .hoja { margin: 12px auto; }

        .hoja { position: relative; width: 8.5in; min-height: var(--alto); margin: 16px auto 24px; padding: var(--margen-arriba) var(--margen-lado) var(--margen-abajo); background: #fff; box-shadow: 0 1px 4px rgb(0 0 0 / 0.15); display: flex; flex-direction: column; }
        b, .etiqueta { font-weight: 700; }
        .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .nw { white-space: nowrap; }
        .chica { font-size: var(--chica); }

        /* Emisor al centro; a la derecha el documento con su sello (a la izquierda el mismo ancho, vacío). */
        .encabezado { display: grid; grid-template-columns: var(--sello) 1fr var(--sello); align-items: start; }
        .emisor { text-align: center; }
        .emisor h1 { margin: 0; font-size: var(--titulo); line-height: 1.15; }
        .renglon { display: flex; flex-wrap: wrap; justify-content: center; column-gap: 1.6em; }
        .comercial { font-weight: 700; letter-spacing: 0.08em; }
        .documento { text-align: right; }
        .documento .tipo { display: inline-block; border: 1.5px solid #000; padding: 1px 6px; font-weight: 800; letter-spacing: 0.06em; font-size: var(--numero); text-align: center; }
        .documento .sello { display: block; margin-top: 3px; font-weight: 800; font-size: var(--chica); letter-spacing: 0.02em; }

        /* Nota y cliente | CAI, fecha, devolución */
        .datos { display: grid; grid-template-columns: 1.08fr 1fr; gap: 0 2em; margin-top: 5px; }
        .datos .fila { display: grid; grid-template-columns: 6.6em 1fr; align-items: baseline; }
        .datos .derecha .fila { grid-template-columns: 7.2em 1fr; }
        .datos .numero { font-weight: 700; font-size: var(--numero); line-height: 1.1; }
        .datos .aparte { margin-left: 1.4em; white-space: nowrap; }
        .cai { white-space: nowrap; font-size: var(--cai); }

        /* La factura que la origina y el motivo (Art. 26, numerales 3 y 4). */
        .origen { margin-top: 4px; border: 1.5px solid #000; padding: 2px 6px; }
        .origen .fila { display: grid; grid-template-columns: 8.4em 1fr; align-items: baseline; }

        /* Detalle */
        table.detalle { width: 100%; border-collapse: collapse; margin-top: 5px; }
        .detalle th { font-weight: 700; text-align: left; padding: 2px 4px; border-top: 1.5px solid #000; border-bottom: 1.5px solid #000; white-space: nowrap; }
        .detalle td { padding: 0.5px 4px; vertical-align: top; line-height: 1.18; }
        .detalle th:first-child, .detalle td:first-child { padding-left: 1px; }
        .detalle .cant { width: 2.4em; text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .detalle .cant small { font-size: var(--nota); }
        .detalle .codigo { white-space: nowrap; font-variant-numeric: tabular-nums; letter-spacing: 0.03em; padding-left: 0.9em; padding-right: 0.9em; }
        .detalle .descripcion { width: 100%; }
        .detalle .letra { width: 1.4em; padding-left: 3px; padding-right: 1px; text-align: left; }
        .detalle tr { break-inside: avoid; }
        .detalle .nota { display: block; font-size: var(--nota); }
        .fin { display: flex; align-items: center; gap: 8px; margin: 3px 0.6in 0; font-size: var(--chica); }
        .fin::before, .fin::after { content: ""; flex: 1; border-top: 1px dashed #000; }

        /* Pie: letras y autorización | importes | totales; abajo las firmas de quien recibe. */
        .pie { margin-top: auto; padding-top: 4px; display: grid; grid-template-columns: 1fr auto auto; gap: 0 1.6em; align-items: end; break-inside: avoid; }
        .pie .fila { display: grid; grid-template-columns: auto 1fr; gap: 0 5px; }
        .pie .fila .etiqueta { white-space: nowrap; }
        .letras { margin: 1px 0 2px; font-weight: 700; }
        .totales { border-collapse: collapse; }
        .totales td { padding: 0; }
        .totales td.num { padding-left: 8px; min-width: 5.6em; }
        .totales .total td { font-weight: 800; font-size: var(--total); border-top: 1.5px solid #000; padding-top: 1px; }
        .firmas { display: grid; grid-template-columns: 1.3fr 1fr 1fr 1fr; gap: 0 1.4em; margin-top: var(--firma); break-inside: avoid; }
        .firmas div { text-align: center; border-top: 1px solid #000; padding-top: 1px; font-size: var(--chica); }
        .firmas .entrego { text-align: left; border-top: 0; align-self: end; }

        @media print {
            body { background: #fff; }
            .barra { display: none; }
            .hoja { width: auto; min-height: calc(var(--alto) - 0.06in); margin: 0; box-shadow: none; box-decoration-break: clone; -webkit-box-decoration-break: clone; }
        }
    </style>
</head>
<body class="{{ $formato->value }}{{ $previa ? ' previa' : '' }}">
@if ($previa)
    <script>
        // En el modal la hoja se achica si el cuadro es más angosto que la hoja (8.5 pulgadas).
        (() => {
            const ajustar = () => { document.body.style.zoom = Math.min(1, (document.documentElement.clientWidth - 16) / 816); };
            ajustar();
            addEventListener('resize', ajustar);
        })();
    </script>
@else
    <div class="barra">
        <span class="cuantos">{{ $titulo }}</span>
        @if ($enlaces !== [])
            <span class="papel">
                <span class="que">Papel:</span>
                @foreach (\App\Enums\FormatoFactura::cases() as $opcion)
                    <a href="{{ $enlaces[$opcion->value] ?? '#' }}" @class(['elegido' => $opcion === $formato])>{{ $opcion->corto() }}</a>
                @endforeach
            </span>
        @endif
        <button type="button" class="principal" onclick="window.print()">Imprimir</button>
    </div>
@endif

<div class="hoja">
    <div class="encabezado">
        <div></div>
        <div class="emisor">
            <h1>{{ $razon }}</h1>
            <div class="renglon">
                @if ($comercial)
                    <span class="comercial">{{ $comercial }}</span>
                @endif
                @if ($fiscales->rtn)
                    <span><b>RTN: {{ $fiscales->rtn }}</b></span>
                @endif
                @if ($fiscales->direccion)
                    <span>{{ $fiscales->direccion }}</span>
                @endif
                @if ($fiscales->telefono)
                    <span><b>Tel:</b> {{ $fiscales->telefono }}</span>
                @endif
                @if ($fiscales->correo)
                    <span><b>Correo:</b> {{ $fiscales->correo }}</span>
                @endif
            </div>
            <div class="renglon chica">
                <span><b>Establecimiento:</b> {{ $establecimiento }}</span>
            </div>
        </div>
        <div class="documento">
            <span class="tipo">{{ $documento }}</span>
            @unless ($nota)
                <span class="sello">SIN VALOR FISCAL</span>
            @endunless
        </div>
    </div>

    <div class="datos">
        <div>
            @if ($nota)
                <div class="fila"><span class="etiqueta">Nota de Crédito:</span><span class="numero">{{ $devolucion->nota_numero }}</span></div>
            @else
                <div class="fila"><span class="etiqueta">{{ $devolucion->falto ? 'Faltante:' : 'Devolución:' }}</span><span class="numero">{{ $devolucion->numero }}</span></div>
            @endif
            <div class="fila"><span class="etiqueta">Cliente:</span><span>{{ $receptor->nombre }}</span></div>
            @if ($receptor->entregarA !== null)
                <div class="fila"><span class="etiqueta">Negocio:</span><span>{{ $receptor->entregarA }}</span></div>
            @endif
            <div class="fila">
                <span class="etiqueta">Teléfono:</span>
                <span>{{ $cliente->telefono ?: '-' }}<span class="aparte"><b>R.T.N.:</b> {{ $receptor->documento ?? '-' }}</span></span>
            </div>
            <div class="fila"><span class="etiqueta">Dirección:</span><span>{{ $direccion ?: '-' }}</span></div>
        </div>
        <div class="derecha">
            @if ($nota)
                <div class="fila"><span class="etiqueta">C.A.I.:</span><span class="cai">{{ $devolucion->cai }}</span></div>
            @endif
            <div class="fila"><span class="etiqueta">Fecha:</span><span>{{ $emitida }}</span></div>
            <div class="fila"><span class="etiqueta">{{ $nota ? 'Devolución:' : 'Pedido:' }}</span><span>{{ $nota ? $devolucion->numero.' · ' : '' }}Pedido {{ $pedido->numero }}</span></div>
            <div class="fila"><span class="etiqueta">Vendedor:</span><span>{{ $pedido->vendedor->codigo ?: $pedido->vendedor->name }}</span></div>
            @if ($pedido->ruta)
                <div class="fila"><span class="etiqueta">Ruta:</span><span><b>{{ $pedido->ruta->codigo() }}</b></span></div>
            @endif
        </div>
    </div>

    <div class="origen">
        @if ($factura)
            <div class="fila">
                <span class="etiqueta">Factura que modifica:</span>
                <span><b class="nw">N° {{ $factura->numero }}</b> · <span class="nw">Emitida el {{ $factura->fecha_emision->format('d/m/Y') }}</span> · <span class="cai nw">C.A.I. {{ $factura->cai }}</span></span>
            </div>
        @endif
        <div class="fila"><span class="etiqueta">Motivo:</span><span>{{ $motivo }} · {{ $queSeLeDa }}</span></div>
    </div>

    <table class="detalle">
        <thead>
        <tr>
            <th class="cant">Bulto</th>
            <th class="cant">Unid.</th>
            <th class="codigo">Código</th>
            <th class="descripcion">Descripción del Producto</th>
            <th class="num">Precio Unit.</th>
            <th class="num">Desc.</th>
            <th class="num">I.S.V.</th>
            <th class="num">Total</th>
            <th class="letra"></th>
        </tr>
        </thead>
        <tbody>
        @foreach ($renglones as $renglon)
            <tr>
                <td class="cant">{{ $renglon->bulto() }}</td>
                <td class="cant">{{ $renglon->suelto() }}</td>
                <td class="codigo">{{ $renglon->producto()->codigo }}</td>
                <td class="descripcion">
                    {{ $renglon->producto()->descripcion }}
                    @foreach ($renglon->notas() as $linea)
                        <span class="nota">{{ $linea }}</span>
                    @endforeach
                </td>
                <td class="num">{{ number_format($renglon->precioUnidad(), 2) }}</td>
                <td class="num">{{ number_format($renglon->descuento(), 2) }}</td>
                <td class="num">{{ number_format($renglon->isv(), 2) }}</td>
                <td class="num">{{ number_format($renglon->total(), 2) }}</td>
                <td class="letra">{{ $renglon->gravado() ? 'G' : 'E' }}</td>
            </tr>
        @endforeach
        </tbody>
    </table>
    <div class="fin">Fin del Detalle de la {{ $nota ? 'Nota de Crédito' : 'Constancia' }} &nbsp;·&nbsp; G = gravado 15 %, E = exento @if ($medidas !== '') &nbsp;·&nbsp; {{ $medidas }} @endif</div>

    <div class="pie">
        <div>
            <div class="letras">Total: {{ \App\Support\NumeroALetras::lempiras($devolucion->total) }}</div>
            @if ($nota)
                <div class="fila chica"><span class="etiqueta">Rango Autorizado:</span><span>del <span class="nw">{{ $devolucion->rango_desde }}</span> al <span class="nw">{{ $devolucion->rango_hasta }}</span></span></div>
                <div class="fila chica"><span class="etiqueta">Fecha Límite de Emisión:</span><span>{{ $devolucion->fecha_limite?->format('d/m/Y') }}</span></div>
                <div class="chica"><b>Moneda: Lempiras (L.)</b> &nbsp;·&nbsp; Original: Cliente - Copia: Emisor</div>
            @else
                <div class="chica"><b>Documento interno, sin valor fiscal:</b> no sustituye a la nota de crédito.{{ $credito ? '' : ' La factura no cambia de valor.' }}</div>
            @endif
        </div>

        <table class="totales">
            <tr><td>Importe Exonerado:</td><td class="num">{{ number_format(0, 2) }}</td></tr>
            <tr><td>Importe Exento:</td><td class="num">{{ number_format($exento, 2) }}</td></tr>
            <tr><td>Importe Gravado 15%:</td><td class="num">{{ number_format($gravado, 2) }}</td></tr>
            <tr><td>Importe Gravado 18%:</td><td class="num">{{ number_format(0, 2) }}</td></tr>
        </table>

        <table class="totales">
            <tr><td>Sub Total:</td><td class="num">{{ number_format($exento + $gravado + $descuento, 2) }}</td></tr>
            <tr><td>Descuento:</td><td class="num">{{ number_format($descuento, 2) }}</td></tr>
            <tr><td>I.S.V. 15%:</td><td class="num">{{ number_format($devolucion->isv, 2) }}</td></tr>
            <tr><td>I.S.V. 18%:</td><td class="num">{{ number_format(0, 2) }}</td></tr>
            <tr class="total"><td>{{ $credito ? 'Total crédito: L.' : 'Valor: L.' }}</td><td class="num">{{ number_format($devolucion->total, 2) }}</td></tr>
        </table>
    </div>

    <div class="firmas">
        <div class="entrego"><b>Emitió:</b> {{ $devolucion->usuario?->name ?? '-' }}</div>
        <div>Nombre completo de quien recibe</div>
        <div>No. de Identidad</div>
        <div>Firma de recibido</div>
    </div>
</div>
</body>
</html>
