{{--
    Productos de una compra como lista tipo carrito (App\Filament\Schemas\Components\LineasCompra)
    y, abajo, la barra con el total y "Registrar compra".

    Arriba el buscador con los productos del proveedor escogido (al tocarlo
    sin escribir salen los primeros). Al tocar un producto entra en su
    presentación más grande y sin costo. En pantalla ancha cada fila es un
    renglón de tabla (producto | viene en | cantidad | costo c/u | total de
    la línea); en el teléfono, la misma fila en dos o tres renglones.
    "+ Otra presentación" agrega otra fila del mismo producto justo debajo
    (10 CJ48, 10 CJ32 y 5 UN en la misma compra); esas filas no repiten el
    nombre.

    Costo c/u y total de la línea van enlazados (2026-12-29, pedido del
    cliente: compran 5 cajas y copian los L 1,600 de las 5): se escribe uno,
    como viene en la factura, y el otro sale solo (en gris). Si se escribió
    el total, ese manda (linea.total): al cambiar la cantidad se queda y
    cambia el costo de cada una. Debajo, la cuenta para revisarla contra la
    factura: "5 CJ24 · L 320.00 cada caja con ISV · L 278.26 sin ISV · L
    13.33 cada unidad". Lo escrito con comas ("1,600.00") se lee bien.

    Arriba del buscador se dice cómo vienen los precios de la factura: «Ya
    traen el ISV» o «Vienen sin ISV» (sinIsv, campo hermano «sin_isv»;
    2026-12-29, pedido del cliente: hay facturas que lo suman hasta abajo).
    Se copian como vienen y a los gravados se les suma (costoReal(),
    facturada(), como RegistrarCompra::lineasConIsv). De entrada, como vino
    la última de ese proveedor (LineasCompra::ultimaSinIsv).

    «No llegó completo»: la cantidad es la de la factura y se pone cuántas
    llegaron (linea.llegaron; null = todas). Entran esas, a lo que costó
    cada una según lo facturado, y abajo dice cuánto no llegó.

    «Cómo queda» (debajo de la última fila de cada producto): la caja y la
    unidad juntas, con el costo de hoy, el de esta compra, en cuánto queda y
    su precio con la utilidad que deja, con la misma cuenta que
    RegistrarCompra. Debajo se escoge, por producto (linea.precio_venta;
    2026-12-29, pedido del cliente), «Dejar el precio actual» (queda fijo) o
    «Ajustar con 16 %» (sale del costo), y dice en cuánto quedaría con la
    otra. De entrada, como está cada una: la de precio fijo se queda y la
    que va con % se ajusta. Si con el precio que queda se vende bajo el
    costo, lo avisa.

    El % de utilidad sale en la línea desde que entra el producto, también
    sin costo todavía (2026-12-30, pedido del cliente: al producto recién
    creado no se le veía): el suyo o el de su categoría y, con el costo
    escrito, el que de verdad queda (utilidadDe()). En el buscador también.

    Si el costo cambia más de 25 % contra el de hoy avisa; con más de 50 %
    hay que marcar «Sí, el costo está bien» (linea.confirmado; se desmarca
    si el costo cambia) y sin eso no se registra
    (LineasCompra::sinConfirmar). Si lo escrito en el costo parece el total
    de la línea, ofrece usarlo como total.

    Abajo de la lista, el total impreso en la factura (campo hermano
    «total_factura», opcional): dice si cuadra con lo que suman los
    productos como los trae la factura, también lo que no llegó, o cuánto
    falta o sobra (Compra::textoDelCuadre). Si no cuadra pero cuadraría con
    el ISV sumado (o sin sumarlo), lo dice y ofrece cambiarlo. No detiene el
    registro.

    En la computadora el buscador y la barra del total se quedan a la vista
    al bajar, y con el teclado: Enter en el buscador agrega y pasa a la
    cantidad; Enter en la cantidad pasa al total de la línea; Enter en el
    total (o en el costo) vuelve al buscador.

    Si se cambia el proveedor, se quitan los productos que no vende el nuevo.

    Un producto lo puede vender más de un proveedor (2026-12-19): el
    buscador trae primero los de este proveedor (el suyo o los que también
    lo vende) y, si se escribió algo, después los de otros, con «De DCASA».
    Al registrar la compra queda anotado que este también lo vende.
    Todo pasa en el teléfono; al servidor solo van la búsqueda y Registrar.
    Los estilos van aquí mismo, sin compilar.

    Stock infinito (2026-12-08): si un producto lo tiene en esta bodega, en
    el buscador sale «∞ stock infinito» y debajo de su última fila un
    recuadro: al registrar la compra se le quita, y pide cuánto había de
    cada presentación antes de esta compra (debajo, lo que dice el sistema)
    y cuánto queda después. Va en el campo «conteos» (habia aquí) y lo usa
    RegistrarCompra; sin eso no registra. Si lo tiene en todas las bodegas,
    lo mismo (desde el 2026-12-19): en esta se le quita y en las demás se
    sigue vendiendo sin límite.

    Costo y total se escriben como vienen en la factura: en los de un
    producto gravado el campo dice «con ISV» o «sin ISV»; los del exento, tal
    cual.
--}}
@php
    use App\Domain\Precios\CalculadoraPrecio;
    use App\Filament\Schemas\Components\LineasCompra;
    use App\Models\Compra;

    $statePath = $getStatePath();
    $config = [
        'clave'     => $getKey(),
        'productos' => (object) $getProductosDeLineas(),
        'tasa'      => CalculadoraPrecio::tasaIsv(),
        'simbolo'   => (string) config('honduras.moneda.simbolo', 'L.'),
        'maximo'    => LineasCompra::MAXIMO_CANTIDAD,
        'metodo'    => LineasCompra::metodoCosto(),
        'proveedor' => $field->resolveRelativeStatePath('proveedor_id'),
        'conteos'   => $field->resolveRelativeStatePath('conteos'),
        'factura'   => $field->resolveRelativeStatePath('total_factura'),
        'sinIsv'    => $field->resolveRelativeStatePath('sin_isv'),
        'avisa'     => LineasCompra::CAMBIO_QUE_AVISA,
        'confirma'  => LineasCompra::CAMBIO_QUE_SE_CONFIRMA,
        'cuadra'    => Compra::CUADRA_HASTA,
    ];
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    @once
        <style>
            .lc { --lc-tenue: var(--gray-500); --lc-linea: var(--gray-100); --lc-borde: rgb(3 7 18 / 0.08); display: grid; gap: 0.75rem; font-size: 0.875rem; }
            .dark .lc { --lc-tenue: var(--gray-400); --lc-linea: rgb(255 255 255 / 0.06); --lc-borde: rgb(255 255 255 / 0.1); }

            /* ── Buscador ── */
            .lc-buscador { position: relative; }
            .lc-buscador .fi-input-wrp-prefix { color: var(--gray-400); }
            .lc-resultados { position: absolute; inset-inline: 0; top: calc(100% + 0.4rem); z-index: 20; border-radius: 0.75rem; background: #fff; outline: 1px solid rgb(3 7 18 / 0.1); box-shadow: 0 10px 24px rgb(0 0 0 / 0.16); max-height: min(22rem, 55vh); overflow-y: auto; overscroll-behavior: contain; }
            .dark .lc-resultados { background: var(--gray-800); outline-color: rgb(255 255 255 / 0.12); }
            .lc-resultado { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; column-gap: 0.75rem; width: 100%; padding: 0.65rem 0.875rem; text-align: start; border-bottom: 1px solid var(--lc-linea); cursor: pointer; }
            .lc-resultado:last-child { border-bottom: 0; }
            .lc-resultado:hover, .lc-resultado:focus-visible { background: var(--gray-50); outline: none; }
            .dark .lc-resultado:hover, .dark .lc-resultado:focus-visible { background: rgb(255 255 255 / 0.05); }
            .lc-resultado-nombre { display: block; font-size: 0.85rem; font-weight: 600; line-height: 1.3; }
            .lc-resultado-meta { display: block; font-size: 0.72rem; color: var(--lc-tenue); font-variant-numeric: tabular-nums; }
            .lc-resultado-otro { display: block; margin-top: 0.1rem; font-size: 0.72rem; font-weight: 600; color: var(--warning-700); }
            .dark .lc-resultado-otro { color: var(--warning-300); }
            .lc-resultado-costo { display: grid; justify-items: end; font-size: 0.72rem; color: var(--lc-tenue); line-height: 1.25; white-space: nowrap; }
            .lc-resultado-costo strong { font-size: 0.85rem; font-weight: 700; color: var(--gray-700); font-variant-numeric: tabular-nums; }
            .dark .lc-resultado-costo strong { color: var(--gray-200); }
            .lc-nota { padding: 0.75rem 0.875rem; font-size: 0.8rem; color: var(--lc-tenue); }
            .lc-aviso-proveedor { padding: 0.6rem 0.75rem; border-radius: 0.5rem; font-size: 0.8rem; font-weight: 600; color: var(--warning-700); background: color-mix(in oklab, var(--warning-500) 12%, transparent); }
            .dark .lc-aviso-proveedor { color: var(--warning-300); }

            /* ── ¿Los precios de la factura traen el ISV? ── */
            .lc-impuesto { display: flex; flex-wrap: wrap; align-items: center; gap: 0.4rem 0.75rem; font-size: 0.8rem; }
            .lc-impuesto-titulo { font-weight: 600; }
            .lc-impuesto-nota { flex: 1 1 16rem; min-width: 0; font-size: 0.75rem; line-height: 1.4; color: var(--lc-tenue); }

            /* ── Lista ── */
            .lc-tabla { container: lc / inline-size; }
            .lc-lista { display: grid; border-radius: 0.75rem; outline: 1px solid var(--lc-borde); overflow: hidden; }
            .lc-cabeza { display: none; }
            .lc-linea { display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center; gap: 0.4rem 0.5rem; padding: 0.6rem 0.75rem; border-top: 1px solid var(--lc-linea); transition: background-color 0.6s ease; }
            .lc-linea.lc-primera { border-top: 0; }
            .lc-linea.lc-sigue { border-top-color: transparent; padding-top: 0.15rem; }
            .lc-linea.lc-resaltada { background: color-mix(in oklab, var(--primary-500) 12%, transparent); transition: none; }
            .lc-producto { order: 0; grid-column: 1; min-width: 0; }
            .lc-sigue .lc-producto { display: none; }
            .lc-nombre { font-size: 0.85rem; font-weight: 600; line-height: 1.3; overflow-wrap: anywhere; }
            .lc-quitar { order: 1; grid-column: 2; display: grid; place-items: center; width: 2rem; height: 2rem; border-radius: 0.5rem; color: var(--gray-400); }
            .lc-sigue .lc-quitar { order: 3; }
            .lc-quitar:hover { color: var(--danger-600); background: color-mix(in oklab, var(--danger-500) 10%, transparent); }
            .lc-quitar svg, .lc-paso svg { width: 1rem; height: 1rem; }
            .lc-control { order: 2; grid-column: 1; display: flex; flex-wrap: wrap; align-items: center; gap: 0.4rem 0.6rem; }
            .lc-monto { order: 4; grid-column: 1 / -1; display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.6rem; }
            .lc-rotulo { display: block; margin-bottom: 0.2rem; font-size: 0.7rem; font-weight: 600; color: var(--lc-tenue); }
            .lc-sub { order: 5; grid-column: 1 / -1; display: flex; flex-wrap: wrap; align-items: baseline; gap: 0.1rem 0.9rem; font-size: 0.74rem; line-height: 1.35; color: var(--lc-tenue); font-variant-numeric: tabular-nums; }
            .lc-sub b { font-weight: 600; color: var(--gray-600); }
            .dark .lc-sub b { color: var(--gray-300); }
            .lc-sub strong { font-weight: 700; color: var(--gray-900); }
            .dark .lc-sub strong { color: #fff; }
            .lc-sub .lc-sube { color: var(--danger-600); }
            .lc-sub .lc-baja { color: var(--success-600); }
            .dark .lc-sub .lc-sube { color: var(--danger-400); }
            .dark .lc-sub .lc-baja { color: var(--success-400); }
            .lc-sub .lc-utilidad { font-weight: 700; color: var(--primary-600); }
            .dark .lc-sub .lc-utilidad { color: var(--primary-300); }
            .lc-aviso-costo { font-weight: 600; color: var(--warning-600); }
            .dark .lc-aviso-costo { color: var(--warning-400); }
            .lc-pista { color: var(--danger-600); font-weight: 600; }
            .dark .lc-pista { color: var(--danger-400); }

            /* No llegó completo: cuántas llegaron de las que trae la factura. */
            .lc-llego { order: 6; grid-column: 1 / -1; display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem 0.75rem; margin: 0.25rem 0 0.1rem; padding: 0.55rem 0.8rem; border-radius: 0.65rem; border: 1px solid color-mix(in oklab, var(--warning-500) 45%, transparent); background: color-mix(in oklab, var(--warning-500) 9%, transparent); font-size: 0.8rem; line-height: 1.45; }
            .lc-llego .lc-stepper { background: #fff; }
            .dark .lc-llego .lc-stepper { background: rgb(255 255 255 / 0.04); }
            .lc-llego-texto { flex: 1 1 14rem; min-width: 0; color: var(--gray-700); font-variant-numeric: tabular-nums; }
            .dark .lc-llego-texto { color: var(--gray-200); }
            .lc-llego b { font-weight: 700; color: var(--gray-950); }
            .dark .lc-llego b { color: #fff; }
            .lc-enlace { font-weight: 600; color: var(--primary-600); }
            .dark .lc-enlace { color: var(--primary-400); }
            .lc-enlace:hover { text-decoration: underline; }

            /* Costo muy distinto al de hoy: hay que confirmarlo. */
            .lc-alto { order: 7; grid-column: 1 / -1; display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem 1rem; margin: 0.25rem 0 0.1rem; padding: 0.6rem 0.8rem; border-radius: 0.65rem; border: 1px solid color-mix(in oklab, var(--danger-500) 45%, transparent); background: color-mix(in oklab, var(--danger-500) 9%, transparent); font-size: 0.8rem; line-height: 1.45; }
            .lc-alto.lc-listo { border-color: color-mix(in oklab, var(--success-500) 40%, transparent); background: color-mix(in oklab, var(--success-500) 7%, transparent); }
            .lc-alto.lc-buscado { outline: 2px solid var(--danger-500); }
            .lc-alto-texto { flex: 1 1 18rem; min-width: 0; color: var(--gray-700); font-variant-numeric: tabular-nums; }
            .dark .lc-alto-texto { color: var(--gray-200); }
            .lc-alto-texto b { font-weight: 700; color: var(--gray-950); }
            .dark .lc-alto-texto b { color: #fff; }
            .lc-alto-total { padding: 0.35rem 0.7rem; border-radius: 0.5rem; font-size: 0.78rem; font-weight: 600; color: #fff; background: var(--primary-600); }
            .lc-alto-total:hover { background: var(--primary-500); }
            .lc-alto-bien { display: inline-flex; align-items: center; gap: 0.45rem; font-weight: 600; cursor: pointer; }

            /* Cómo queda: la caja y la unidad juntas. */
            .lc-queda { order: 8; grid-column: 1 / -1; margin: 0.25rem 0 0.15rem; padding: 0.35rem 0.75rem 0.45rem; border-radius: 0.65rem; background: var(--gray-50); overflow-x: auto; }
            .dark .lc-queda { background: rgb(255 255 255 / 0.03); }
            .lc-queda table { width: 100%; border-collapse: collapse; font-size: 0.78rem; font-variant-numeric: tabular-nums; }
            .lc-queda th { padding: 0.15rem 0.6rem; font-size: 0.66rem; font-weight: 600; text-align: end; white-space: nowrap; color: var(--lc-tenue); }
            .lc-queda td { padding: 0.15rem 0.6rem; text-align: end; white-space: nowrap; color: var(--gray-600); }
            .dark .lc-queda td { color: var(--gray-300); }
            .lc-queda :is(th, td):first-child { padding-inline-start: 0; text-align: start; }
            .lc-queda :is(th, td):last-child { padding-inline-end: 0; }
            .lc-queda td:first-child { font-weight: 700; }
            .lc-queda td strong { font-weight: 700; color: var(--gray-950); }
            .dark .lc-queda td strong { color: #fff; }
            .lc-queda td strong.lc-sube { color: var(--danger-600); }
            .lc-queda td strong.lc-baja { color: var(--success-600); }
            .dark .lc-queda td strong.lc-sube { color: var(--danger-400); }
            .dark .lc-queda td strong.lc-baja { color: var(--success-400); }
            .lc-queda th .lc-ancho { font-weight: 400; }
            .lc-queda td.lc-bajo { font-weight: 700; color: var(--danger-600); }
            .dark .lc-queda td.lc-bajo { color: var(--danger-400); }

            /* ¿Qué se hace con el precio de venta? */
            .lc-venta { display: flex; flex-wrap: wrap; align-items: center; gap: 0.4rem 0.75rem; margin-top: 0.45rem; padding-top: 0.5rem; border-top: 1px solid var(--lc-linea); font-size: 0.78rem; }
            .lc-venta-titulo { font-weight: 600; }
            .lc-venta-nota { flex: 1 1 14rem; min-width: 0; font-size: 0.74rem; line-height: 1.4; color: var(--lc-tenue); font-variant-numeric: tabular-nums; }
            .lc-venta-bajo { flex-basis: 100%; font-weight: 600; color: var(--danger-600); }
            .dark .lc-venta-bajo { color: var(--danger-400); }
            .lc-queda-nota { display: none; margin-top: 0.2rem; font-size: 0.7rem; color: var(--lc-tenue); }
            .lc-queda-nota::first-letter { text-transform: uppercase; }
            .lc-acciones { margin-inline-start: auto; display: inline-flex; flex-wrap: wrap; gap: 0.1rem 1rem; }
            .lc-otra { display: inline-flex; align-items: center; gap: 0.25rem; font-weight: 600; color: var(--primary-600); }
            .dark .lc-otra { color: var(--primary-400); }
            .lc-otra svg { width: 0.85rem; height: 0.85rem; }
            .lc-otra:hover { text-decoration: underline; }

            /* Stock infinito en esta bodega: cuánto había antes de la compra. */
            .lc-infinito { order: 9; grid-column: 1 / -1; display: grid; gap: 0.6rem; margin: 0.3rem 0 0.2rem; padding: 0.7rem 0.85rem; border-radius: 0.75rem; border: 1px solid color-mix(in oklab, var(--primary-500) 35%, transparent); background: color-mix(in oklab, var(--primary-500) 7%, transparent); }
            .lc-infinito-texto { display: flex; gap: 0.55rem; align-items: flex-start; font-size: 0.8rem; line-height: 1.45; color: var(--gray-700); }
            .dark .lc-infinito-texto { color: var(--gray-300); }
            .lc-infinito-texto b { font-weight: 600; color: var(--gray-950); }
            .dark .lc-infinito-texto b { color: #fff; }
            .lc-infinito-texto svg { flex: none; width: 1.1rem; height: 1.1rem; margin-top: 0.05rem; color: var(--primary-600); }
            .dark .lc-infinito-texto svg { color: var(--primary-300); }
            .lc-infinito-campos { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 0.6rem 1rem; }
            .lc-infinito-campo { display: grid; gap: 0.25rem; }
            .lc-infinito-etiqueta { font-size: 0.75rem; font-weight: 600; color: var(--primary-700); }
            .dark .lc-infinito-etiqueta { color: var(--primary-300); }
            .lc-infinito-campo input { width: 7rem; height: 2rem; padding: 0 0.6rem; border: 0; border-radius: 0.5rem; outline: 1px solid rgb(3 7 18 / 0.15); background: #fff; font-size: 0.9rem; font-weight: 700; font-variant-numeric: tabular-nums; }
            .dark .lc-infinito-campo input { outline-color: rgb(255 255 255 / 0.18); background: rgb(255 255 255 / 0.04); }
            .lc-infinito-campo input:focus { outline: 2px solid var(--primary-600); box-shadow: none; }
            .lc-infinito-campo input.lc-falta { outline: 2px solid var(--danger-500); }
            .lc-infinito-campo input::placeholder { font-weight: 500; }
            .lc-infinito-ayuda { font-size: 0.7rem; color: var(--lc-tenue); }
            .lc-infinito-queda { margin-inline-start: auto; display: grid; justify-items: end; font-size: 0.72rem; color: var(--lc-tenue); }
            .lc-infinito-queda b { font-size: 0.85rem; font-weight: 700; color: var(--gray-950); font-variant-numeric: tabular-nums; }
            .dark .lc-infinito-queda b { color: #fff; }

            /* CJ12 | CJ8 | UN */
            .lc-segmento { display: inline-flex; flex-wrap: wrap; padding: 0.15rem; border-radius: 0.5rem; background: var(--gray-100); }
            .dark .lc-segmento { background: rgb(255 255 255 / 0.06); }
            .lc-segmento button { padding: 0.3rem 0.55rem; border-radius: 0.375rem; font-size: 0.75rem; font-weight: 600; line-height: 1.1rem; color: var(--gray-600); }
            .dark .lc-segmento button { color: var(--gray-300); }
            .lc-segmento button.lc-activo { color: #fff; background: var(--primary-600); }
            .lc-segmento button:disabled { opacity: 0.35; text-decoration: line-through; cursor: not-allowed; }
            .lc-sigla { display: inline-block; padding: 0.3rem 0.55rem; font-size: 0.75rem; font-weight: 700; color: var(--gray-600); }
            .dark .lc-sigla { color: var(--gray-300); }

            /* − cantidad + */
            .lc-stepper { display: inline-flex; align-items: center; border-radius: 0.5rem; outline: 1px solid rgb(3 7 18 / 0.12); }
            .dark .lc-stepper { outline-color: rgb(255 255 255 / 0.15); }
            .lc-stepper:focus-within { outline: 2px solid var(--primary-600); }
            .lc-paso { display: grid; place-items: center; width: 2rem; height: 2rem; color: var(--gray-600); }
            .dark .lc-paso { color: var(--gray-300); }
            .lc-paso:disabled { opacity: 0.3; cursor: not-allowed; }
            .lc-stepper input { width: 3.25rem; padding: 0; border: 0; background: transparent; text-align: center; font-size: 0.9rem; font-weight: 700; font-variant-numeric: tabular-nums; -moz-appearance: textfield; }
            .lc-stepper input:focus, .lc-costo input:focus { outline: none; box-shadow: none; }
            .lc-stepper input::-webkit-outer-spin-button, .lc-stepper input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }

            /* L. costo */
            .lc-costo { display: flex; align-items: center; height: 2.1rem; border-radius: 0.5rem; outline: 1px solid rgb(3 7 18 / 0.12); }
            .dark .lc-costo { outline-color: rgb(255 255 255 / 0.15); }
            .lc-costo:focus-within { outline: 2px solid var(--primary-600); }
            .lc-costo.lc-falta { outline: 2px solid var(--danger-500); }
            .lc-costo span { padding-inline-start: 0.55rem; font-size: 0.8rem; color: var(--lc-tenue); }
            .lc-costo input { flex: 1; min-width: 0; width: 6.25rem; padding: 0 0.55rem 0 0.3rem; border: 0; background: transparent; font-size: 0.9rem; font-weight: 700; font-variant-numeric: tabular-nums; }
            .lc-costo input::placeholder { font-weight: 500; font-size: 0.8rem; }
            /* El que sale solo del otro: en gris. */
            .lc-costo.lc-sale-solo { outline-style: dashed; }
            .lc-costo.lc-sale-solo input { font-weight: 600; color: var(--gray-500); }
            .dark .lc-costo.lc-sale-solo input { color: var(--gray-400); }
            .lc-costo .lc-isv { display: none; padding-inline-end: 0.55rem; font-style: normal; font-size: 0.68rem; font-weight: 700; white-space: nowrap; color: var(--primary-600); }
            .dark .lc-costo .lc-isv { color: var(--primary-300); }
            /* Pantalla ancha: un renglón de tabla por fila, las columnas alineadas. */
            @container lc (min-width: 54rem) {
                .lc-lista { grid-template-columns: minmax(9rem, 1fr) auto auto 11rem 11.5rem 2rem; column-gap: 0.85rem; }
                .lc-cabeza, .lc-linea { grid-column: 1 / -1; display: grid; grid-template-columns: subgrid; align-items: center; }
                .lc-cabeza { padding: 0.45rem 0.75rem; font-size: 0.68rem; font-weight: 700; letter-spacing: 0.03em; text-transform: uppercase; color: var(--lc-tenue); background: var(--gray-50); }
                .dark .lc-cabeza { background: rgb(255 255 255 / 0.03); }
                .lc-linea { row-gap: 0.2rem; padding: 0.45rem 0.75rem; }
                .lc-control, .lc-monto { display: contents; }
                .lc-linea.lc-primera { border-top: 1px solid var(--lc-linea); }
                .lc-linea.lc-sigue { padding-top: 0; }
                .lc-producto { grid-column: 1; grid-row: 1; }
                .lc-pres { grid-column: 2; grid-row: 1; }
                .lc-cant { grid-column: 3; grid-row: 1; }
                .lc-precio { grid-column: 4; grid-row: 1; }
                .lc-del-total { grid-column: 5; grid-row: 1; }
                .lc-rotulo { display: none; }
                .lc-costo .lc-isv { display: inline; }
                .lc-quitar { grid-column: 6; grid-row: 1; order: 0; }
                .lc-sub { grid-column: 1 / -1; grid-row: 2; }
                .lc-llego { grid-column: 1 / -1; grid-row: 3; }
                .lc-alto { grid-column: 1 / -1; grid-row: 4; }
                .lc-queda { grid-column: 1 / -1; grid-row: 5; }
                /* Las columnas en el mismo lugar en todos los productos. */
                .lc-queda table { table-layout: fixed; }
                .lc-queda th:first-child { width: 36%; white-space: normal; }
                .lc-infinito { grid-column: 1 / -1; grid-row: 6; }
            }

            /* Angosto: el costo de hoy y el precio de hoy no caben. */
            @container lc (max-width: 34rem) {
                .lc-queda .lc-ancho { display: none; }
                .lc-queda-nota { display: block; }
                .lc-queda :is(th, td) { padding-inline: 0.35rem; }
            }

            @supports not (grid-template-columns: subgrid) {
                @container lc (min-width: 54rem) {
                    .lc-cabeza, .lc-linea { grid-template-columns: minmax(9rem, 1fr) 9rem 7.5rem 11rem 11.5rem 2rem; column-gap: 0.85rem; }
                }
            }

            .lc-vacio { padding: 1.5rem 1rem; text-align: center; font-size: 0.875rem; color: var(--lc-tenue); border-radius: 0.75rem; outline: 1px dashed rgb(3 7 18 / 0.15); }
            .dark .lc-vacio { outline-color: rgb(255 255 255 / 0.15); }

            /* ── ¿Cuadra con la factura? ── */
            .lc-cuadre { display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem 1.5rem; padding: 0.85rem 1.25rem; border-radius: 0.75rem; outline: 1px solid var(--lc-borde); }
            .lc-cuadre-texto { flex: 1 1 14rem; min-width: 0; display: grid; gap: 0.1rem; }
            .lc-cuadre-texto label { font-weight: 600; }
            .lc-cuadre-texto span { font-size: 0.75rem; color: var(--lc-tenue); }
            .lc-cuadre .lc-costo { width: 11.5rem; }
            .lc-cuadre-estado { display: inline-flex; align-items: center; gap: 0.35rem; font-size: 0.85rem; font-weight: 700; font-variant-numeric: tabular-nums; }
            .lc-cuadre-estado svg { flex: none; width: 1.1rem; height: 1.1rem; }
            .lc-bien { color: var(--success-600); }
            .dark .lc-bien { color: var(--success-400); }
            .lc-mal { color: var(--danger-600); }
            .dark .lc-mal { color: var(--danger-400); }

            .lc-cuadre-pista { flex-basis: 100%; display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem 0.9rem; padding-top: 0.7rem; border-top: 1px solid var(--lc-linea); font-size: 0.8rem; line-height: 1.45; }
            .lc-cuadre-pista span { flex: 1 1 16rem; min-width: 0; }

            /* ── Barra del total ── */
            .lc-barra { display: flex; align-items: center; justify-content: space-between; gap: 1rem; padding: 1rem 1.25rem; border-radius: 0.75rem; background: #fff; box-shadow: 0 1px 2px rgb(0 0 0 / 0.05); outline: 1px solid rgb(3 7 18 / 0.05); }
            .dark .lc-barra { background: var(--gray-900); outline-color: rgb(255 255 255 / 0.1); }
            .lc-barra-total { min-width: 0; display: grid; gap: 0.1rem; }
            .lc-barra-etiqueta { font-size: 0.75rem; font-weight: 500; color: var(--lc-tenue); }
            .lc-barra-monto { font-size: 1.5rem; font-weight: 800; line-height: 1.15; letter-spacing: -0.01em; font-variant-numeric: tabular-nums; }
            .lc-barra-detalle { font-size: 0.75rem; color: var(--lc-tenue); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .lc-barra-detalle b { font-weight: 700; }
            .lc-barra-detalle.lc-bien { color: var(--success-600); }
            .lc-barra-detalle.lc-mal { color: var(--danger-600); }
            .lc-barra-detalle.lc-aviso-costo { color: var(--warning-600); }
            .dark .lc-barra-detalle.lc-aviso-costo { color: var(--warning-400); }
            .dark .lc-barra-detalle.lc-bien { color: var(--success-400); }
            .dark .lc-barra-detalle.lc-mal { color: var(--danger-400); }
            .lc-barra .fi-btn { flex-shrink: 0; }

            /* Teléfono: menos relleno en las secciones. */
            @media (max-width: 639.98px) {
                .fi-main .pv > .fi-section:not(.fi-section-not-contained):not(.fi-aside) > .fi-section-header { padding: 0.875rem 1rem; }
                .fi-main .pv > .fi-section:not(.fi-section-not-contained):not(.fi-divided) > .fi-section-content-ctn > .fi-section-content { padding: 1rem; }
            }

            /* Teléfono y tableta: la barra fija abajo; con el teclado abierto se esconde. */
            @media (max-width: 1023.98px) {
                .lc-barra { position: fixed; inset-inline: 0; bottom: 0; z-index: 15; border-radius: 1rem 1rem 0 0; padding: 0.75rem 1rem calc(0.75rem + env(safe-area-inset-bottom)); outline: none; border-top: 1px solid var(--gray-200); box-shadow: 0 -6px 20px rgb(0 0 0 / 0.08); transition: transform 0.2s ease; }
                .dark .lc-barra { border-top-color: rgb(255 255 255 / 0.1); }
                .fi-main:has(.lc-barra) { padding-bottom: 8rem; }
                .fi-main:has(:is(input:not([type=radio]):not([type=checkbox]), textarea):focus) .lc-barra { transform: translateY(110%); }
            }

            /* Computadora: con muchos productos, el buscador y el total se quedan a la vista al bajar. */
            @media (min-width: 1024px) {
                .lc-buscador { position: sticky; top: calc(var(--topbar-height, 4rem) + 0.5rem); z-index: 12; border-radius: 0.5rem; background: #fff; box-shadow: 0 0 0 0.5rem #fff; }
                .dark .lc-buscador { background: var(--gray-900); box-shadow: 0 0 0 0.5rem var(--gray-900); }
                .lc-barra { position: sticky; bottom: 0.75rem; z-index: 11; padding: 0.75rem 1rem 0.75rem 1.25rem; outline-color: rgb(3 7 18 / 0.1); box-shadow: 0 6px 20px rgb(0 0 0 / 0.1); }
                .dark .lc-barra { outline-color: rgb(255 255 255 / 0.12); box-shadow: 0 6px 20px rgb(0 0 0 / 0.4); }
                /* Al pasar de campo con el teclado, que no quede debajo del buscador ni de la barra. */
                .lc-linea input, .lc-cuadre input { scroll-margin-block: 9rem 8.5rem; }
            }
        </style>
    @endonce

    <div
        wire:ignore
        class="lc"
        x-data="{
            lineas: $wire.$entangle(@js($statePath)),
            {{-- Lo que había antes de la compra de los que tienen stock infinito aquí: { 'p12': { 'r34': 5 } }. --}}
            habia: $wire.$entangle(@js($config['conteos'])),
            {{-- El total impreso en la factura (opcional), para ver si cuadra. --}}
            factura: $wire.$entangle(@js($config['factura'])),
            {{-- Si la factura trae los precios sin ISV y lo suma hasta abajo. --}}
            sinIsv: $wire.$entangle(@js($config['sinIsv'])),
            {{-- Lo escogieron a mano: ya no se cambia solo con el proveedor. --}}
            isvEscogido: false,
            isvDeLaUltima: false,
            productos: @js($config['productos']),
            proveedor: $wire.get(@js($config['proveedor'])),
            buscar: '',
            resultados: [],
            abierto: false,
            buscando: false,
            buscado: false,
            turno: 0,
            espera: null,
            resaltada: null,
            avisoProveedor: '',
            silencio: false,
            {{-- Se quiso registrar sin confirmar el costo de alguno: se marcan. --}}
            faltaConfirmar: false,

            init() {
                if (! Array.isArray(this.lineas)) {
                    this.lineas = Object.values(this.lineas ?? {})
                }

                if (Array.isArray(this.habia) || ! this.habia) {
                    this.habia = {}
                }

                this.$wire.$watch(@js($config['proveedor']), (id) => this.cambioProveedor(id))
            },

            llamar(metodo, argumentos) {
                return Livewire.fireAction(this.$wire.__instance, 'callSchemaComponentMethod', [@js($config['clave']), metodo, argumentos], { async: true })
            },

            n(valor) {
                const numero = parseInt(valor, 10)

                return Number.isFinite(numero) ? numero : 0
            },

            {{-- Como se escribe: 1600 · 1600.00 · 1,600.00 · 1,600 (miles) · 320,50 (coma decimal). --}}
            decimal(valor) {
                if (typeof valor === 'number') {
                    return Number.isFinite(valor) ? valor : 0
                }

                let texto = String(valor ?? '').replace(/[a-z]+\.?/gi, '').replace(/[^0-9.,-]/g, '')
                const comaDecimal = texto.lastIndexOf(',') > texto.lastIndexOf('.') && ! /^-?[1-9]\d{0,2}(,\d{3})+$/.test(texto)

                texto = comaDecimal
                    ? texto.replace(/\./g, '').replace(/,(?=.*,)/g, '').replace(',', '.')
                    : texto.replace(/,/g, '')

                const numero = parseFloat(texto)

                return Number.isFinite(numero) ? numero : 0
            },

            redondear(numero) {
                return Math.round((numero + Number.EPSILON) * 100) / 100
            },

            dinero(numero) {
                return @js($config['simbolo']) + ' ' + Number(numero || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
            },

            {{-- ── Proveedor ── --}}
            cambioProveedor(id) {
                this.proveedor = id
                this.cerrarBusqueda()

                const antes = this.lineas.length
                this.lineas = this.lineas.filter((linea) => (this.productos[linea.producto_id]?.proveedores ?? []).map(Number).includes(Number(id)))

                const quitados = antes - this.lineas.length
                this.avisoProveedor = quitados === 0 ? '' : (quitados === 1 ? 'Se quitó 1 producto: no lo vende' : 'Se quitaron ' + quitados + ' productos: no los vende') + ' este proveedor.'
                this.isvDelProveedor(id)
            },

            {{-- ── ¿Los precios de la factura traen el ISV? ── --}}
            {{-- Como vino la última de ese proveedor, si no lo escogieron ya a mano. --}}
            async isvDelProveedor(id) {
                this.isvDeLaUltima = false

                if (! id || this.isvEscogido) {
                    return
                }

                let ultima = null

                try {
                    ultima = await this.llamar('ultimaSinIsv', { proveedor: Number(id) })
                } catch (e) {}

                if (Number(this.proveedor) !== Number(id) || this.isvEscogido) {
                    return
                }

                this.fijarSinIsv(ultima === true)
                this.isvDeLaUltima = typeof ultima === 'boolean'
            },

            {{-- El costo de los gravados cambia: lo que se había confirmado se vuelve a ver. --}}
            fijarSinIsv(valor) {
                if (Boolean(this.sinIsv) === valor) {
                    return
                }

                this.sinIsv = valor
                this.lineas.filter((linea) => this.productos[linea.producto_id]?.gravado).forEach((linea) => { linea.confirmado = false })
            },

            escogerSinIsv(valor) {
                this.isvEscogido = true
                this.isvDeLaUltima = false
                this.fijarSinIsv(valor)
            },

            notaDeIsv() {
                const como = this.sinIsv
                    ? 'Cópielos como vienen: el sistema les suma el ' + this.porciento(@js($config['tasa'])) + ' a los gravados.'
                    : 'Si la factura suma el ISV hasta abajo, marque «Vienen sin ISV».'

                return (this.isvDeLaUltima ? 'Como en la última compra a este proveedor. ' : '') + como
            },

            {{-- «con ISV», «sin ISV» o nada si es exento: lo que dice el campo. --}}
            rotuloIsv(linea) {
                return this.productos[linea.producto_id]?.gravado ? (this.sinIsv ? 'sin ISV' : 'con ISV') : ''
            },

            leFaltaIsv(linea, sinIsv) {
                return Boolean(sinIsv) && Boolean(this.productos[linea.producto_id]?.gravado)
            },

            {{-- ── Buscador ── --}}
            alEnfocar() {
                {{-- Volvió aquí con Enter desde el costo: espera a que escriba. --}}
                if (this.silencio) {
                    this.silencio = false

                    return
                }

                if (this.proveedor && this.buscar.trim() === '' && ! this.buscado) {
                    this.pedir('')
                }

                this.abierto = true
            },

            alEscribir() {
                clearTimeout(this.espera)
                this.abierto = true
                this.buscando = true
                this.espera = setTimeout(() => this.pedir(this.buscar.trim()), 300)
            },

            async pedir(texto) {
                const turno = ++this.turno
                let encontrados = []

                this.buscando = true

                try {
                    encontrados = await this.llamar('buscarProductos', { buscar: texto })
                } catch (e) {}

                if (turno !== this.turno) {
                    return
                }

                this.resultados = encontrados ?? []
                this.buscando = false
                this.buscado = true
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
                this.abierto = false
                this.buscado = false
                this.buscando = false
            },

            {{-- ── Líneas ── --}}
            presentacion(linea) {
                return (this.productos[linea.producto_id]?.presentaciones ?? []).find((pr) => Number(pr.id) === Number(linea.presentacion_id)) ?? null
            },

            {{-- Costo de hoy de la presentación de la línea, con ISV si es gravado. --}}
            hoy(linea) {
                return Number(this.presentacion(linea)?.costoHoy) || 0
            },

            presentaciones(linea) {
                return this.productos[linea.producto_id]?.presentaciones ?? []
            },

            {{-- La fila es otra presentación del producto de arriba: no repite el nombre. --}}
            sigue(i) {
                return i > 0 && Number(this.lineas[i - 1]?.producto_id) === Number(this.lineas[i]?.producto_id)
            },

            {{-- Computadora con teclado y ratón: el foco va solo de un campo al otro. En el teléfono no, para no abrir el teclado. --}}
            conTeclado() {
                return window.matchMedia('(min-width: 1024px) and (pointer: fine)').matches
            },

            {{-- La raíz se busca antes: al tocar un resultado, su botón ya no está cuando toca enfocar y desde él no se encuentra. --}}
            enfocar(i, campo) {
                const raiz = this.$root

                this.$nextTick(() => raiz.querySelectorAll('.lc-linea')[i]?.querySelector(campo)?.focus())
            },

            {{-- Tocar un producto: entra en su presentación más grande con el costo vacío (se escribe el de la factura), debajo de las otras filas de ese producto. Si ya estaba en esa presentación, le suma 1. --}}
            agregar(p) {
                const pr = (p.presentaciones ?? [])[0]

                if (! pr) {
                    return
                }

                this.productos[p.id] = p

                let i = this.lineas.findIndex((linea) => Number(linea.producto_id) === Number(p.id) && Number(linea.presentacion_id) === Number(pr.id))

                if (i >= 0) {
                    this.mover(this.lineas[i], 1)
                } else {
                    const ultima = this.lineas.findLastIndex((linea) => Number(linea.producto_id) === Number(p.id))
                    i = ultima >= 0 ? ultima + 1 : this.lineas.length
                    this.lineas.splice(i, 0, { producto_id: Number(p.id), presentacion_id: Number(pr.id), cantidad: 1, costo: '', total: null, confirmado: false, precio_venta: this.decision(p.id), llegaron: null })
                }

                this.avisoProveedor = ''
                this.cerrarBusqueda()
                this.$refs.buscador.blur()
                this.resaltar(i)

                if (this.conTeclado()) {
                    this.enfocar(i, '.lc-cant input')
                }
            },

            {{-- Enter en la cantidad: al total de esa fila (lo más fácil de copiar de la factura). --}}
            alCantidadEnter(evento) {
                evento.target.closest('.lc-linea')?.querySelector('.lc-del-total input')?.focus()
            },

            {{-- Enter en el total o en el costo: listo; en la computadora, de vuelta al buscador por el siguiente producto. --}}
            alCostoEnter(evento) {
                evento.target.blur()

                if (this.conTeclado() && this.proveedor) {
                    this.silencio = true
                    this.$refs.buscador.focus({ preventScroll: true })
                }
            },

            resaltar(i) {
                this.resaltada = i
                setTimeout(() => {
                    if (this.resaltada === i) {
                        this.resaltada = null
                    }
                }, 900)
            },

            quitar(i) {
                this.lineas.splice(i, 1)
            },

            {{-- "1 producto", "3 productos" o, si alguno viene en varias presentaciones, "2 productos (4 líneas)". --}}
            textoCuantos() {
                const productos = new Set(this.lineas.map((linea) => Number(linea.producto_id))).size
                const texto = productos === 1 ? '1 producto' : productos + ' productos'

                return this.lineas.length > productos ? texto + ' (' + this.lineas.length + ' líneas)' : texto
            },

            {{-- Las presentaciones del producto que todavía no tienen fila en la compra. --}}
            sinFila(linea) {
                const usadas = this.lineas.filter((otra) => Number(otra.producto_id) === Number(linea.producto_id)).map((otra) => Number(otra.presentacion_id))

                return (this.productos[linea.producto_id]?.presentaciones ?? []).filter((pr) => ! usadas.includes(Number(pr.id)))
            },

            {{-- Otra fila del mismo producto en la siguiente presentación que no está (10 CJ48 + 10 CJ32 + 5 UN), justo debajo. --}}
            otraPresentacion(i) {
                const linea = this.lineas[i]
                const pr = this.sinFila(linea)[0]

                if (! pr) {
                    return
                }

                this.lineas.splice(i + 1, 0, { producto_id: Number(linea.producto_id), presentacion_id: Number(pr.id), cantidad: 1, costo: '', total: null, confirmado: false, precio_venta: this.decision(linea.producto_id), llegaron: null })
                this.resaltar(i + 1)
            },

            {{-- Esa presentación ya tiene otra fila de este producto: no se escoge dos veces (se suma en la que ya está). --}}
            ocupada(i, pr) {
                const linea = this.lineas[i]

                return this.lineas.some((otra, j) => j !== i && Number(otra.producto_id) === Number(linea?.producto_id) && Number(otra.presentacion_id) === Number(pr.id))
            },

            {{-- Otra presentación: el costo escrito era de la otra, así que se vuelve a escribir. El total de la línea es el de la factura: se queda. --}}
            cambiarPresentacion(i, pr) {
                const linea = this.lineas[i]

                if (! linea || Number(linea.presentacion_id) === Number(pr.id) || this.ocupada(i, pr)) {
                    return
                }

                linea.presentacion_id = Number(pr.id)
                linea.confirmado = false

                if (! this.conTotal(linea)) {
                    linea.costo = ''
                }
            },

            {{-- Con el total de la factura escrito, otra cantidad cambia el costo de cada una; si no, cambia el total. --}}
            fijarCantidad(linea, valor) {
                linea.cantidad = Math.min(Math.max(this.n(valor), 1), @js($config['maximo']))

                if (this.entran(linea) >= linea.cantidad) {
                    linea.llegaron = null
                }

                this.repartirTotal(linea)
            },

            {{-- ── No llegó completo ── --}}
            {{-- Cuántas entran a la bodega: las que llegaron o, si no se dijo, todas las de la factura. --}}
            entran(linea) {
                return linea.llegaron === null || linea.llegaron === undefined ? this.n(linea.cantidad) : this.n(linea.llegaron)
            },

            incompleta(linea) {
                return this.entran(linea) < this.n(linea.cantidad)
            },

            fijarLlegaron(linea, valor) {
                const llegaron = Math.max(this.n(valor), 0)
                linea.llegaron = llegaron >= this.n(linea.cantidad) ? null : llegaron
            },

            {{-- Si entra algo del producto; del que no llegó nada no se pide cuánto había. --}}
            entraAlgo(productoId) {
                return this.lineas.some((linea) => Number(linea.producto_id) === Number(productoId) && this.entran(linea) > 0)
            },

            textoNoLlego(linea) {
                const faltan = this.n(linea.cantidad) - this.entran(linea)
                const vale = this.redondear(this.facturada(linea) - this.totalLinea(linea))

                return (faltan === 1 ? 'Falta 1 ' : 'Faltan ' + faltan.toLocaleString('en-US') + ' ') + (this.presentacion(linea)?.sigla ?? '') + (vale > 0 ? ': ' + this.dinero(vale) + ' para reclamarle al proveedor' : '') + '.'
            },

            mover(linea, paso) {
                this.fijarCantidad(linea, this.n(linea.cantidad) + paso)
            },

            {{-- Se escribió el total de la línea: ese manda y el costo de cada una sale de él. --}}
            conTotal(linea) {
                return Number(linea.total) > 0
            },

            repartirTotal(linea) {
                if (! this.conTotal(linea)) {
                    return
                }

                const costo = this.r4(Number(linea.total) / Math.max(1, this.n(linea.cantidad)))

                if (costo !== Number(linea.costo)) {
                    linea.costo = costo
                    linea.confirmado = false
                }
            },

            fijarTotal(linea, valor) {
                const total = this.redondear(this.decimal(valor))

                if (total <= 0) {
                    linea.total = null
                    linea.costo = ''
                    linea.confirmado = false

                    return
                }

                linea.total = total
                this.repartirTotal(linea)
            },

            fijarCosto(linea, valor) {
                const costo = this.r4(this.decimal(valor))

                if (costo !== Number(linea.costo)) {
                    linea.confirmado = false
                }

                linea.total = null
                linea.costo = costo > 0 ? costo : ''
            },

            {{-- 1600 se ve 1,600.00; si trae más decimales (33.3333), se dejan. --}}
            mostrarCosto(costo) {
                if (costo === '' || costo === null || costo === undefined || Number(costo) <= 0) {
                    return ''
                }

                return Number(costo).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 4 })
            },

            {{-- El total de la línea como está en la factura: el escrito o, si no, costo × cantidad. --}}
            escrito(linea) {
                return this.conTotal(linea) ? Number(linea.total) : this.redondear(this.n(linea.cantidad) * this.decimal(linea.costo))
            },

            {{-- Lo facturado de la línea, ya con ISV (RegistrarCompra::lineasConIsv y facturadoDe). --}}
            facturada(linea, sinIsv = this.sinIsv) {
                if (! this.leFaltaIsv(linea, sinIsv)) {
                    return this.escrito(linea)
                }

                const factor = 1 + @js($config['tasa'])

                return this.conTotal(linea)
                    ? Math.round((Number(linea.total) * factor + 0.000001) * 100) / 100
                    : this.redondear(this.n(linea.cantidad) * this.costoReal(linea, sinIsv))
            },

            {{-- Lo que cuesta cada una, ya con ISV: con lo que se compara y lo que entra a la bodega. --}}
            costoReal(linea, sinIsv = this.sinIsv) {
                if (! this.leFaltaIsv(linea, sinIsv)) {
                    return this.decimal(linea.costo)
                }

                return this.conTotal(linea)
                    ? this.r4(this.facturada(linea, sinIsv) / Math.max(1, this.n(linea.cantidad)))
                    : this.r4(this.decimal(linea.costo) * (1 + @js($config['tasa'])) + 0.000000001)
            },

            {{-- Lo que suma lo que entra de la línea, con ISV (RegistrarCompra::totalDe). --}}
            totalLinea(linea) {
                return this.incompleta(linea) ? this.redondear(this.entran(linea) * this.costoReal(linea)) : this.facturada(linea)
            },

            total() {
                return this.redondear(this.lineas.reduce((suma, linea) => suma + this.totalLinea(linea), 0))
            },

            {{-- Lo que suman los productos como los trae la factura, también lo que no llegó: esto se compara con el total impreso. --}}
            facturado(sinIsv = this.sinIsv) {
                return this.redondear(this.lineas.reduce((suma, linea) => suma + this.facturada(linea, sinIsv), 0))
            },

            noLlego() {
                return this.redondear(this.facturado() - this.total())
            },

            {{-- El ISV que trae la factura: sale del total de lo gravado. --}}
            isv() {
                const tasa = @js($config['tasa'])

                return this.redondear(this.lineas
                    .filter((linea) => this.productos[linea.producto_id]?.gravado)
                    .reduce((suma, linea) => suma + this.totalLinea(linea) - this.redondear(this.totalLinea(linea) / (1 + tasa)), 0))
            },

            r4(numero) {
                return Math.round((numero + Number.EPSILON) * 10000) / 10000
            },

            conIsv(monto, gravado) {
                return this.r4(gravado ? monto * (1 + @js($config['tasa'])) : monto)
            },

            {{-- Las líneas de ese producto que entran y ya tienen costo. --}}
            conCosto(productoId) {
                return this.lineas.filter((linea) => Number(linea.producto_id) === Number(productoId) && this.presentacion(linea) && this.entran(linea) >= 1 && this.decimal(linea.costo) > 0)
            },

            trae(pr) {
                return Math.max(1, Number(pr?.contenido) || 1)
            },

            {{-- Las unidades que había en la bodega antes de la compra. Al de stock infinito se le cuenta lo que se escribe abajo (y si todavía no, lo del sistema), como RegistrarCompra. --}}
            unidadesAntes(productoId) {
                const p = this.productos[productoId]

                if (! ['aqui', 'todas'].includes(p?.infinito)) {
                    return Number(p?.unidades) || 0
                }

                return (p.presentaciones ?? []).reduce((suma, pr) => {
                    const habia = this.habiaDe(productoId, pr.id)

                    return suma + (habia === '' ? this.n(pr.existencia) : this.n(habia)) * this.trae(pr)
                }, 0)
            },

            {{-- Costo por unidad, sin ISV, con que queda el producto después de TODAS sus líneas en esta compra, en el orden de RegistrarCompra: el costo es uno por unidad (promedio con las unidades que había en la bodega, en cualquier presentación, o el último). null si todavía no hay costo escrito. --}}
            costoUnidadFinal(productoId) {
                const p = this.productos[productoId]
                const lineas = this.conCosto(productoId).sort((a, b) => Number(a.presentacion_id) - Number(b.presentacion_id))

                if (! p || lineas.length === 0) {
                    return null
                }

                let unidades = this.unidadesAntes(productoId)
                let porUnidad = Number(p.costoUnidad) || 0

                for (const linea of lineas) {
                    const trae = this.trae(this.presentacion(linea))
                    const entran = this.entran(linea) * trae
                    const deCompra = this.costoReal(linea) / (p.gravado ? 1 + @js($config['tasa']) : 1) / trae

                    porUnidad = @js($config['metodo']) === 'ultimo' || unidades <= 0 || porUnidad <= 0
                        ? deCompra
                        : (unidades * porUnidad + entran * deCompra) / (unidades + entran)
                    unidades += entran
                }

                return porUnidad
            },

            {{-- ── Precio de venta: dejar el actual o ajustarlo con el % (App\Enums\PrecioEnCompra) ── --}}
            {{-- Lo que se escogió para el producto: 'dejar', 'ajustar' o null (cada presentación como está). --}}
            decision(productoId) {
                return this.lineas.find((linea) => Number(linea.producto_id) === Number(productoId) && linea.precio_venta)?.precio_venta ?? null
            },

            decidirPrecio(productoId, decision) {
                this.lineas.filter((linea) => Number(linea.producto_id) === Number(productoId)).forEach((linea) => { linea.precio_venta = decision })
            },

            {{-- Si la presentación queda con el precio de hoy. Sin precio todavía no hay cuál dejar (PrecioEnCompra::seDeja). --}}
            seDeja(productoId, pr) {
                const decision = this.decision(productoId)

                return Number(pr.precioHoy) > 0 && (decision === null ? Boolean(pr.fijo) : decision === 'dejar')
            },

            {{-- El botón marcado: 'dejar', 'ajustar' o 'cada' (sin escoger, y unas son fijas y otras con %). --}}
            modoPrecio(productoId) {
                const conPrecio = (this.productos[productoId]?.presentaciones ?? []).filter((pr) => Number(pr.precioHoy) > 0)
                const seDejan = conPrecio.filter((pr) => this.seDeja(productoId, pr)).length

                return seDejan === 0 ? 'ajustar' : (seDejan === conPrecio.length ? 'dejar' : 'cada')
            },

            tienePrecio(productoId) {
                return (this.productos[productoId]?.presentaciones ?? []).some((pr) => Number(pr.precioHoy) > 0)
            },

            porciento(parte) {
                return String(Math.round(parte * 10000) / 100) + ' %'
            },

            {{-- El % de utilidad del producto: «22 %» o, si no es el mismo en todas, «CJ12 24 % · UN 22 %». Con el costo escrito, el que queda; sin él, el suyo (o el de su categoría) y, si su precio es fijo, el que deja con el costo de hoy. --}}
            utilidadDe(p) {
                const quedan = this.quedan(p?.id)
                const suyas = (p?.presentaciones ?? []).map((pr) => {
                    const queda = quedan.find((q) => Number(q.id) === Number(pr.id))
                    const precio = Number(pr.precioHoy)

                    if (queda) {
                        return [pr.sigla, queda.utilidad]
                    }

                    if (this.seDeja(p.id, pr)) {
                        return [pr.sigla, Number(pr.costoHoy) > 0 ? this.porciento((precio - Number(pr.costoHoy)) / precio) : 'según su precio fijo (' + this.dinero(precio) + ')']
                    }

                    return [pr.sigla, this.porciento(Number(pr.margen ?? p.margen))]
                })

                return new Set(suyas.map(([, utilidad]) => utilidad)).size === 1 ? suyas[0][1] : suyas.map((suya) => suya.join(' ')).join(' · ')
            },

            {{-- «Ajustar con 16 %» o, si cada una tiene el suyo, «Ajustar con su %». --}}
            textoAjustar(productoId) {
                const p = this.productos[productoId]
                const suyos = [...new Set((p?.presentaciones ?? []).map((pr) => this.porciento(Number(pr.margen ?? p.margen))))]

                return 'Ajustar con ' + (suyos.length === 1 ? suyos[0] : 'su %')
            },

            {{-- Qué pasa con lo escogido y en cuánto quedaría con la otra. --}}
            notaDePrecio(productoId) {
                const filas = this.quedan(productoId)
                const modo = this.modoPrecio(productoId)
                const lista = (campo) => filas.filter((q) => q[campo] > 0).map((q) => q.sigla + ' ' + this.dinero(q[campo])).join(' · ')

                if (! this.tienePrecio(productoId)) {
                    return 'Todavía no tiene precio de venta: sale del costo.'
                }

                if (modo === 'dejar') {
                    return 'Queda fijo: las compras no lo mueven. Ajustado quedaría en ' + lista('ajustado') + '.'
                }

                if (modo === 'ajustar') {
                    return 'Sale del costo nuevo y lo sigue en cada compra. Si lo deja, sigue en ' + lista('precioHoy') + '.'
                }

                return 'Como está hoy: ' + filas.map((q) => q.sigla + (q.seDeja ? ' es fijo y se queda' : ' va con % y se ajusta')).join('; ') + '.'
            },

            {{-- Si alguna sale del costo con 0 %: se vendería sin ganar nada. --}}
            sinUtilidad(productoId) {
                const p = this.productos[productoId]

                return (p?.presentaciones ?? []).some((pr) => ! this.seDeja(productoId, pr) && Number(pr.margen ?? p.margen) <= 0)
            },

            {{-- Las que con el precio que queda se venden bajo el costo. --}}
            bajoElCosto(productoId) {
                return this.quedan(productoId).filter((q) => q.bajo).map((q) => q.sigla).join(' y ')
            },

            {{-- «Cómo queda»: cada presentación del producto (la caja y la unidad) con su costo de hoy, el de esta compra, en cuánto queda y su precio (el que se deja o el ajustado), con ISV si es gravado. --}}
            quedan(productoId) {
                const p = this.productos[productoId]
                const porUnidad = this.costoUnidadFinal(productoId)

                if (! p || porUnidad === null) {
                    return []
                }

                const lineas = this.conCosto(productoId)
                const compradas = lineas.reduce((suma, linea) => suma + this.entran(linea) * this.trae(this.presentacion(linea)), 0)
                const pagado = lineas.reduce((suma, linea) => suma + this.totalLinea(linea), 0)

                return (p.presentaciones ?? []).map((pr) => {
                    const suya = lineas.find((linea) => Number(linea.presentacion_id) === Number(pr.id))
                    const final = this.r4(porUnidad * this.trae(pr))
                    const margen = Number(pr.margen ?? p.margen)
                    const costo = this.redondear(this.conIsv(final, p.gravado))
                    const ajustado = this.redondear(this.conIsv(this.r4(final / (1 - margen)), p.gravado))
                    const seDeja = this.seDeja(productoId, pr)
                    const precio = seDeja ? Number(pr.precioHoy) : ajustado

                    return {
                        id: pr.id,
                        sigla: pr.sigla,
                        costoHoy: Number(pr.costoHoy) || 0,
                        compra: this.redondear(suya ? this.costoReal(suya) : pagado / compradas * this.trae(pr)),
                        costo,
                        precioHoy: Number(pr.precioHoy) || 0,
                        precio,
                        ajustado,
                        seDeja,
                        {{-- La que deja de verdad: con el precio que se queda no es la del %. --}}
                        utilidad: this.porciento(seDeja ? (precio - costo) / precio : margen),
                        bajo: precio < costo - 0.005,
                    }
                })
            },

            {{-- Por qué el costo que queda no es el de la compra: se promedia con lo que ya había. --}}
            notaDeQueda(productoId) {
                const p = this.productos[productoId]

                if (@js($config['metodo']) === 'ultimo') {
                    return 'queda el costo de esta compra (último costo)'
                }

                if (! p || this.unidadesAntes(productoId) <= 0 || Number(p.costoUnidad) <= 0) {
                    return 'no había en bodega con costo: queda el de esta compra'
                }

                const habia = (p.presentaciones ?? [])
                    .map((pr) => {
                        const escrito = this.conInfinito({ producto_id: productoId }) ? this.habiaDe(productoId, pr.id) : ''

                        return [escrito === '' ? this.n(pr.existencia) : this.n(escrito), pr.sigla]
                    })
                    .filter(([cuantas]) => cuantas !== 0)
                    .map(([cuantas, sigla]) => cuantas.toLocaleString('en-US') + ' ' + sigla)
                    .join(' · ')

                return 'promediado con lo que ya había (' + habia + ')'
            },

            {{-- La cuenta, para revisarla contra la factura: "5 CJ24 · L 320.00 cada caja con ISV · L 278.26 sin ISV · L 13.33 cada unidad". --}}
            cuenta(linea) {
                const p = this.productos[linea.producto_id]
                const pr = this.presentacion(linea)
                const costo = this.costoReal(linea)

                if (! p || ! pr || costo <= 0) {
                    return ''
                }

                const partes = [this.n(linea.cantidad).toLocaleString('en-US') + ' ' + pr.sigla, this.dinero(costo) + ' cada ' + pr.medida + (p.gravado ? ' con ISV' : '')]

                if (p.gravado) {
                    partes.push(this.dinero(costo / (1 + @js($config['tasa']))) + ' sin ISV')
                }

                if (this.trae(pr) > 1) {
                    partes.push(this.dinero(costo / this.trae(pr)) + ' cada unidad')
                }

                return partes.join(' · ')
            },

            {{-- Sin costo escrito todavía: a cuánto está hoy. --}}
            deHoy(linea) {
                const pr = this.presentacion(linea)

                if (! pr || this.decimal(linea.costo) > 0) {
                    return ''
                }

                return Number(pr.costoHoy) > 0 ? 'Hoy: costo ' + this.dinero(pr.costoHoy) + ' · precio ' + this.dinero(pr.precioHoy) : 'Todavía sin costo'
            },

            claseCambio(antes, despues) {
                {{-- Un centavo es redondeo, no cambio. --}}
                if (antes <= 0 || Math.abs(despues - antes) < 0.015) {
                    return ''
                }

                return despues > antes ? 'lc-sube' : 'lc-baja'
            },

            {{-- ── Costo muy distinto al de hoy (error de dedo) ── --}}
            {{-- Cuánto cambia el costo escrito contra el de hoy: 0.25 = 25 % más caro. --}}
            cambio(linea) {
                const hoy = this.hoy(linea)
                const costo = this.costoReal(linea)

                return hoy > 0 && costo > 0 ? (costo - hoy) / hoy : 0
            },

            pideConfirmar(linea) {
                return this.entran(linea) > 0 && Math.abs(this.cambio(linea)) > @js($config['confirma'])
            },

            porConfirmar() {
                return this.lineas.filter((linea) => this.pideConfirmar(linea) && ! linea.confirmado).length
            },

            textoCambio(linea) {
                const cambio = this.cambio(linea)

                return Math.round(Math.abs(cambio) * 100).toLocaleString('en-US') + ' % ' + (cambio > 0 ? 'más caro' : 'más barato') + ' que hoy'
            },

            avisoCosto(linea) {
                return Math.abs(this.cambio(linea)) >= @js($config['avisa']) && ! this.pideConfirmar(linea) ? 'Ojo: ' + this.textoCambio(linea) + '. ¿Está bien escrito?' : ''
            },

            {{-- Escribieron en el costo lo que parece el total de la línea (L 1,600 por 5 cajas que valen como L 320). --}}
            pareceTotal(linea) {
                const cuantas = this.n(linea.cantidad)
                const hoy = this.hoy(linea)

                return ! this.conTotal(linea) && cuantas > 1 && this.cambio(linea) > @js($config['confirma'])
                    && Math.abs(this.costoReal(linea) / cuantas - hoy) / hoy <= @js($config['confirma'])
            },

            {{-- Registrar con un costo sin confirmar: no se manda y lleva al primero. --}}
            alRegistrar(evento) {
                if (this.porConfirmar() === 0) {
                    return
                }

                evento.preventDefault()
                this.faltaConfirmar = true

                const i = this.lineas.findIndex((linea) => this.pideConfirmar(linea) && ! linea.confirmado)
                this.$nextTick(() => this.$root.querySelectorAll('.lc-linea')[i]?.scrollIntoView({ block: 'center', behavior: 'smooth' }))
            },

            {{-- ── ¿Cuadra con la factura? ── --}}
            fijarFactura(valor) {
                const total = this.redondear(this.decimal(valor))
                this.factura = total > 0 ? total : null
            },

            {{-- Como Compra::textoDelCuadre: null si no se escribió el total de la factura o no hay productos. --}}
            cuadre() {
                if (! (Number(this.factura) > 0) || this.lineas.length === 0) {
                    return null
                }

                const diferencia = this.redondear(this.facturado() - Number(this.factura))

                if (Math.abs(diferencia) <= @js($config['cuadra'])) {
                    return { bien: true, texto: 'Cuadra con la factura' }
                }

                return { bien: false, falta: diferencia < 0, texto: diferencia < 0 ? 'Faltan ' + this.dinero(-diferencia) : 'Sobran ' + this.dinero(diferencia) }
            },

            {{-- No cuadra, pero al revés sí: lo que pasa es el ISV. --}}
            esPorElIsv() {
                const cuadre = this.cuadre()

                return cuadre !== null && ! cuadre.bien && Math.abs(this.redondear(this.facturado(! this.sinIsv) - Number(this.factura))) <= @js($config['cuadra'])
            },

            {{-- ── Stock infinito en esta bodega: al registrar se le quita y se escribe cuánto había antes de la compra. ── --}}
            conInfinito(linea) {
                return ['aqui', 'todas'].includes(this.productos[linea.producto_id]?.infinito) && this.entraAlgo(linea.producto_id)
            },

            ultimaDelProducto(i) {
                const id = Number(this.lineas[i]?.producto_id)

                return this.lineas.findLastIndex((otra) => Number(otra.producto_id) === id) === i
            },

            habiaDe(productoId, presentacionId) {
                const todo = Array.isArray(this.habia) || ! this.habia ? {} : this.habia
                const valor = todo['p' + productoId]?.['r' + presentacionId]

                return valor === undefined || valor === null ? '' : valor
            },

            {{-- Siempre un objeto con claves p/r: así no se vuelve lista al ir y volver del servidor. --}}
            fijarHabia(productoId, presentacionId, valor) {
                const todo = Array.isArray(this.habia) || ! this.habia ? {} : { ...this.habia }
                const suyo = { ...(todo['p' + productoId] ?? {}) }
                const numero = parseInt(valor, 10)

                if (String(valor).trim() !== '' && Number.isFinite(numero) && numero >= 0) {
                    suyo['r' + presentacionId] = Math.min(numero, @js($config['maximo']))
                } else {
                    delete suyo['r' + presentacionId]
                }

                todo['p' + productoId] = suyo
                this.habia = todo
            },

            {{-- Lo que queda de cada presentación: lo que había (o lo del sistema, si todavía no se escribe) + lo que entra. --}}
            textoQueda(productoId) {
                const partes = (this.productos[productoId]?.presentaciones ?? []).map((pr) => {
                    const habia = this.habiaDe(productoId, pr.id)
                    const entra = this.lineas
                        .filter((linea) => Number(linea.producto_id) === Number(productoId) && Number(linea.presentacion_id) === Number(pr.id))
                        .reduce((suma, linea) => suma + this.entran(linea), 0)
                    const queda = (habia === '' ? this.n(pr.existencia) : this.n(habia)) + entra

                    return queda === 0 ? '' : queda.toLocaleString('en-US') + ' ' + pr.sigla
                }).filter((parte) => parte !== '')

                return partes.length === 0 ? '0' : partes.join(' · ')
            },

            {{-- Cuántos productos de la compra pierden el stock infinito. --}}
            cuantosInfinitos() {
                return new Set(this.lineas.filter((linea) => this.conInfinito(linea)).map((linea) => Number(linea.producto_id))).size
            },

            meta(linea) {
                const p = this.productos[linea.producto_id]

                if (! p) {
                    return ''
                }

                // De otro proveedor: queda anotado que este también lo vende.
                const deOtro = ! (p.proveedores ?? []).map(Number).includes(Number(this.proveedor))

                return p.codigo + (p.gravado ? '' : ' · exento') + (deOtro ? ' · de ' + (p.proveedorNombre ?? 'otro proveedor') + ' (queda que este también lo vende)' : '')
            },
        }"
    >
        {{-- ¿Los precios de la factura traen el ISV o lo suma hasta abajo? --}}
        <div class="lc-impuesto" x-show="proveedor" x-cloak>
            <span class="lc-impuesto-titulo">Los precios de la factura</span>
            <div class="lc-segmento" role="radiogroup" aria-label="Si los precios de la factura traen el ISV">
                <button type="button" role="radio" x-bind:class="{ 'lc-activo': ! sinIsv }" x-bind:aria-checked="! sinIsv" x-on:click="escogerSinIsv(false)">Ya traen el ISV</button>
                <button type="button" role="radio" x-bind:class="{ 'lc-activo': sinIsv }" x-bind:aria-checked="Boolean(sinIsv)" x-on:click="escogerSinIsv(true)">Vienen sin ISV</button>
            </div>
            <span class="lc-impuesto-nota" x-text="notaDeIsv()"></span>
        </div>

        {{-- Buscador --}}
        <div class="lc-buscador" x-on:click.outside="abierto = false">
            <div class="fi-input-wrp" x-bind:class="{ 'fi-disabled': ! proveedor }">
                <div class="fi-input-wrp-prefix fi-input-wrp-prefix-has-content fi-inline">
                    {{ svg('heroicon-m-magnifying-glass', 'fi-icon fi-size-md') }}
                </div>

                <div class="fi-input-wrp-content-ctn">
                    <input
                        x-ref="buscador"
                        x-model="buscar"
                        x-on:focus="alEnfocar()"
                        x-on:input="alEscribir()"
                        x-on:keydown.enter.prevent="alEnter()"
                        x-on:keydown.escape.prevent="cerrarBusqueda()"
                        x-bind:disabled="! proveedor"
                        x-bind:placeholder="proveedor ? 'Código o nombre del producto' : 'Escoja primero el proveedor'"
                        type="search"
                        enterkeyhint="search"
                        autocomplete="off"
                        aria-label="Buscar producto por código o nombre"
                        class="fi-input"
                    />
                </div>

                <div class="fi-input-wrp-suffix fi-inline" x-show="buscando" x-cloak>
                    {{ svg('heroicon-m-arrow-path', 'fi-icon fi-size-md animate-spin') }}
                </div>
            </div>

            <div class="lc-resultados" x-show="abierto && buscado" x-cloak>
                <template x-for="p in resultados" x-bind:key="p.id">
                    <button type="button" class="lc-resultado" x-on:click="agregar(p)">
                        <span>
                            <span class="lc-resultado-nombre" x-text="p.descripcion"></span>
                            <span class="lc-resultado-meta" x-text="p.codigo + ' · ' + (p.presentaciones ?? []).map((pr) => pr.sigla).join(' · ') + (p.gravado ? '' : ' · exento') + ' · utilidad ' + utilidadDe(p) + (p.infinito === 'aqui' ? ' · ∞ stock infinito en esta bodega' : (p.infinito === 'todas' ? ' · ∞ stock infinito' : ''))"></span>
                            <span class="lc-resultado-otro" x-show="p.deOtro" x-text="'De ' + (p.proveedorNombre ?? 'otro proveedor') + ': al registrar queda que este proveedor también lo vende'"></span>
                        </span>
                        <span class="lc-resultado-costo">
                            <span>costo hoy</span>
                            <strong x-text="Number(p.presentaciones?.[0]?.costoHoy) > 0 ? dinero(p.presentaciones[0].costoHoy) : '—'"></strong>
                            <span x-text="p.presentaciones?.[0]?.sigla ?? ''"></span>
                        </span>
                    </button>
                </template>

                <div class="lc-nota" x-show="resultados.length === 0">No hay productos activos con ese código o nombre.</div>
            </div>
        </div>

        <div class="lc-aviso-proveedor" x-show="avisoProveedor !== ''" x-cloak x-text="avisoProveedor"></div>

        {{-- Lista --}}
        <div class="lc-tabla" x-show="lineas.length > 0">
            <div class="lc-lista">
                <div class="lc-cabeza" aria-hidden="true">
                    <span>Producto</span>
                    <span>Viene en</span>
                    <span>Cantidad</span>
                    <span>Costo c/u</span>
                    <span>Total de la línea</span>
                </div>

                <template x-for="(linea, i) in lineas" x-bind:key="linea.producto_id + '-' + linea.presentacion_id + '-' + i">
                    <div class="lc-linea" x-bind:class="{ 'lc-primera': i === 0, 'lc-sigue': sigue(i), 'lc-resaltada': resaltada === i }" x-effect="if (resaltada === i) $nextTick(() => $el.scrollIntoView({ block: 'nearest', behavior: 'smooth' }))">
                        <div class="lc-producto">
                            <div class="lc-nombre" x-text="productos[linea.producto_id]?.descripcion ?? ('Producto ' + linea.producto_id)"></div>
                        </div>

                        <button type="button" class="lc-quitar" x-on:click="quitar(i)" tabindex="-1" aria-label="Quitar de la compra" title="Quitar">
                            {{ svg('heroicon-m-x-mark') }}
                        </button>

                        <div class="lc-control">
                            {{-- En qué presentación viene --}}
                            <div class="lc-pres">
                                <div class="lc-segmento" x-show="presentaciones(linea).length > 1">
                                    <template x-for="pr in presentaciones(linea)" x-bind:key="'pres-' + pr.id">
                                        <button type="button" tabindex="-1" x-bind:class="{ 'lc-activo': Number(linea.presentacion_id) === Number(pr.id) }" x-bind:disabled="ocupada(i, pr)" x-bind:title="ocupada(i, pr) ? pr.nombre + ': ya está en otra fila' : pr.nombre" x-on:click="cambiarPresentacion(i, pr)" x-text="pr.sigla"></button>
                                    </template>
                                </div>
                                <span class="lc-sigla" x-show="presentaciones(linea).length <= 1" x-bind:title="presentacion(linea)?.nombre ?? ''" x-text="presentacion(linea)?.sigla ?? ''"></span>
                            </div>

                            <div class="lc-cant">
                                <div class="lc-stepper">
                                    <button type="button" class="lc-paso" tabindex="-1" x-on:click="mover(linea, -1)" x-bind:disabled="n(linea.cantidad) <= 1" aria-label="Uno menos">{{ svg('heroicon-m-minus') }}</button>
                                    <input
                                        type="number"
                                        inputmode="numeric"
                                        min="1"
                                        enterkeyhint="next"
                                        x-bind:aria-label="'Cantidad de ' + (presentacion(linea)?.plural ?? 'unidades')"
                                        x-bind:value="linea.cantidad"
                                        x-on:focus="$event.target.select()"
                                        x-on:change="fijarCantidad(linea, $event.target.value); $event.target.value = linea.cantidad"
                                        x-on:keydown.enter.prevent="alCantidadEnter($event)"
                                    >
                                    <button type="button" class="lc-paso" tabindex="-1" x-on:click="mover(linea, 1)" aria-label="Uno más">{{ svg('heroicon-m-plus') }}</button>
                                </div>
                            </div>
                        </div>

                        {{-- Costo de cada una y total de la línea: se escribe uno y el otro sale solo --}}
                        <div class="lc-monto">
                            <label class="lc-precio">
                                <span class="lc-rotulo" x-text="'Costo c/u' + (rotuloIsv(linea) === '' ? '' : ' (' + rotuloIsv(linea) + ')')"></span>
                                <span class="lc-costo" x-bind:class="{ 'lc-falta': linea.costo === '', 'lc-sale-solo': conTotal(linea) }" x-bind:title="conTotal(linea) ? 'Sale del total de la línea ÷ la cantidad' : ''">
                                    <span>{{ $config['simbolo'] }}</span>
                                    <input
                                        type="text"
                                        inputmode="decimal"
                                        enterkeyhint="done"
                                        placeholder="0.00"
                                        x-bind:aria-label="'Costo de cada ' + (presentacion(linea)?.medida ?? 'una') + ' como viene en la factura' + ', ' + (rotuloIsv(linea) || 'exento')"
                                        x-bind:value="mostrarCosto(linea.costo)"
                                        x-on:focus="$event.target.select()"
                                        x-on:change="fijarCosto(linea, $event.target.value); $event.target.value = mostrarCosto(linea.costo)"
                                        x-on:keydown.enter.prevent="alCostoEnter($event)"
                                    >
                                    {{-- Gravado: con ISV o sin él, como venga la factura; exento, tal cual. --}}
                                    <em class="lc-isv" x-show="rotuloIsv(linea) !== ''" aria-hidden="true" x-text="rotuloIsv(linea)"></em>
                                </span>
                            </label>

                            <label class="lc-del-total">
                                <span class="lc-rotulo" x-text="'Total de la línea' + (rotuloIsv(linea) === '' ? '' : ' (' + rotuloIsv(linea) + ')')"></span>
                                <span class="lc-costo" x-bind:class="{ 'lc-falta': linea.costo === '', 'lc-sale-solo': linea.costo !== '' && ! conTotal(linea) }" x-bind:title="linea.costo !== '' && ! conTotal(linea) ? 'Sale del costo de cada una × la cantidad' : ''">
                                    <span>{{ $config['simbolo'] }}</span>
                                    <input
                                        type="text"
                                        inputmode="decimal"
                                        enterkeyhint="done"
                                        placeholder="0.00"
                                        x-bind:aria-label="'Total de la línea como viene en la factura' + ', ' + (rotuloIsv(linea) || 'exento')"
                                        x-bind:value="mostrarCosto(escrito(linea))"
                                        x-on:focus="$event.target.select()"
                                        x-on:change="fijarTotal(linea, $event.target.value); $event.target.value = mostrarCosto(escrito(linea))"
                                        x-on:keydown.enter.prevent="alCostoEnter($event)"
                                    >
                                    <em class="lc-isv" x-show="rotuloIsv(linea) !== ''" aria-hidden="true" x-text="rotuloIsv(linea)"></em>
                                </span>
                            </label>
                        </div>

                        {{-- Código, la cuenta para revisarla contra la factura y, sin costo todavía, a cuánto está hoy --}}
                        <div class="lc-sub">
                            <span x-show="! sigue(i)" x-text="meta(linea)"></span>
                            <span class="lc-utilidad" x-show="! sigue(i)" x-text="'Utilidad ' + utilidadDe(productos[linea.producto_id])"></span>
                            <span x-show="cuenta(linea) !== ''" title="El «sin ISV» es el precio unitario que trae la factura; si la línea trae descuento, aquí sale menor porque ya va restado"><b x-text="cuenta(linea)"></b></span>
                            <span x-show="deHoy(linea) !== ''" x-text="deHoy(linea)"></span>
                            <span class="lc-pista" x-show="linea.costo === ''">Escriba el total de la línea o el costo de cada una</span>
                            <span class="lc-aviso-costo" x-show="avisoCosto(linea) !== ''" x-text="avisoCosto(linea)"></span>
                            <span class="lc-acciones">
                                <button type="button" class="lc-enlace" tabindex="-1" x-show="! incompleta(linea)" x-on:click="fijarLlegaron(linea, n(linea.cantidad) - 1)" title="La factura lo trae pero no llegó, o llegaron menos">No llegó completo</button>
                                <button type="button" class="lc-otra" tabindex="-1" x-show="sinFila(linea).length > 0 && ultimaDelProducto(i)" x-on:click="otraPresentacion(i)">
                                    {{ svg('heroicon-m-plus') }}
                                    <span x-text="'Otra presentación (' + sinFila(linea).map((pr) => pr.sigla).join(', ') + ')'"></span>
                                </button>
                            </span>
                        </div>

                        {{-- No llegó completo: entra lo que llegó, a lo que costó cada una según la factura --}}
                        <div class="lc-llego" x-show="incompleta(linea)" x-cloak>
                            <span>La factura trae <b x-text="n(linea.cantidad).toLocaleString('en-US') + ' ' + (presentacion(linea)?.sigla ?? '')"></b>. Llegaron</span>
                            <div class="lc-stepper">
                                <button type="button" class="lc-paso" tabindex="-1" x-on:click="fijarLlegaron(linea, entran(linea) - 1)" x-bind:disabled="entran(linea) <= 0" aria-label="Llegó una menos">{{ svg('heroicon-m-minus') }}</button>
                                <input
                                    type="number"
                                    inputmode="numeric"
                                    min="0"
                                    x-bind:max="n(linea.cantidad)"
                                    x-bind:aria-label="'Cuántas llegaron de las ' + n(linea.cantidad) + ' de la factura'"
                                    x-bind:value="entran(linea)"
                                    x-on:focus="$event.target.select()"
                                    x-on:change="fijarLlegaron(linea, $event.target.value); $event.target.value = entran(linea)"
                                    x-on:keydown.enter.prevent="$event.target.blur()"
                                >
                                <button type="button" class="lc-paso" tabindex="-1" x-on:click="fijarLlegaron(linea, entran(linea) + 1)" aria-label="Llegó una más">{{ svg('heroicon-m-plus') }}</button>
                            </div>
                            <span class="lc-llego-texto"><b x-text="textoNoLlego(linea)"></b> <span x-text="entran(linea) === 0 ? 'No entra nada a la bodega ni cambia el costo.' : 'Entra solo lo que llegó y el costo de cada una no cambia.'"></span></span>
                            <button type="button" class="lc-enlace" x-show="entran(linea) > 0" x-on:click="fijarLlegaron(linea, 0)">No llegó nada</button>
                            <button type="button" class="lc-enlace" x-on:click="fijarLlegaron(linea, linea.cantidad)">Sí llegó completo</button>
                        </div>

                        {{-- Costo muy distinto al de hoy: no se registra hasta confirmarlo --}}
                        <div class="lc-alto" x-show="pideConfirmar(linea)" x-cloak x-bind:class="{ 'lc-listo': linea.confirmado, 'lc-buscado': faltaConfirmar && ! linea.confirmado }">
                            <span class="lc-alto-texto">
                                Cada <span x-text="presentacion(linea)?.medida"></span> sale a <b x-text="dinero(costoReal(linea))"></b>: <b x-text="textoCambio(linea)"></b> (<span x-text="dinero(hoy(linea))"></span>). <span x-show="! linea.confirmado">Revise la cantidad y el total.</span>
                            </span>
                            <button type="button" class="lc-alto-total" x-show="pareceTotal(linea)" x-on:click="fijarTotal(linea, linea.costo)" x-text="dinero(decimal(linea.costo)) + ' es el total de ' + (n(linea.cantidad) === 1 ? 'la línea' : 'las ' + n(linea.cantidad))"></button>
                            <label class="lc-alto-bien">
                                <input type="checkbox" class="fi-checkbox-input" x-bind:checked="Boolean(linea.confirmado)" x-on:change="linea.confirmado = $event.target.checked">
                                Sí, el costo está bien
                            </label>
                        </div>

                        {{-- Cómo quedan la caja y la unidad con todas las líneas del producto --}}
                        <div class="lc-queda" x-show="ultimaDelProducto(i) && quedan(linea.producto_id).length > 0" x-cloak>
                            <table>
                                <thead>
                                    <tr>
                                        <th scope="col">Cómo queda<span class="lc-ancho" x-text="' · ' + notaDeQueda(linea.producto_id)"></span></th>
                                        <th scope="col" class="lc-ancho">Costo hoy</th>
                                        <th scope="col">Esta compra</th>
                                        <th scope="col">Costo queda</th>
                                        <th scope="col" class="lc-ancho">Precio hoy</th>
                                        <th scope="col">Precio queda</th>
                                        <th scope="col" class="lc-ancho">Utilidad</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="q in (ultimaDelProducto(i) ? quedan(linea.producto_id) : [])" x-bind:key="'queda-' + q.id">
                                        <tr>
                                            <td x-text="q.sigla"></td>
                                            <td class="lc-ancho" x-text="q.costoHoy > 0 ? dinero(q.costoHoy) : '—'"></td>
                                            <td x-text="dinero(q.compra)"></td>
                                            <td><strong x-bind:class="claseCambio(q.costoHoy, q.costo)" x-text="dinero(q.costo)"></strong></td>
                                            <td class="lc-ancho" x-text="q.precioHoy > 0 ? dinero(q.precioHoy) : '—'"></td>
                                            <td><strong x-bind:class="claseCambio(q.precioHoy, q.precio)" x-text="dinero(q.precio)"></strong></td>
                                            <td class="lc-ancho" x-bind:class="{ 'lc-bajo': q.bajo }" x-text="q.utilidad"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                            <div class="lc-queda-nota" x-text="notaDeQueda(linea.producto_id)"></div>

                            {{-- ¿En cuánto se sigue vendiendo? --}}
                            <div class="lc-venta">
                                <span class="lc-venta-titulo">Precio de venta</span>
                                <div class="lc-segmento" role="radiogroup" aria-label="Qué se hace con el precio de venta">
                                    <button type="button" role="radio" x-bind:class="{ 'lc-activo': modoPrecio(linea.producto_id) === 'dejar' }" x-bind:aria-checked="modoPrecio(linea.producto_id) === 'dejar'" x-bind:disabled="! tienePrecio(linea.producto_id)" x-on:click="decidirPrecio(linea.producto_id, 'dejar')">Dejar el precio actual</button>
                                    <button type="button" role="radio" x-bind:class="{ 'lc-activo': modoPrecio(linea.producto_id) === 'ajustar' }" x-bind:aria-checked="modoPrecio(linea.producto_id) === 'ajustar'" x-on:click="decidirPrecio(linea.producto_id, 'ajustar')" x-text="textoAjustar(linea.producto_id)"></button>
                                </div>
                                <span class="lc-venta-nota" x-text="notaDePrecio(linea.producto_id)"></span>
                                <span class="lc-venta-bajo" x-show="sinUtilidad(linea.producto_id)">Ojo: con 0 % se vende al costo, sin ganancia. Póngale su % en Productos y precios → Actualizar.</span>
                                <span class="lc-venta-bajo" x-show="bajoElCosto(linea.producto_id) !== ''" x-text="'Ojo: con ese precio se vende bajo el costo: ' + bajoElCosto(linea.producto_id) + '.'"></span>
                            </div>
                        </div>

                        {{-- Stock infinito en esta bodega: cuánto había antes de la compra (al registrar se le quita) --}}
                        <div class="lc-infinito" x-show="ultimaDelProducto(i) && conInfinito(linea)" x-cloak>
                            <div class="lc-infinito-texto">
                                @include('filament.inventario.existencias.infinito')
                                <span x-show="productos[linea.producto_id]?.infinito === 'aqui'">Tiene <b>stock infinito</b> en esta bodega: al registrar la compra <b>se le quita</b> y desde ahí cada venta descuenta. <b>¿Cuánto había en bodega antes de esta compra?</b></span>
                                <span x-show="productos[linea.producto_id]?.infinito === 'todas'" x-cloak>Tiene <b>stock infinito en todas las bodegas</b>: al registrar la compra <b>se le quita en esta</b> (en las demás sigue igual) y desde ahí cada venta descuenta. <b>¿Cuánto había en bodega antes de esta compra?</b></span>
                            </div>
                            <div class="lc-infinito-campos">
                                <template x-for="pr in presentaciones(linea)" x-bind:key="'habia-' + linea.producto_id + '-' + pr.id">
                                    <label class="lc-infinito-campo">
                                        <span class="lc-infinito-etiqueta" x-text="String(pr.plural ?? '').charAt(0).toUpperCase() + String(pr.plural ?? '').slice(1) + ' (' + pr.sigla + ')'"></span>
                                        <input
                                            type="number"
                                            inputmode="numeric"
                                            min="0"
                                            x-bind:class="{ 'lc-falta': habiaDe(linea.producto_id, pr.id) === '' }"
                                            x-bind:placeholder="'Había…'"
                                            x-bind:aria-label="'Cuántas ' + (pr.plural ?? '') + ' había antes de esta compra'"
                                            x-bind:value="habiaDe(linea.producto_id, pr.id)"
                                            x-on:focus="$event.target.select()"
                                            x-on:change="fijarHabia(linea.producto_id, pr.id, $event.target.value); $event.target.value = habiaDe(linea.producto_id, pr.id)"
                                        >
                                        <span class="lc-infinito-ayuda" x-text="'El sistema dice ' + n(pr.existencia).toLocaleString('en-US')"></span>
                                    </label>
                                </template>
                                <div class="lc-infinito-queda">
                                    <span>Después de la compra quedan</span>
                                    <b x-text="textoQueda(linea.producto_id)"></b>
                                </div>
                            </div>
                        </div>
                    </div>
                </template>
            </div>
        </div>

        <div class="lc-vacio" x-show="lineas.length === 0" x-text="proveedor ? 'Todavía no hay productos. Búsquelos arriba y tóquelos para agregarlos.' : 'Escoja el proveedor y después busque sus productos arriba.'"></div>

        {{-- El total impreso en la factura: ¿cuadra con lo que suman los productos? --}}
        <div class="lc-cuadre" x-show="lineas.length > 0" x-cloak>
            <div class="lc-cuadre-texto">
                <label for="{{ $getId() }}-factura">Total impreso en la factura</label>
                <span>Opcional. Escríbalo como viene, aunque algo no haya llegado: dice si falta un producto o si los precios venían sin ISV.</span>
            </div>

            <span class="lc-cuadre-estado" x-show="cuadre() !== null" x-bind:class="cuadre()?.bien ? 'lc-bien' : 'lc-mal'">
                <span x-show="cuadre()?.bien">{{ svg('heroicon-m-check-circle') }}</span>
                <span x-show="! cuadre()?.bien">{{ svg('heroicon-m-exclamation-triangle') }}</span>
                <span x-text="cuadre()?.texto ?? ''"></span>
            </span>

            <span class="lc-costo">
                <span>{{ $config['simbolo'] }}</span>
                <input
                    id="{{ $getId() }}-factura"
                    type="text"
                    inputmode="decimal"
                    enterkeyhint="done"
                    placeholder="0.00"
                    x-bind:value="mostrarCosto(factura)"
                    x-on:focus="$event.target.select()"
                    x-on:change="fijarFactura($event.target.value); $event.target.value = mostrarCosto(factura)"
                    x-on:keydown.enter.prevent="$event.target.blur()"
                >
            </span>

            {{-- Por qué no cuadra: el ISV o un producto que no se agregó --}}
            <div class="lc-cuadre-pista" x-show="esPorElIsv()" x-cloak>
                <span x-text="sinIsv ? 'Es el ISV: los precios de esta factura ya lo traen y el sistema se los está sumando otra vez.' : 'Es el ISV: los precios de esta factura vienen sin él y se suma hasta abajo.'"></span>
                <button type="button" class="lc-alto-total" x-on:click="escogerSinIsv(! sinIsv)" x-text="sinIsv ? 'Ya traen el ISV' : 'Sumarles el ISV'"></button>
            </div>
            <div class="lc-cuadre-pista" x-show="cuadre()?.falta && ! esPorElIsv()" x-cloak>
                <span>¿Algo de la factura no vino? Agréguelo igual y toque «No llegó completo»: no entra a la bodega y queda anotado para reclamarlo.</span>
            </div>
        </div>

        {{-- Total y Registrar: en el teléfono queda fija abajo --}}
        <div class="lc-barra">
            <div class="lc-barra-total">
                <span class="lc-barra-etiqueta" x-text="noLlego() > 0 ? 'Total de lo que llegó' : 'Total de la compra'">Total de la compra</span>
                <span class="lc-barra-monto" x-text="dinero(total())">{{ lempiras(0) }}</span>
                <span class="lc-barra-detalle lc-mal" x-show="porConfirmar() > 0" x-cloak><b x-text="porConfirmar() === 1 ? 'Confirme 1 costo' : 'Confirme ' + porConfirmar() + ' costos'"></b></span>
                <span class="lc-barra-detalle" x-show="porConfirmar() === 0 && cuadre() !== null" x-cloak x-bind:class="cuadre()?.bien ? 'lc-bien' : 'lc-mal'"><b x-text="cuadre()?.bien ? 'Cuadra con la factura' : 'No cuadra: ' + (cuadre()?.texto ?? '').toLowerCase().replace('l.', 'L.')"></b></span>
                <span class="lc-barra-detalle lc-aviso-costo" x-show="noLlego() > 0" x-cloak x-text="'No llegó ' + dinero(noLlego())"></span>
                <span class="lc-barra-detalle" x-text="textoCuantos() + (isv() > 0 ? ' · ISV ' + dinero(isv()) : '') + (cuantosInfinitos() > 0 ? ' · ' + cuantosInfinitos() + ' le quita el stock infinito' : '')"></span>
            </div>

            <x-filament::button type="submit" size="lg" icon="heroicon-m-check" wire:target="create,save" x-on:click="alRegistrar($event)">
                {{ $getRecord() instanceof \App\Models\Compra ? 'Guardar cambios' : 'Registrar compra' }}
            </x-filament::button>
        </div>
    </div>
</x-dynamic-component>
