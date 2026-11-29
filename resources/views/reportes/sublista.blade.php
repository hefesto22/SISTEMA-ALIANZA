{{--
    Hoja tipo "sublista" (carta vertical), para tabular, alistar, cargar y
    verificar la entrega: arriba la empresa, el título, de qué es y cuándo se
    sacó, con una insignia a la derecha (el día, la ruta o el vendedor);
    debajo los totales en cuadros; luego el cuerpo ($parte) y, al final, la
    verificación (casillas) y las firmas. En papel cada hoja repite el
    encabezado de las tablas y lleva abajo la empresa y "Página X de Y".
    Abre sola la ventana de imprimir; con $embebido (el modal del panel) no
    lleva la barra de arriba ni la abre.
    Datos: $titulo, $empresa, $meta (de qué es: "Facturas del miércoles 18
    de noviembre de 2026 · SANTA ROSA DE COPÁN"), $insignia (y $insigniaSub),
    $kpis (list<array{0: etiqueta, 1: valor, 2?: 'total'|'regalo'}>), $parte y
    $d (el cuerpo y sus datos), $verificacion (list<string>), $firmas
    (list<string>), $usuario y $embebido.
    Controladores: App\Http\Controllers\SublistaController,
    App\Http\Controllers\HojaDeAlistoController.
--}}
@php
    $insigniaSub ??= null;
    $kpis ??= [];
    $verificacion ??= [];
    $firmas ??= [];
    $sacado = now()->format('d/m/Y H:i');
    $pie = $empresa.' · '.$titulo.' · '.$meta.' · Sacado el '.$sacado;
    // Para el pie de cada hoja impresa (CSS): sin comillas, barras ni "<" que corten el estilo.
    $pieCss = str_replace(['\\', '"', '<', "\n"], ['\\\\', '\\"', '\\3C ', ' '], $pie);
@endphp
<!DOCTYPE html>
<html lang="es" translate="no">
<head>
    <meta charset="utf-8">
    <meta name="google" content="notranslate">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $titulo }} · {{ $meta }}</title>
    <style>
        :root {
            --sl-azul: #1e3a5f; --sl-azul-claro: #e8eef6; --sl-verde: #15803d; --sl-verde-claro: #ecfdf3;
            --sl-texto: #111827; --sl-tenue: #6b7280; --sl-linea: #e5e7eb; --sl-zebra: #f8fafc;
        }
        * { box-sizing: border-box; }
        html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        body { margin: 0; font-family: Arial, "Helvetica Neue", Helvetica, sans-serif; color: var(--sl-texto); background: #eef0f3; font-size: 12.5px; line-height: 1.35; font-variant-numeric: tabular-nums; }

        .barra { position: sticky; top: 0; z-index: 5; display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; padding: 10px 20px; color: #fff; background: var(--sl-azul); }
        .barra .que { margin-right: auto; display: grid; gap: 1px; }
        .barra .que b { font-size: 15px; }
        .barra .que span { font-size: 12px; opacity: 0.85; }
        .barra button { font: inherit; font-weight: 700; padding: 8px 14px; border-radius: 6px; border: 0; cursor: pointer; }
        .barra .cerrar { color: #fff; background: rgb(255 255 255 / 0.15); }
        .barra .imprimir { color: #1f2937; background: #f5b335; }

        .hoja { width: 8.5in; max-width: 100%; margin: 20px auto 28px; padding: 0.55in 0.6in 0.5in; background: #fff; box-shadow: 0 1px 3px rgb(0 0 0 / 0.12), 0 10px 28px rgb(0 0 0 / 0.07); }

        /* Encabezado */
        .cabeza { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; padding-bottom: 12px; border-bottom: 3px solid var(--sl-azul); }
        .cabeza .empresa { margin: 0; font-size: 20px; font-weight: 700; letter-spacing: 0.01em; color: var(--sl-azul); }
        .cabeza h1 { margin: 2px 0 4px; font-size: 16px; font-weight: 700; }
        .cabeza .meta { font-size: 11.5px; color: var(--sl-tenue); }
        .insignia { flex: none; display: grid; justify-items: end; gap: 4px; text-align: right; }
        .insignia b { display: inline-block; padding: 6px 12px; border-radius: 6px; font-size: 15px; font-weight: 800; letter-spacing: 0.02em; color: #fff; background: var(--sl-azul); white-space: nowrap; }
        .insignia small { font-size: 10.5px; line-height: 1.35; color: var(--sl-tenue); max-width: 2.1in; }

        /* Totales en cuadros */
        .kpis { display: flex; gap: 10px; margin: 16px 0 18px; }
        .kpi { flex: 1 1 0; min-width: 0; padding: 9px 8px 10px; text-align: center; border: 1px solid var(--sl-linea); border-top: 3px solid var(--sl-azul); border-radius: 6px; background: #fbfcfe; }
        .kpi span { display: block; font-size: 9.5px; font-weight: 700; letter-spacing: 0.06em; text-transform: uppercase; color: var(--sl-tenue); }
        .kpi strong { display: block; margin-top: 3px; font-size: 19px; font-weight: 800; color: var(--sl-texto); white-space: nowrap; }
        .kpi.total { flex-grow: 1.6; border-top-color: var(--sl-verde); }
        .kpi.total strong { color: var(--sl-verde); }
        .kpi.regalo { border-top-color: var(--sl-verde); background: var(--sl-verde-claro); }

        /* Tablas */
        .seccion + .seccion, .regalos + .seccion { margin-top: 18px; }
        .seccion h2 { margin: 0 0 6px; display: flex; flex-wrap: wrap; align-items: baseline; gap: 2px 10px; font-size: 13.5px; color: var(--sl-azul); }
        .seccion h2 small { font-size: 11px; font-weight: 400; color: var(--sl-tenue); }
        table.sl { width: 100%; border-collapse: collapse; font-size: 11.5px; }
        .sl thead th { padding: 6px 6px; text-align: left; white-space: nowrap; font-size: 9.5px; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: #fff; background: var(--sl-azul); }
        .sl tbody td { padding: 5px 6px; vertical-align: top; border-bottom: 1px solid var(--sl-linea); }
        .sl tbody tr.fila:nth-child(even) td { background: var(--sl-zebra); }
        .sl tbody tr { break-inside: avoid; }
        .sl .n { text-align: right; white-space: nowrap; }
        .sl th.n { text-align: right; }
        .sl .c { text-align: center; }
        .sl th.c { text-align: center; }
        .sl .num { width: 1.6rem; color: #9ca3af; font-size: 10px; text-align: right; }
        .sl .cod { white-space: nowrap; font-family: "SFMono-Regular", Menlo, Consolas, "Liberation Mono", monospace; font-size: 10.5px; color: #4b5563; }
        .sl .fuerte { font-weight: 700; }
        .sl .tenue { font-size: 10.5px; color: #4b5563; }
        .sl .desc small { display: block; margin-top: 2px; font-size: 10px; line-height: 1.4; color: var(--sl-tenue); }
        .sl td.udc { width: 1%; white-space: nowrap; text-align: center; font-size: 10.5px; font-weight: 700; color: #374151; }
        .sl th.udc { text-align: center; }
        .sl .cant { width: 3.4rem; text-align: right; white-space: nowrap; font-size: 12.5px; font-weight: 700; }
        .sl .cant small { display: block; font-size: 9.5px; font-weight: 600; color: var(--sl-tenue); }
        .sl .dinero { width: 1%; text-align: right; white-space: nowrap; font-weight: 700; }
        .sl .escribir { width: 3.6rem; border-left: 1px dashed #cbd5e1; background: #fffdf5; }
        .sl tbody tr.fila:nth-child(even) td.escribir { background: #fdf9ec; }
        .sl .marca { width: 1.9rem; text-align: center; vertical-align: middle; }
        .casilla { display: inline-block; width: 13px; height: 13px; border: 1.5px solid #374151; border-radius: 2px; vertical-align: middle; }
        .sl tr.grupo td { padding: 7px 8px; font-size: 11.5px; font-weight: 700; color: var(--sl-azul); background: var(--sl-azul-claro) !important; border-left: 4px solid var(--sl-azul); border-bottom: 0; }
        .sl tr.grupo td span { float: right; }
        .sl tr.subtotal td { font-weight: 700; background: #f1f5f9 !important; border-bottom: 2px solid #cbd5e1; }
        .sl tfoot td { padding: 7px 6px; font-weight: 800; color: #fff; background: var(--sl-azul); }
        .sl tfoot td.n { font-size: 12.5px; }
        .sello { display: inline-block; padding: 1px 6px; border: 1px solid var(--sl-verde); border-radius: 4px; font-size: 9px; font-weight: 800; letter-spacing: 0.05em; color: var(--sl-verde); background: var(--sl-verde-claro); white-space: nowrap; }
        .nota { margin: 6px 0 0; font-size: 10.5px; color: var(--sl-tenue); }
        .vacio { padding: 36px 12px; text-align: center; color: var(--sl-tenue); border: 1px dashed #cbd5e1; border-radius: 6px; }

        /* Bonificaciones */
        .regalos { margin-top: 18px; padding: 12px 14px 12px; border: 2px solid #86efac; border-radius: 8px; background: #f7fdf9; break-inside: avoid; }
        .regalos h2 { margin: 0 0 8px; font-size: 12.5px; letter-spacing: 0.04em; text-transform: uppercase; color: var(--sl-verde); }
        .regalos .sl thead th { background: var(--sl-verde); }
        .regalos .sl tbody td { background: transparent !important; }
        .regalos .nota { color: #166534; }

        /* Verificación y firmas */
        .verificar { margin-top: 20px; padding: 14px 18px 16px; border: 1.5px solid #cbd5e1; border-radius: 8px; break-inside: avoid; }
        .verificar h2 { margin: 0 0 6px; padding-bottom: 6px; font-size: 12.5px; letter-spacing: 0.06em; text-transform: uppercase; color: var(--sl-azul); border-bottom: 1px solid var(--sl-linea); }
        .verificar ul { margin: 0; padding: 0; list-style: none; }
        .verificar li { display: flex; align-items: center; gap: 10px; padding: 6px 0; font-size: 12px; border-bottom: 1px dashed var(--sl-linea); }
        .verificar li:last-child { border-bottom: 0; }
        .firmas { display: grid; grid-template-columns: repeat(3, 1fr); gap: 28px; margin-top: 42px; }
        .firma { padding-top: 5px; text-align: center; font-size: 11px; color: #4b5563; border-top: 1px solid #374151; }

        .pie { margin-top: 18px; padding-top: 8px; text-align: center; font-size: 10px; color: #9ca3af; border-top: 1px solid var(--sl-linea); }

        @media screen and (max-width: 860px) {
            .hoja { margin: 0; padding: 20px 16px; box-shadow: none; }
            .cabeza { flex-direction: column; }
            .insignia { justify-items: start; text-align: left; }
            .sl-ancha { overflow-x: auto; }
            .firmas { grid-template-columns: 1fr; gap: 34px; }
            .kpis { flex-wrap: wrap; }
            .kpi { flex-basis: 40%; }
        }

        @page {
            size: letter portrait;
            margin: 0.45in 0.45in 0.55in;
            @bottom-left { content: "{!! $pieCss !!}"; font: 7.5pt Arial, sans-serif; color: #6b7280; }
            @bottom-right { content: "Página " counter(page) " de " counter(pages); font: 7.5pt Arial, sans-serif; color: #6b7280; }
        }

        @media print {
            body { background: #fff; font-size: 11px; }
            .barra, .pie { display: none; }
            .hoja { width: auto; margin: 0; padding: 0; box-shadow: none; }
            .kpi strong { font-size: 16px; }
            table.sl { font-size: 10.5px; }
            .sl thead { display: table-header-group; }
            .sl tfoot { display: table-row-group; }
            .seccion h2 { break-after: avoid; }
        }
    </style>
</head>
<body @class(['embebido' => $embebido ?? false])>
@unless ($embebido ?? false)
    <div class="barra">
        <div class="que">
            <b>{{ $titulo }}</b>
            <span>{{ $meta }} · Para el PDF, en la ventana de imprimir escoja «Guardar como PDF»</span>
        </div>
        <button type="button" class="cerrar" onclick="window.close()">Cerrar</button>
        <button type="button" class="imprimir" onclick="window.print()">Imprimir o guardar PDF</button>
    </div>
@endunless

<div class="hoja">
    <header class="cabeza">
        <div>
            <p class="empresa">{{ $empresa }}</p>
            <h1>{{ $titulo }}</h1>
            <div class="meta">{{ $meta }} · Sacado el {{ $sacado }} por {{ $usuario }}</div>
        </div>
        <div class="insignia">
            <b>{{ $insignia }}</b>
            @if (filled($insigniaSub))
                <small>{{ $insigniaSub }}</small>
            @endif
        </div>
    </header>

    @if ($kpis !== [])
        <div class="kpis">
            @foreach ($kpis as $kpi)
                <div @class(['kpi', 'total' => ($kpi[2] ?? null) === 'total', 'regalo' => ($kpi[2] ?? null) === 'regalo'])>
                    <span>{{ $kpi[0] }}</span>
                    <strong>{{ $kpi[1] }}</strong>
                </div>
            @endforeach
        </div>
    @endif

    @include($parte, ['d' => $d])

    @if ($verificacion !== [] || $firmas !== [])
        <section class="verificar">
            <h2>Verificación</h2>
            @if ($verificacion !== [])
                <ul>
                    @foreach ($verificacion as $punto)
                        <li><span class="casilla"></span>{{ $punto }}</li>
                    @endforeach
                </ul>
            @endif
            @if ($firmas !== [])
                <div class="firmas">
                    @foreach ($firmas as $firma)
                        <div class="firma">{{ $firma }}</div>
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    <div class="pie">{{ $pie }}</div>
</div>

@unless ($embebido ?? false)
    <script>
        window.addEventListener('load', () => setTimeout(() => window.print(), 400));
    </script>
@endunless
</body>
</html>
