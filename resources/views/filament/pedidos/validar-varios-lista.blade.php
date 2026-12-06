{{--
    La lista de pedidos del modal de validar varios (Validar del cuadro del
    manifiesto, Validar todos y Validar seleccionados;
    App\Filament\Resources\Pedidos\Actions\ValidarVariosAction::campoPedidos):
      - arriba, cuántos van marcados, el total a validar y cuántos se quedan
        pendientes;
      - un buscador (número, cliente o vendedor) y Marcar todos / Quitar todos
        (de los que se ven con la búsqueda);
      - la tabla, del más viejo al más nuevo (el orden en que se validan). Se
        marca tocando la fila. Al que se le quita la marca se le baja el color
        y dice "Queda pendiente".
    Todo se cuenta aquí (Alpine), sin ir al servidor: lo marcado se manda al
    darle Validar (el estado del campo, con entangle). El botón Validar del
    modal dice "Validar 8 pedidos · L. …" por Alpine.store('validarPedidos').
--}}
@php
    /** @var list<array{id: int, numero: string, cliente: string, vendedor: string, productos: int, total: float, fecha: string|null, buscar: string}> $pedidos */
    $pedidos ??= [];
    $statePath = $getStatePath();
    $estado = $getState();
    $marcados = is_array($estado) ? array_map('intval', array_filter($estado, 'is_numeric')) : [];
    $elegidos = array_values(array_filter($pedidos, fn (array $pedido): bool => in_array($pedido['id'], $marcados, true)));
    $cuantos = count($elegidos);
    $suma = array_sum(array_column($elegidos, 'total'));
    $productos = array_sum(array_column($elegidos, 'productos'));
    $quedan = count($pedidos) - $cuantos;
    // Para contar sin ir al servidor.
    $paraAlpine = array_map(fn (array $pedido): array => [
        'id'        => $pedido['id'],
        'productos' => $pedido['productos'],
        'total'     => $pedido['total'],
        'buscar'    => $pedido['buscar'],
    ], $pedidos);
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <style>
        .vv { --vv-borde: var(--gray-200); --vv-fondo: var(--gray-50); --vv-tenue: var(--gray-500); --vv-linea: var(--gray-100); display: grid; gap: 1rem; min-width: 0; }
        .dark .vv { --vv-borde: rgb(255 255 255 / 0.1); --vv-fondo: rgb(255 255 255 / 0.03); --vv-tenue: var(--gray-400); --vv-linea: rgb(255 255 255 / 0.05); }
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
        .vv-fila { display: grid; grid-template-columns: 2.25rem 7.5rem minmax(0, 1fr) 10rem 3.5rem 7.5rem; align-items: center; column-gap: 0.25rem; padding: 0 1rem; }
        .vv-titulos { height: 2.4rem; font-size: 0.7rem; font-weight: 600; text-transform: uppercase; letter-spacing: 0.04em; color: var(--vv-tenue); border-bottom: 1px solid var(--vv-borde); }
        .vv-lista { max-height: 23rem; overflow-y: auto; }
        .vv-lista .vv-fila { min-height: 3.25rem; border-bottom: 1px solid var(--vv-linea); cursor: pointer; transition: opacity 0.15s; }
        .vv-lista .vv-fila:hover { background: var(--vv-fondo); }
        .vv-lista .vv-fila.fuera { opacity: 0.5; }
        .vv-numero { font-family: var(--mono-font-family, ui-monospace, monospace); font-size: 0.8rem; color: var(--primary-600); }
        .dark .vv-numero { color: var(--primary-400); }
        .vv-cliente { display: flex; align-items: center; gap: 0.5rem; min-width: 0; font-size: 0.875rem; font-weight: 600; }
        .vv-corta { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .vv-pendiente { flex: none; font-size: 0.7rem; font-weight: 600; padding: 0.1rem 0.5rem; border-radius: 999px; color: var(--warning-700); background: color-mix(in oklab, var(--warning-500) 15%, transparent); }
        .dark .vv-pendiente { color: var(--warning-300); }
        .vv-vendedor { display: grid; min-width: 0; font-size: 0.8rem; color: var(--gray-600); }
        .dark .vv-vendedor { color: var(--gray-300); }
        .vv-vendedor small { font-size: 0.7rem; color: var(--vv-tenue); }
        .vv-num { font-size: 0.875rem; text-align: center; font-variant-numeric: tabular-nums; }
        .vv-total { font-size: 0.875rem; font-weight: 600; text-align: right; font-variant-numeric: tabular-nums; }
        .vv-celular { display: none; }
        .vv-nada { margin: 0; padding: 1.5rem 1rem; text-align: center; font-size: 0.875rem; color: var(--vv-tenue); }
        .vv-pie { display: flex; flex-wrap: wrap; gap: 0.5rem 1rem; justify-content: space-between; align-items: center; padding: 0.75rem 1rem; border-top: 1px solid var(--vv-borde); background: var(--vv-fondo); font-size: 0.875rem; }
        .vv-pie span { color: var(--vv-tenue); }
        .vv-pie strong { font-weight: 600; font-variant-numeric: tabular-nums; }
        @media (max-width: 640px) {
            .vv-cuadros { grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); }
            .vv-cuadro.queda { display: none; }
            .vv-fila { grid-template-columns: 2.25rem minmax(0, 1fr) 6.5rem; padding: 0.4rem 0.75rem; }
            .vv-fila > .vv-solo-ancho { display: none; }
            .vv-celular { display: block; font-size: 0.75rem; font-weight: 400; color: var(--vv-tenue); }
        }
    </style>

    <div
        class="vv"
        x-data="{
            marcados: $wire.$entangle(@js($statePath)),
            buscar: '',
            pedidos: @js($paraAlpine),
            normal(texto) {
                return (texto ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim()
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
            get suma() {
                return this.elegidos.reduce((s, p) => s + p.total, 0)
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
            lempiras(monto) {
                return 'L. ' + monto.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
            },
            get pie() {
                const n = this.elegidos.length

                return n + (n === 1 ? ' pedido · ' : ' pedidos · ') + this.elegidos.reduce((s, p) => s + p.productos, 0) + ' productos · ' + this.lempiras(this.suma)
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
            Marque los pedidos que ya están alistados. Se descuentan de la bodega y pasan a <strong>Validado</strong>, del más viejo al más nuevo. Los que no marque se quedan en <strong>Pendiente</strong>.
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
            <div class="vv-cuadro queda">
                <span>Se quedan pendientes</span>
                <strong x-text="pedidos.length - elegidos.length === 0 ? 'Ninguno' : pedidos.length - elegidos.length">{{ $quedan === 0 ? 'Ninguno' : $quedan }}</strong>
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
                <input
                    type="checkbox"
                    class="fi-checkbox-input"
                    aria-label="Marcar o quitar todos los que se ven"
                    @checked($quedan === 0)
                    x-bind:checked="todosLosQueSeVen"
                    x-on:change="marcarLosQueSeVen($event.target.checked)"
                />
                <span class="vv-solo-ancho">Pedido</span>
                <span>Cliente</span>
                <span class="vv-solo-ancho">Vendedor</span>
                <span class="vv-solo-ancho" style="text-align: center">Prod.</span>
                <span style="text-align: right">Total</span>
            </div>

            <div class="vv-lista">
                @foreach ($pedidos as $pedido)
                    <label
                        wire:key="vv-{{ $pedido['id'] }}"
                        class="vv-fila @if (! in_array($pedido['id'], $marcados, true)) fuera @endif"
                        x-show="seVe({{ $pedido['id'] }})"
                        x-bind:class="{ 'fuera': ! marcado({{ $pedido['id'] }}) }"
                    >
                        <input
                            type="checkbox"
                            class="fi-checkbox-input"
                            aria-label="Validar {{ $pedido['numero'] }}"
                            @checked(in_array($pedido['id'], $marcados, true))
                            x-bind:checked="marcado({{ $pedido['id'] }})"
                            x-on:change="alternar({{ $pedido['id'] }})"
                        />
                        <span class="vv-numero vv-solo-ancho">{{ $pedido['numero'] }}</span>
                        <span style="min-width: 0">
                            <span class="vv-cliente">
                                <span class="vv-corta" title="{{ $pedido['cliente'] }}">{{ $pedido['cliente'] }}</span>
                                <span class="vv-pendiente" x-cloak x-show="! marcado({{ $pedido['id'] }})">Queda pendiente</span>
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
                        <span class="vv-total">{{ lempiras($pedido['total']) }}</span>
                    </label>
                @endforeach

                <p class="vv-nada" x-cloak x-show="visibles.length === 0">Ningún pedido coincide con la búsqueda.</p>
            </div>

            <div class="vv-pie">
                <span>Del más viejo al más nuevo. Para cambiar algo de uno, valídelo uno por uno.</span>
                <strong x-text="pie">{{ $cuantos }} {{ $cuantos === 1 ? 'pedido' : 'pedidos' }} · {{ $productos }} productos · {{ lempiras($suma) }}</strong>
            </div>
        </div>
    </div>
</x-dynamic-component>
