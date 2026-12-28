{{--
    El modal de «Regresar a pendiente» de un cuadro de Validado
    (App\Filament\Resources\Pedidos\Actions\RegresarAPendienteAction::modal,
    2026-12-28):
      - arriba, en un recuadro, qué pasa al regresarlos: quedan tal cual se
        validaron, la existencia que el sistema descontó al validar se
        devuelve (en la bodega no se mueve nada) y siguen en su manifiesto y
        con su fecha;
      - la lista de los validados que nunca se imprimieron, del más viejo al
        más nuevo: la casilla, el número y sus marcas (promoción aparte,
        bonificación extra, a crédito), el cliente, el vendedor y cuántos
        productos, y el total. Si hay más de uno, arriba un buscador y
        Marcar todos / Quitar (de los que se ven); abajo, cuántos van y por
        cuánto.
    Todo se cuenta aquí (Alpine): lo marcado es el estado de este campo
    (entangle) y el botón del modal dice "Regresar 2 pedidos" por
    Alpine.store('regresarPendientes'); sin ninguno marcado no se puede.
--}}
@php
    /** @var list<array{id: int, numero: string, cliente: string, vendedor: string, productos: int, total: float, aparte: bool, extra: bool, credito: bool, buscar: string}> $pedidos */
    $pedidos ??= [];
    $statePath = $getStatePath();
    $estado = $getState();
    $marcados = is_array($estado) ? array_map('intval', array_filter($estado, 'is_numeric')) : [];
    $paraAlpine = array_map(fn (array $p): array => ['id' => $p['id'], 'total' => $p['total'], 'buscar' => $p['buscar']], $pedidos);
    $varios = count($pedidos) > 1;
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <style>
        .rp { --rp-borde: var(--gray-200); --rp-fondo: var(--gray-50); --rp-tenue: var(--gray-500); --rp-linea: var(--gray-100); display: grid; gap: 1rem; min-width: 0; }
        .dark .rp { --rp-borde: rgb(255 255 255 / 0.1); --rp-fondo: rgb(255 255 255 / 0.03); --rp-tenue: var(--gray-400); --rp-linea: rgb(255 255 255 / 0.06); }
        .rp-aviso { display: flex; gap: 0.85rem; padding: 0.9rem 1rem; border-radius: 0.75rem; border: 1px solid color-mix(in oklab, var(--warning-500) 35%, transparent); background: color-mix(in oklab, var(--warning-500) 8%, transparent); }
        .rp-aviso-icono { flex: none; display: grid; place-items: center; width: 2.25rem; height: 2.25rem; border-radius: 999px; color: var(--warning-600); background: color-mix(in oklab, var(--warning-500) 18%, transparent); }
        .dark .rp-aviso-icono { color: var(--warning-400); }
        .rp-aviso-icono .fi-icon { width: 1.2rem; height: 1.2rem; }
        .rp-aviso-titulo { margin: 0 0 0.35rem; font-size: 0.9rem; font-weight: 600; color: var(--gray-950); }
        .dark .rp-aviso-titulo { color: #fff; }
        .rp-pasos { margin: 0; padding: 0; list-style: none; display: grid; gap: 0.3rem; }
        .rp-pasos li { display: flex; gap: 0.5rem; align-items: flex-start; font-size: 0.82rem; line-height: 1.45; color: var(--gray-600); }
        .dark .rp-pasos li { color: var(--gray-300); }
        .rp-pasos .fi-icon { flex: none; width: 1rem; height: 1rem; margin-top: 0.1rem; color: var(--warning-600); }
        .dark .rp-pasos .fi-icon { color: var(--warning-400); }
        .rp-pasos strong { font-weight: 600; color: var(--gray-900); }
        .dark .rp-pasos strong { color: #fff; }
        .rp-cabeza { display: flex; flex-wrap: wrap; gap: 0.25rem 0.75rem; justify-content: space-between; align-items: baseline; }
        .rp-titulo { margin: 0; font-size: 0.9rem; font-weight: 600; color: var(--gray-950); }
        .dark .rp-titulo { color: #fff; }
        .rp-cabeza span { font-size: 0.8rem; color: var(--rp-tenue); }
        .rp-tabla { border: 1px solid var(--rp-borde); border-radius: 0.75rem; overflow: hidden; }
        .rp-barra { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; padding: 0.65rem; border-bottom: 1px solid var(--rp-borde); background: var(--rp-fondo); }
        .rp-barra .fi-input-wrp { flex: 1 1 14rem; }
        .rp-lista { max-height: 26rem; overflow-y: auto; }
        .rp-fila { display: flex; align-items: center; gap: 0.85rem; width: 100%; min-height: 4rem; padding: 0.65rem 1rem; border-bottom: 1px solid var(--rp-linea); cursor: pointer; transition: background-color 0.12s; }
        .rp-fila:last-child { border-bottom: 0; }
        .rp-fila:hover { background: var(--rp-fondo); }
        .rp-fila.marcada { background: color-mix(in oklab, var(--warning-500) 9%, transparent); box-shadow: inset 3px 0 0 var(--warning-500); }
        .rp-fila .fi-checkbox-input { flex: none; }
        .rp-datos { flex: 1; min-width: 0; display: grid; gap: 0.15rem; }
        .rp-arriba { display: flex; flex-wrap: wrap; align-items: center; gap: 0.4rem; min-width: 0; }
        .rp-numero { font-family: var(--mono-font-family, ui-monospace, monospace); font-size: 0.8rem; font-weight: 600; color: var(--primary-600); white-space: nowrap; }
        .dark .rp-numero { color: var(--primary-400); }
        .rp-chip { flex: none; font-size: 0.68rem; font-weight: 600; line-height: 1.4; padding: 0.05rem 0.5rem; border-radius: 999px; color: var(--gray-600); background: color-mix(in oklab, var(--gray-500) 14%, transparent); }
        .dark .rp-chip { color: var(--gray-300); }
        .rp-chip.aparte { color: var(--warning-700); background: color-mix(in oklab, var(--warning-500) 18%, transparent); }
        .dark .rp-chip.aparte { color: var(--warning-300); }
        .rp-chip.extra { color: var(--info-700); background: color-mix(in oklab, var(--info-500) 16%, transparent); }
        .dark .rp-chip.extra { color: var(--info-300); }
        .rp-cliente { font-size: 0.9rem; font-weight: 600; color: var(--gray-950); }
        .dark .rp-cliente { color: #fff; }
        .rp-detalle { font-size: 0.75rem; color: var(--rp-tenue); }
        .rp-corta { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .rp-total { flex: none; text-align: right; font-size: 0.9rem; font-weight: 600; font-variant-numeric: tabular-nums; color: var(--gray-950); }
        .dark .rp-total { color: #fff; }
        .rp-total.cero { color: var(--rp-tenue); font-weight: 500; }
        .rp-nada { margin: 0; padding: 1.75rem 1rem; text-align: center; font-size: 0.875rem; color: var(--rp-tenue); }
        .rp-pie { display: flex; flex-wrap: wrap; gap: 0.25rem 1rem; justify-content: space-between; align-items: center; padding: 0.75rem 1rem; border-top: 1px solid var(--rp-borde); background: var(--rp-fondo); font-size: 0.875rem; }
        .rp-pie span { color: var(--rp-tenue); }
        .rp-pie strong { font-weight: 600; font-variant-numeric: tabular-nums; }
        .rp-nota { margin: 0; display: flex; gap: 0.4rem; align-items: center; font-size: 0.75rem; color: var(--rp-tenue); }
        .rp-nota .fi-icon { flex: none; width: 0.95rem; height: 0.95rem; }
        @media (max-width: 640px) {
            .rp-fila { padding: 0.6rem 0.75rem; gap: 0.65rem; }
            .rp-aviso { padding: 0.8rem; }
        }
    </style>

    <div
        class="rp"
        x-data="{
            marcados: $wire.$entangle(@js($statePath)),
            buscar: '',
            pedidos: @js($paraAlpine),
            init() {
                Alpine.store('regresarPendientes') ?? Alpine.store('regresarPendientes', { boton: 'Regresar a pendiente', vacio: true })
            },
            normal(texto) {
                return (texto ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim()
            },
            get ids() {
                return (Array.isArray(this.marcados) ? this.marcados : []).map(Number)
            },
            marcado(id) {
                return this.ids.includes(id)
            },
            seVe(id) {
                const q = this.normal(this.buscar)

                return q === '' || (this.pedidos.find((p) => p.id === id)?.buscar ?? '').includes(q)
            },
            get visibles() {
                return this.pedidos.filter((p) => this.seVe(p.id))
            },
            get elegidos() {
                const ids = this.ids

                return this.pedidos.filter((p) => ids.includes(p.id))
            },
            alternar(id) {
                this.marcados = this.marcado(id) ? this.ids.filter((x) => x !== id) : [...this.ids, id]
            },
            marcarLosQueSeVen(si) {
                const v = this.visibles.map((p) => p.id)
                const resto = this.ids.filter((id) => ! v.includes(id))

                this.marcados = si ? [...resto, ...v] : resto
            },
            lempiras(monto) {
                return 'L. ' + monto.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
            },
            cuantos(n) {
                return n === 1 ? '1 pedido' : n + ' pedidos'
            },
            get suma() {
                return this.elegidos.reduce((s, p) => s + p.total, 0)
            },
            get boton() {
                const n = this.elegidos.length

                return n === 0 ? 'Marque los pedidos' : 'Regresar ' + this.cuantos(n) + ' a pendiente'
            },
        }"
        x-effect="const s = Alpine.store('regresarPendientes'); if (s) { s.boton = boton; s.vacio = elegidos.length === 0 }"
    >
        <div class="rp-aviso">
            <span class="rp-aviso-icono">{{ svg('heroicon-o-arrow-uturn-left', 'fi-icon') }}</span>
            <div>
                <p class="rp-aviso-titulo">Regresan a Pendiente tal cual se validaron</p>
                <ul class="rp-pasos">
                    <li>{{ svg('heroicon-m-check-circle', 'fi-icon') }}<span>Lo que salió de cada producto pasa a ser lo pedido, con <strong>los mismos precios</strong> y la promoción aparte si la llevaba.</span></li>
                    <li>{{ svg('heroicon-m-check-circle', 'fi-icon') }}<span>La existencia que el sistema descontó al validar <strong>se devuelve</strong> (solo en el sistema: en la bodega no se mueve nada).</span></li>
                    <li>{{ svg('heroicon-m-check-circle', 'fi-icon') }}<span>Siguen en <strong>su manifiesto y con su fecha</strong>: se corrigen en Pendiente y se vuelven a validar.</span></li>
                </ul>
            </div>
        </div>

        <div class="rp-cabeza">
            <p class="rp-titulo">¿Cuáles regresan a pendiente?</p>
            <span>{{ count($pedidos) === 1 ? '1 validado sin imprimir' : count($pedidos).' validados sin imprimir' }}</span>
        </div>

        <div class="rp-tabla">
            @if ($varios)
                <div class="rp-barra">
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
                                placeholder="Número, cliente o vendedor"
                                aria-label="Buscar por número, cliente o vendedor"
                                class="fi-input"
                            />
                        </div>
                    </div>

                    <x-filament::button type="button" size="sm" color="gray" outlined x-on:click="marcarLosQueSeVen(true)">
                        Marcar todos
                    </x-filament::button>

                    <x-filament::button type="button" size="sm" color="gray" outlined x-on:click="marcarLosQueSeVen(false)">
                        Quitar
                    </x-filament::button>
                </div>
            @endif

            <div class="rp-lista">
                @forelse ($pedidos as $pedido)
                    @php($id = $pedido['id'])
                    <label
                        wire:key="rp-{{ $id }}"
                        class="rp-fila @if (in_array($id, $marcados, true)) marcada @endif"
                        x-show="seVe({{ $id }})"
                        x-bind:class="{ 'marcada': marcado({{ $id }}) }"
                    >
                        <input
                            type="checkbox"
                            class="fi-checkbox-input"
                            aria-label="Regresar a pendiente el pedido {{ $pedido['numero'] }}"
                            @checked(in_array($id, $marcados, true))
                            x-bind:checked="marcado({{ $id }})"
                            x-on:change="alternar({{ $id }})"
                        />
                        <span class="rp-datos">
                            <span class="rp-arriba">
                                <span class="rp-numero">{{ $pedido['numero'] }}</span>
                                @if ($pedido['aparte'])
                                    <span class="rp-chip aparte">Promoción aparte</span>
                                @endif
                                @if ($pedido['extra'])
                                    <span class="rp-chip extra">Bonificación extra</span>
                                @endif
                                @if ($pedido['credito'])
                                    <span class="rp-chip">A crédito</span>
                                @endif
                            </span>
                            <span class="rp-cliente rp-corta" title="{{ $pedido['cliente'] }}">{{ $pedido['cliente'] }}</span>
                            <span class="rp-detalle rp-corta">{{ $pedido['vendedor'] }} · {{ $pedido['productos'] === 1 ? '1 producto' : $pedido['productos'].' productos' }}</span>
                        </span>
                        <span @class(['rp-total', 'cero' => $pedido['total'] <= 0])>{{ lempiras($pedido['total']) }}</span>
                    </label>
                @empty
                    <p class="rp-nada">No hay pedidos validados sin imprimir en este manifiesto.</p>
                @endforelse

                @if ($varios)
                    <p class="rp-nada" x-cloak x-show="visibles.length === 0">Ningún pedido coincide con la búsqueda.</p>
                @endif
            </div>

            @if ($pedidos !== [])
                <div class="rp-pie">
                    <span>Marcados</span>
                    <strong x-text="elegidos.length === 0 ? 'Ninguno' : cuantos(elegidos.length) + ' · ' + lempiras(suma)">Ninguno</strong>
                </div>
            @endif
        </div>

        <p class="rp-nota">{{ svg('heroicon-m-information-circle', 'fi-icon') }}<span>Lo que ya se imprimió no sale aquí: no regresa a pendiente.</span></p>
    </div>
</x-dynamic-component>
