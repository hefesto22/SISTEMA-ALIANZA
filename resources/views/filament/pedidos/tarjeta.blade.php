{{--
    Un pedido en la lista "Uno por uno", en una fila (diseño compacto del
    2026-12-09, canvas «Pedidos compacto»): el cliente y su estado; el número,
    el manifiesto, el código del cliente y el municipio (y la factura); el
    vendedor y hace cuánto; el total y los productos. Los botones y la casilla
    para marcar los pone la tabla. Arriba, la fila de títulos es la de la
    casilla "marcar todos" de Filament.
    En el celular (canvas «Pedidos · en el celular»): el cliente y el total; el
    número, el manifiesto y el municipio con los productos; quién y cuándo
    (al vendedor no le sale: es él y el día va arriba); y el estado con los
    botones chicos a la derecha (encima del renglón del estado).
    Columna: App\Filament\Resources\Pedidos\Tables\PedidosTable (ViewColumn "tarjeta").
--}}
@php
    /** @var \App\Models\Pedido $pedido */
    $pedido = $getRecord();
    $cliente = $pedido->cliente;
    // Sin los regalos de promoción (PedidoResource cuenta solo lo que se cobra).
    $lineas = (int) ($pedido->items_count ?? $pedido->items()->where('bonificacion', false)->count());
    $esVendedor = \App\Filament\Support\Acceso::esVendedor();
    // El vendedor no ve el manifiesto (es de bodega); en el celular tampoco sale el código del cliente.
    $manifiesto = $esVendedor ? null : $pedido->manifiesto?->codigo;
    $municipio = $cliente->municipio?->nombre;
    $factura = $pedido->factura;
    // Ya se entregó (se liquidó su manifiesto, o una carga de antes): la pestaña Liquidado.
    $entrega = $pedido->estado === \App\Enums\EstadoPedido::Impreso ? $factura?->cargaActual() : null;
    $entregado = $entrega !== null && $entrega->estado === \App\Enums\EntregaFactura::Entregada ? $entrega : null;
    $porSustituir = $pedido->esReimpresion() ? $pedido->facturaPorSustituir() : null;
    // Al vendedor no le sale quién: es él.
    $quien = $esVendedor ? null : collect([$pedido->vendedor->codigo, $pedido->vendedor->name])->filter()->implode(' · ');
@endphp

@once
    <style>
        /* En oscuro el tema shadcn cambia gray-500/600/700: el texto tenue usa gray-400 ahí. */
        .pedidos-filas { --pf-espacio: 0.875rem; --pf-casilla: 1rem; --pf-quien: 9.5rem; --pf-total: 7rem; --pf-acciones: 14.5rem; }
        .pt { --pt-tenue: var(--gray-500); --pt-borde: var(--gray-200); display: grid; grid-template-columns: minmax(0, 1fr) auto; grid-template-areas: "principal principal" "quien total"; gap: 0.55rem 0.75rem; width: 100%; min-width: 0; text-align: start; white-space: normal; }
        .dark .pt { --pt-tenue: var(--gray-400); --pt-borde: rgb(255 255 255 / 0.1); }
        .pt-principal { grid-area: principal; min-width: 0; display: grid; gap: 0.2rem; }
        .pt-linea { display: flex; flex-wrap: wrap; align-items: center; gap: 0.4rem; }
        .pt-marcas { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 0.4rem; }
        .pt-cliente { font-size: 0.92rem; font-weight: 700; line-height: 1.3; letter-spacing: 0.01em; overflow-wrap: anywhere; }
        .pt-pill { font-size: 0.7rem; font-weight: 600; line-height: 1.4; padding: 0.05rem 0.45rem; border-radius: 0.375rem; border: 1px solid; white-space: nowrap; }
        .pt-pill.pendiente { color: var(--warning-700); border-color: color-mix(in oklab, var(--warning-500) 45%, transparent); background: color-mix(in oklab, var(--warning-500) 12%, transparent); }
        .pt-pill.por_imprimir { color: var(--info-700); border-color: color-mix(in oklab, var(--info-500) 45%, transparent); background: color-mix(in oklab, var(--info-500) 12%, transparent); }
        .pt-pill.reimprimir { color: var(--primary-700); border-color: color-mix(in oklab, var(--primary-500) 55%, transparent); background: color-mix(in oklab, var(--primary-500) 14%, transparent); }
        .pt-pill.impreso { color: var(--success-700); border-color: color-mix(in oklab, var(--success-500) 45%, transparent); background: color-mix(in oklab, var(--success-500) 12%, transparent); }
        .pt-pill.cargado { color: var(--primary-700); border-color: color-mix(in oklab, var(--primary-500) 45%, transparent); background: color-mix(in oklab, var(--primary-500) 12%, transparent); }
        .pt-pill.anulado { color: var(--pt-tenue); border-color: var(--pt-borde); background: color-mix(in oklab, var(--gray-400) 12%, transparent); }
        .pt-pill.fuera { color: var(--danger-700); border-color: color-mix(in oklab, var(--danger-500) 45%, transparent); background: color-mix(in oklab, var(--danger-500) 10%, transparent); }
        .pt-pill.credito { color: var(--warning-700); border-color: color-mix(in oklab, var(--warning-500) 55%, transparent); background: color-mix(in oklab, var(--warning-500) 16%, transparent); }
        .dark .pt-pill.pendiente, .dark .pt-pill.credito { color: var(--warning-400); }
        .dark .pt-pill.por_imprimir { color: var(--info-400); }
        .dark .pt-pill.reimprimir, .dark .pt-pill.cargado { color: var(--primary-400); }
        .dark .pt-pill.impreso { color: var(--success-400); }
        .dark .pt-pill.fuera { color: var(--danger-400); }
        .pt-codigo { font-size: 0.78rem; line-height: 1.45; color: var(--pt-tenue); font-variant-numeric: tabular-nums; overflow-wrap: anywhere; }
        .pt-numero { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace; font-weight: 600; color: var(--gray-700); }
        .dark .pt-numero { color: var(--gray-300); }
        .pt-codigo.pt-anulada { color: var(--danger-600); font-weight: 600; }
        .dark .pt-codigo.pt-anulada { color: var(--danger-400); }
        .pt-quien { grid-area: quien; min-width: 0; display: grid; justify-items: start; align-content: center; gap: 0.2rem; }
        .pt-chip { max-width: 100%; font-size: 0.72rem; font-weight: 600; padding: 0.1rem 0.5rem; border-radius: 0.375rem; color: var(--primary-600); border: 1px solid color-mix(in oklab, var(--primary-500) 40%, transparent); background: color-mix(in oklab, var(--primary-500) 10%, transparent); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; box-sizing: border-box; }
        .dark .pt-chip { color: var(--primary-400); }
        .pt-tiempo { font-size: 0.74rem; color: var(--pt-tenue); white-space: nowrap; }
        .pt-total { grid-area: total; align-self: center; text-align: end; }
        .pt-monto { font-size: 0.95rem; font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .pt-monto.anulado { text-decoration: line-through; color: var(--pt-tenue); }
        .pt-lineas { font-size: 0.74rem; color: var(--pt-tenue); white-space: nowrap; }

        /* La fila no se estira con los textos largos. */
        .pedidos-filas .fi-ta-record-content-ctn,
        .pedidos-filas .fi-ta-record-content-ctn > div,
        .pedidos-filas .fi-ta-record-content,
        .pedidos-filas .fi-ta-record-content .fi-ta-col { min-width: 0; max-width: 100%; }
        .pedidos-filas .fi-ta-record-content .fi-ta-col { width: 100%; }

        /* Los días del vendedor (PedidosTable::porDia): el día a la izquierda, cuántos y cuánto a la derecha. */
        .pedidos-filas .fi-ta-group-header { padding: 0.45rem 1rem; }
        .pedidos-filas .fi-ta-group-header > div { display: flex; flex: 1; align-items: baseline; justify-content: space-between; gap: 0.75rem; }
        .pedidos-filas .fi-ta-group-heading { font-size: 0.68rem; font-weight: 700; letter-spacing: 0.07em; text-transform: uppercase; color: var(--gray-500); }
        .pedidos-filas .fi-ta-group-description { font-size: 0.75rem; font-weight: 600; color: var(--gray-500); white-space: nowrap; font-variant-numeric: tabular-nums; }
        .dark .pedidos-filas .fi-ta-group-heading, .dark .pedidos-filas .fi-ta-group-description { color: var(--gray-400); }

        /* Celular (canvas «Pedidos · en el celular»): renglones cortos; el estado abajo con los botones chicos a su derecha. */
        @media (max-width: 767px) {
            .pedidos-filas { --pf-reserva: 12.5rem; }
            .pedidos-filas.pf-vendedor { --pf-reserva: 8.5rem; }
            .pt { grid-template-columns: minmax(0, 1fr) auto; grid-template-areas: "cliente monto" "codigo lineas" "factura factura" "quien quien" "marcas marcas"; column-gap: 0.625rem; row-gap: 0; }
            .pt-principal, .pt-linea, .pt-total { display: contents; }
            .pt-cliente { grid-area: cliente; min-width: 0; font-size: 0.92rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; overflow-wrap: normal; }
            .pt-monto { grid-area: monto; align-self: baseline; }
            .pt-codigo { grid-area: codigo; min-width: 0; margin-top: 0.15rem; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; overflow-wrap: normal; }
            .pt-codigo .pt-cli { display: none; }
            .pt-lineas { grid-area: lineas; margin-top: 0.15rem; align-self: baseline; text-align: end; }
            .pt-codigo.pt-factura { grid-area: factura; margin-top: 0.1rem; }
            .pt-quien { grid-area: quien; min-width: 0; margin-top: 0.15rem; display: flex; align-items: baseline; gap: 0.3rem; }
            .pt-quien .pt-chip { min-width: 0; padding: 0; border: 0; background: none; color: var(--pt-tenue); font-size: 0.75rem; font-weight: 400; }
            .dark .pt-quien .pt-chip { color: var(--pt-tenue); }
            .pt-quien .pt-chip + .pt-tiempo::before { content: '· '; }
            .pf-vendedor .pt-quien { display: none; }
            .pt-marcas { grid-area: marcas; margin-top: 0.55rem; min-height: 1.875rem; padding-inline-end: var(--pf-reserva); }

            .pedidos-filas .fi-ta-content:not(.fi-ta-content-grid) .fi-ta-record .fi-ta-record-content-ctn { gap: 0; padding-block: 0.75rem; }
            /* Los botones suben al renglón del estado; lo de al lado se sigue tocando. */
            .pedidos-filas .fi-ta-record .fi-ta-actions { margin-top: -1.875rem; align-self: flex-end; justify-content: flex-end; flex-wrap: nowrap; gap: 0.375rem; pointer-events: none; }
            .pedidos-filas .fi-ta-record .fi-ta-actions > * { pointer-events: auto; }
            .pedidos-filas .fi-ta-record .fi-ta-actions .fi-btn { min-height: 1.875rem; height: 1.875rem; padding: 0 0.65rem; gap: 0.3rem; font-size: 0.8rem; }
            .pedidos-filas .fi-ta-record .fi-ta-actions .fi-icon-btn { width: 1.875rem; height: 1.875rem; }
            /* Ver: a bodega solo el ojo; al vendedor no le sale (toca el renglón). */
            .pedidos-filas .fi-ta-record .fi-ta-actions .pf-ver { width: 1.875rem; padding: 0; gap: 0; font-size: 0; justify-content: center; }
            .pedidos-filas.pf-vendedor .fi-ta-record .fi-ta-actions .pf-ver { display: none; }
            .pedidos-filas .fi-ta-content-header::after { content: 'Marcar todos'; font-size: 0.85rem; color: var(--gray-500); }
            .dark .pedidos-filas .fi-ta-content-header::after { color: var(--gray-400); }
        }

        /* Computadora: una fila por pedido, con los botones a la derecha y los títulos arriba. */
        @media (min-width: 768px) {
            .pt { grid-template-columns: minmax(0, 1fr) var(--pf-quien) var(--pf-total); grid-template-areas: "principal quien total"; column-gap: var(--pf-espacio); }
            .pt-codigo { overflow-wrap: normal; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
            .pedidos-filas .fi-ta-content:not(.fi-ta-content-grid) .fi-ta-record { gap: var(--pf-espacio); padding-inline: 1rem; }
            .pedidos-filas .fi-ta-record .fi-ta-record-checkbox { margin: 0; }
            .pedidos-filas .fi-ta-content:not(.fi-ta-content-grid) .fi-ta-record .fi-ta-record-content-ctn { display: grid; grid-template-columns: minmax(0, 1fr) var(--pf-acciones); align-items: center; column-gap: var(--pf-espacio); padding-block: 0.7rem; }
            .pedidos-filas .fi-ta-content:not(.fi-ta-content-grid) .fi-ta-record .fi-ta-record-content,
            .pedidos-filas .fi-ta-content:not(.fi-ta-content-grid) .fi-ta-record .fi-ta-actions { padding-inline: 0; }
            .pedidos-filas .fi-ta-record .fi-ta-actions { justify-content: flex-end; flex-wrap: nowrap; gap: 0.375rem; }
            /* La que no se puede marcar deja el lugar de la casilla, para que todo quede alineado. */
            .pedidos-filas .fi-ta-content-ctn:has(.fi-ta-content-header) .fi-ta-record:not(.fi-ta-record-with-content-prefix) { padding-inline-start: calc(1rem + var(--pf-casilla) + var(--pf-espacio)); }
            .pedidos-filas .fi-ta-content-header { display: grid; grid-template-columns: var(--pf-casilla) minmax(0, 1fr) var(--pf-quien) var(--pf-total) var(--pf-acciones); column-gap: var(--pf-espacio); align-items: center; padding: 0.45rem 1rem; font-size: 0.68rem; font-weight: 600; letter-spacing: 0.06em; text-transform: uppercase; color: var(--gray-500); }
            .dark .pedidos-filas .fi-ta-content-header { color: var(--gray-400); }
            .pedidos-filas .fi-ta-content-header .fi-ta-page-checkbox { grid-column: 1; grid-row: 1; margin: 0; }
            .pedidos-filas .fi-ta-content-header::before { content: 'Cliente · pedido'; grid-column: 2; grid-row: 1; }
            /* "Vendedor · hace" a la izquierda de su columna y "Total" a la derecha de la suya. Los espacios
               de adentro son U+2004: al justificar solo se estiran el espacio y el U+00A0. */
            .pedidos-filas .fi-ta-content-header::after { content: 'Vendedor\2004·\2004hace Total'; grid-column: 3 / 5; grid-row: 1; white-space: nowrap; text-align: justify; text-align-last: justify; }
        }
    </style>
@endonce

<div class="pt">
    <div class="pt-principal">
        <div class="pt-linea">
            <span class="pt-cliente">{{ $cliente->nombre }}</span>
            <span class="pt-marcas">
                @if ($pedido->esReimpresion())
                    <span class="pt-pill reimprimir" title="Se corrigió después de impreso{{ $pedido->corregido_at ? ' · '.$pedido->corregido_at->format('d/m/Y H:i') : '' }}{{ $porSustituir ? '. Sale factura nueva; retire la N° '.$porSustituir->numero.' (anulada).' : '' }}">Por reimprimir</span>
                @elseif ($pedido->estado === \App\Enums\EstadoPedido::Impreso && $pedido->se_lo_lleva)
                    <span class="pt-pill cargado" title="Venta en bodega: el cliente se lo llevó (no va en camión)">Se lo llevó</span>
                @elseif ($entregado !== null)
                    <span class="pt-pill cargado" title="Entregado · liquidación {{ $entregado->carga->nombre() }}{{ $entregado->carga->liquidada_at ? ' · '.$entregado->carga->liquidada_at->format('d/m/Y') : '' }}">Liquidado</span>
                @elseif ($pedido->estado === \App\Enums\EstadoPedido::Impreso)
                    <span class="pt-pill impreso" title="{{ $pedido->impreso_at?->format('d/m/Y H:i') }}">Impreso{{ $pedido->impresiones > 1 ? ' · '.$pedido->impresiones.' veces' : '' }}</span>
                @else
                    <span class="pt-pill {{ $pedido->estado->value }}">{{ $pedido->estado->getLabel() }}</span>
                @endif

                @if ($pedido->fuera_de_ruta)
                    <span class="pt-pill fuera" title="{{ $pedido->motivo_fuera_ruta }}">Fuera de ruta</span>
                @endif

                @if ($pedido->a_credito)
                    <span class="pt-pill credito" title="Venta a crédito: {{ \App\Domain\Creditos\CuentaDelCliente::PLAZO }} días para pagar{{ $factura?->vence_el ? ' · vence el '.$factura->vence_el->format('d/m/Y') : '' }}">Crédito</span>
                @endif

                @if ($pedido->bonificacion_extra)
                    <span class="pt-pill por_imprimir" title="Bonificación extra: todo sale en L 0.00">Bonificación extra</span>
                @endif

                @if ($pedido->en_bodega)
                    <span class="pt-pill por_imprimir" title="La vendió un usuario de bodega{{ $pedido->descuento_mayoreo > 0 ? ' con '.lempiras($pedido->descuento_mayoreo).' de descuento' : '' }}">En bodega</span>
                @endif
            </span>
        </div>

        <div class="pt-codigo"><span class="pt-numero">{{ $pedido->numero }}</span>@if ($manifiesto)<span class="pt-man"> · {{ $manifiesto }}</span>@endif<span class="pt-cli"> · {{ $cliente->codigo }}</span>@if ($municipio)<span> · {{ $municipio }}</span>@endif</div>

        @if ($factura)
            <div class="pt-codigo pt-factura">Factura {{ $factura->numero }}</div>
        @elseif ($porSustituir)
            <div class="pt-codigo pt-factura pt-anulada">Factura {{ $porSustituir->numero }} anulada: retirarla</div>
        @endif
    </div>

    <div class="pt-quien">
        @if ($quien !== null)
            <span class="pt-chip" title="{{ $quien }}">{{ $quien }}</span>
        @endif
        <span class="pt-tiempo" title="{{ $pedido->created_at?->format('d/m/Y H:i') }}">{{ $pedido->created_at?->diffForHumans() }}</span>
    </div>

    <div class="pt-total">
        <div @class(['pt-monto', 'anulado' => $pedido->estado === \App\Enums\EstadoPedido::Anulado])>{{ lempiras($pedido->total) }}</div>
        <div class="pt-lineas">{{ $lineas }} {{ $lineas === 1 ? 'producto' : 'productos' }}</div>
    </div>
</div>
