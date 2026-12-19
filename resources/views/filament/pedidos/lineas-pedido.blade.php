{{--
    Productos de la preventa como lista tipo carrito (App\Filament\Schemas\Components\LineasPedido)
    y, abajo, la barra con el total y Guardar.

    Todo lo de la lista pasa en el teléfono (Alpine): agregar, presentación,
    − y +, quitar. Al servidor solo van la búsqueda, el total con promociones
    (cuando se deja de tocar), el último pedido del cliente y Guardar.

    Cada producto es una sola fila corta (lo que lleva en cada presentación,
    "2 CJ12 + 3 UN", nombre, subtotal); al tocarla se abre con un − y + por
    cada presentación que se vende. Por dentro es una línea por presentación,
    como las ve bodega. El que se acaba de agregar queda abierto (con 1 en la
    presentación más chica).
    El buscador se queda arriba al bajar por la lista. Los estilos van aquí
    mismo, sin compilar.

    Existencia: lo DISPONIBLE en la bodega del pedido, o sea lo que hay menos
    lo apartado en otros pedidos pendientes, de cada presentación ("2 CJ48 ·
    5 UN": una caja solo sale de sus cajas; las sueltas, de las sueltas o de
    abrir cajas) (administración sin bodega
    escogida: lo de todas). En el buscador salen primero los que tienen
    disponible; los que no, al final con "SIN EXISTENCIA" en rojo. Solo se
    muestra lo disponible (lo de otros pedidos ya va restado). Con
    "controlar existencias" encendido, o en venta en bodega (el vendedor
    escogido es de bodega: lo ya vendido en preventa no se vende otra vez en
    el mostrador; controla()), los que no tienen se ven pero no se pueden
    agregar, y no se deja pedir más de lo disponible. Con stock infinito
    (de la bodega o del producto: sinLimite()) no hay límite ni se dice lo
    que hay.

    Promociones de hoy (las de la bodega del pedido): arriba de la lista,
    cada una con "Agregar al pedido" (lo que pide la promoción y, si es con
    descuento, lo que se descuenta; el regalo de las gratis se agrega solo
    al guardar, como bonificación). En el buscador los productos en promoción salen marcados y, al
    tocar uno que todavía no lleva, se pregunta si agrega la promoción o solo
    el producto. En la fila, lo que la promoción le descuenta (o "Gratis").
    Las del plan del proveedor dicen cuánto regalo queda de lo autorizado
    ("Quedan 140 de 500 UN de regalo"); agotada, no se ofrece ni se agrega.
--}}
@php
    use App\Domain\Inventario\ModoInventario;
    use App\Domain\Pedidos\VentaEnBodega;
    use App\Domain\Precios\CalculadoraPrecio;
    use App\Filament\Resources\Pedidos\Schemas\PedidoForm;
    use App\Filament\Schemas\Components\LineasPedido;
    use App\Filament\Support\Acceso;
    use App\Models\Configuracion;

    $statePath = $getStatePath();
    $lineasIniciales = LineasPedido::normalizar($getState());
    $bonificacion = $field->esBonificacionExtra();
    $resumen = PedidoForm::resumenDe($lineasIniciales, $field->bodegaDelPedido(), null, $field->porcentajeMayoreo(), $field->proveedorDelDescuento(), $bonificacion);
    $hoy = $getPromocionesDeHoy();
    $productosIniciales = count(array_unique(array_column($lineasIniciales, 'producto_id')));
    $edicion = (bool) $getRecord()?->exists;

    $config = [
        'clave'      => $getKey(),
        'productos'  => (object) ($getProductosDeLineas() + $hoy['productos']),
        'hoy'        => $hoy['promos'],
        'descuentos' => (object) $resumen['descuentos'],
        'total'      => $resumen['total'],
        'bonificacion' => $bonificacion,
        'ahorro'     => $resumen['ahorro'],
        'rebaja'     => $resumen['rebaja'],
        'promos'     => $resumen['promociones'],
        'regalos'    => (object) $resumen['regalos'],
        'tasa'       => CalculadoraPrecio::tasaIsv(),
        'simbolo'    => (string) config('honduras.moneda.simbolo', 'L.'),
        'maximo'     => LineasPedido::MAXIMO_CANTIDAD,
        'edicion'    => $edicion,
        'controlar'  => Configuracion::actual()->controlar_existencias,
        'enBodega'   => VentaEnBodega::vendedores(),
        'veTodo'     => Acceso::veTodo(),
        'bodega'     => $field->bodegaDelPedido(),
        'infinitas'  => ModoInventario::bodegas(),
    ];
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <style>
        .pv-carrito > * + * { margin-top: 1rem; }

        /* ── Buscador: se queda arriba al bajar por la lista ── */
        .pv-buscador { position: sticky; top: var(--topbar-height, 4rem); z-index: 6; margin: -0.5rem -0.5rem 0; padding: 0.5rem; border-radius: 0 0 0.875rem 0.875rem; background: #fff; }
        .dark .pv-buscador { background: var(--gray-900); }
        .pv-carrito .fi-input-wrp-prefix { color: var(--gray-400); }
        .pv-resultados { margin-top: 0.5rem; border-radius: 0.75rem; background: #fff; outline: 1px solid rgb(3 7 18 / 0.1); box-shadow: 0 8px 20px rgb(0 0 0 / 0.12); max-height: min(22rem, 55vh); overflow-y: auto; overscroll-behavior: contain; }
        .dark .pv-resultados { background: var(--gray-800); outline-color: rgb(255 255 255 / 0.12); }
        .pv-resultado { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; column-gap: 0.75rem; width: 100%; padding: 0.7rem 0.875rem; text-align: start; border-bottom: 1px solid var(--gray-100); cursor: pointer; }
        .pv-resultado-texto { display: grid; gap: 0.1rem; min-width: 0; }
        .pv-resultado-hay { display: grid; justify-items: center; min-width: 4.75rem; padding: 0.3rem 0.5rem; border-radius: 0.5rem; background: var(--success-50); color: var(--success-700); line-height: 1.15; text-align: center; }
        .pv-resultado-hay strong { font-size: 0.85rem; font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .pv-resultado-hay span { font-size: 0.65rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.03em; opacity: 0.8; }
        .dark .pv-resultado-hay { background: rgb(34 197 94 / 0.12); color: var(--success-400); }
        .pv-resultado-hay.pv-hay-poco { background: var(--warning-50); color: var(--warning-700); }
        .dark .pv-resultado-hay.pv-hay-poco { background: rgb(245 158 11 / 0.12); color: var(--warning-400); }
        /* Sin existencia: rojo lleno, que se vea. */
        .pv-resultado-hay.pv-hay-nada, .dark .pv-resultado-hay.pv-hay-nada { background: var(--danger-600); color: #fff; }
        .pv-resultado-hay.pv-hay-nada :is(span, strong) { font-size: 0.72rem; font-weight: 800; letter-spacing: 0.03em; text-transform: uppercase; opacity: 1; }
        .pv-resultado.pv-agotado .pv-resultado-nombre { color: var(--gray-500); }
        .dark .pv-resultado.pv-agotado .pv-resultado-nombre { color: var(--gray-400); }
        /* Controlando la existencia: se ve, pero no se puede agregar. */
        .pv-resultado.pv-bloqueado { cursor: not-allowed; }
        .pv-resultado.pv-bloqueado .pv-resultado-texto { opacity: 0.55; }
        .pv-resultado.pv-bloqueado:hover { background: transparent; }
        .pv-aviso-sin { display: flex; align-items: center; gap: 0.5rem; margin: 0.5rem; padding: 0.6rem 0.75rem; border-radius: 0.5rem; font-size: 0.8rem; font-weight: 600; color: var(--danger-700); background: color-mix(in oklab, var(--danger-500) 12%, transparent); }
        .dark .pv-aviso-sin { color: var(--danger-300); }
        .pv-aviso-sin svg { flex-shrink: 0; width: 1.1rem; height: 1.1rem; }
        .dark .pv-resultado { border-bottom-color: rgb(255 255 255 / 0.06); }
        .pv-resultado:last-child { border-bottom: 0; }
        .pv-resultado:hover, .pv-resultado:focus-visible { background: var(--gray-50); outline: none; }
        .dark .pv-resultado:hover, .dark .pv-resultado:focus-visible { background: rgb(255 255 255 / 0.05); }
        .pv-resultado-nombre { font-size: 0.875rem; font-weight: 600; line-height: 1.3; }
        .pv-resultado-meta { font-size: 0.75rem; color: var(--gray-500); font-variant-numeric: tabular-nums; }
        .pv-resultado-lleva { font-size: 0.72rem; font-weight: 600; color: var(--primary-600); }
        .dark .pv-resultado-meta { color: var(--gray-400); }
        .dark .pv-resultado-lleva { color: var(--primary-400); }
        .pv-hay { font-size: 0.72rem; font-weight: 600; color: var(--success-600); font-variant-numeric: tabular-nums; }
        .dark .pv-hay { color: var(--success-400); }
        .pv-hay.pv-hay-poco { color: var(--warning-600); }
        .dark .pv-hay.pv-hay-poco { color: var(--warning-400); }
        .pv-hay.pv-hay-nada { color: var(--danger-600); }
        .dark .pv-hay.pv-hay-nada { color: var(--danger-400); }
        .pv-tope { font-size: 0.75rem; font-weight: 600; color: var(--warning-600); }
        .dark .pv-tope { color: var(--warning-400); }
        .pv-paso:disabled { opacity: 0.35; cursor: not-allowed; }
        .pv-aviso { padding: 0.75rem 0.875rem; font-size: 0.8rem; color: var(--gray-500); }

        /* ── Promociones (panel, pregunta y marcas) ── */
        .pv-resultado-promo { display: inline-flex; align-items: center; gap: 0.25rem; justify-self: start; margin-top: 0.1rem; padding: 0.05rem 0.45rem; border-radius: 999px; font-size: 0.7rem; font-weight: 700; color: var(--success-700); background: color-mix(in oklab, var(--success-500) 14%, transparent); }
        .dark .pv-resultado-promo { color: var(--success-400); }
        .pv-resultado-promo svg { width: 0.85rem; height: 0.85rem; }
        .pv-promos { border-radius: 0.75rem; outline: 1px solid color-mix(in oklab, var(--success-500) 40%, transparent); background: color-mix(in oklab, var(--success-500) 7%, transparent); overflow: hidden; }
        .pv-promos-boton { display: flex; align-items: center; gap: 0.6rem; width: 100%; padding: 0.75rem 0.875rem; text-align: start; color: var(--success-700); }
        .dark .pv-promos-boton { color: var(--success-400); }
        .pv-promos-boton > svg { flex-shrink: 0; width: 1.25rem; height: 1.25rem; }
        .pv-promos-titulo { font-size: 0.9rem; font-weight: 700; }
        .pv-promos-cuantas { min-width: 1.4rem; padding: 0 0.4rem; border-radius: 999px; text-align: center; font-size: 0.75rem; font-weight: 800; line-height: 1.4rem; color: #fff; background: var(--success-600); }
        .pv-promos-ver { margin-inline-start: auto; font-size: 0.8rem; font-weight: 600; }
        /* Hoja de promociones: pantalla completa en el teléfono; en la computadora, al centro. */
        .pv-hoja-fondo { position: fixed; inset: 0; z-index: 50; margin: 0; display: flex; align-items: stretch; justify-content: center; background: rgb(3 7 18 / 0.55); }
        .pv-hoja { display: flex; flex-direction: column; width: 100%; max-width: 40rem; height: 100%; background: var(--gray-50); }
        .dark .pv-hoja { background: var(--gray-900); }
        .pv-hoja-arriba { display: grid; gap: 0.6rem; padding: calc(0.85rem + env(safe-area-inset-top)) 1rem 0.75rem; border-bottom: 1px solid rgb(3 7 18 / 0.08); background: #fff; }
        .dark .pv-hoja-arriba { border-bottom-color: rgb(255 255 255 / 0.08); background: var(--gray-800); }
        .pv-hoja-titulo { display: flex; align-items: center; gap: 0.5rem; font-size: 1.05rem; font-weight: 800; color: var(--success-700); }
        .dark .pv-hoja-titulo { color: var(--success-400); }
        .pv-hoja-titulo > svg { width: 1.35rem; height: 1.35rem; }
        .pv-hoja-cerrar { margin-inline-start: auto; padding: 0.4rem 0.8rem; border-radius: 0.5rem; font-size: 0.85rem; font-weight: 700; color: var(--gray-700); outline: 1px solid rgb(3 7 18 / 0.15); }
        .dark .pv-hoja-cerrar { color: var(--gray-200); outline-color: rgb(255 255 255 / 0.2); }
        .pv-hoja-nota { font-size: 0.78rem; line-height: 1.35; color: var(--gray-500); }
        .dark .pv-hoja-nota { color: var(--gray-400); }
        .pv-hoja-buscar { width: 100%; padding: 0.55rem 0.75rem; border: 0; border-radius: 0.5rem; font-size: 0.9rem; background: var(--gray-50); outline: 1px solid rgb(3 7 18 / 0.12); }
        .dark .pv-hoja-buscar { background: var(--gray-900); outline-color: rgb(255 255 255 / 0.15); }
        .pv-hoja-lista { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; gap: 0.9rem; padding: 0.9rem 0.75rem calc(1.25rem + env(safe-area-inset-bottom)); overflow-y: auto; overscroll-behavior: contain; }
        .pv-hoja-lista > * { flex-shrink: 0; }
        @media (min-width: 640px) {
            .pv-hoja-fondo { align-items: center; padding: 1.5rem; }
            .pv-hoja { height: auto; max-height: 90vh; border-radius: 1rem; overflow: hidden; }
            .pv-hoja-arriba { padding-top: 1rem; }
        }

        /* Una línea de la promoción, como en la hoja del proveedor: mecánica, regalo, productos y lo que queda. */
        .pv-promo { display: grid; border-radius: 0.75rem; overflow: hidden; background: #fff; outline: 1px solid rgb(3 7 18 / 0.1); }
        .dark .pv-promo { background: var(--gray-800); outline-color: rgb(255 255 255 / 0.1); }
        .pv-promo-cabeza { display: grid; gap: 0.4rem; padding: 0.75rem 0.85rem; background: color-mix(in oklab, var(--success-500) 9%, transparent); border-bottom: 1px solid color-mix(in oklab, var(--success-500) 22%, transparent); }
        .pv-promo-arriba { display: flex; align-items: center; gap: 0.65rem; }
        .pv-promo-mecanica { flex-shrink: 0; padding: 0.15rem 0.6rem; border-radius: 0.5rem; font-size: 1.25rem; font-weight: 800; line-height: 1.3; font-variant-numeric: tabular-nums; color: #fff; background: var(--success-600); }
        .pv-promo-titulo { min-width: 0; font-size: 0.86rem; font-weight: 700; line-height: 1.3; overflow-wrap: anywhere; }
        .pv-promo-lleva { display: flex; align-items: flex-start; gap: 0.4rem; font-size: 0.88rem; font-weight: 700; line-height: 1.35; color: var(--success-700); }
        .dark .pv-promo-lleva { color: var(--success-400); }
        .pv-promo-lleva svg { flex-shrink: 0; width: 1.1rem; height: 1.1rem; margin-top: 0.05rem; }
        .pv-promo-cuerpo { display: grid; }
        .pv-promo-etiqueta { padding: 0.55rem 0.85rem 0.1rem; font-size: 0.7rem; font-weight: 700; letter-spacing: 0.04em; text-transform: uppercase; color: var(--gray-500); }
        .dark .pv-promo-etiqueta { color: var(--gray-400); }
        .pv-promo-lista { display: grid; gap: 0.15rem; margin: 0; padding: 0.25rem 0.85rem 0.6rem 2rem; list-style: disc; font-size: 0.84rem; line-height: 1.35; }
        .pv-promo-opcion { display: flex; align-items: center; gap: 0.75rem; min-height: 3.1rem; padding: 0.5rem 0.85rem; font-size: 0.84rem; line-height: 1.3; }
        .pv-promo-opcion + .pv-promo-opcion { border-top: 1px solid rgb(3 7 18 / 0.07); }
        .dark .pv-promo-opcion + .pv-promo-opcion { border-top-color: rgb(255 255 255 / 0.07); }
        .pv-promo-opcion > span { flex: 1 1 auto; min-width: 0; overflow-wrap: anywhere; }
        .pv-promo-mas { flex-shrink: 0; display: inline-flex; align-items: center; gap: 0.25rem; padding: 0.5rem 0.75rem; border-radius: 0.5rem; font-size: 0.82rem; font-weight: 700; white-space: nowrap; color: #fff; background: var(--success-600); }
        .pv-promo-mas:hover { background: var(--success-700); }
        .pv-promo-mas svg { width: 0.95rem; height: 0.95rem; }
        .pv-promo-pie { display: grid; gap: 0.35rem; padding: 0.6rem 0.85rem 0.75rem; border-top: 1px solid rgb(3 7 18 / 0.07); }
        .dark .pv-promo-pie { border-top-color: rgb(255 255 255 / 0.07); }
        .pv-promo-barra { height: 0.4rem; border-radius: 999px; overflow: hidden; background: color-mix(in oklab, var(--gray-500) 22%, transparent); }
        .pv-promo-barra > span { display: block; height: 100%; border-radius: 999px; background: var(--success-600); }
        .pv-promo-tope { font-size: 0.78rem; font-weight: 600; font-variant-numeric: tabular-nums; color: var(--gray-600); }
        .dark .pv-promo-tope { color: var(--gray-300); }
        .pv-promo-tope.pv-promo-agotada { color: var(--danger-700); }
        .dark .pv-promo-tope.pv-promo-agotada { color: var(--danger-400); }
        .pv-promo-nota { font-size: 0.75rem; font-style: italic; color: var(--gray-500); }
        .dark .pv-promo-nota { color: var(--gray-400); }
        .pv-promo-agregar { display: inline-flex; align-items: center; justify-content: center; gap: 0.35rem; padding: 0.6rem 0.9rem; border-radius: 0.5rem; font-size: 0.88rem; font-weight: 700; color: #fff; background: var(--success-600); }
        .pv-promo-agregar:hover { background: var(--success-700); }
        .pv-promo-agregar svg { width: 1rem; height: 1rem; }
        .pv-promo-cuerpo > .pv-promo-agregar { margin: 0.1rem 0.85rem 0.75rem; }
        .pv-promo-agregar:disabled { opacity: 0.45; cursor: not-allowed; }

        /* Cuántas de cada producto (promoción del plan). */
        .pv-armar { display: grid; gap: 0.7rem; }
        .pv-armar-filas { display: grid; border-radius: 0.6rem; overflow: hidden; outline: 1px solid rgb(3 7 18 / 0.1); background: #fff; }
        .dark .pv-armar-filas { outline-color: rgb(255 255 255 / 0.12); background: var(--gray-900); }
        .pv-armar-fila { display: flex; align-items: center; gap: 0.75rem; padding: 0.6rem 0.7rem; }
        .pv-armar-fila + .pv-armar-fila { border-top: 1px solid rgb(3 7 18 / 0.08); }
        .dark .pv-armar-fila + .pv-armar-fila { border-top-color: rgb(255 255 255 / 0.08); }
        .pv-armar-nombre { flex: 1 1 auto; min-width: 0; display: grid; gap: 0.15rem; font-size: 0.84rem; font-weight: 600; line-height: 1.3; overflow-wrap: anywhere; }
        .pv-armar-cajas { font-size: 0.75rem; font-weight: 600; color: var(--gray-500); }
        .dark .pv-armar-cajas { color: var(--gray-400); }
        .pv-armar-cajas.pv-armar-mal { color: var(--danger-600); }
        .dark .pv-armar-cajas.pv-armar-mal { color: var(--danger-400); }
        .pv-armar-cuenta { padding: 0.6rem 0.75rem; border-radius: 0.5rem; font-size: 0.88rem; font-weight: 700; color: var(--gray-700); background: color-mix(in oklab, var(--gray-500) 12%, transparent); }
        .dark .pv-armar-cuenta { color: var(--gray-200); }
        .pv-armar-cuenta.pv-armar-ok { color: var(--success-700); background: color-mix(in oklab, var(--success-500) 14%, transparent); }
        .dark .pv-armar-cuenta.pv-armar-ok { color: var(--success-400); }
        .pv-promo-ok { display: flex; align-items: center; gap: 0.5rem; padding: 0.6rem 0.75rem; border-radius: 0.5rem; font-size: 0.82rem; font-weight: 600; color: var(--success-700); background: color-mix(in oklab, var(--success-500) 12%, transparent); }
        .dark .pv-promo-ok { color: var(--success-400); }
        .pv-promo-ok svg { flex-shrink: 0; width: 1.1rem; height: 1.1rem; }
        .pv-corta-texto { flex: 1 1 auto; min-width: 0; display: grid; gap: 0.15rem; }
        .pv-linea-promo { justify-self: start; font-size: 0.72rem; font-weight: 700; color: var(--success-700); }
        .dark .pv-linea-promo { color: var(--success-400); }

        /* ¿Agrega la promoción? En el teléfono sale abajo; en la computadora, al centro. */
        .pv-pregunta-fondo { position: fixed; inset: 0; z-index: 50; margin: 0; display: flex; align-items: flex-end; justify-content: center; padding: 0; background: rgb(3 7 18 / 0.55); }
        .pv-pregunta { display: grid; gap: 0.6rem; width: 100%; max-width: 32rem; max-height: 85vh; overflow-y: auto; padding: 1.1rem 1rem calc(1rem + env(safe-area-inset-bottom)); border-radius: 1rem 1rem 0 0; background: var(--gray-50); box-shadow: 0 -10px 30px rgb(0 0 0 / 0.2); }
        .dark .pv-pregunta { background: var(--gray-800); }
        .pv-pregunta-titulo { display: flex; align-items: center; gap: 0.5rem; font-size: 1rem; font-weight: 800; color: var(--success-700); }
        .dark .pv-pregunta-titulo { color: var(--success-400); }
        .pv-pregunta-titulo svg { width: 1.4rem; height: 1.4rem; }
        .pv-pregunta-producto { font-size: 0.9rem; font-weight: 600; }
        .pv-pregunta-dile { font-size: 0.75rem; font-weight: 600; letter-spacing: 0.03em; text-transform: uppercase; color: var(--gray-500); }
        .dark .pv-pregunta-dile { color: var(--gray-400); }
        .pv-pregunta .pv-promo-agregar { padding: 0.7rem 1rem; font-size: 0.95rem; }
        .pv-pregunta-no { width: 100%; padding: 0.7rem 1rem; border-radius: 0.5rem; font-size: 0.9rem; font-weight: 600; color: var(--gray-700); outline: 1px solid rgb(3 7 18 / 0.15); }
        .dark .pv-pregunta-no { color: var(--gray-200); outline-color: rgb(255 255 255 / 0.18); }
        @media (min-width: 640px) {
            .pv-pregunta-fondo { align-items: center; padding: 1rem; }
            .pv-pregunta { border-radius: 1rem; padding-bottom: 1.1rem; }
        }

        /* ── Último pedido del cliente ── */
        .pv-ultimo { display: grid; gap: 0.5rem; padding: 0.875rem 1rem; border-radius: 0.75rem; background: color-mix(in oklab, var(--primary-500) 8%, transparent); outline: 1px solid color-mix(in oklab, var(--primary-500) 35%, transparent); }
        .pv-ultimo-titulo { font-size: 0.875rem; font-weight: 600; }
        .pv-ultimo-detalle { font-size: 0.78rem; color: var(--gray-500); }
        .dark .pv-ultimo-detalle { color: var(--gray-400); }
        .pv-ultimo button { justify-self: start; padding: 0.5rem 0.875rem; border-radius: 0.5rem; font-size: 0.85rem; font-weight: 600; color: #fff; background: var(--primary-600); }

        /* ── Lista ── */
        .pv-lista-titulo { display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; font-size: 0.8rem; font-weight: 600; color: var(--gray-500); }
        .pv-lista-titulo button { font-weight: 600; color: var(--primary-600); }
        .dark .pv-lista-titulo button { color: var(--primary-400); }
        .pv-lista { display: grid; border-radius: 0.75rem; outline: 1px solid rgb(3 7 18 / 0.08); overflow: hidden; }
        .dark .pv-lista { outline-color: rgb(255 255 255 / 0.1); }
        .pv-linea { border-bottom: 1px solid var(--gray-100); transition: background-color 0.6s ease; }
        .dark .pv-linea { border-bottom-color: rgb(255 255 255 / 0.06); }
        .pv-linea:last-child { border-bottom: 0; }
        .pv-linea.pv-resaltada { background: color-mix(in oklab, var(--primary-500) 14%, transparent); transition: none; }
        .pv-linea.pv-abierta { background: color-mix(in oklab, var(--primary-500) 5%, transparent); }

        /* Fila corta: cantidad, nombre y subtotal. Al tocarla se abre. */
        .pv-corta { display: flex; align-items: center; gap: 0.625rem; width: 100%; padding: 0.6rem 0.875rem; text-align: start; cursor: pointer; }
        /* Cantidad bien visible: "3 UN" (unidades) o "2 CJ" (cajas, en color lleno para que no se confundan). */
        .pv-cant { flex-shrink: 0; min-width: 3.6rem; padding: 0.3rem 0.45rem; border-radius: 0.5rem; text-align: center; font-size: 0.85rem; font-weight: 800; letter-spacing: 0.02em; line-height: 1.2; white-space: nowrap; font-variant-numeric: tabular-nums; color: var(--primary-700); background: color-mix(in oklab, var(--primary-500) 14%, transparent); outline: 1px solid color-mix(in oklab, var(--primary-500) 45%, transparent); }
        .dark .pv-cant { color: var(--primary-200); }
        .pv-cant.pv-cant-caja, .dark .pv-cant.pv-cant-caja { color: #fff; background: var(--primary-600); outline-color: var(--primary-600); }
        .pv-corta-nombre { flex: 1 1 auto; min-width: 0; font-size: 0.85rem; font-weight: 600; line-height: 1.3; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
        .pv-linea-subtotal { flex-shrink: 0; font-size: 0.9rem; font-weight: 700; font-variant-numeric: tabular-nums; white-space: nowrap; }

        /* Fila abierta. */
        .pv-detalle { display: grid; gap: 0.45rem; padding: 0.7rem 0.875rem 0.8rem; }
        .pv-linea-arriba { display: flex; align-items: flex-start; gap: 0.5rem; cursor: pointer; }
        .pv-linea-nombre { flex: 1 1 auto; min-width: 0; font-size: 0.875rem; font-weight: 600; line-height: 1.3; overflow-wrap: anywhere; }
        .pv-quitar { flex-shrink: 0; display: grid; place-items: center; width: 2rem; height: 2rem; margin: -0.35rem -0.4rem 0 0; border-radius: 0.5rem; color: var(--gray-400); }
        .pv-quitar:hover { color: var(--danger-600); background: color-mix(in oklab, var(--danger-500) 10%, transparent); }
        .pv-quitar svg, .pv-paso svg { width: 1.1rem; height: 1.1rem; }
        .pv-linea-precio { font-size: 0.75rem; color: var(--gray-500); font-variant-numeric: tabular-nums; }
        .dark .pv-linea-precio { color: var(--gray-400); }
        .pv-linea-controles { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem 0.75rem; }
        .pv-listo { margin-inline-start: auto; font-size: 0.8rem; font-weight: 600; color: var(--primary-600); padding: 0.4rem 0.25rem; }
        .dark .pv-listo { color: var(--primary-400); }

        /* Cajas y unidades del mismo producto, cada una con su − y +. */
        .pv-cants { flex-shrink: 0; display: grid; gap: 0.25rem; }
        .pv-cantidades { display: flex; flex-wrap: wrap; gap: 0.6rem 1rem; }
        .pv-cantidad { display: grid; gap: 0.25rem; }
        .pv-cantidad-etiqueta { font-size: 0.72rem; font-weight: 700; letter-spacing: 0.03em; text-transform: uppercase; color: var(--gray-500); }
        .dark .pv-cantidad-etiqueta { color: var(--gray-400); }

        /* − cantidad + */
        .pv-stepper { display: inline-flex; align-items: center; border-radius: 0.5rem; outline: 1px solid rgb(3 7 18 / 0.12); }
        .dark .pv-stepper { outline-color: rgb(255 255 255 / 0.15); }
        .pv-stepper:focus-within { outline: 2px solid var(--primary-600); }
        .pv-paso { display: grid; place-items: center; width: 2.4rem; height: 2.4rem; color: var(--gray-600); }
        .dark .pv-paso { color: var(--gray-300); }
        .pv-stepper input { width: 3.25rem; padding: 0; border: 0; background: transparent; text-align: center; font-size: 1rem; font-weight: 700; font-variant-numeric: tabular-nums; -moz-appearance: textfield; }
        .pv-stepper input:focus { outline: none; box-shadow: none; }
        .pv-stepper input::-webkit-outer-spin-button, .pv-stepper input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }

        .pv-vacio { padding: 1.5rem 1rem; text-align: center; font-size: 0.875rem; color: var(--gray-500); border-radius: 0.75rem; outline: 1px dashed rgb(3 7 18 / 0.15); }
        .dark .pv-vacio { outline-color: rgb(255 255 255 / 0.15); }

        /* ── Barra del total ── */
        .pv-barra { display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: 1rem 1.25rem; border-radius: 0.75rem; background: #fff; box-shadow: 0 1px 2px rgb(0 0 0 / 0.05); outline: 1px solid rgb(3 7 18 / 0.05); }
        .dark .pv-barra { background: var(--gray-900); outline-color: rgb(255 255 255 / 0.1); }
        .pv-barra-total { min-width: 0; display: grid; gap: 0.1rem; }
        .pv-barra-etiqueta { font-size: 0.75rem; font-weight: 500; color: var(--gray-500); }
        .pv-barra-monto { font-size: 1.5rem; font-weight: 800; line-height: 1.15; letter-spacing: -0.01em; font-variant-numeric: tabular-nums; }
        .pv-barra-detalle { font-size: 0.75rem; color: var(--gray-500); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pv-barra-ahorro { color: var(--success-600); font-weight: 600; }
        .dark .pv-barra-etiqueta, .dark .pv-barra-detalle { color: var(--gray-400); }
        .dark .pv-barra-ahorro { color: var(--success-400); }
        .pv-barra .fi-btn { flex-shrink: 0; }

        /* Datos para facturar (PedidoForm): un recuadro compacto bajo el cliente. */
        .pv-facturar { padding: 0.75rem; border-radius: 0.75rem; border: 1px solid color-mix(in oklab, var(--warning-500) 35%, transparent); background: color-mix(in oklab, var(--warning-500) 7%, transparent); }
        .pv-facturar > .fi-sc.fi-sc-has-gap { gap: 0.5rem; }

        /* Teléfono: menos relleno para que quepa más. */
        @media (max-width: 639.98px) {
            .fi-main .pv > .fi-section:not(.fi-section-not-contained):not(.fi-aside) > .fi-section-header { padding: 0.875rem 1rem; }
            .fi-main .pv > .fi-section:not(.fi-section-not-contained):not(.fi-divided) > .fi-section-content-ctn > .fi-section-content { padding: 1rem; }
            .pv-corta { padding: 0.6rem 0.75rem; }
            .pv-detalle { padding: 0.7rem 0.75rem 0.8rem; }
        }

        /* Teléfono y tableta: la barra fija abajo; con el teclado abierto se esconde. */
        @media (max-width: 1023.98px) {
            .pv-barra { position: fixed; inset-inline: 0; bottom: 0; z-index: 15; border-radius: 1rem 1rem 0 0; padding: 0.75rem 1rem calc(0.75rem + env(safe-area-inset-bottom)); outline: none; border-top: 1px solid var(--gray-200); box-shadow: 0 -6px 20px rgb(0 0 0 / 0.08); transition: transform 0.2s ease; }
            .dark .pv-barra { border-top-color: rgb(255 255 255 / 0.1); }
            .fi-main:has(.pv-barra) { padding-bottom: 6.5rem; }
            .fi-main:has(:is(input:not([type=radio]):not([type=checkbox]), textarea):focus) .pv-barra { transform: translateY(110%); }
        }
    </style>

    <div
        wire:ignore
        class="pv-carrito"
        x-data="{
            lineas: $wire.$entangle(@js($statePath)),
            productos: @js($config['productos']),
            ordenProductos: [],
            buscar: '',
            resultados: [],
            buscando: false,
            buscado: false,
            turnoBusqueda: 0,
            turnoResumen: 0,
            turnoUltimo: 0,
            esperaBusqueda: null,
            esperaResumen: null,
            resaltada: null,
            abierta: null,
            topado: null,
            esperaTope: null,
            sinExistencia: '',
            esperaSinExistencia: null,
            ultimo: null,
            promosHoy: @js($config['hoy']),
            verPromos: false,
            buscarPromo: '',
            armar: null,
            avisoArmar: '',
            pregunta: null,
            avisoPromo: '',
            esperaAvisoPromo: null,
            promoAgregada: '',
            esperaPromoAgregada: null,
            turnoPromos: 0,
            descuentos: @js($config['descuentos']),
            total: @js($config['total']),
            bonificacion: @js($config['bonificacion']),
            ahorro: @js($config['ahorro']),
            rebaja: @js($config['rebaja']),
            promociones: @js($config['promos']),
            regalosPedido: @js($config['regalos']),

            init() {
                if (! Array.isArray(this.lineas)) {
                    this.lineas = Object.values(this.lineas ?? {})
                }

                {{-- Un producto = una fila: si venía dos veces en la misma presentación, se juntan. --}}
                const unidas = []

                for (const l of this.lineas) {
                    const j = unidas.findIndex((u) => Number(u.presentacion_id) === Number(l.presentacion_id))

                    if (j >= 0) {
                        unidas[j].cantidad = Number(unidas[j].cantidad) + Number(l.cantidad)
                    } else {
                        unidas.push({ ...l })
                    }
                }

                if (unidas.length !== this.lineas.length) {
                    this.lineas = unidas
                }

                this.ordenProductos = [...new Set(this.lineas.map((l) => Number(l.producto_id)))]

                this.$watch('lineas', () => this.recalcular())

                {{-- El descuento (venta en bodega, o al mayorista): el total cambia con el vendedor, el cliente y el %. --}}
                this.$wire.$watch('data.vendedor_id', () => this.recalcular())
                this.$wire.$watch('data.cliente_id', () => this.recalcular())
                this.$wire.$watch('data.descuento_mayoreo_porcentaje', () => this.recalcular())

                {{-- Administración: al cambiar la bodega, las promociones son las de esa bodega. --}}
                if (@js($config['veTodo'])) {
                    this.$wire.$watch('data.bodega_id', () => this.pedirPromos())
                }

                {{-- Al crear: si el cliente ya tiene pedidos, ofrecer los mismos productos. --}}
                if (! @js($config['edicion'])) {
                    this.$wire.$watch('data.cliente_id', (id) => this.pedirUltimo(id))
                    this.pedirUltimo(this.$wire.get('data.cliente_id'))
                }
            },

            llamar(metodo, argumentos) {
                return Livewire.fireAction(this.$wire.__instance, 'callSchemaComponentMethod', [@js($config['clave']), metodo, argumentos], { async: true })
            },

            redondear(n) {
                return Math.round((n + Number.EPSILON) * 100) / 100
            },

            dinero(n) {
                return @js($config['simbolo']) + ' ' + Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
            },

            {{-- Las presentaciones que se venden del producto, la más grande primero (CJ12, CJ8, UN). --}}
            presentacionesDe(id) {
                return this.productos[id]?.presentaciones ?? []
            },

            presentacion(id, pres) {
                return this.presentacionesDe(id).find((pr) => Number(pr.id) === Number(pres)) ?? null
            },

            {{-- Igual que el servidor: precio sin ISV × cantidad (a 2 decimales), más el 15% si es gravado. --}}
            subtotal(linea) {
                const p = this.productos[linea.producto_id] ?? null
                const pr = this.presentacion(linea.producto_id, linea.presentacion_id)

                if (! p || ! pr) {
                    return 0
                }

                const bruto = this.redondear(Number(pr.precio) * Number(linea.cantidad || 0))

                return this.redondear(bruto + (p.gravado ? this.redondear(bruto * @js($config['tasa'])) : 0))
            },

            {{-- "Cajas de 12", "Unidades": encima de cada contador. --}}
            titulo(pr) {
                const plural = String(pr?.plural ?? '')

                return plural.charAt(0).toUpperCase() + plural.slice(1)
            },

            {{-- Cada producto es una fila con lo que lleva en cada presentación (por dentro, una línea por presentación). --}}
            get grupos() {
                const ids = [...new Set(this.lineas.map((l) => Number(l.producto_id)))]
                const conocidos = this.ordenProductos.filter((id) => ids.includes(id))

                return [...conocidos, ...ids.filter((id) => ! conocidos.includes(id))].reverse()
            },

            indice(id, pres) {
                return this.lineas.findIndex((l) => Number(l.producto_id) === Number(id) && Number(l.presentacion_id) === Number(pres))
            },

            cant(id, pres) {
                const i = this.indice(id, pres)

                return i >= 0 ? Number(this.lineas[i].cantidad || 0) : 0
            },

            {{-- Unidades base que ya lleva del producto (sin contar la presentación que se está cambiando). --}}
            unidadesDe(id, sin = null) {
                return this.lineas
                    .filter((l) => Number(l.producto_id) === Number(id) && Number(l.presentacion_id) !== Number(sin))
                    .reduce((t, l) => t + Number(l.cantidad || 0) * Math.max(1, Number(this.presentacion(id, l.presentacion_id)?.contenido ?? 1)), 0)
            },

            subtotalDe(id) {
                return this.redondear(this.lineas.filter((l) => Number(l.producto_id) === Number(id)).reduce((t, l) => t + this.subtotal(l), 0))
            },

            nombreDe(id) {
                return this.productos[id]?.descripcion ?? ('Producto ' + id)
            },

            precioDe(id) {
                const p = this.productos[id]

                if (! p) {
                    return ''
                }

                return p.codigo + ' · ' + this.presentacionesDe(id).map((pr) => pr.sigla + ' ' + this.dinero(pr.precioIsv)).join(' · ')
                    + (p.gravado ? '' : ' · exento')
            },

            {{-- Pone la cantidad en una presentación. En 0 esa parte se quita, pero el producto siempre queda con algo: para quitarlo está la ✕. --}}
            fijarCant(id, pres, valor) {
                const pedido = Math.max(0, parseInt(valor, 10) || 0)
                const maximo = this.maximoPara(id, pres)
                let n = Math.min(pedido, maximo)
                const otras = this.lineas.filter((l) => Number(l.producto_id) === Number(id) && Number(l.presentacion_id) !== Number(pres)).length

                if (pedido > maximo && maximo < @js($config['maximo'])) {
                    this.avisarTope(id)
                }

                if (n === 0 && otras === 0) {
                    n = 1
                }

                const i = this.indice(id, pres)

                if (n === 0) {
                    if (i >= 0) {
                        this.lineas.splice(i, 1)
                    }
                } else if (i >= 0) {
                    this.lineas[i].cantidad = n
                } else {
                    this.lineas.push({ producto_id: Number(id), presentacion_id: Number(pres), cantidad: n })
                }
            },

            cambiarCant(id, pres, paso) {
                this.fijarCant(id, pres, this.cant(id, pres) + paso)
            },

            alEscribirCant(evento, id, pres) {
                this.fijarCant(id, pres, evento.target.value)
                evento.target.value = this.cant(id, pres)
            },

            quitarProducto(id) {
                this.lineas = this.lineas.filter((l) => Number(l.producto_id) !== Number(id))

                if (this.abierta === Number(id)) {
                    this.abierta = null
                }
            },

            {{-- Lo que ya lleva de ese producto: "2 CJ12 + 3 UN" (en el buscador y en la fila corta). --}}
            lleva(id) {
                return this.presentacionesDe(id)
                    .filter((pr) => this.cant(id, pr.id) > 0)
                    .map((pr) => this.cant(id, pr.id) + ' ' + pr.sigla)
                    .join(' + ')
            },

            {{-- La que entra al tocar el producto: la más chica que se vende (la UN, si se vende suelta). --}}
            porDefecto(p) {
                const presentaciones = p?.presentaciones ?? []

                return presentaciones.length > 0 ? presentaciones[presentaciones.length - 1] : null
            },

            {{-- Unidades base como se cuentan en bodega, con la presentación más grande: 29 en cajas de 12 = "2 CJ12 + 5 UN". --}}
            enCajas(unidades, p) {
                const u = Number(unidades) || 0

                if (u === 0) {
                    return '0'
                }

                const resto = Math.abs(u)
                const porCaja = Math.max(1, Number(p?.mayor_contenido) || 1)
                const base = p?.base_sigla ?? 'UN'
                const signo = u < 0 ? '-' : ''

                if (porCaja === 1) {
                    return signo + resto + ' ' + base
                }

                const partes = []
                const cajas = Math.floor(resto / porCaja)
                const sueltas = resto % porCaja

                if (cajas > 0) {
                    partes.push(cajas + ' ' + p.mayor_sigla)
                }

                if (sueltas > 0) {
                    partes.push(sueltas + ' ' + base)
                }

                return signo + partes.join(' + ')
            },

            {{-- Unidades disponibles en la bodega del pedido: lo que hay menos lo apartado en otros pedidos pendientes (null si no se sabe o si es sin límite). --}}
            hayDe(id) {
                const hay = this.productos[id]?.hay

                return hay === null || hay === undefined || this.sinLimite(this.productos[id]) ? null : Number(hay)
            },

            {{-- Lo disponible de cada presentación, para leer: "2 CJ48 · 5 UN" (cada caja tiene su existencia). --}}
            textoDisponible(p) {
                return p?.hay_texto ?? this.enCajas(p?.hay ?? 0, p)
            },

            {{-- Debajo del producto abierto, solo lo disponible: "Disponible 2 CJ48 · 5 UN" o "Sin existencia". --}}
            textoHay(id) {
                const hay = this.hayDe(id) ?? 0

                return hay > 0 ? 'Disponible ' + this.textoDisponible(this.productos[id]) : 'Sin existencia'
            },

            {{-- En el buscador, a la derecha: "disponible / 2 CJ48" ("en todas" sin bodega escogida) o "sin / existencia". --}}
            etiquetaHay(p) {
                if (Number(p?.hay ?? 0) > 0) {
                    return [this.sinBodegaEscogida() ? 'en todas' : 'disponible', this.textoDisponible(p)]
                }

                return ['sin', 'existencia']
            },

            {{-- Cajas (no la base) disponibles en esa presentación: una caja solo sale de sus cajas. null si es la base o no se sabe. --}}
            cajasDe(id, pres) {
                const pr = this.presentacion(id, pres)
                const por = this.productos[id]?.hay_por

                if (! pr || pr.es_base || ! por || this.sinLimite(this.productos[id])) {
                    return null
                }

                return Number(por[pres] ?? 0)
            },

            {{-- Si no se pasa de lo disponible: con "controlar existencias" o en venta en bodega (el vendedor escogido es de bodega); con stock infinito, nunca. --}}
            controla() {
                return ! this.infinito() && (@js($config['controlar']) || @js($config['enBodega']).includes(Number(this.$wire.get('data.vendedor_id'))))
            },

            {{-- La bodega del pedido (la escogida, si es administración) tiene stock infinito: no hay límite ni se dice lo que hay. --}}
            infinito() {
                const bodega = @js($config['veTodo']) ? Number(this.$wire.get('data.bodega_id') || 0) : Number(@js($config['bodega']) || 0)

                return @js($config['infinitas']).includes(bodega)
            },

            {{-- Stock infinito de la bodega o del producto: sin límite y sin decir lo que hay. --}}
            sinLimite(p) {
                return this.infinito() || Boolean(p?.infinito)
            },

            {{-- Controlando la existencia, lo que no tiene disponible se ve pero no se agrega. --}}
            bloqueado(p) {
                return this.controla() && ! this.sinLimite(p) && ! this.sinBodegaEscogida() && Number(p?.hay ?? 0) <= 0
            },

            {{-- Poco: menos de lo que trae la presentación más grande. --}}
            hayPoco(p) {
                return Number(p?.hay ?? 0) < Math.max(2, Number(p?.mayor_contenido ?? 1))
            },

            {{-- Sin presentación con precio no se puede vender. --}}
            sinPrecio(p) {
                return (p?.presentaciones ?? []).length === 0
            },

            {{-- Lo más que se puede pedir en esa presentación sin pasar de lo que hay (con lo que ya lleva en las otras). --}}
            maximoPara(id, pres) {
                const hay = this.hayDe(id)

                if (! this.controla() || hay === null || this.sinBodegaEscogida()) {
                    return @js($config['maximo'])
                }

                const contenido = Math.max(1, Number(this.presentacion(id, pres)?.contenido ?? 1))
                const porUnidades = Math.max(0, Math.floor((hay - this.unidadesDe(id, pres)) / contenido))
                const cajas = this.cajasDe(id, pres)

                return cajas === null ? porUnidades : Math.min(porUnidades, Math.max(0, cajas))
            },

            avisarTope(id) {
                this.topado = Number(id)
                clearTimeout(this.esperaTope)
                this.esperaTope = setTimeout(() => this.topado = null, 2500)
            },

            {{-- Administración sin bodega escogida: lo que hay es lo de todas las bodegas. --}}
            sinBodegaEscogida() {
                return @js($config['veTodo']) && ! this.$wire.get('data.bodega_id')
            },

            {{-- Controlando la existencia, sin bodega no se sabe qué se puede despachar. --}}
            sinBodega() {
                return this.controla() && this.sinBodegaEscogida()
            },

            recordar(id) {
                if (! this.ordenProductos.includes(Number(id))) {
                    this.ordenProductos.push(Number(id))
                }
            },

            {{-- El total sale al instante en el teléfono; las promociones las calcula el servidor al dejar de tocar. --}}
            recalcular() {
                this.total = this.bonificacion ? 0 : this.redondear(this.lineas.reduce((t, l) => t + this.subtotal(l), 0))
                clearTimeout(this.esperaResumen)

                if (this.lineas.length === 0) {
                    this.ahorro = 0
                    this.rebaja = 0
                    this.promociones = ''
                    this.descuentos = {}
                    this.regalosPedido = {}

                    return
                }

                this.esperaResumen = setTimeout(() => this.pedirResumen(), 600)
            },

            async pedirResumen() {
                const turno = ++this.turnoResumen

                try {
                    const r = await this.llamar('resumen', { lineas: JSON.parse(JSON.stringify(this.lineas)) })

                    if (turno !== this.turnoResumen || ! r) {
                        return
                    }

                    this.total = r.total
                    this.ahorro = r.ahorro
                    this.rebaja = r.rebaja ?? 0
                    this.promociones = r.promociones
                    this.descuentos = r.descuentos ?? {}
                    this.regalosPedido = r.regalos ?? {}

                    {{-- Lo que queda de cada tope, al momento (con lo que otros guardaron). --}}
                    for (const pr of this.promosHoy) {
                        if (r.quedan && r.quedan[pr.id] !== undefined) {
                            pr.quedan = r.quedan[pr.id]
                        }
                    }
                } catch (e) {}
            },

            async pedirUltimo(id) {
                const turno = ++this.turnoUltimo
                this.ultimo = null

                if (! id) {
                    return
                }

                try {
                    const r = await this.llamar('ultimoPedido', { clienteId: Number(id) })

                    if (turno === this.turnoUltimo && r && r.lineas.length > 0) {
                        this.ultimo = r
                    }
                } catch (e) {}
            },

            repetirUltimo() {
                if (! this.ultimo) {
                    return
                }

                Object.assign(this.productos, this.ultimo.productos)

                for (const l of this.ultimo.lineas) {
                    this.recordar(l.producto_id)
                    this.fijarCant(l.producto_id, l.presentacion_id, this.cant(l.producto_id, l.presentacion_id) + Number(l.cantidad))
                }

                this.ultimo = null
                this.abierta = null
            },

            alEscribir() {
                clearTimeout(this.esperaBusqueda)
                const texto = this.buscar.trim()

                if (texto.length < 2 && ! /^\d+$/.test(texto)) {
                    this.resultados = []
                    this.buscando = false
                    this.buscado = false

                    return
                }

                this.buscando = true
                this.esperaBusqueda = setTimeout(async () => {
                    const turno = ++this.turnoBusqueda
                    let r = []

                    try {
                        r = await this.llamar('buscarProductos', { buscar: texto })
                    } catch (e) {}

                    if (turno !== this.turnoBusqueda) {
                        return
                    }

                    this.resultados = r ?? []
                    this.buscando = false
                    this.buscado = true
                }, 300)
            },

            {{-- Enter: si el código coincide exacto o hay un solo resultado, lo agrega. --}}
            alEnter() {
                const texto = this.buscar.trim().toUpperCase()
                const exacto = this.resultados.find((p) => String(p.codigo).toUpperCase() === texto)

                if (exacto) {
                    this.agregar(exacto)
                } else if (this.resultados.length === 1) {
                    this.agregar(this.resultados[0])
                }
            },

            cerrarBusqueda() {
                this.buscar = ''
                this.resultados = []
                this.buscado = false
                this.buscando = false
            },

            {{-- Tocar un producto: suma 1 en la presentación más chica y su fila queda abierta para poner las demás. Sin precio, o sin disponible (controlando la existencia), no entra: avisa. Si está en promoción y todavía no lo lleva, primero pregunta si agrega la promoción. --}}
            agregar(p) {
                if (this.sinPrecio(p)) {
                    this.sinExistencia = p.descripcion + ' no tiene precio de venta: no se puede agregar todavía.'
                    clearTimeout(this.esperaSinExistencia)
                    this.esperaSinExistencia = setTimeout(() => this.sinExistencia = '', 3500)

                    return
                }

                if (this.bloqueado(p)) {
                    this.sinExistencia = 'No hay existencia de ' + p.descripcion + ' en la bodega: no se puede agregar.'
                    clearTimeout(this.esperaSinExistencia)
                    this.esperaSinExistencia = setTimeout(() => this.sinExistencia = '', 3500)

                    return
                }

                this.sinExistencia = ''

                if (this.lleva(p.id) === '' && this.enPromo(p.id)) {
                    this.productos[Number(p.id)] = p
                    this.avisoPromo = ''
                    this.pregunta = { p: p, promos: this.promosDe(p.id).map((pr) => this.paraProducto(pr, p.id)) }
                    this.cerrarBusqueda()
                    this.$refs.buscador.blur()

                    return
                }

                this.agregarProducto(p)
            },

            agregarProducto(p) {
                const id = Number(p.id)
                this.productos[id] = p
                this.recordar(id)
                this.cambiarCant(id, this.porDefecto(p).id, 1)
                this.abierta = id
                this.resaltar(id)
                this.cerrarBusqueda()
                this.$refs.buscador.blur()
            },

            {{-- "No, solo el producto": entra como siempre (1 en la presentación más chica y la fila abierta). --}}
            soloProducto() {
                const p = this.pregunta?.p

                this.pregunta = null

                if (p) {
                    this.agregarProducto(p)
                }
            },

            {{-- Promociones en las que entra el producto: lo pide la promoción o es el regalo (las agotadas no). --}}
            promosDe(id) {
                return this.promosHoy.filter((pr) => ! this.agotada(pr) && (pr.compra.includes(Number(id)) || ((pr.opciones ?? []).length === 0 && Number(pr.regalo) === Number(id))))
            },

            {{-- Al abrir la hoja se piden otra vez: lo que queda de cada tope, con los pedidos que otros guardaron. --}}
            abrirPromos() {
                this.buscarPromo = ''
                this.avisoPromo = ''
                this.verPromos = true
                this.pedirPromos()
            },

            {{-- Las de la hoja que tienen el producto buscado (sin importar tildes ni mayúsculas). --}}
            promosFiltradas() {
                const quitar = (t) => String(t ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase()
                const busca = quitar(this.buscarPromo.trim())

                if (busca === '') {
                    return this.promosHoy
                }

                return this.promosHoy.filter((pr) => quitar([pr.nombre, pr.partes?.lleva, ...(pr.partes?.productos ?? []), ...(pr.opciones ?? []).map((o) => o.nombre)].join(' ')).includes(busca))
            },

            {{-- En las del plan (no se mezclan) la promoción con lo que agrega ese producto; las demás, igual. --}}
            paraProducto(pr, id) {
                const op = (pr.opciones ?? []).find((o) => Number(o.producto_id) === Number(id))

                return op ? { ...pr, lineas: op.lineas, solo: op } : pr
            },

            {{-- Lo que este pedido ya lleva de regalo de esa promoción (lo dice el servidor en cada resumen). --}}
            llevaDe(pr) {
                return Math.max(0, Number(this.regalosPedido?.[pr.id] ?? 0))
            },

            {{-- Lo que le queda al tope contando lo de este pedido (null = sin tope). --}}
            quedanAhora(pr) {
                if (pr.quedan === null || pr.quedan === undefined) return null

                return Math.max(0, Number(pr.quedan) - this.llevaDe(pr))
            },

            {{-- Con tope (plan del proveedor): ya no queda regalo para dar. --}}
            agotada(pr) {
                const queda = this.quedanAhora(pr)

                return queda !== null && queda <= 0
            },

            {{-- Lo que queda del tope, de 0 a 100 (la barra de la tarjeta). --}}
            quedaPct(pr) {
                return Number(pr.tope) > 0 ? Math.max(0, Math.min(100, Math.round(Number(this.quedanAhora(pr) ?? 0) / Number(pr.tope) * 100))) : 0
            },

            {{-- "Quedan 139 de 500 UN de regalo · este pedido lleva 1" / "Agotada: ya se regalaron las 500 UN autorizadas". --}}
            topeTexto(pr) {
                const queda = this.quedanAhora(pr)

                if (queda === null) return ''

                const lleva = this.llevaDe(pr)

                if (queda <= 0) {
                    return lleva > 0
                        ? 'Este pedido lleva las últimas ' + lleva + ' ' + pr.sigla + ' de regalo autorizadas.'
                        : 'Agotada: ya se regalaron las ' + pr.tope + ' ' + pr.sigla + ' autorizadas.'
                }

                return 'Quedan ' + queda + ' de ' + pr.tope + ' ' + pr.sigla + ' de regalo' + (lleva > 0 ? ' · este pedido lleva ' + lleva : '') + '.'
            },

            enPromo(id) {
                return this.promosDe(id).length > 0
            },

            {{-- Controlando la existencia: el primer producto de la promoción que no alcanza ('' si alcanza todo). --}}
            noAlcanzaPara(lineas) {
                if (! this.controla() || this.sinBodegaEscogida()) {
                    return ''
                }

                const pide = {}

                for (const l of lineas) {
                    const contenido = Math.max(1, Number(this.presentacion(l.producto_id, l.presentacion_id)?.contenido ?? 1))
                    pide[l.producto_id] = (pide[l.producto_id] ?? 0) + Number(l.cantidad) * contenido

                    {{-- Una caja solo sale de sus cajas. --}}
                    const cajas = this.cajasDe(l.producto_id, l.presentacion_id)

                    if (cajas !== null && this.cant(l.producto_id, l.presentacion_id) + Number(l.cantidad) > cajas) {
                        return this.nombreDe(l.producto_id)
                    }
                }

                for (const id of Object.keys(pide)) {
                    const hay = this.hayDe(id)

                    if (hay !== null && this.unidadesDe(id) + pide[id] > hay) {
                        return this.nombreDe(id)
                    }
                }

                return ''
            },

            {{-- Agrega lo que pide la promoción (y lo que se descuenta, si no es gratis), sobre lo que ya lleve. En las del plan, lo del producto escogido (op). --}}
            agregarPromo(promo, op = null) {
                const lineas = op ? op.lineas : promo.lineas
                const falta = this.noAlcanzaPara(lineas)

                if (falta !== '') {
                    this.avisoPromo = 'No alcanza ' + falta + ' en la bodega para esta promoción.'
                    clearTimeout(this.esperaAvisoPromo)
                    this.esperaAvisoPromo = setTimeout(() => this.avisoPromo = '', 4000)

                    return
                }

                for (const l of lineas) {
                    this.recordar(l.producto_id)
                    this.fijarCant(l.producto_id, l.presentacion_id, this.cant(l.producto_id, l.presentacion_id) + Number(l.cantidad))
                }

                this.pregunta = null
                this.verPromos = false
                this.abierta = null
                this.avisoPromo = ''
                const deCuales = [...new Set(lineas.map((l) => Number(l.producto_id)))]

                this.promoAgregada = promo.partes?.mecanica && lineas.length > 0
                    ? 'Se agregó la ' + promo.partes.mecanica + (deCuales.length === 1 ? ' de ' + this.nombreDe(deCuales[0]) : ' (' + deCuales.length + ' productos)')
                    : 'Se agregó ' + promo.nombre
                clearTimeout(this.esperaPromoAgregada)
                this.esperaPromoAgregada = setTimeout(() => this.promoAgregada = '', 3500)

                if (lineas.length > 0) {
                    this.resaltar(Number(lineas[0].producto_id))
                }
            },

            {{-- Las del plan: abre la ventana para escoger cuántas. Si se mezclan, de cada producto (el que se tocó empieza con N); si no, solo de ese producto (empieza con N). --}}
            armarPromo(pr, op = null) {
                const n = Math.max(1, Number(pr.cada ?? 1))
                const opciones = pr.opciones ?? []
                const escogida = op ?? opciones[0] ?? null
                const filas = pr.mezcla
                    ? opciones.map((o) => ({ producto_id: Number(o.producto_id), nombre: o.nombre, cantidad: op && Number(o.producto_id) === Number(op.producto_id) ? n : 0 }))
                    : (escogida ? [{ producto_id: Number(escogida.producto_id), nombre: escogida.nombre, cantidad: n }] : [])

                this.pregunta = null
                this.avisoPromo = ''
                this.avisoArmar = ''
                this.armar = { pr: pr, mezcla: !! pr.mezcla, n: n, filas: filas }
            },

            {{-- − / +: de 1 en 1 si se mezclan; si no, de N en N (cada vez que se cumple). --}}
            pasoArmar(f, signo) {
                const paso = this.armar?.mezcla ? 1 : (this.armar?.n ?? 1)

                f.cantidad = Math.max(0, (Math.floor(Number(f.cantidad)) || 0) + signo * paso)
                this.avisoArmar = ''
            },

            unidadesArmar(f) {
                return Math.max(0, Math.floor(Number(f.cantidad)) || 0)
            },

            totalArmar() {
                return (this.armar?.filas ?? []).reduce((t, f) => t + this.unidadesArmar(f), 0)
            },

            {{-- Lo que le toca de regalo con lo escogido (hasta lo que queda del tope). --}}
            regalosArmar() {
                if (! this.armar) {
                    return 0
                }

                const n = this.armar.n
                const m = Math.max(1, Number(this.armar.pr.regala ?? 1))
                const ganadas = this.armar.mezcla
                    ? Math.floor(this.totalArmar() / n) * m
                    : this.armar.filas.reduce((t, f) => t + Math.floor(this.unidadesArmar(f) / n) * m, 0)
                const quedan = this.quedanAhora(this.armar.pr)

                return quedan === null ? ganadas : Math.min(ganadas, quedan)
            },

            {{-- "Lleva 18 UN · le faltan 6 para otro regalo", "Lleva 24 UN · regalo: 2" … --}}
            cuentaArmar() {
                if (! this.armar) {
                    return ''
                }

                const n = this.armar.n
                const total = this.totalArmar()
                const regalos = this.regalosArmar()
                const sigla = this.armar.pr.sigla ?? 'UN'

                if (total === 0) {
                    return this.armar.mezcla ? 'Ponga cuántas de cada uno: con ' + n + ' juntas lleva el regalo.' : 'Ponga cuántas lleva: cada ' + n + ' llevan regalo.'
                }

                const resto = this.armar.mezcla ? total % n : this.armar.filas.reduce((t, f) => t + this.unidadesArmar(f) % n, 0)
                let texto = 'Lleva ' + total + ' · regalo: ' + regalos + ' ' + sigla

                if (regalos === 0) {
                    texto = 'Lleva ' + total + ' · le faltan ' + (n - (total % n)) + ' para el regalo'
                } else if (resto > 0 && this.armar.mezcla) {
                    texto += ' · le faltan ' + (n - resto) + ' para otro'
                }

                const ganadas = this.armar.mezcla ? Math.floor(total / n) : this.armar.filas.reduce((t, f) => t + Math.floor(this.unidadesArmar(f) / n), 0)
                const quedan = this.quedanAhora(this.armar.pr)

                if (quedan !== null && ganadas * Math.max(1, Number(this.armar.pr.regala ?? 1)) > quedan) {
                    texto += ' (solo quedan ' + quedan + ' de regalo)'
                }

                return texto
            },

            {{-- Unidades en las presentaciones que se venden, la más grande primero: 30 en cajas de 12 = 2 CJ12 + 6 UN. --}}
            enLineas(id, unidades) {
                let queda = Math.max(0, Math.floor(Number(unidades)) || 0)
                const lineas = []

                for (const pr of this.presentacionesDe(id)) {
                    const contenido = Math.max(1, Number(pr.contenido) || 1)
                    const cuantas = Math.floor(queda / contenido)

                    if (cuantas > 0) {
                        lineas.push({ producto_id: Number(id), presentacion_id: pr.id, cantidad: cuantas })
                        queda -= cuantas * contenido
                    }
                }

                return { lineas: lineas, sobra: queda }
            },

            {{-- "= 2 CJ12 + 6 UN" de una fila (o que no se vende suelto). --}}
            textoArmar(f) {
                const { lineas, sobra } = this.enLineas(f.producto_id, this.unidadesArmar(f))

                if (sobra > 0) {
                    const chica = Math.max(1, Number(this.porDefecto(this.productos[f.producto_id])?.contenido ?? 1))

                    return 'No se vende suelto: de ' + chica + ' en ' + chica
                }

                return lineas.length === 0 ? '' : '= ' + lineas.map((l) => l.cantidad + ' ' + (this.presentacion(l.producto_id, l.presentacion_id)?.sigla ?? '')).join(' + ')
            },

            puedeArmar() {
                return this.totalArmar() > 0 && (this.armar?.filas ?? []).every((f) => this.enLineas(f.producto_id, this.unidadesArmar(f)).sobra === 0)
            },

            {{-- Agrega lo escogido (si alcanza en la bodega) y cierra todo. --}}
            agregarArmado() {
                if (! this.armar || ! this.puedeArmar()) {
                    return
                }

                const lineas = this.armar.filas.flatMap((f) => this.enLineas(f.producto_id, this.unidadesArmar(f)).lineas)
                const falta = this.noAlcanzaPara(lineas)

                if (falta !== '') {
                    this.avisoArmar = 'No alcanza ' + falta + ' en la bodega.'

                    return
                }

                const pr = this.armar.pr

                this.armar = null
                this.agregarPromo(pr, { lineas: lineas })
            },

            async pedirPromos() {
                const turno = ++this.turnoPromos

                try {
                    const r = await this.llamar('promocionesDeHoy', {})

                    if (turno !== this.turnoPromos || ! r) {
                        return
                    }

                    Object.assign(this.productos, r.productos)
                    this.promosHoy = r.promos
                } catch (e) {}
            },

            {{-- Lo que la promoción le quita al producto, con ISV (lo calcula el servidor). --}}
            descuentoDe(id) {
                return Number(this.descuentos?.[id] ?? 0)
            },

            {{-- "Gratis" si la promoción lo deja en cero; si no, "Promo −L. 12.00". --}}
            textoPromo(id) {
                const descuento = this.descuentoDe(id)

                return descuento >= this.subtotalDe(id) - 0.005 ? 'Gratis' : 'Promo −' + this.dinero(descuento)
            },

            netoDe(id) {
                return this.redondear(Math.max(0, this.subtotalDe(id) - this.descuentoDe(id)))
            },

            abrir(id) {
                this.abierta = this.abierta === id ? null : id
            },

            resaltar(id) {
                this.resaltada = id
                setTimeout(() => {
                    if (this.resaltada === id) {
                        this.resaltada = null
                    }
                }, 900)
            },
        }"
    >
        {{-- Buscador (se queda arriba al bajar por la lista) --}}
        <div class="pv-buscador">
            <div class="fi-input-wrp">
                <div class="fi-input-wrp-prefix fi-input-wrp-prefix-has-content fi-inline">
                    {{ svg('heroicon-m-magnifying-glass', 'fi-icon fi-size-md') }}
                </div>

                <div class="fi-input-wrp-content-ctn">
                    <input
                        x-ref="buscador"
                        x-model="buscar"
                        x-on:input="alEscribir()"
                        x-on:keydown.enter.prevent="alEnter()"
                        x-on:keydown.escape.prevent="cerrarBusqueda()"
                        type="search"
                        enterkeyhint="search"
                        autocomplete="off"
                        placeholder="Agregar producto: código o nombre…"
                        aria-label="Buscar producto por código o nombre"
                        class="fi-input"
                    />
                </div>

                <div class="fi-input-wrp-suffix fi-inline" x-show="buscando" x-cloak>
                    {{ svg('heroicon-m-arrow-path', 'fi-icon fi-size-md animate-spin') }}
                </div>
            </div>

            <div class="pv-resultados" x-show="buscado || (buscar.trim().length === 1 && ! /^\d+$/.test(buscar.trim()))" x-cloak>
                <div class="pv-aviso-sin" x-show="sinExistencia !== ''" x-cloak>
                    {{ svg('heroicon-m-no-symbol') }}
                    <span x-text="sinExistencia"></span>
                </div>

                <template x-for="p in resultados" x-bind:key="p.id">
                    <button type="button" class="pv-resultado" x-bind:class="{ 'pv-agotado': ! sinLimite(p) && Number(p.hay ?? 0) <= 0, 'pv-bloqueado': bloqueado(p) || sinPrecio(p) }" x-bind:aria-disabled="bloqueado(p) || sinPrecio(p)" x-on:click="agregar(p)">
                        <span class="pv-resultado-texto">
                            <span class="pv-resultado-nombre" x-text="p.descripcion"></span>
                            <span class="pv-resultado-meta" x-text="p.codigo + ' · ' + (sinPrecio(p) ? 'sin precio' : (p.presentaciones ?? []).map((pr) => pr.sigla + ' ' + dinero(pr.precioIsv)).join(' · '))"></span>
                            <span class="pv-resultado-lleva" x-show="lleva(p.id) !== ''" x-text="'Ya lleva ' + lleva(p.id) + ' · tocar suma 1 ' + (porDefecto(p)?.sigla ?? '')"></span>
                            <span class="pv-resultado-promo" x-show="enPromo(p.id)" x-cloak>{{ svg('heroicon-m-gift') }} En promoción</span>
                        </span>
                        <span
                            class="pv-resultado-hay"
                            x-show="p.hay !== null && p.hay !== undefined && ! sinLimite(p)"
                            x-bind:class="{ 'pv-hay-nada': Number(p.hay ?? 0) <= 0, 'pv-hay-poco': Number(p.hay ?? 0) > 0 && hayPoco(p) }"
                        >
                            <span x-text="etiquetaHay(p)[0]"></span>
                            <strong x-text="etiquetaHay(p)[1]"></strong>
                        </span>
                    </button>
                </template>

                <div class="pv-aviso" x-show="buscado && resultados.length === 0" x-text="sinBodega()
                    ? 'Escoja arriba la bodega que despacha para ver lo que hay.'
                    : 'No hay productos activos con ese código o nombre.'"></div>
                <div class="pv-aviso" x-show="! buscado && buscar.trim().length === 1">Escriba al menos 2 letras (o el código).</div>
            </div>
        </div>

        {{-- Promociones de hoy de la bodega: en una hoja aparte (pantalla completa en el teléfono), como la del proveedor; se agregan de un toque --}}
        @if ($config['hoy'] !== [] || $config['veTodo'])
            <div class="pv-promos" x-show="promosHoy.length > 0" @if ($config['hoy'] === []) style="display: none" @endif>
                <button type="button" class="pv-promos-boton" x-on:click="abrirPromos()" aria-haspopup="dialog">
                    {{ svg('heroicon-m-gift') }}
                    <span class="pv-promos-titulo">Promociones de hoy</span>
                    <span class="pv-promos-cuantas" x-text="promosHoy.length">{{ count($config['hoy']) }}</span>
                    <span class="pv-promos-ver">Ver y agregar</span>
                </button>
            </div>

            <div class="pv-hoja-fondo" x-show="verPromos" x-cloak x-transition.opacity x-on:click.self="verPromos = false" x-on:keydown.escape.window="verPromos = false">
                <div class="pv-hoja" role="dialog" aria-modal="true" aria-labelledby="pv-hoja-titulo">
                    <div class="pv-hoja-arriba">
                        <div class="pv-hoja-titulo" id="pv-hoja-titulo">
                            {{ svg('heroicon-m-gift') }}
                            <span>Promociones de hoy</span>
                            <span class="pv-promos-cuantas" x-text="promosHoy.length"></span>
                            <button type="button" class="pv-hoja-cerrar" x-on:click="verPromos = false">Cerrar</button>
                        </div>
                        <div class="pv-hoja-nota">Toque el botón verde del producto que lleva el cliente: se agrega lo que pide la promoción y el regalo se pone solo.</div>
                        <input type="search" class="pv-hoja-buscar" x-model="buscarPromo" x-show="promosHoy.length > 3" placeholder="Buscar producto en las promociones…" autocomplete="off" enterkeyhint="search">
                    </div>

                    <div class="pv-hoja-lista">
                        <div class="pv-aviso-sin" x-show="avisoPromo !== '' && ! pregunta" x-cloak>
                            {{ svg('heroicon-m-no-symbol') }}
                            <span x-text="avisoPromo"></span>
                        </div>

                        <template x-for="pr in promosFiltradas()" x-bind:key="pr.id">
                            @include('filament.pedidos.promo-tarjeta', ['enPregunta' => false])
                        </template>

                        <div class="pv-aviso" x-show="promosFiltradas().length === 0">Ninguna promoción tiene ese producto.</div>
                    </div>
                </div>
            </div>
        @endif

        <div class="pv-promo-ok" x-show="promoAgregada !== ''" x-cloak>
            {{ svg('heroicon-m-check-circle') }}
            <span x-text="promoAgregada"></span>
        </div>

        {{-- Último pedido de este cliente (al crear, con la lista vacía) --}}
        <div class="pv-ultimo" x-show="ultimo && lineas.length === 0" x-cloak>
            <div>
                <div class="pv-ultimo-titulo" x-text="'Último pedido de este cliente: ' + (ultimo?.numero ?? '') + ' del ' + (ultimo?.fecha ?? '')"></div>
                <div class="pv-ultimo-detalle" x-text="(ultimo ? Object.keys(ultimo.productos).length : 0) + ' productos, con los precios de hoy' + (ultimo?.fuera ? ' (' + ultimo.fuera + (controla() ? ' no se agregan: ya no se venden o no hay disponible en la bodega)' : ' ya no se venden)') : '') + '.'"></div>
            </div>
            <button type="button" x-on:click="repetirUltimo()">Agregar los mismos productos</button>
        </div>

        {{-- Lista: un producto por fila; lo último que se agregó queda arriba --}}
        <div class="pv-vacio" x-show="lineas.length === 0" @if ($productosIniciales > 0) style="display: none" @endif>
            Todavía no hay productos. Búsquelos arriba y tóquelos para agregarlos.
        </div>

        <div class="pv-lista-titulo" x-show="lineas.length > 0" @if ($productosIniciales === 0) style="display: none" @endif>
            <span x-text="grupos.length === 1 ? '1 producto en el pedido' : grupos.length + ' productos en el pedido'">{{ $productosIniciales === 1 ? '1 producto en el pedido' : "{$productosIniciales} productos en el pedido" }}</span>
            <span x-show="abierta === null" class="pv-aviso" style="padding: 0">Toque uno para cambiarlo</span>
        </div>

        <div class="pv-lista" x-show="lineas.length > 0" @if ($productosIniciales === 0) style="display: none" @endif>
            <template x-for="id in grupos" x-bind:key="id">
                <div class="pv-linea" x-bind:class="{ 'pv-resaltada': resaltada === id, 'pv-abierta': abierta === id }">
                    {{-- Corta: lo que lleva en cada presentación, nombre, subtotal --}}
                    <button type="button" class="pv-corta" x-show="abierta !== id" x-on:click="abrir(id)">
                        <span class="pv-cants">
                            <template x-for="pr in presentacionesDe(id).filter((pr) => cant(id, pr.id) > 0)" x-bind:key="'cant-' + pr.id">
                                <span class="pv-cant" x-bind:class="{ 'pv-cant-caja': ! pr.es_base }" x-text="cant(id, pr.id) + ' ' + pr.sigla"></span>
                            </template>
                        </span>
                        <span class="pv-corta-texto">
                            <span class="pv-corta-nombre" x-text="nombreDe(id)"></span>
                            <span class="pv-linea-promo" x-show="descuentoDe(id) > 0" x-cloak x-text="textoPromo(id)"></span>
                        </span>
                        <span class="pv-linea-subtotal" x-text="dinero(netoDe(id))"></span>
                    </button>

                    {{-- Abierta: un contador por presentación del mismo producto --}}
                    <div class="pv-detalle" x-show="abierta === id">
                        <div class="pv-linea-arriba" x-on:click="abrir(id)">
                            <div class="pv-linea-nombre" x-text="nombreDe(id)"></div>
                            <div class="pv-linea-subtotal" x-text="dinero(netoDe(id))"></div>
                            <button type="button" class="pv-quitar" x-on:click.stop="quitarProducto(id)" aria-label="Quitar del pedido" title="Quitar">
                                {{ svg('heroicon-m-x-mark') }}
                            </button>
                        </div>

                        <div class="pv-linea-precio" x-text="precioDe(id)"></div>
                        <div class="pv-linea-promo" x-show="descuentoDe(id) > 0" x-cloak x-text="textoPromo(id) + ' por promoción'"></div>
                        <div class="pv-hay" x-show="hayDe(id) !== null" x-bind:class="{ 'pv-hay-poco': hayPoco(productos[id]), 'pv-hay-nada': (hayDe(id) ?? 0) <= 0 }" x-text="textoHay(id)"></div>
                        <div class="pv-tope" x-show="topado === id" x-cloak x-text="'No hay más: disponible ' + textoDisponible(productos[id])"></div>

                        <div class="pv-cantidades">
                            <template x-for="pr in presentacionesDe(id)" x-bind:key="'pres-' + pr.id">
                                <div class="pv-cantidad">
                                    <span class="pv-cantidad-etiqueta" x-text="titulo(pr)"></span>
                                    <div class="pv-stepper">
                                        <button type="button" class="pv-paso" x-on:click="cambiarCant(id, pr.id, -1)" x-bind:aria-label="'Una menos: ' + pr.nombre">
                                            {{ svg('heroicon-m-minus') }}
                                        </button>
                                        <input
                                            type="number"
                                            inputmode="numeric"
                                            min="0"
                                            x-bind:aria-label="titulo(pr)"
                                            x-bind:value="cant(id, pr.id)"
                                            x-on:change="alEscribirCant($event, id, pr.id)"
                                            x-on:focus="$event.target.select()"
                                            x-on:keydown.enter.prevent="$event.target.blur()"
                                        />
                                        <button type="button" class="pv-paso" x-on:click="cambiarCant(id, pr.id, 1)" x-bind:disabled="maximoPara(id, pr.id) <= cant(id, pr.id)" x-bind:aria-label="'Una más: ' + pr.nombre">
                                            {{ svg('heroicon-m-plus') }}
                                        </button>
                                    </div>
                                </div>
                            </template>
                        </div>

                        <div class="pv-linea-controles">
                            <button type="button" class="pv-listo" x-on:click="abierta = null">Listo</button>
                        </div>
                    </div>
                </div>
            </template>
        </div>

        <div x-show="promociones && lineas.length > 0" x-html="promociones" @if ($resumen['promociones'] === '' || $lineasIniciales === []) style="display: none" @endif>{!! $resumen['promociones'] !!}</div>

        {{-- Producto en promoción: ¿agrega la promoción o solo el producto? --}}
        <div class="pv-pregunta-fondo" x-show="pregunta" x-cloak x-transition.opacity x-on:click.self="pregunta = null" x-on:keydown.escape.window="pregunta = null">
            <div class="pv-pregunta" role="dialog" aria-modal="true" aria-labelledby="pv-pregunta-titulo">
                <div class="pv-pregunta-titulo" id="pv-pregunta-titulo">
                    {{ svg('heroicon-m-gift') }}
                    <span>Este producto está en promoción</span>
                </div>
                <div class="pv-pregunta-producto" x-text="pregunta?.p?.descripcion ?? ''"></div>
                <div class="pv-pregunta-dile">Dígale al cliente:</div>

                <div class="pv-aviso-sin" x-show="avisoPromo !== ''" x-cloak>
                    {{ svg('heroicon-m-no-symbol') }}
                    <span x-text="avisoPromo"></span>
                </div>

                <template x-for="pr in (pregunta?.promos ?? [])" x-bind:key="pr.id">
                    @include('filament.pedidos.promo-tarjeta', ['enPregunta' => true])
                </template>

                <button type="button" class="pv-pregunta-no" x-on:click="soloProducto()">No, solo el producto</button>
            </div>
        </div>

        {{-- Promoción del plan: cuántas de cada producto (si se mezclan) o del producto escogido. Va encima de la hoja de promociones. --}}
        <div class="pv-pregunta-fondo" x-show="armar" x-cloak x-transition.opacity x-on:click.self="armar = null" x-on:keydown.escape.window="armar = null">
            <div class="pv-pregunta" role="dialog" aria-modal="true" aria-labelledby="pv-armar-titulo">
                <template x-if="armar">
                    <div class="pv-armar">
                        <div class="pv-promo-arriba">
                            <span class="pv-promo-mecanica" x-text="armar.pr.partes.mecanica"></span>
                            <span class="pv-promo-titulo" id="pv-armar-titulo" x-text="armar.mezcla ? '¿Cuántas de cada uno? Se pueden mezclar' : '¿Cuántas lleva?'"></span>
                        </div>
                        <div class="pv-promo-lleva">
                            {{ svg('heroicon-m-gift') }}
                            <span x-text="armar.pr.partes.lleva"></span>
                        </div>

                        <div class="pv-armar-filas">
                            <template x-for="f in armar.filas" x-bind:key="f.producto_id">
                                <div class="pv-armar-fila">
                                    <div class="pv-armar-nombre">
                                        <span x-text="f.nombre"></span>
                                        <span class="pv-armar-cajas" x-bind:class="{ 'pv-armar-mal': enLineas(f.producto_id, unidadesArmar(f)).sobra > 0 }" x-text="textoArmar(f)"></span>
                                    </div>
                                    <div class="pv-stepper">
                                        <button type="button" class="pv-paso" x-on:click="pasoArmar(f, -1)" x-bind:aria-label="'Menos de ' + f.nombre">
                                            {{ svg('heroicon-m-minus') }}
                                        </button>
                                        <input type="number" inputmode="numeric" min="0" x-model.number="f.cantidad" x-on:input="avisoArmar = ''" x-bind:aria-label="'Unidades de ' + f.nombre">
                                        <button type="button" class="pv-paso" x-on:click="pasoArmar(f, 1)" x-bind:aria-label="'Más de ' + f.nombre">
                                            {{ svg('heroicon-m-plus') }}
                                        </button>
                                    </div>
                                </div>
                            </template>
                        </div>

                        <div class="pv-armar-cuenta" x-bind:class="{ 'pv-armar-ok': regalosArmar() > 0 }" x-text="cuentaArmar()"></div>

                        <div class="pv-aviso-sin" x-show="avisoArmar !== ''">
                            {{ svg('heroicon-m-no-symbol') }}
                            <span x-text="avisoArmar"></span>
                        </div>

                        <button type="button" class="pv-promo-agregar" x-bind:disabled="! puedeArmar()" x-on:click="agregarArmado()">
                            {{ svg('heroicon-m-plus') }} Agregar al pedido
                        </button>
                        <button type="button" class="pv-pregunta-no" x-on:click="armar = null">Cancelar</button>
                    </div>
                </template>
            </div>
        </div>

        {{-- Total y Guardar: en el teléfono queda fija abajo --}}
        <div class="pv-barra">
            <div class="pv-barra-total">
                <span class="pv-barra-etiqueta">{{ $bonificacion ? 'Bonificación extra · todo va regalado' : 'Total estimado' }}</span>
                <span class="pv-barra-monto" x-text="dinero(total)">{{ lempiras($resumen['total']) }}</span>
                <span class="pv-barra-detalle">
                    <span x-text="grupos.length === 0 ? 'Agregue productos' : (grupos.length === 1 ? '1 producto' : grupos.length + ' productos')">{{ $productosIniciales === 0 ? 'Agregue productos' : ($productosIniciales === 1 ? '1 producto' : "{$productosIniciales} productos") }}</span><span x-show="ahorro > 0" @if ($resumen['ahorro'] <= 0) style="display: none" @endif> · <span class="pv-barra-ahorro" x-text="'ahorra ' + dinero(ahorro)">ahorra {{ lempiras($resumen['ahorro']) }}</span></span><span x-show="rebaja > 0" @if ($resumen['rebaja'] <= 0) style="display: none" @endif> · <span class="pv-barra-ahorro" x-text="'descuento ' + dinero(rebaja)">descuento {{ lempiras($resumen['rebaja']) }}</span></span>
                </span>
            </div>

            <x-filament::button
                type="submit"
                size="lg"
                icon="heroicon-m-check"
                wire:target="{{ $edicion ? 'save' : 'create' }}"
            >
                {{ $edicion ? 'Guardar cambios' : 'Guardar pedido' }}
            </x-filament::button>
        </div>
    </div>
</x-dynamic-component>
