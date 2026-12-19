{{--
    La factura en la Epson LX-350 (papel continuo media carta), como el
    Formato Hosana de Distribuidora Hozana: texto ESC/P directo a la
    impresora con QZ Tray (App\Domain\Facturacion\FacturaMatricial). En
    pantalla sale el mismo texto, forma por forma, con la letra y el
    renglón del tamaño de la impresora (12 cpi y 8 lpi).

    Mismos datos que pedidos/imprimir.blade.php (la de carta). El ESC/P va
    en #escp (base64): desde el panel lo manda a QZ Tray
    resources/views/filament/imprimir-hoja.blade.php; abierta en otra
    pestaña, el botón Imprimir. Si QZ Tray no responde, se imprime esta
    misma hoja con el diálogo del navegador.
--}}
@php
    $enlaces ??= [];
    $previa ??= false;
    $matricial = new \App\Domain\Facturacion\FacturaMatricial($fiscales, (bool) ($firmado ?? false));
    $medidas = $matricial->medidas();
    $hojas = [];

    foreach ($pedidos as $pedido) {
        foreach ($matricial->paginas($pedido) as $lineas) {
            $hojas[] = $lineas;
        }
    }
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
        @page { size: 8.5in 5.5in; margin: 0; }
        * { box-sizing: border-box; }
        body { margin: 0; background: #e5e7eb; color: #000; font-family: Arial, "Helvetica Neue", Helvetica, sans-serif; }
        .barra { max-width: 8.5in; margin: 16px auto 0; display: flex; flex-wrap: wrap; gap: 8px; align-items: center; font-size: 14px; line-height: 1.3; }
        .barra .cuantos { margin-right: auto; color: #4b5563; }
        .barra button, .barra .boton { font: inherit; padding: 8px 14px; border-radius: 6px; border: 1px solid #d1d5db; background: #fff; color: #111; cursor: pointer; text-decoration: none; }
        .barra .principal { background: #111; color: #fff; border-color: #111; }
        .barra .estado { width: 100%; color: #4b5563; font-size: 13px; }
        .papel { display: inline-flex; align-items: center; margin-right: 8px; }
        .papel .que { color: #4b5563; margin-right: 8px; }
        .papel a { padding: 8px 12px; border: 1px solid #d1d5db; background: #fff; color: #111; text-decoration: none; }
        .papel a:first-of-type { border-radius: 6px 0 0 6px; }
        .papel a:last-of-type { border-radius: 0 6px 6px 0; border-left: 0; }
        .papel a.elegido { background: #111; color: #fff; border-color: #111; }

        /* Una forma: 8.5 × 5.5 pulgadas; la letra mide lo mismo que en la impresora. */
        .hoja { width: 8.5in; height: 5.5in; margin: 16px auto 24px; padding: 0.2in 0 0 calc(0.25in + {{ $medidas['margen'] }}ch); background: #fff; box-shadow: 0 1px 4px rgb(0 0 0 / 0.15); overflow: hidden; font: 700 {{ $medidas['letra'] }}/{{ $medidas['renglon'] }} "Courier New", Courier, monospace; }
        .hoja pre { margin: 0; font: inherit; white-space: pre; }
        body.previa .hoja { margin: 12px auto; }

        @media print {
            body { background: #fff; }
            .barra { display: none; }
            .hoja { margin: 0; box-shadow: none; height: 5.45in; }
            .hoja + .hoja { break-before: page; }
        }
    </style>
</head>
<body class="matricial{{ $previa ? ' previa' : '' }}">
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
        <span class="cuantos">{{ $titulo }}{{ $pedidos->count() > 1 ? ', una tras otra' : '' }}</span>
        @if ($enlaces !== [])
            <span class="papel">
                <span class="que">Papel:</span>
                @foreach (\App\Enums\FormatoFactura::cases() as $opcion)
                    <a href="{{ $enlaces[$opcion->value] ?? '#' }}" title="{{ $opcion->getDescription() }}" @class(['elegido' => $opcion === $formato])>{{ $opcion->corto() }}</a>
                @endforeach
            </span>
        @endif
        <button type="button" onclick="window.close()">Cerrar</button>
        <a class="boton" id="prn" href="#" download="facturas.prn" title="Para mandarlo a la impresora sin QZ Tray">Descargar .prn</a>
        <button type="button" class="principal" id="imprimir">Imprimir en la LX-350</button>
        <span class="estado" id="estado">Sale directo en la LX-350 con QZ Tray; si no está abierto, con el diálogo de imprimir.</span>
    </div>
@endif

@foreach ($hojas as $lineas)
    <div class="hoja"><pre>{{ implode("\n", $lineas) }}</pre></div>
@endforeach

@unless ($previa)
    <script type="text/plain" id="escp" data-impresora="{{ config('escp.printer_name_hint') }}">{{ base64_encode($matricial->escp($hojas)) }}</script>
    @include('pedidos.partes.qz')
    <script>
        (() => {
            const datos = document.getElementById('escp');
            const estado = document.getElementById('estado');
            const base64 = datos.textContent.trim();

            const binario = atob(base64);
            const bytes = new Uint8Array(binario.length);

            for (let i = 0; i < binario.length; i++) {
                bytes[i] = binario.charCodeAt(i);
            }

            document.getElementById('prn').href = URL.createObjectURL(new Blob([bytes], { type: 'application/octet-stream' }));

            document.getElementById('imprimir').addEventListener('click', async (evento) => {
                const boton = evento.currentTarget;

                boton.disabled = true;
                estado.textContent = 'Conectando con QZ Tray…';

                try {
                    const impresora = await window.imprimirMatricial(base64, datos.dataset.impresora);

                    estado.textContent = 'Enviada a ' + impresora + '.';
                } catch (error) {
                    estado.textContent = 'QZ Tray no respondió (' + (error?.message ?? error) + '): se abrió el diálogo de imprimir.';
                    window.print();
                } finally {
                    boton.disabled = false;
                }
            });
        })();
    </script>
@endunless
</body>
</html>
