{{--
    Hoja tipo "sublista" (carta vertical) para tabular, cargar,
    cuadrar y verificar la entrega. Arriba el membrete (logo o iniciales,
    nombre, razón social, RTN, teléfono, correo y dirección) y, a la derecha,
    el folio del documento (MANIFIESTO · MAN-COP-00012); debajo una banda con
    el título y quién la sacó, la ficha (fecha, bodega, ruta…), los totales en
    cuadros, el cuerpo ($parte) y, al final, la verificación (casillas y
    observaciones) y las firmas. En papel cada hoja repite el encabezado de
    las tablas y lleva abajo el folio y "Página X de Y". Abre sola la ventana
    de imprimir; con $embebido (el modal del panel) no lleva la barra de
    arriba ni la abre.
    Datos: $titulo, $membrete (App\Domain\Reportes\Membrete::actual()),
    $documento (['etiqueta' => 'Manifiesto', 'numero' => 'MAN-COP-00012']),
    $ficha (list<array{0: etiqueta, 1: valor}>), $kpis (list<array{etiqueta,
    valor, nota?, tono?: 'total'|'regalo'|'alerta'}>), $parte y $d (el cuerpo
    y sus datos), $verificacion (list<string>), $firmas (list<string>),
    $usuario y $embebido.
    Controlador: App\Http\Controllers\ManifiestoController.
--}}
@php
    $ficha ??= [];
    $kpis ??= [];
    $verificacion ??= [];
    $firmas ??= [];
    $sacado = now()->format('d/m/Y H:i');
    $folio = $documento['etiqueta'].' '.$documento['numero'];
    $pie = $folio.' · '.$titulo.' · '.$membrete['nombre'];
    // Para el pie de cada hoja impresa (CSS): sin comillas, barras ni "<" que corten el estilo.
    $pieCss = str_replace(['\\', '"', '<', "\n"], ['\\\\', '\\"', '\\3C ', ' '], $pie);
@endphp
<!DOCTYPE html>
<html lang="es" translate="no">
<head>
    <meta charset="utf-8">
    <meta name="google" content="notranslate">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $titulo }} · {{ $folio }}</title>
    <link rel="icon" href="{{ \App\Support\MarcaDelPanel::urlDelFavicon() }}">
    <style>
        :root {
            --azul: #16324f; --azul-2: #22507a; --azul-claro: #e9f0f8; --oro: #c9973f;
            --verde: #157a3c; --verde-claro: #ecfaf1; --rojo: #b42318; --rojo-claro: #fef3f2;
            --texto: #0f172a; --tenue: #64748b; --suave: #94a3b8; --linea: #e2e8f0; --zebra: #f7f9fc;
            --mono: "SF Mono", SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace;
        }
        * { box-sizing: border-box; }
        html { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        body { margin: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; color: var(--texto); background: #e9edf2; font-size: 12px; line-height: 1.4; font-variant-numeric: tabular-nums; }

        .barra { position: sticky; top: 0; z-index: 5; display: flex; flex-wrap: wrap; align-items: center; gap: 8px 16px; padding: 10px 20px; color: #fff; background: var(--azul); }
        .barra .que { margin-right: auto; display: grid; gap: 1px; }
        .barra .que b { font-size: 15px; }
        .barra .que span { font-size: 12px; opacity: 0.85; }
        .barra button { font: inherit; font-weight: 700; padding: 8px 14px; border-radius: 6px; border: 0; cursor: pointer; }
        .barra .cerrar { color: #fff; background: rgb(255 255 255 / 0.15); }
        .barra .imprimir { color: #1f2937; background: #f5b335; }

        .hoja { width: 8.5in; max-width: 100%; margin: 20px auto 28px; padding: 0.5in 0.55in 0.45in; background: #fff; box-shadow: 0 1px 3px rgb(15 23 42 / 0.12), 0 12px 32px rgb(15 23 42 / 0.08); }

        /* Membrete y folio */
        .membrete { display: flex; align-items: stretch; justify-content: space-between; gap: 18px; }
        .emisor { display: flex; align-items: center; gap: 12px; min-width: 0; }
        .monograma { flex: none; display: grid; place-items: center; width: 52px; height: 52px; border-radius: 10px; font-size: 19px; font-weight: 800; letter-spacing: 0.02em; color: #fff; background: linear-gradient(135deg, var(--azul-2), var(--azul)); box-shadow: inset 0 -3px 0 var(--oro); }
        .logo { flex: none; max-width: 1.5in; max-height: 0.62in; object-fit: contain; }
        .emisor-datos { min-width: 0; display: grid; gap: 1px; }
        .emisor .nombre { font-size: 17px; font-weight: 800; letter-spacing: 0.01em; line-height: 1.2; color: var(--azul); }
        .emisor .razon { font-size: 10.5px; font-weight: 700; color: #334155; }
        .emisor .linea { font-size: 9.5px; line-height: 1.35; color: var(--tenue); }
        .folio { flex: none; align-self: flex-start; min-width: 1.85in; text-align: center; border: 1.5px solid var(--azul); border-radius: 7px; overflow: hidden; }
        .folio-etiqueta { padding: 4px 10px; font-size: 9.5px; font-weight: 800; letter-spacing: 0.16em; text-transform: uppercase; color: #fff; background: var(--azul); }
        .folio-numero { padding: 7px 12px 8px; font-family: var(--mono); font-size: 15px; font-weight: 700; letter-spacing: 0.02em; color: var(--azul); white-space: nowrap; }

        .banda { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: 2px 14px; margin-top: 14px; padding: 8px 14px; border-radius: 6px; color: #fff; background: linear-gradient(90deg, var(--azul), var(--azul-2)); border-bottom: 2px solid var(--oro); }
        .banda h1 { margin: 0; font-size: 14px; font-weight: 800; letter-spacing: 0.09em; text-transform: uppercase; }
        .banda span { font-size: 10px; opacity: 0.85; }

        .ficha { display: grid; grid-template-columns: repeat(var(--columnas, 4), minmax(0, 1fr)); margin: 10px 0 0; border: 1px solid var(--linea); border-radius: 6px; overflow: hidden; }
        .ficha div { min-width: 0; padding: 6px 10px 7px; border-left: 1px solid var(--linea); background: #fbfcfe; }
        .ficha div:first-child { border-left: 0; }
        .ficha dt { font-size: 8.5px; font-weight: 700; letter-spacing: 0.08em; text-transform: uppercase; color: var(--suave); }
        .ficha dd { margin: 1px 0 0; font-size: 11.5px; font-weight: 700; color: var(--texto); overflow-wrap: anywhere; }

        /* Totales en cuadros */
        .kpis { display: flex; gap: 8px; margin: 12px 0 16px; }
        .kpi { flex: 1 1 0; min-width: 0; padding: 8px 10px 9px; border: 1px solid var(--linea); border-radius: 7px; background: #fff; box-shadow: inset 0 3px 0 var(--azul-2); }
        .kpi span { display: block; font-size: 8.5px; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; color: var(--tenue); }
        .kpi strong { display: block; margin-top: 2px; font-size: 18px; font-weight: 800; line-height: 1.2; color: var(--texto); white-space: nowrap; }
        .kpi small { display: block; margin-top: 1px; font-size: 9.5px; color: var(--suave); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
        .kpi.total { flex-grow: 1.55; border-color: #bbe5cb; background: var(--verde-claro); box-shadow: inset 0 3px 0 var(--verde); }
        .kpi.total strong { color: var(--verde); }
        .kpi.regalo { border-color: #bbe5cb; box-shadow: inset 0 3px 0 var(--verde); }
        .kpi.regalo strong { color: var(--verde); }
        .kpi.alerta { border-color: #fecdca; background: var(--rojo-claro); box-shadow: inset 0 3px 0 var(--rojo); }
        .kpi.alerta strong { color: var(--rojo); }

        /* Secciones y tablas */
        .seccion + .seccion, .regalos + .seccion, .seccion + .cuadre { margin-top: 16px; }
        .seccion h2 { margin: 0 0 7px; display: flex; flex-wrap: wrap; align-items: baseline; gap: 2px 10px; padding-left: 9px; font-size: 12.5px; font-weight: 800; letter-spacing: 0.06em; text-transform: uppercase; color: var(--azul); border-left: 3px solid var(--oro); }
        .seccion h2 small { font-size: 10.5px; font-weight: 400; letter-spacing: 0; text-transform: none; color: var(--tenue); }
        table.sl { width: 100%; border-collapse: separate; border-spacing: 0; font-size: 11px; }
        .sl thead th { padding: 6px 7px; text-align: left; white-space: nowrap; font-size: 8.5px; font-weight: 800; letter-spacing: 0.07em; text-transform: uppercase; color: #fff; background: var(--azul); }
        .sl thead th:first-child { border-top-left-radius: 6px; }
        .sl thead th:last-child { border-top-right-radius: 6px; }
        .sl tbody td { padding: 5px 7px; vertical-align: top; border-bottom: 1px solid var(--linea); }
        .sl tbody tr.fila:nth-child(even) td { background: var(--zebra); }
        .sl tbody tr { break-inside: avoid; }
        .sl .n { text-align: right; white-space: nowrap; }
        .sl th.n { text-align: right; }
        .sl .c { text-align: center; }
        .sl th.c { text-align: center; }
        .sl .num { width: 1.6rem; color: var(--suave); font-size: 9.5px; text-align: right; }
        .sl .cod { white-space: nowrap; font-family: var(--mono); font-size: 10px; color: #475569; }
        .sl .fuerte { font-weight: 700; color: var(--texto); }
        .sl .tenue { font-size: 10px; color: #475569; }
        .sl .desc { font-weight: 600; }
        .sl .desc small { display: block; margin-top: 1px; font-size: 9.5px; font-weight: 400; line-height: 1.4; color: var(--tenue); }
        .sl td.udc { width: 1%; white-space: nowrap; text-align: center; font-size: 10px; font-weight: 700; color: var(--azul-2); }
        .sl th.udc { text-align: center; }
        .sl .cant { width: 3.4rem; text-align: right; white-space: nowrap; font-size: 12px; font-weight: 800; }
        .sl .cant small { display: block; font-size: 9px; font-weight: 600; color: var(--tenue); }
        .sl .dinero { width: 1%; text-align: right; white-space: nowrap; font-weight: 700; }
        .sl .escribir { width: 3.6rem; border-left: 1px dashed #cbd5e1; background: #fffcf3; }
        .sl tbody tr.fila:nth-child(even) td.escribir { background: #fdf7e7; }
        .sl .marca { width: 1.9rem; text-align: center; vertical-align: middle; }
        .casilla { display: inline-block; width: 12px; height: 12px; border: 1.5px solid #334155; border-radius: 2.5px; vertical-align: middle; }
        .sl tr.grupo td { padding: 6px 9px; font-size: 10.5px; font-weight: 800; letter-spacing: 0.02em; color: var(--azul); background: var(--azul-claro) !important; border-left: 4px solid var(--azul-2); border-bottom: 1px solid #c9d8ea; }
        .sl tr.grupo td span { float: right; font-weight: 700; }
        .sl tr.subtotal td { font-weight: 800; color: var(--azul); background: #f1f5f9 !important; border-bottom: 2px solid #cbd5e1; }
        .sl tfoot td { padding: 7px 7px; font-weight: 800; color: #fff; background: var(--azul); }
        .sl tfoot td:first-child { border-bottom-left-radius: 6px; }
        .sl tfoot td:last-child { border-bottom-right-radius: 6px; }
        .sl tfoot td.n { font-size: 12px; }
        .sello { display: inline-block; padding: 1px 6px; border: 1px solid #86d3a4; border-radius: 4px; font-size: 8.5px; font-weight: 800; letter-spacing: 0.05em; color: var(--verde); background: var(--verde-claro); white-space: nowrap; }
        .sello.anulada { border-color: #fda29b; color: var(--rojo); background: var(--rojo-claro); }
        .nota { margin: 6px 0 0; font-size: 10px; color: var(--tenue); }
        .vacio { padding: 34px 12px; text-align: center; color: var(--tenue); border: 1px dashed #cbd5e1; border-radius: 7px; }

        /* Bonificaciones */
        .regalos { margin-top: 16px; padding: 11px 13px 11px; border: 1px solid #a6dfbb; border-left: 4px solid var(--verde); border-radius: 7px; background: #f6fcf8; break-inside: avoid; }
        .regalos h2 { margin: 0 0 8px; font-size: 11.5px; font-weight: 800; letter-spacing: 0.06em; text-transform: uppercase; color: var(--verde); }
        .regalos .sl thead th { background: var(--verde); }
        .regalos .sl tbody td { background: transparent !important; }
        .regalos .nota { color: #166534; }

        /* Verificación, observaciones y firmas */
        .verificar { margin-top: 18px; padding: 12px 16px 16px; border: 1px solid #cbd5e1; border-radius: 8px; break-inside: avoid; }
        .verificar h2 { margin: 0 0 6px; padding-bottom: 6px; font-size: 11.5px; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; color: var(--azul); border-bottom: 1px solid var(--linea); }
        .verificar-cuerpo { display: grid; grid-template-columns: 1.15fr 1fr; gap: 18px; }
        .verificar ul { margin: 0; padding: 0; list-style: none; }
        .verificar li { display: flex; align-items: center; gap: 9px; padding: 5px 0; font-size: 11px; border-bottom: 1px dashed var(--linea); }
        .verificar li:last-child { border-bottom: 0; }
        .observaciones { display: grid; align-content: start; gap: 0; }
        .observaciones b { font-size: 8.5px; font-weight: 800; letter-spacing: 0.08em; text-transform: uppercase; color: var(--tenue); }
        .observaciones i { display: block; height: 22px; border-bottom: 1px solid #cbd5e1; }
        .firmas { display: grid; grid-template-columns: repeat(3, 1fr); gap: 26px; margin-top: 40px; }
        .firma { padding-top: 5px; text-align: center; font-size: 10px; color: #475569; border-top: 1px solid #334155; }

        .pie { display: flex; justify-content: space-between; gap: 12px; margin-top: 16px; padding-top: 7px; font-size: 9.5px; color: var(--suave); border-top: 1px solid var(--linea); }

        @media screen and (max-width: 860px) {
            .hoja { margin: 0; padding: 20px 16px; box-shadow: none; }
            .membrete { flex-direction: column; }
            .folio { align-self: stretch; }
            .ficha { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .ficha div:nth-child(3) { border-left: 0; }
            .ficha div:nth-child(n+3) { border-top: 1px solid var(--linea); }
            .sl-ancha { overflow-x: auto; }
            .verificar-cuerpo { grid-template-columns: 1fr; }
            .firmas { grid-template-columns: 1fr; gap: 34px; }
            .kpis { flex-wrap: wrap; }
            .kpi { flex-basis: 40%; }
            .pie { flex-direction: column; }
        }

        @page {
            size: letter portrait;
            margin: 0.42in 0.45in 0.55in;
            @bottom-left { content: "{!! $pieCss !!}"; font: 7.5pt Arial, sans-serif; color: #64748b; }
            @bottom-right { content: "Página " counter(page) " de " counter(pages); font: 7.5pt Arial, sans-serif; color: #64748b; }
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
            <b>{{ $titulo }} · {{ $folio }}</b>
            <span>Para el PDF, en la ventana de imprimir escoja «Guardar como PDF»</span>
        </div>
        <button type="button" class="cerrar" onclick="window.close()">Cerrar</button>
        <button type="button" class="imprimir" onclick="window.print()">Imprimir o guardar PDF</button>
    </div>
@endunless

<div class="hoja">
    <header class="membrete">
        <div class="emisor">
            @if (filled($membrete['logo']))
                <img class="logo" src="{{ $membrete['logo'] }}" alt="{{ $membrete['nombre'] }}">
            @else
                <div class="monograma" aria-hidden="true">{{ $membrete['iniciales'] }}</div>
            @endif
            <div class="emisor-datos">
                <div class="nombre">{{ $membrete['nombre'] }}</div>
                @if (filled($membrete['razon']))
                    <div class="razon">{{ $membrete['razon'] }}</div>
                @endif
                @if (filled($membrete['contacto']))
                    <div class="linea">{{ $membrete['contacto'] }}</div>
                @endif
                @if (filled($membrete['direccion']))
                    <div class="linea">{{ $membrete['direccion'] }}</div>
                @endif
            </div>
        </div>
        <div class="folio">
            <div class="folio-etiqueta">{{ $documento['etiqueta'] }}</div>
            <div class="folio-numero">{{ $documento['numero'] }}</div>
        </div>
    </header>

    <div class="banda">
        <h1>{{ $titulo }}</h1>
        <span>Sacado el {{ $sacado }} por {{ $usuario }}</span>
    </div>

    @if ($ficha !== [])
        <dl class="ficha" style="--columnas: {{ count($ficha) }}">
            @foreach ($ficha as [$etiqueta, $valor])
                <div>
                    <dt>{{ $etiqueta }}</dt>
                    <dd>{{ $valor }}</dd>
                </div>
            @endforeach
        </dl>
    @endif

    @if ($kpis !== [])
        <div class="kpis">
            @foreach ($kpis as $kpi)
                <div @class(['kpi', (string) ($kpi['tono'] ?? '') => filled($kpi['tono'] ?? null)])>
                    <span>{{ $kpi['etiqueta'] }}</span>
                    <strong>{{ $kpi['valor'] }}</strong>
                    @if (filled($kpi['nota'] ?? null))
                        <small>{{ $kpi['nota'] }}</small>
                    @endif
                </div>
            @endforeach
        </div>
    @endif

    @include($parte, ['d' => $d])

    @if ($verificacion !== [] || $firmas !== [])
        <section class="verificar">
            <h2>Verificación</h2>
            <div class="verificar-cuerpo">
                <ul>
                    @foreach ($verificacion as $punto)
                        <li><span class="casilla"></span>{{ $punto }}</li>
                    @endforeach
                </ul>
                <div class="observaciones">
                    <b>Observaciones</b>
                    <i></i><i></i><i></i><i></i>
                </div>
            </div>
            @if ($firmas !== [])
                <div class="firmas">
                    @foreach ($firmas as $firma)
                        <div class="firma">{{ $firma }}</div>
                    @endforeach
                </div>
            @endif
        </section>
    @endif

    <div class="pie">
        <span>{{ $pie }}</span>
        <span>Sacado el {{ $sacado }}</span>
    </div>
</div>

@unless ($embebido ?? false)
    <script>
        window.addEventListener('load', () => setTimeout(() => window.print(), 400));
    </script>
@endunless
</body>
</html>
