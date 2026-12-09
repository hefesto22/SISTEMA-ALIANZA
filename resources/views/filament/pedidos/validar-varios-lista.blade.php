{{--
    La tabla de pedidos del modal de validar varios (Validar del cuadro del
    manifiesto, Validar todos y Validar seleccionados;
    App\Filament\Resources\Pedidos\Actions\ValidarVariosAction::campoPedidos):
      - arriba, cuántos van marcados, el total a validar y cuántos van con
        cambios;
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
    /** @var list<array{id: int, numero: string, cliente: string, vendedor: string, productos: int, total: float, fecha: string|null, buscar: string, lineas: list<array{id: int, producto: string, hay: string|null, infinito: bool, medidas: list<array{id: int, sigla: string, codigo: string, pide: int, unitario: float}>}>, regalos: list<string>}> $pedidos */
    $pedidos ??= [];
    $cambiosPath ??= 'cambios';
    $statePath = $getStatePath();
    $cambiosStatePath = \Illuminate\Support\Str::beforeLast($statePath, '.').'.'.$cambiosPath;
    $estado = $getState();
    $marcados = is_array($estado) ? array_map('intval', array_filter($estado, 'is_numeric')) : [];
    $elegidos = array_values(array_filter($pedidos, fn (array $pedido): bool => in_array($pedido['id'], $marcados, true)));
    $cuantos = count($elegidos);
    $suma = array_sum(array_column($elegidos, 'total'));
    $productos = array_sum(array_column($elegidos, 'productos'));
    // Para contar y abrir el detalle sin ir al servidor.
    $paraAlpine = array_map(fn (array $pedido): array => [
        'id'      => $pedido['id'],
        'total'   => $pedido['total'],
        'buscar'  => $pedido['buscar'],
        'lineas'  => $pedido['lineas'],
        'regalos' => $pedido['regalos'],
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
        .vv-cuadros { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 0.75rem; }
        .vv-cuadro { display: grid; gap: 0.25rem; padding: 0.85rem 1rem; border-radius: 0.65rem; border: 1px solid var(--vv-borde); background: var(--vv-fondo); }
        .vv-cuadro span { font-size: 0.7rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: var(--vv-tenue); }
        .vv-cuadro strong { font-size: 1.4rem; font-weight: 700; font-variant-numeric: tabular-nums; line-height: 1.2; }
        .vv-cuadro.total { border-color: color-mix(in oklab, var(--success-500) 30%, transparent); background: color-mix(in oklab, var(--success-500) 8%, transparent); }
        .vv-cuadro.total span { color: var(--success-700); }
        .dark .vv-cuadro.total span { color: var(--success-400); }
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
        .vv-regalo { display: flex; align-items: center; gap: 0.5rem; padding: 0.6rem 0.85rem; border-bottom: 1px solid var(--vv-linea); font-size: 0.8rem; }
        .vv-cierre { display: flex; flex-wrap: wrap; gap: 0.5rem 0.75rem; align-items: center; justify-content: space-between; padding: 0.6rem 0.85rem; background: var(--vv-fondo); font-size: 0.875rem; }
        .vv-cierre small { display: block; font-size: 0.75rem; color: var(--vv-tenue); }
        .vv-cierre > div:last-child { display: flex; gap: 0.5rem; }
        .vv-nada { margin: 0; padding: 1.5rem 1rem; text-align: center; font-size: 0.875rem; color: var(--vv-tenue); }
        .vv-pie { display: flex; flex-wrap: wrap; gap: 0.5rem 1rem; justify-content: space-between; align-items: center; padding: 0.75rem 1rem; border-top: 1px solid var(--vv-borde); background: var(--vv-fondo); font-size: 0.875rem; }
        .vv-pie span { color: var(--vv-tenue); }
        .vv-pie strong { font-weight: 600; font-variant-numeric: tabular-nums; }
        @media (max-width: 640px) {
            .vv-cuadros { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
            .vv-cuadro.cambios { display: none; }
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
            abierto: null,
            buscar: '',
            pedidos: @js($paraAlpine),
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

                delete todo[p.id]
                this.cambios = todo
            },
            conCambios(p) {
                return this.medidas(p).some((m) => this.sale(p, m) !== m.pide)
            },
            conMenos(p) {
                return this.medidas(p).some((m) => this.sale(p, m) < m.pide)
            },
            conMas(p) {
                return this.medidas(p).some((m) => this.sale(p, m) > m.pide)
            },
            totalDe(p) {
                return Math.max(0, this.medidas(p).reduce((t, m) => t - (m.pide - this.sale(p, m)) * m.unitario, p.total))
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

                return n + (n === 1 ? ' pedido · ' : ' pedidos · ') + this.elegidos.reduce((s, p) => s + p.lineas.length, 0) + ' productos · ' + this.lempiras(this.suma)
            },
            get boton() {
                const n = this.elegidos.length

                if (n === 0) {
                    return 'Marque al menos un pedido'
                }

                return (n === 1 ? 'Validar 1 pedido · ' : 'Validar ' + n + ' pedidos · ') + this.lempiras(this.suma)
            },
        }"
        x-init="Alpine.store('validarPedidos') ?? Alpine.store('validarPedidos', { boton: 'Validar', vacio: false })"
        x-effect="const s = Alpine.store('validarPedidos'); if (s) { s.boton = boton; s.vacio = elegidos.length === 0 }"
    >
        <p class="vv-texto">
            Marque los pedidos que ya están alistados. <strong>Toque un pedido</strong> para ver sus productos, precios y cantidades, y cambiar lo que sale: menos si no lo encontró, más si el cliente pidió más. Los que no marque se quedan en <strong>Pendiente</strong>.
        </p>

        <div class="vv-cuadros">
            <div class="vv-cuadro">
                <span>Pedidos marcados</span>
                <strong x-text="elegidos.length + ' de ' + pedidos.length">{{ $cuantos }} de {{ count($pedidos) }}</strong>
            </div>
            <div class="vv-cuadro total">
                <span>Total a validar</span>
                <strong x-text="lempiras(suma)">{{ lempiras($suma) }}</strong>
            </div>
            <div class="vv-cuadro cambios">
                <span>Van con cambios</span>
                <strong x-text="cuantosConCambios === 0 ? 'Ninguno' : cuantosConCambios">Ninguno</strong>
            </div>
        </div>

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
</x-dynamic-component>
