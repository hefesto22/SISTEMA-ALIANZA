{{--
    La tabla de pedidos del modal de validar varios (Validar del cuadro del
    manifiesto, Validar todos y Validar seleccionados;
    App\Filament\Resources\Pedidos\Actions\ValidarVariosAction::campoPedidos).
    Arriba, dos vistas (desde el 18/12/2026; de entrada, Productos):
      - Productos: lo que llevan los pedidos marcados, sumado, como la
        sublista de productos que se imprime (un renglón por producto, por
        descripción y código, con su número y código; y por bodega, si van de
        varias), para cotejarla renglón por renglón. Cada medida que pidieron
        (CJ12, UN…) trae "Hay" (− / +, de entrada lo que pidieron). Si de
        algo no hay todo, se baja el número y el sistema lo reparte del más
        viejo al más nuevo (el orden en que se validan): completo a los
        primeros, lo que quede al siguiente y nada a los últimos. El renglón
        solo dice cuánto falta (a quién se le quitó se ve en Pedidos y queda
        en la bitácora al validar). Eso se escribe en "cambios" como si se
        hubiera bajado a mano en el detalle; el pedido al que no le sale nada
        queda pendiente al validar.
      - Pedidos: la tabla de los pedidos (abajo).
    Debajo, cuántos productos faltan y qué pasa con los pedidos.
    En el detalle de cada pedido, "Agregar producto" busca (en el servidor:
    TablaDeValidarVarios::buscarProductos) uno que el pedido no traía y lo
    suma como renglón "Agregado" con su − / + por medida y su precio
    aproximado (con ISV, sin descuentos); va en el campo oculto "agregados"
    ([pedido => [{id, medidas: [{presentacion_id, sale}]}]]) y al validar
    entra como línea nueva con "pidió 0" (ValidarVarios).
    La tabla:
      - un buscador (número, cliente o vendedor) y Marcar todos / Quitar todos
        (de los que se ven con la búsqueda);
      - la tabla, del más viejo al más nuevo (el orden en que se validan). La
        casilla marca si se valida; al que se le quita la marca se le baja el
        color y dice "Queda pendiente". Al tocar el resto de la fila se abre su
        detalle (uno a la vez): cada producto en un renglón, con lo que hay en
        la bodega; si pidió cajas y sueltas (o fardos y sueltas), cada medida
        va una debajo de la otra con su etiqueta de color (CJ, FB, SQ, BT,
        UN…): lo que pidió, lo que sale (− / +; puede ser menos o más de lo
        pedido) y el precio. Un subtotal por producto ("2 CJ12 + 3 UN" si son
        varias) y un No hay que deja en cero todo el producto. Abajo, los
        regalos. Si se cambia algo,
        el pedido dice "Con cambios" y su total cambia (el precio de la unidad
        con ISV y descuento; los regalos y los descuentos se vuelven a calcular
        al validar). Lo de menos baja la venta de la comisión del vendedor; lo
        de más se le cobra al cliente pero no cuenta para la comisión.
    Todo se cuenta aquí (Alpine), sin ir al servidor: lo marcado (el estado de
    este campo) y lo que se bajó (el campo oculto "cambios": [pedido => [línea
    => cuánto sale]]) se mandan al darle Validar, con entangle. El botón
    Validar del modal dice "Validar 8 pedidos · L. …" por
    Alpine.store('validarPedidos').
--}}
@php
    /** @var list<array{id: int, numero: string, cliente: string, vendedor: string, productos: int, total: float, fecha: string|null, buscar: string, bodega: int, nombreBodega: string, lineas: list<array{id: int, producto: string, codigo: string, hay: string|null, infinito: bool, medidas: list<array{id: int, sigla: string, codigo: string, contenido: int, pide: int, unitario: float, hay: int|null}>}>, regalos: list<string>}> $pedidos */
    $pedidos ??= [];
    $cambiosPath ??= 'cambios';
    $agregadosPath ??= 'agregados';
    /** @var array<int, int> $orden En qué lugar va cada producto en la vista Productos (ValidarVariosAction::campoPedidos). */
    $orden ??= [];
    /** @var array<int, string> $grupos El grupo de cada producto (proveedor · categoría), como en la sublista de productos. */
    $grupos ??= [];
    $statePath = $getStatePath();
    $cambiosStatePath = \Illuminate\Support\Str::beforeLast($statePath, '.').'.'.$cambiosPath;
    $agregadosStatePath = \Illuminate\Support\Str::beforeLast($statePath, '.').'.'.$agregadosPath;
    // Para llamar al buscador de "Agregar producto" (callSchemaComponentMethod).
    $componente = $getKey();
    $estado = $getState();
    $marcados = is_array($estado) ? array_map('intval', array_filter($estado, 'is_numeric')) : [];
    $elegidos = array_values(array_filter($pedidos, fn (array $pedido): bool => in_array($pedido['id'], $marcados, true)));
    $cuantos = count($elegidos);
    $suma = array_sum(array_column($elegidos, 'total'));
    $productos = array_sum(array_column($elegidos, 'productos'));
    // Para contar y abrir el detalle sin ir al servidor.
    $paraAlpine = array_map(fn (array $pedido): array => [
        'id'           => $pedido['id'],
        'numero'       => $pedido['numero'],
        'cliente'      => $pedido['cliente'],
        'bodega'       => $pedido['bodega'],
        'nombreBodega' => $pedido['nombreBodega'],
        'total'        => $pedido['total'],
        'buscar'       => $pedido['buscar'],
        'lineas'       => $pedido['lineas'],
        'regalos'      => $pedido['regalos'],
    ], $pedidos);
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <style>
        .vv { --vv-borde: var(--gray-200); --vv-fondo: var(--gray-50); --vv-tenue: var(--gray-500); --vv-linea: var(--gray-100); --vv-detalle: #fff; display: grid; gap: 1rem; min-width: 0; }
        .dark .vv { --vv-borde: rgb(255 255 255 / 0.1); --vv-fondo: rgb(255 255 255 / 0.03); --vv-tenue: var(--gray-400); --vv-linea: rgb(255 255 255 / 0.05); --vv-detalle: rgb(0 0 0 / 0.2); }
        .vv-texto { margin: 0; font-size: 0.875rem; line-height: 1.55; color: var(--gray-600); }
        .dark .vv-texto { color: var(--gray-300); }
        .vv-texto strong { color: var(--gray-950); font-weight: 600; }
        .dark .vv-texto strong { color: #fff; }
        .vv-paso { display: grid; gap: 1rem; min-width: 0; }
        .vv-vistas { justify-self: start; display: inline-flex; gap: 0.25rem; max-width: 100%; padding: 0.25rem; overflow-x: auto; border: 1px solid var(--vv-borde); border-radius: 0.65rem; background: var(--vv-fondo); }
        .vv-vistas button { display: inline-flex; align-items: center; gap: 0.45rem; height: 2.4rem; padding: 0 0.9rem; border: 0; border-radius: 0.5rem; background: transparent; color: var(--gray-600); font: inherit; font-size: 0.875rem; font-weight: 600; white-space: nowrap; cursor: pointer; }
        .dark .vv-vistas button { color: var(--gray-300); }
        .vv-vistas button.activa { background: #fff; color: var(--primary-700); box-shadow: 0 1px 2px rgb(0 0 0 / 0.12); }
        .dark .vv-vistas button.activa { background: rgb(255 255 255 / 0.1); color: var(--primary-300); }
        .vv-cuenta { padding: 0.05rem 0.45rem; border-radius: 999px; background: var(--vv-linea); color: var(--vv-tenue); font-size: 0.72rem; font-weight: 700; font-variant-numeric: tabular-nums; }
        .vv-cuenta.falta { background: color-mix(in oklab, var(--warning-500) 15%, transparent); color: var(--warning-700); }
        .dark .vv-cuenta.falta { color: var(--warning-300); }
        .vv-cuenta.cambios { background: color-mix(in oklab, var(--info-500) 15%, transparent); color: var(--info-700); }
        .dark .vv-cuenta.cambios { color: var(--info-300); }
        .vv-quitar { justify-self: start; padding: 0; border: 0; background: none; font: inherit; font-size: 0.8rem; color: var(--vv-tenue); text-decoration: underline; cursor: pointer; }
        .vv-productos { max-height: 32rem; overflow-y: auto; border: 1px solid var(--vv-borde); border-radius: 0.65rem; }
        .vv-prod { display: grid; grid-template-columns: 2rem 6.5rem minmax(0, 1fr) auto; align-items: center; column-gap: 0.75rem; padding: 0.5rem 1rem; border-bottom: 1px solid var(--vv-linea); }
        .vv-prod.titulos { position: sticky; top: 0; z-index: 1; padding-block: 0.5rem; border-bottom-color: var(--vv-borde); background: var(--gray-50); font-size: 0.68rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: var(--vv-tenue); }
        .dark .vv-prod.titulos { background: var(--gray-900); }
        .vv-prod.corto { background: color-mix(in oklab, var(--warning-500) 8%, transparent); }
        /* Título de cada grupo (proveedor · categoría), como en la sublista de productos impresa. */
        .vv-grupo { padding: 0.35rem 1rem; border-bottom: 1px solid var(--vv-linea); background: color-mix(in oklab, var(--primary-500) 8%, transparent); font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--primary-700); }
        .dark .vv-grupo { color: var(--primary-300); }
        .vv-prod-num { font-size: 0.75rem; color: var(--vv-tenue); font-variant-numeric: tabular-nums; }
        .vv-prod-codigo { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace; font-size: 0.78rem; color: var(--gray-600); }
        .dark .vv-prod-codigo { color: var(--gray-400); }
        .vv-prod-info { display: grid; gap: 0.1rem; min-width: 0; }
        .vv-prod-info b { font-size: 0.875rem; font-weight: 600; overflow-wrap: anywhere; }
        .vv-prod-info small { font-size: 0.75rem; color: var(--vv-tenue); }
        .vv-prod-hay { display: grid; gap: 0.3rem; justify-items: end; }
        .vv-contador.grande button { width: 2.25rem; height: 2.25rem; font-size: 1.1rem; }
        .vv-contador input { width: 3.5rem; height: 2.25rem; border-radius: 0.5rem; border: 1px solid var(--vv-borde); background: transparent; color: inherit; font: inherit; font-weight: 700; text-align: center; font-variant-numeric: tabular-nums; -moz-appearance: textfield; appearance: textfield; }
        .vv-contador input::-webkit-outer-spin-button, .vv-contador input::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
        .vv-contador input.menos { border-color: var(--warning-500); color: var(--warning-700); }
        .dark .vv-contador input.menos { color: var(--warning-300); }
        .vv-resumen { padding: 0.8rem 1rem; border: 1px solid var(--vv-borde); border-radius: 0.65rem; background: var(--vv-fondo); font-size: 0.875rem; line-height: 1.5; }
        .vv-resumen.falta { border-color: color-mix(in oklab, var(--warning-500) 40%, transparent); background: color-mix(in oklab, var(--warning-500) 9%, transparent); }
        .vv-resumen strong { font-weight: 600; }
        .vv-tabla { border: 1px solid var(--vv-borde); border-radius: 0.65rem; overflow: hidden; }
        .vv-barra { display: flex; flex-wrap: wrap; gap: 0.5rem 0.75rem; align-items: center; padding: 0.75rem; border-bottom: 1px solid var(--vv-borde); background: var(--vv-fondo); }
        .vv-barra .fi-input-wrp { flex: 1 1 16rem; }
        .vv-fila { display: flex; align-items: center; padding-left: 1rem; }
        .vv-casilla { flex: none; width: 2.25rem; display: flex; }
        .vv-columnas { flex: 1; min-width: 0; display: grid; grid-template-columns: 7.5rem minmax(0, 1fr) 10rem 3.5rem 7.5rem 1.75rem; align-items: center; column-gap: 0.25rem; padding-right: 0.75rem; }
        .vv-titulos { height: 2.4rem; font-size: 0.7rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: var(--vv-tenue); border-bottom: 1px solid var(--vv-borde); }
        .vv-lista { max-height: 30rem; overflow-y: auto; }
        .vv-pedido { border-bottom: 1px solid var(--vv-linea); transition: opacity 0.15s; }
        .vv-pedido.fuera > .vv-fila { opacity: 0.5; }
        .vv-pedido.abierto { background: color-mix(in oklab, var(--primary-500) 6%, transparent); }
        .vv-abre { min-height: 3.25rem; border: 0; background: transparent; color: inherit; text-align: left; font: inherit; cursor: pointer; }
        .vv-abre:hover { background: var(--vv-fondo); }
        .vv-numero { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace; font-size: 0.8rem; color: var(--primary-600); }
        .dark .vv-numero { color: var(--primary-400); }
        .vv-cliente { display: flex; align-items: center; gap: 0.5rem; min-width: 0; font-size: 0.875rem; font-weight: 600; }
        .vv-corta { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .vv-chip { flex: none; font-size: 0.7rem; font-weight: 600; padding: 0.1rem 0.5rem; border-radius: 999px; }
        .vv-chip.pendiente { color: var(--warning-700); background: color-mix(in oklab, var(--warning-500) 15%, transparent); }
        .dark .vv-chip.pendiente { color: var(--warning-300); }
        .vv-chip.cambios { color: var(--info-700); background: color-mix(in oklab, var(--info-500) 15%, transparent); }
        .dark .vv-chip.cambios { color: var(--info-300); }
        .vv-chip.regalo { color: var(--primary-700); background: color-mix(in oklab, var(--primary-500) 15%, transparent); }
        .dark .vv-chip.regalo { color: var(--primary-300); }
        .vv-vendedor { display: grid; min-width: 0; font-size: 0.8rem; color: var(--gray-600); }
        .dark .vv-vendedor { color: var(--gray-300); }
        .vv-vendedor small { font-size: 0.7rem; color: var(--vv-tenue); }
        .vv-num { font-size: 0.875rem; text-align: center; font-variant-numeric: tabular-nums; }
        .vv-total { font-size: 0.875rem; font-weight: 600; text-align: right; font-variant-numeric: tabular-nums; }
        .vv-flecha { display: flex; justify-content: flex-end; color: var(--vv-tenue); transition: transform 0.15s; }
        .vv-pedido.abierto .vv-flecha { transform: rotate(180deg); }
        .vv-celular { display: none; }
        .vv-detalle { margin: 0 1rem 1rem 3.25rem; border: 1px solid var(--vv-borde); border-radius: 0.65rem; background: var(--vv-detalle); overflow: hidden; }
        .vv-linea { display: grid; grid-template-columns: minmax(0, 1fr) 3rem 10rem 7.5rem 6.75rem 4.75rem; align-items: center; gap: 0.5rem; padding: 0.6rem 0.85rem; border-bottom: 1px solid var(--vv-linea); font-size: 0.875rem; }
        .vv-linea.titulos { padding-block: 0.5rem; font-size: 0.68rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: var(--vv-tenue); border-bottom-color: var(--vv-borde); }
        .vv-producto { display: grid; gap: 0.15rem; min-width: 0; }
        .vv-nombre { font-weight: 500; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; overflow-wrap: anywhere; }
        .vv-producto small { font-size: 0.75rem; color: var(--vv-tenue); }
        .vv-producto small b { font-weight: 600; color: var(--gray-700); }
        .dark .vv-producto small b { color: var(--gray-300); }
        .vv-pila { display: grid; gap: 0.35rem; min-width: 0; }
        .vv-renglon { min-height: 2rem; display: flex; align-items: center; }
        .vv-renglon.vv-centro { justify-content: center; }
        .vv-precio { justify-content: flex-end; gap: 0.25rem; white-space: nowrap; font-variant-numeric: tabular-nums; }
        .vv-precio small { font-size: 0.7rem; color: var(--vv-tenue); }
        .vv-subtotal { display: grid; justify-items: end; gap: 0.1rem; font-weight: 600; }
        .vv-subtotal small { font-size: 0.72rem; font-weight: 400; color: var(--vv-tenue); white-space: nowrap; }
        .vv-medida { flex: none; display: inline-flex; align-items: center; justify-content: center; min-width: 2.75rem; height: 1.4rem; margin-left: 0.15rem; padding: 0 0.4rem; border-radius: 0.375rem; font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace; font-size: 0.72rem; font-weight: 700; color: var(--primary-700); background: color-mix(in oklab, var(--primary-500) 12%, transparent); }
        .dark .vv-medida { color: var(--primary-300); }
        .vv-medida.vv-m-cj { color: #1d4ed8; background: rgb(59 130 246 / 0.13); }
        .dark .vv-medida.vv-m-cj { color: #93c5fd; }
        .vv-medida.vv-m-fb { color: #b45309; background: rgb(245 158 11 / 0.16); }
        .dark .vv-medida.vv-m-fb { color: #fcd34d; }
        .vv-medida.vv-m-sq { color: #15803d; background: rgb(34 197 94 / 0.14); }
        .dark .vv-medida.vv-m-sq { color: #86efac; }
        .vv-medida.vv-m-bt { color: #0f766e; background: rgb(20 184 166 / 0.15); }
        .dark .vv-medida.vv-m-bt { color: #5eead4; }
        .vv-medida.vv-m-un { color: var(--gray-700); background: var(--gray-100); }
        .dark .vv-medida.vv-m-un { color: var(--gray-300); background: rgb(255 255 255 / 0.08); }
        .vv-falta { color: var(--warning-700); font-weight: 600; }
        .dark .vv-falta { color: var(--warning-300); }
        .vv-demas { color: var(--info-700); font-weight: 600; }
        .dark .vv-demas { color: var(--info-300); }
        .vv-centro { text-align: center; font-variant-numeric: tabular-nums; }
        .vv-derecha { text-align: right; font-variant-numeric: tabular-nums; }
        .vv-contador { display: flex; align-items: center; justify-content: flex-start; gap: 0.35rem; }
        .vv-contador button { width: 2rem; height: 2rem; border-radius: 0.5rem; border: 1px solid var(--vv-borde); background: var(--vv-fondo); color: inherit; font-size: 1rem; line-height: 1; cursor: pointer; }
        .vv-contador button:disabled { opacity: 0.4; cursor: not-allowed; }
        .vv-contador strong { min-width: 1.75rem; text-align: center; font-variant-numeric: tabular-nums; }
        .vv-contador strong.menos { color: var(--warning-600); }
        .dark .vv-contador strong.menos { color: var(--warning-300); }
        .vv-contador strong.mas { color: var(--info-600); }
        .dark .vv-contador strong.mas { color: var(--info-300); }
        .vv-nohay { height: 1.9rem; padding: 0 0.5rem; border-radius: 0.5rem; border: 1px solid color-mix(in oklab, var(--warning-500) 40%, transparent); background: transparent; color: var(--warning-700); font-size: 0.75rem; font-weight: 600; cursor: pointer; }
        .dark .vv-nohay { color: var(--warning-300); }
        .vv-nohay:disabled { opacity: 0.4; cursor: not-allowed; }
        .vv-chip.agregado { color: var(--success-700); background: color-mix(in oklab, var(--success-500) 15%, transparent); }
        .dark .vv-chip.agregado { color: var(--success-300); }
        .vv-linea.vv-agregado { background: color-mix(in oklab, var(--success-500) 5%, transparent); }
        .vv-agregar { padding: 0.6rem 0.85rem; border-bottom: 1px solid var(--vv-linea); }
        .vv-agregar-boton { display: inline-flex; align-items: center; gap: 0.35rem; height: 2rem; padding: 0 0.75rem; border: 1px dashed var(--vv-borde); border-radius: 0.5rem; background: transparent; color: var(--primary-600); font: inherit; font-size: 0.8rem; font-weight: 600; cursor: pointer; }
        .dark .vv-agregar-boton { color: var(--primary-400); }
        .vv-agregar-boton:hover { background: var(--vv-fondo); }
        .vv-buscador { display: grid; gap: 0.5rem; }
        .vv-buscador-fila { display: flex; gap: 0.5rem; align-items: center; }
        .vv-buscador-fila .fi-input-wrp { flex: 1; }
        .vv-resultados { display: grid; max-height: 14rem; overflow-y: auto; border: 1px solid var(--vv-borde); border-radius: 0.5rem; }
        .vv-resultado { display: flex; gap: 0.75rem; align-items: center; justify-content: space-between; padding: 0.5rem 0.75rem; border: 0; border-bottom: 1px solid var(--vv-linea); background: transparent; color: inherit; font: inherit; text-align: left; cursor: pointer; }
        .vv-resultado:hover:not(:disabled) { background: var(--vv-fondo); }
        .vv-resultado:disabled { opacity: 0.55; cursor: not-allowed; }
        .vv-resultado-info { display: grid; gap: 0.1rem; min-width: 0; }
        .vv-resultado-info b { font-size: 0.85rem; font-weight: 600; overflow-wrap: anywhere; }
        .vv-resultado-info small, .vv-buscando { font-size: 0.75rem; color: var(--vv-tenue); }
        .vv-buscando { margin: 0; }
        .vv-resultado-precio { flex: none; font-size: 0.8rem; font-weight: 600; font-variant-numeric: tabular-nums; }
        .vv-regalo { display: flex; align-items: center; gap: 0.5rem; padding: 0.6rem 0.85rem; border-bottom: 1px solid var(--vv-linea); font-size: 0.8rem; }
        .vv-cierre { display: flex; flex-wrap: wrap; gap: 0.5rem 0.75rem; align-items: center; justify-content: space-between; padding: 0.6rem 0.85rem; background: var(--vv-fondo); font-size: 0.875rem; }
        .vv-cierre small { display: block; font-size: 0.75rem; color: var(--vv-tenue); }
        .vv-cierre > div:last-child { display: flex; gap: 0.5rem; }
        .vv-nada { margin: 0; padding: 1.5rem 1rem; text-align: center; font-size: 0.875rem; color: var(--vv-tenue); }
        .vv-pie { display: flex; flex-wrap: wrap; gap: 0.5rem 1rem; justify-content: space-between; align-items: center; padding: 0.75rem 1rem; border-top: 1px solid var(--vv-borde); background: var(--vv-fondo); font-size: 0.875rem; }
        .vv-pie span { color: var(--vv-tenue); }
        .vv-pie strong { font-weight: 600; font-variant-numeric: tabular-nums; }
        @media (max-width: 640px) {
            .vv-prod { grid-template-columns: 1.5rem minmax(0, 1fr); row-gap: 0.4rem; padding-inline: 0.75rem; }
            .vv-prod.titulos, .vv-prod-codigo { display: none; }
            .vv-prod-hay { grid-column: 1 / -1; }
            .vv-fila { padding-left: 0.75rem; }
            .vv-columnas { grid-template-columns: minmax(0, 1fr) 6.5rem 1.5rem; padding-block: 0.4rem; }
            .vv-columnas > .vv-solo-ancho { display: none; }
            .vv-celular { display: block; font-size: 0.75rem; font-weight: 400; color: var(--vv-tenue); }
            .vv-detalle { margin: 0 0.5rem 0.75rem; }
            .vv-linea { grid-template-columns: minmax(0, 1fr) auto; row-gap: 0.45rem; }
            .vv-linea.titulos { display: none; }
            .vv-linea > .vv-producto { grid-column: 1 / -1; }
            .vv-linea > .vv-solo-ancho { display: none; }
        }
    </style>

    <div
        class="vv"
        x-data="{
            marcados: $wire.$entangle(@js($statePath)),
            cambios: $wire.$entangle(@js($cambiosStatePath)),
            agregados: $wire.$entangle(@js($agregadosStatePath)),
            // El buscador de Agregar producto: en qué pedido está abierto, el texto y lo que encontró.
            buscandoEn: null,
            buscarAgregar: '',
            resultados: [],
            cargando: false,
            buscado: false,
            turno: 0,
            espera: null,
            abierto: null,
            buscar: '',
            pedidos: @js($paraAlpine),
            // [producto => lugar]: el orden de la sublista de productos (por proveedor y categoría, descripción y código).
            orden: @js((object) $orden),
            // [producto => grupo]: el renglón de título de cada grupo, como en la hoja impresa.
            grupos: @js((object) $grupos),
            // Lo que se ve arriba: 'productos' (lo sumado, con cuánto hay) o 'pedidos' (la tabla).
            vista: 'productos',
            // Lo que se bajó en Productos: [bodega|producto|sigla => cuántas hay]; lo completo no va.
            encontre: {},
            buscarProducto: '',
            normal(texto) {
                return (texto ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim()
            },
            pedido(id) {
                return this.pedidos.find((p) => p.id === id)
            },
            get ids() {
                return (Array.isArray(this.marcados) ? this.marcados : []).map(Number)
            },
            marcado(id) {
                return this.ids.includes(id)
            },
            seVe(id) {
                const q = this.normal(this.buscar)

                return q === '' || (this.pedido(id)?.buscar ?? '').includes(q)
            },
            get visibles() {
                return this.pedidos.filter((p) => this.seVe(p.id))
            },
            get elegidos() {
                const ids = this.ids

                return this.pedidos.filter((p) => ids.includes(p.id))
            },
            get todosLosQueSeVen() {
                const v = this.visibles

                return v.length > 0 && v.every((p) => this.marcado(p.id))
            },
            alternar(id) {
                this.marcados = this.marcado(id) ? this.ids.filter((x) => x !== id) : [...this.ids, id]
            },
            marcarLosQueSeVen(si) {
                const v = this.visibles.map((p) => p.id)
                const resto = this.ids.filter((id) => ! v.includes(id))

                this.marcados = si ? [...resto, ...v] : resto
            },
            abrir(id) {
                this.abierto = this.abierto === id ? null : id
            },
            mapa() {
                const c = this.cambios

                return c && ! Array.isArray(c) && typeof c === 'object' ? c : {}
            },
            maximo: 99999,
            // Cada renglón es un producto; sus medidas (la caja, las sueltas…) son las líneas del pedido.
            medidas(p) {
                return p.lineas.flatMap((l) => l.medidas)
            },
            sale(p, m) {
                const n = this.mapa()[p.id]?.[m.id]

                return n === undefined || n === null ? m.pide : Math.max(0, Math.min(this.maximo, Number(n)))
            },
            poner(p, m, n) {
                this.ponerVarias(p, [[m, n]])
            },
            ponerVarias(p, cuales) {
                const todo = JSON.parse(JSON.stringify(this.mapa()))
                const del = todo[p.id] ?? {}

                for (const [m, cuanto] of cuales) {
                    const n = Math.max(0, Math.min(this.maximo, cuanto))

                    if (n === m.pide) {
                        delete del[m.id]
                    } else {
                        del[m.id] = n
                    }
                }

                if (Object.keys(del).length === 0) {
                    delete todo[p.id]
                } else {
                    todo[p.id] = del
                }

                this.cambios = todo
            },
            noHay(p, l) {
                this.ponerVarias(p, l.medidas.map((m) => [m, 0]))
            },
            nada(p, l) {
                return l.medidas.every((m) => this.sale(p, m) === 0)
            },
            subtotal(p, l) {
                return l.medidas.reduce((t, m) => t + this.sale(p, m) * m.unitario, 0)
            },
            resumen(p, l) {
                return l.medidas.map((m) => this.sale(p, m) + ' ' + m.sigla).join(' + ')
            },
            pidio(l) {
                return l.medidas.map((m) => m.pide + ' ' + m.sigla).join(' + ')
            },
            notas(p, l) {
                return l.medidas.flatMap((m) => {
                    const d = this.sale(p, m) - m.pide

                    if (d === 0) {
                        return []
                    }

                    return [d < 0
                        ? { texto: 'faltan ' + (-d) + ' ' + m.sigla, clase: 'vv-falta' }
                        : { texto: '+' + d + ' ' + m.sigla + ' de más', clase: 'vv-demas' }]
                })
            },
            volver(p) {
                const todo = JSON.parse(JSON.stringify(this.mapa()))
                const otros = JSON.parse(JSON.stringify(this.mapaAgregados()))

                delete todo[p.id]
                delete otros[p.id]
                this.cambios = todo
                this.agregados = otros
            },
            conCambios(p) {
                return this.medidas(p).some((m) => this.sale(p, m) !== m.pide) || this.conAgregados(p)
            },
            conMenos(p) {
                return this.medidas(p).some((m) => this.sale(p, m) < m.pide)
            },
            conMas(p) {
                return this.medidas(p).some((m) => this.sale(p, m) > m.pide) || this.conAgregados(p)
            },
            totalDe(p) {
                const pedido = Math.max(0, this.medidas(p).reduce((t, m) => t - (m.pide - this.sale(p, m)) * m.unitario, p.total))

                return pedido + this.agregadosDe(p).reduce((t, a) => t + this.subtotalAgregado(a), 0)
            },
            // Agregar producto: lo que se le agregó a cada pedido (productos que no traía).
            mapaAgregados() {
                const a = this.agregados

                return a && ! Array.isArray(a) && typeof a === 'object' ? a : {}
            },
            agregadosDe(p) {
                const lista = this.mapaAgregados()[p.id]

                return Array.isArray(lista) ? lista : []
            },
            conAgregados(p) {
                return this.agregadosDe(p).some((a) => a.medidas.some((m) => m.sale > 0))
            },
            subtotalAgregado(a) {
                return a.medidas.reduce((t, m) => t + m.sale * m.unitario, 0)
            },
            llamar(metodo, argumentos) {
                return Livewire.fireAction(this.$wire.__instance, 'callSchemaComponentMethod', [@js($componente), metodo, argumentos], { async: true })
            },
            abrirBuscador(p) {
                this.buscandoEn = p.id
                this.buscarAgregar = ''
                this.resultados = []
                this.buscado = false
                this.cargando = false
            },
            cerrarBuscador() {
                clearTimeout(this.espera)
                this.turno++
                this.buscandoEn = null
                this.buscarAgregar = ''
                this.resultados = []
                this.buscado = false
                this.cargando = false
            },
            alEscribir(p) {
                clearTimeout(this.espera)
                const texto = this.buscarAgregar.trim()

                if (texto.length < 2 && ! /^[0-9]+$/.test(texto)) {
                    this.turno++
                    this.resultados = []
                    this.cargando = false
                    this.buscado = false

                    return
                }

                this.cargando = true
                this.espera = setTimeout(async () => {
                    const turno = ++this.turno
                    let r = []

                    try {
                        r = await this.llamar('buscarProductos', { pedido: p.id, buscar: texto })
                    } catch (e) {}

                    if (turno !== this.turno) {
                        return
                    }

                    this.resultados = Array.isArray(r) ? r : []
                    this.cargando = false
                    this.buscado = true
                }, 300)
            },
            // Enter: si el código coincide exacto o hay un solo resultado, lo agrega.
            alEnter(p) {
                const texto = this.buscarAgregar.trim().toUpperCase()
                const libres = this.resultados.filter((r) => r.bloqueado === null)
                const exacto = libres.find((r) => String(r.codigo).toUpperCase() === texto)

                if (exacto) {
                    this.agregar(p, exacto)
                } else if (libres.length === 1) {
                    this.agregar(p, libres[0])
                }
            },
            precioDe(r) {
                const m = r.medidas.find((x) => x.sale > 0) ?? r.medidas[0]

                return m ? this.lempiras(m.unitario) + ' c/' + m.sigla : ''
            },
            agregar(p, r) {
                if (r.bloqueado !== null) {
                    return
                }

                const todo = JSON.parse(JSON.stringify(this.mapaAgregados()))
                const lista = Array.isArray(todo[p.id]) ? todo[p.id] : []

                if (! lista.some((a) => a.id === r.id)) {
                    lista.push({ id: r.id, producto: r.producto, codigo: r.codigo, hay: r.hay, medidas: r.medidas.map((m) => ({ ...m })) })
                }

                todo[p.id] = lista
                this.agregados = todo
                this.cerrarBuscador()
            },
            ponerAgregado(p, a, m, n) {
                const todo = JSON.parse(JSON.stringify(this.mapaAgregados()))
                const suyo = (todo[p.id] ?? []).find((x) => x.id === a.id)
                const medida = suyo?.medidas.find((x) => x.presentacion_id === m.presentacion_id)

                if (! medida) {
                    return
                }

                medida.sale = Math.max(0, Math.min(this.maximo, Math.floor(Number(n) || 0)))
                this.agregados = todo
            },
            quitarAgregado(p, a) {
                const todo = JSON.parse(JSON.stringify(this.mapaAgregados()))
                const lista = (todo[p.id] ?? []).filter((x) => x.id !== a.id)

                if (lista.length === 0) {
                    delete todo[p.id]
                } else {
                    todo[p.id] = lista
                }

                this.agregados = todo
            },
            get suma() {
                return this.elegidos.reduce((s, p) => s + this.totalDe(p), 0)
            },
            get cuantosConCambios() {
                return this.elegidos.filter((p) => this.conCambios(p)).length
            },
            lempiras(monto) {
                return 'L. ' + monto.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
            },
            get pie() {
                const n = this.elegidos.length

                return n + (n === 1 ? ' pedido · ' : ' pedidos · ') + this.elegidos.reduce((s, p) => s + p.lineas.length + this.agregadosDe(p).length, 0) + ' productos · ' + this.lempiras(this.suma)
            },
            // Un renglón por producto (y por bodega) de los pedidos marcados, en el orden de la sublista de
            // productos; adentro, cada medida que pidieron (la caja antes que las sueltas) con lo que pidieron entre todos.
            get productos() {
                const lista = {}

                for (const p of this.elegidos) {
                    for (const l of p.lineas) {
                        const k = p.bodega + '|' + l.id

                        for (const m of l.medidas) {
                            if (m.pide <= 0) {
                                continue
                            }

                            lista[k] ??= {
                                clave: k,
                                orden: this.orden[l.id] ?? 999999,
                                grupo: this.grupos[l.id] ?? '',
                                codigo: l.codigo ?? '',
                                producto: l.producto,
                                bodega: p.nombreBodega,
                                medidas: {},
                                buscar: this.normal(l.producto + ' ' + (l.codigo ?? '')),
                            }
                            lista[k].medidas[m.sigla] ??= {
                                clave: k + '|' + m.sigla,
                                sigla: m.sigla,
                                color: m.codigo.toLowerCase(),
                                contenido: m.contenido ?? 1,
                                hay: m.hay,
                                pidieron: 0,
                            }
                            lista[k].medidas[m.sigla].pidieron += m.pide
                        }
                    }
                }

                return Object.values(lista)
                    .map((x) => ({ ...x, medidas: Object.values(x.medidas).sort((a, b) => b.contenido - a.contenido || (a.sigla < b.sigla ? -1 : 1)) }))
                    .sort((a, b) => a.orden - b.orden || (a.bodega < b.bodega ? -1 : a.bodega > b.bodega ? 1 : 0))
            },
            get productosQueSeVen() {
                const q = this.normal(this.buscarProducto)

                return q === '' ? this.productos : this.productos.filter((x) => x.buscar.includes(q))
            },
            get variasBodegas() {
                return new Set(this.elegidos.map((p) => p.bodega)).size > 1
            },
            encontro(m) {
                const n = this.encontre[m.clave]

                return n === undefined ? m.pidieron : Math.min(n, m.pidieron)
            },
            ponerEncontre(m, n) {
                const cuanto = Math.max(0, Math.min(m.pidieron, Math.floor(Number(n) || 0)))
                const todo = { ...this.encontre }

                if (cuanto >= m.pidieron) {
                    delete todo[m.clave]
                } else {
                    todo[m.clave] = cuanto
                }

                this.encontre = todo
                this.repartir([m.clave])
            },
            corto(x) {
                return x.medidas.some((m) => this.encontro(m) < m.pidieron)
            },
            // Lo que pidieron entre todos (2 CJ12 + 2 UN), cuánto falta y, si el sistema tiene menos, cuánto tiene.
            // Ojo: aquí (dentro de x-data) no puede ir ninguna comilla doble: cierra el atributo y rompe el modal.
            pidieron(x) {
                return 'Pidieron ' + x.medidas.map((m) => m.pidieron + ' ' + m.sigla).join(' + ')
            },
            falta(x) {
                const cuales = x.medidas.filter((m) => this.encontro(m) < m.pidieron)

                return cuales.length === 0 ? '' : 'faltan ' + cuales.map((m) => (m.pidieron - this.encontro(m)) + ' ' + m.sigla).join(' + ')
            },
            sistema(x) {
                const cuales = x.medidas.filter((m) => m.hay !== null && m.hay < m.pidieron)

                return cuales.length === 0 ? '' : 'en el sistema solo hay ' + cuales.map((m) => m.hay + ' ' + m.sigla).join(' + ')
            },
            get anotado() {
                return Object.keys(this.encontre).length > 0
            },
            quitarAnotado() {
                const claves = Object.keys(this.encontre)

                this.encontre = {}
                this.repartir(claves)
            },
            // Reparte lo que hay de esos productos entre los pedidos marcados, del más viejo al más nuevo:
            // completo mientras alcance, lo que quede al siguiente y nada a los demás. Lo escribe en cambios,
            // como si se bajara a mano en el detalle; sin nada bajado (o a los que no van), sale lo que pidió.
            repartir(claves) {
                if (claves.length === 0) {
                    return
                }

                const todo = JSON.parse(JSON.stringify(this.mapa()))
                const queda = {}

                for (const k of claves) {
                    queda[k] = this.encontre[k] ?? null
                }

                for (const p of this.pedidos) {
                    const va = this.marcado(p.id)

                    for (const l of p.lineas) {
                        for (const m of l.medidas) {
                            const k = p.bodega + '|' + l.id + '|' + m.sigla

                            if (! (k in queda)) {
                                continue
                            }

                            let sale = m.pide

                            if (va && queda[k] !== null) {
                                sale = Math.min(m.pide, queda[k])
                                queda[k] -= sale
                            }

                            const del = todo[p.id] ?? {}

                            if (sale === m.pide) {
                                delete del[m.id]
                            } else {
                                del[m.id] = sale
                            }

                            if (Object.keys(del).length === 0) {
                                delete todo[p.id]
                            } else {
                                todo[p.id] = del
                            }
                        }
                    }
                }

                this.cambios = todo
            },
            get faltantes() {
                return this.productos.filter((x) => this.corto(x))
            },
            sinNada(p) {
                const todas = this.medidas(p)

                return todas.length > 0 && todas.every((m) => this.sale(p, m) === 0) && ! this.conAgregados(p)
            },
            get resumenFalta() {
                const f = this.faltantes.length

                if (f === 0) {
                    return 'Todo completo: los pedidos salen como los pidieron.'
                }

                const nada = this.elegidos.filter((p) => this.sinNada(p)).length
                const menos = this.elegidos.filter((p) => this.conMenos(p) && ! this.sinNada(p)).length
                const partes = []

                if (menos > 0) {
                    partes.push(menos === 1 ? '1 pedido va con menos' : menos + ' pedidos van con menos')
                }

                if (nada > 0) {
                    partes.push(nada === 1 ? '1 queda pendiente porque no le sale nada' : nada + ' quedan pendientes porque no les sale nada')
                }

                return (f === 1 ? 'Falta 1 producto' : 'Faltan ' + f + ' productos') + (partes.length > 0 ? ': ' + partes.join(' y ') : '') + '. Lo que no sale no se cobra.'
            },
            get boton() {
                const n = this.elegidos.length

                if (n === 0) {
                    return 'Marque al menos un pedido'
                }

                return (n === 1 ? 'Validar 1 pedido · ' : 'Validar ' + n + ' pedidos · ') + this.lempiras(this.suma)
            },
        }"
        x-init="Alpine.store('validarPedidos') ?? Alpine.store('validarPedidos', { boton: 'Validar', vacio: false }); $watch('marcados', () => repartir(Object.keys(encontre)))"
        x-effect="const s = Alpine.store('validarPedidos'); if (s) { s.boton = boton; s.vacio = elegidos.length === 0 }"
    >
        <div class="vv-vistas" role="tablist" aria-label="Ver los productos o los pedidos">
            <button type="button" role="tab" class="activa" x-bind:class="{ 'activa': vista === 'productos' }" x-bind:aria-selected="vista === 'productos'" x-on:click="vista = 'productos'">
                {{ svg('heroicon-m-cube', 'fi-icon fi-size-sm') }}
                <span>Productos</span>
                <span class="vv-cuenta" x-text="productos.length"></span>
                <span class="vv-cuenta falta" x-cloak x-show="faltantes.length > 0" x-text="faltantes.length === 1 ? 'falta 1' : 'faltan ' + faltantes.length"></span>
            </button>
            <button type="button" role="tab" x-bind:class="{ 'activa': vista === 'pedidos' }" x-bind:aria-selected="vista === 'pedidos'" x-on:click="vista = 'pedidos'">
                {{ svg('heroicon-m-document-text', 'fi-icon fi-size-sm') }}
                <span>Pedidos</span>
                <span class="vv-cuenta" x-text="elegidos.length + ' de ' + pedidos.length">{{ $cuantos }} de {{ count($pedidos) }}</span>
                <span class="vv-cuenta cambios" x-cloak x-show="cuantosConCambios > 0" x-text="cuantosConCambios === 1 ? '1 con cambios' : cuantosConCambios + ' con cambios'"></span>
            </button>
        </div>

        {{-- Pedidos: la tabla, del más viejo al más nuevo. --}}
        <div class="vv-paso" x-cloak x-show="vista === 'pedidos'">
            <p class="vv-texto">
                Estos son los pedidos, del más viejo al más nuevo. <strong>Toque uno</strong> para ver lo que lleva o cambiar una cantidad (menos si no lo encontró, más si el cliente pidió más). Al que le quite la marca no se valida: queda en <strong>Pendiente</strong>.
            </p>

            <div class="vv-tabla">
                <div class="vv-barra">
                    <div class="fi-input-wrp">
                        <div class="fi-input-wrp-prefix fi-input-wrp-prefix-has-content fi-inline">
                            {{ svg('heroicon-m-magnifying-glass', 'fi-icon fi-size-md') }}
                        </div>

                        <div class="fi-input-wrp-content-ctn">
                            <input
                                x-model="buscar"
                                x-on:keydown.enter.prevent
                                type="search"
                                enterkeyhint="search"
                                autocomplete="off"
                                placeholder="Buscar por número, cliente o vendedor"
                                aria-label="Buscar por número, cliente o vendedor"
                                class="fi-input"
                            />
                        </div>
                    </div>

                    <x-filament::button type="button" color="gray" outlined x-on:click="marcarLosQueSeVen(true)">
                        Marcar todos
                    </x-filament::button>

                    <x-filament::button type="button" color="gray" outlined x-on:click="marcarLosQueSeVen(false)">
                        Quitar todos
                    </x-filament::button>
                </div>

                <div class="vv-fila vv-titulos">
                    <span class="vv-casilla">
                        <input
                            type="checkbox"
                            class="fi-checkbox-input"
                            aria-label="Marcar o quitar todos los que se ven"
                            @checked($cuantos === count($pedidos))
                            x-bind:checked="todosLosQueSeVen"
                            x-on:change="marcarLosQueSeVen($event.target.checked)"
                        />
                    </span>
                    <span class="vv-columnas">
                        <span class="vv-solo-ancho">Pedido</span>
                        <span>Cliente</span>
                        <span class="vv-solo-ancho">Vendedor</span>
                        <span class="vv-solo-ancho" style="text-align: center">Prod.</span>
                        <span style="text-align: right">Total</span>
                        <span></span>
                    </span>
                </div>

                <div class="vv-lista">
                    @foreach ($pedidos as $pedido)
                        @php($id = $pedido['id'])
                        <div
                            wire:key="vv-{{ $id }}"
                            class="vv-pedido @if (! in_array($id, $marcados, true)) fuera @endif"
                            x-show="seVe({{ $id }})"
                            x-bind:class="{ 'fuera': ! marcado({{ $id }}), 'abierto': abierto === {{ $id }} }"
                        >
                            <div class="vv-fila">
                                <span class="vv-casilla">
                                    <input
                                        type="checkbox"
                                        class="fi-checkbox-input"
                                        aria-label="Validar {{ $pedido['numero'] }}"
                                        @checked(in_array($id, $marcados, true))
                                        x-bind:checked="marcado({{ $id }})"
                                        x-on:change="alternar({{ $id }})"
                                    />
                                </span>
                                <button
                                    type="button"
                                    class="vv-columnas vv-abre"
                                    aria-label="Ver los productos de {{ $pedido['numero'] }}"
                                    x-on:click="abrir({{ $id }})"
                                    x-bind:aria-expanded="abierto === {{ $id }}"
                                >
                                    <span class="vv-numero vv-solo-ancho">{{ $pedido['numero'] }}</span>
                                    <span style="min-width: 0">
                                        <span class="vv-cliente">
                                            <span class="vv-corta" title="{{ $pedido['cliente'] }}">{{ $pedido['cliente'] }}</span>
                                            <span class="vv-chip cambios" x-cloak x-show="conCambios(pedido({{ $id }}))">Con cambios</span>
                                            <span class="vv-chip pendiente" x-cloak x-show="! marcado({{ $id }})">Queda pendiente</span>
                                        </span>
                                        <span class="vv-celular vv-corta">{{ $pedido['numero'] }} · {{ $pedido['vendedor'] }} · {{ $pedido['productos'] }} prod.</span>
                                    </span>
                                    <span class="vv-vendedor vv-solo-ancho">
                                        <span class="vv-corta" title="{{ $pedido['vendedor'] }}">{{ $pedido['vendedor'] }}</span>
                                        @if ($pedido['fecha'] !== null)
                                            <small>{{ $pedido['fecha'] }}</small>
                                        @endif
                                    </span>
                                    <span class="vv-num vv-solo-ancho">{{ $pedido['productos'] }}</span>
                                    <span class="vv-total" x-text="lempiras(totalDe(pedido({{ $id }})))">{{ lempiras($pedido['total']) }}</span>
                                    <span class="vv-flecha">{{ svg('heroicon-m-chevron-down', 'fi-icon fi-size-md') }}</span>
                                </button>
                            </div>

                            <template x-if="abierto === {{ $id }}">
                                <div class="vv-detalle" x-data="{ get p() { return pedido({{ $id }}) } }">
                                    <div class="vv-linea titulos">
                                        <span>Producto</span>
                                        <span class="vv-centro vv-solo-ancho">Pidió</span>
                                        <span>Sale</span>
                                        <span class="vv-derecha vv-solo-ancho">Precio</span>
                                        <span class="vv-derecha">Subtotal</span>
                                        <span class="vv-solo-ancho"></span>
                                    </div>

                                    <template x-for="l in p.lineas" x-bind:key="l.id">
                                        <div class="vv-linea">
                                            <span class="vv-producto">
                                                <b class="vv-nombre" x-text="l.producto" x-bind:title="l.producto"></b>
                                                <small>
                                                    <span x-show="l.hay !== null">Hay en bodega: <b x-text="l.hay"></b></span>
                                                    <span x-show="l.infinito">Stock infinito</span>
                                                    <template x-for="(nota, i) in notas(p, l)" x-bind:key="i">
                                                        <span><span x-show="i > 0 || l.hay !== null || l.infinito"> · </span><span x-bind:class="nota.clase" x-text="nota.texto"></span></span>
                                                    </template>
                                                    <span class="vv-celular" x-text="'Pidió ' + pidio(l)"></span>
                                                </small>
                                            </span>
                                            <span class="vv-pila vv-solo-ancho">
                                                <template x-for="m in l.medidas" x-bind:key="m.id">
                                                    <span class="vv-renglon vv-centro" x-text="m.pide"></span>
                                                </template>
                                            </span>
                                            <span class="vv-pila">
                                                <template x-for="m in l.medidas" x-bind:key="m.id">
                                                    <span class="vv-renglon vv-contador">
                                                        <button type="button" x-on:click="poner(p, m, sale(p, m) - 1)" x-bind:disabled="sale(p, m) === 0" x-bind:aria-label="'Uno menos (' + m.sigla + ') de ' + l.producto">−</button>
                                                        <strong x-bind:class="{ 'menos': sale(p, m) < m.pide, 'mas': sale(p, m) > m.pide }" x-text="sale(p, m)"></strong>
                                                        <button type="button" x-on:click="poner(p, m, sale(p, m) + 1)" x-bind:disabled="sale(p, m) >= maximo" x-bind:aria-label="'Uno más (' + m.sigla + ') de ' + l.producto">+</button>
                                                        <span class="vv-medida" x-bind:class="'vv-m-' + m.codigo.toLowerCase()" x-text="m.sigla"></span>
                                                    </span>
                                                </template>
                                            </span>
                                            <span class="vv-pila vv-solo-ancho">
                                                <template x-for="m in l.medidas" x-bind:key="m.id">
                                                    <span class="vv-renglon vv-precio"><span x-text="lempiras(m.unitario)"></span><small x-text="'c/' + m.sigla"></small></span>
                                                </template>
                                            </span>
                                            <span class="vv-subtotal">
                                                <span x-text="lempiras(subtotal(p, l))"></span>
                                                <small x-show="l.medidas.length > 1" x-text="resumen(p, l)"></small>
                                            </span>
                                            <span class="vv-solo-ancho" style="text-align: right">
                                                <button type="button" class="vv-nohay" x-on:click="noHay(p, l)" x-bind:disabled="nada(p, l)" x-bind:aria-label="'No hay ' + l.producto">No hay</button>
                                            </span>
                                        </div>
                                    </template>

                                    <template x-for="a in agregadosDe(p)" x-bind:key="'a' + a.id">
                                        <div class="vv-linea vv-agregado">
                                            <span class="vv-producto">
                                                <b class="vv-nombre" x-text="a.producto" x-bind:title="a.producto"></b>
                                                <small>
                                                    <span class="vv-chip agregado">Agregado</span><span x-show="a.hay" x-text="' Hay en bodega: ' + a.hay"></span>
                                                    <button type="button" class="vv-quitar vv-celular" x-on:click="quitarAgregado(p, a)">Quitar</button>
                                                </small>
                                            </span>
                                            <span class="vv-pila vv-solo-ancho">
                                                <template x-for="m in a.medidas" x-bind:key="m.presentacion_id">
                                                    <span class="vv-renglon vv-centro">0</span>
                                                </template>
                                            </span>
                                            <span class="vv-pila">
                                                <template x-for="m in a.medidas" x-bind:key="m.presentacion_id">
                                                    <span class="vv-renglon vv-contador">
                                                        <button type="button" x-on:click="ponerAgregado(p, a, m, m.sale - 1)" x-bind:disabled="m.sale === 0" x-bind:aria-label="'Uno menos (' + m.sigla + ') de ' + a.producto">−</button>
                                                        <strong x-bind:class="{ 'mas': m.sale > 0 }" x-text="m.sale"></strong>
                                                        <button type="button" x-on:click="ponerAgregado(p, a, m, m.sale + 1)" x-bind:disabled="m.sale >= maximo" x-bind:aria-label="'Uno más (' + m.sigla + ') de ' + a.producto">+</button>
                                                        <span class="vv-medida" x-bind:class="'vv-m-' + m.codigo.toLowerCase()" x-text="m.sigla"></span>
                                                    </span>
                                                </template>
                                            </span>
                                            <span class="vv-pila vv-solo-ancho">
                                                <template x-for="m in a.medidas" x-bind:key="m.presentacion_id">
                                                    <span class="vv-renglon vv-precio"><span x-text="lempiras(m.unitario)"></span><small x-text="'c/' + m.sigla"></small></span>
                                                </template>
                                            </span>
                                            <span class="vv-subtotal">
                                                <span x-text="lempiras(subtotalAgregado(a))"></span>
                                            </span>
                                            <span class="vv-solo-ancho" style="text-align: right">
                                                <button type="button" class="vv-nohay" x-on:click="quitarAgregado(p, a)" x-bind:aria-label="'Quitar ' + a.producto">Quitar</button>
                                            </span>
                                        </div>
                                    </template>

                                    <div class="vv-agregar">
                                        <button type="button" class="vv-agregar-boton" x-show="buscandoEn !== p.id" x-on:click="abrirBuscador(p)">
                                            {{ svg('heroicon-m-plus', 'fi-icon fi-size-sm') }}
                                            <span>Agregar producto</span>
                                        </button>

                                        <template x-if="buscandoEn === p.id">
                                            <div class="vv-buscador">
                                                <div class="vv-buscador-fila">
                                                    <div class="fi-input-wrp">
                                                        <div class="fi-input-wrp-prefix fi-input-wrp-prefix-has-content fi-inline">
                                                            {{ svg('heroicon-m-magnifying-glass', 'fi-icon fi-size-md') }}
                                                        </div>

                                                        <div class="fi-input-wrp-content-ctn">
                                                            <input
                                                                x-model="buscarAgregar"
                                                                x-init="$nextTick(() => $el.focus())"
                                                                x-on:input="alEscribir(p)"
                                                                x-on:keydown.enter.prevent="alEnter(p)"
                                                                x-on:keydown.escape.stop="cerrarBuscador()"
                                                                type="search"
                                                                enterkeyhint="search"
                                                                autocomplete="off"
                                                                placeholder="Producto que no venía: nombre o código"
                                                                aria-label="Buscar el producto que se va a agregar"
                                                                class="fi-input"
                                                            />
                                                        </div>
                                                    </div>

                                                    <x-filament::button type="button" color="gray" size="sm" outlined x-on:click="cerrarBuscador()">
                                                        Cerrar
                                                    </x-filament::button>
                                                </div>

                                                <p class="vv-buscando" x-show="cargando">Buscando…</p>

                                                <div class="vv-resultados" x-show="resultados.length > 0">
                                                    <template x-for="r in resultados" x-bind:key="r.id">
                                                        <button type="button" class="vv-resultado" x-bind:disabled="r.bloqueado !== null" x-on:click="agregar(p, r)">
                                                            <span class="vv-resultado-info">
                                                                <b x-text="r.producto"></b>
                                                                <small x-text="r.codigo + (r.hay ? ' · hay ' + r.hay : '')"></small>
                                                            </span>
                                                            <span class="vv-resultado-precio" x-text="r.bloqueado ?? precioDe(r)"></span>
                                                        </button>
                                                    </template>
                                                </div>

                                                <p class="vv-buscando" x-show="! cargando && buscado && resultados.length === 0">No se encontró. Los que ya trae el pedido se suben en su renglón.</p>
                                            </div>
                                        </template>
                                    </div>

                                    <template x-for="(regalo, i) in p.regalos" x-bind:key="i">
                                        <div class="vv-regalo">
                                            <span class="vv-chip regalo">Regalo</span>
                                            <span x-text="regalo"></span>
                                        </div>
                                    </template>

                                    <div class="vv-cierre">
                                        <div>
                                            Este pedido sale por <strong x-text="lempiras(totalDe(p))"></strong><span x-show="conCambios(p)" x-text="' · pidió ' + lempiras(p.total)"></span>
                                            <small x-show="conMenos(p)">Lo que se bajó se le resta al vendedor de la venta para su comisión.</small>
                                            <small x-show="conMas(p)">Lo de más se le cobra al cliente, pero no cuenta para la comisión del vendedor.</small>
                                            <small x-show="conCambios(p)">Los regalos y los descuentos se vuelven a calcular al validar.</small>
                                        </div>
                                        <div>
                                            <x-filament::button type="button" color="gray" size="sm" outlined x-show="conCambios(p)" x-on:click="volver(p)">
                                                Volver a lo pedido
                                            </x-filament::button>
                                            <x-filament::button type="button" color="gray" size="sm" x-on:click="abrir({{ $id }})">
                                                Cerrar detalle
                                            </x-filament::button>
                                        </div>
                                    </div>
                                </div>
                            </template>
                        </div>
                    @endforeach

                    <p class="vv-nada" x-cloak x-show="visibles.length === 0">Ningún pedido coincide con la búsqueda.</p>
                </div>

                <div class="vv-pie">
                    <span>Del más viejo al más nuevo. Toque un pedido para ver lo que lleva.</span>
                    <strong x-text="pie">{{ $cuantos }} {{ $cuantos === 1 ? 'pedido' : 'pedidos' }} · {{ $productos }} productos · {{ lempiras($suma) }}</strong>
                </div>
            </div>
        </div>

        {{-- Productos: lo que llevan los marcados, sumado; lo que no hay se les quita a los últimos que pidieron. --}}
        <div class="vv-paso" x-show="vista === 'productos'">
            <p class="vv-texto">
                Lo que llevan los pedidos marcados, sumado y en el mismo orden que la sublista de productos. Si de algo no hay todo, <strong>baje el número en Hay</strong>: se les quita a los últimos que pidieron. Lo demás déjelo como está.
            </p>

            <div class="fi-input-wrp">
                <div class="fi-input-wrp-prefix fi-input-wrp-prefix-has-content fi-inline">
                    {{ svg('heroicon-m-magnifying-glass', 'fi-icon fi-size-md') }}
                </div>

                <div class="fi-input-wrp-content-ctn">
                    <input
                        x-model="buscarProducto"
                        x-on:keydown.enter.prevent
                        type="search"
                        enterkeyhint="search"
                        autocomplete="off"
                        placeholder="Buscar el producto por nombre o código"
                        aria-label="Buscar el producto por nombre o código"
                        class="fi-input"
                    />
                </div>
            </div>

            <div class="vv-productos">
                <div class="vv-prod titulos">
                    <span>#</span>
                    <span>Código</span>
                    <span>Producto</span>
                    <span style="text-align: right">Hay</span>
                </div>

                <template x-for="(x, i) in productosQueSeVen" x-bind:key="x.clave">
                    <div>
                        <div class="vv-grupo" x-show="x.grupo !== '' && (i === 0 || x.grupo !== productosQueSeVen[i - 1].grupo)" x-text="x.grupo"></div>
                        <div class="vv-prod" x-bind:class="{ 'corto': corto(x) }">
                            <span class="vv-prod-num" x-text="i + 1"></span>
                            <span class="vv-prod-codigo" x-text="x.codigo"></span>
                            <span class="vv-prod-info">
                                <b x-text="x.producto"></b>
                                <small>
                                    <span x-text="pidieron(x)"></span><span x-show="variasBodegas" x-text="' · ' + x.bodega"></span><span class="vv-falta" x-show="falta(x) !== ''" x-text="' · ' + falta(x)"></span><span x-show="sistema(x) !== ''" x-text="' · ' + sistema(x)"></span>
                                </small>
                            </span>
                            <span class="vv-prod-hay">
                                <template x-for="m in x.medidas" x-bind:key="m.clave">
                                    <span class="vv-contador grande">
                                        <button type="button" x-on:click="ponerEncontre(m, encontro(m) - 1)" x-bind:disabled="encontro(m) === 0" x-bind:aria-label="'Uno menos (' + m.sigla + ') de ' + x.producto">−</button>
                                        <input
                                            type="number"
                                            inputmode="numeric"
                                            min="0"
                                            x-bind:max="m.pidieron"
                                            x-bind:value="encontro(m)"
                                            x-bind:class="{ 'menos': encontro(m) < m.pidieron }"
                                            x-on:change="ponerEncontre(m, $event.target.value); $event.target.value = encontro(m)"
                                            x-on:keydown.enter.prevent="$event.target.blur()"
                                            x-on:focus="$event.target.select()"
                                            x-bind:aria-label="'Cuántas ' + m.sigla + ' de ' + x.producto + ' hay'"
                                        />
                                        <button type="button" x-on:click="ponerEncontre(m, encontro(m) + 1)" x-bind:disabled="encontro(m) >= m.pidieron" x-bind:aria-label="'Uno más (' + m.sigla + ') de ' + x.producto">+</button>
                                        <span class="vv-medida" x-bind:class="'vv-m-' + m.color" x-text="m.sigla"></span>
                                    </span>
                                </template>
                            </span>
                        </div>
                    </div>
                </template>

                <p class="vv-nada" x-show="productosQueSeVen.length === 0">Ningún producto coincide con la búsqueda.</p>
            </div>

            <button type="button" class="vv-quitar" x-cloak x-show="anotado" x-on:click="quitarAnotado()">Poner todo como lo pidieron</button>
        </div>

        <div class="vv-resumen" x-show="vista === 'productos' || faltantes.length > 0" x-bind:class="{ 'falta': faltantes.length > 0 }">
            <strong x-text="resumenFalta">Todo completo: los pedidos salen como los pidieron.</strong>
            <span x-cloak x-show="faltantes.length > 0 && vista === 'pedidos'"> Los que van con menos dicen «Con cambios».</span>
        </div>
    </div>
</x-dynamic-component>
