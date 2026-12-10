{{--
    El modal "Productos" de un grupo de comisión (ComisionGrupoResource::accionProductos):
    los productos que se venden en la bodega, para marcar los que van en el
    grupo. Arriba, un buscador (código o producto), el proveedor y qué ver
    (todos, en este grupo, sin grupo, en otro grupo); Marcar / Quitar los que
    se ven. El que está en otro grupo de la bodega sale apagado ("En
    LIMPIEZA"): un producto va en un solo grupo. Abajo, cuántos quedan en el
    grupo y qué cambia (+n nuevos · −n se quitan).
    Todo se cuenta aquí (Alpine), sin ir al servidor: lo marcado es el estado
    de este campo (entangle) y se manda al darle Guardar.
--}}
@php
    /** @var list<array{id: int, codigo: string, descripcion: string, proveedor: string, categoria: string, otro: string|null, buscar: string}> $productos */
    $productos ??= [];
    /** @var list<string> $proveedores */
    $proveedores ??= [];
    /** @var list<int> $antes */
    $antes ??= [];
    $grupo ??= '';
    $bodega ??= '';
    $statePath = $getStatePath();
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <style>
        .pg { --pg-borde: var(--gray-200); --pg-fondo: var(--gray-50); --pg-tenue: var(--gray-500); --pg-linea: var(--gray-100); display: grid; gap: 0.75rem; min-width: 0; }
        .dark .pg { --pg-borde: rgb(255 255 255 / 0.1); --pg-fondo: rgb(255 255 255 / 0.03); --pg-tenue: var(--gray-400); --pg-linea: rgb(255 255 255 / 0.05); }
        .pg-barra { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; }
        .pg-barra .pg-buscar { flex: 1 1 15rem; }
        .pg-barra .pg-proveedor { flex: 0 1 15rem; }
        .pg-vistas { display: inline-flex; border: 1px solid var(--pg-borde); border-radius: 0.5rem; overflow: hidden; }
        .pg-vistas button { min-height: 2.25rem; padding: 0 0.75rem; border: 0; border-left: 1px solid var(--pg-borde); background: transparent; color: var(--pg-tenue); font: inherit; font-size: 0.8rem; font-weight: 600; cursor: pointer; white-space: nowrap; }
        .pg-vistas button:first-child { border-left: 0; }
        .pg-vistas button:hover { background: var(--pg-fondo); }
        .pg-vistas button.escogida { background: color-mix(in oklab, var(--primary-500) 14%, transparent); color: var(--primary-700); }
        .dark .pg-vistas button.escogida { color: var(--primary-300); }
        .pg-linea { display: flex; flex-wrap: wrap; gap: 0.5rem 1rem; justify-content: space-between; align-items: center; font-size: 0.8rem; color: var(--pg-tenue); }
        .pg-linea div { display: flex; gap: 0.5rem; }
        .pg-tabla { border: 1px solid var(--pg-borde); border-radius: 0.65rem; overflow: hidden; }
        .pg-lista { max-height: min(26rem, 50vh); overflow-y: auto; }
        .pg-fila { display: grid; grid-template-columns: auto 6.5rem minmax(0, 1fr) auto; gap: 0.75rem; align-items: center; width: 100%; padding: 0.5rem 0.85rem; border-bottom: 1px solid var(--pg-linea); cursor: pointer; }
        .pg-fila:hover { background: var(--pg-fondo); }
        .pg-fila.marcada { background: color-mix(in oklab, var(--primary-500) 7%, transparent); }
        .pg-fila.ocupada { cursor: not-allowed; opacity: 0.55; }
        .pg-fila.ocupada:hover { background: transparent; }
        .pg-codigo { font-family: var(--mono-font-family, ui-monospace, monospace); font-size: 0.75rem; color: var(--pg-tenue); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pg-datos { display: grid; gap: 0.05rem; min-width: 0; }
        .pg-datos b { font-size: 0.85rem; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pg-datos span { font-size: 0.72rem; color: var(--pg-tenue); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .pg-chip { justify-self: end; padding: 0.1rem 0.55rem; border-radius: 999px; font-size: 0.7rem; font-weight: 600; white-space: nowrap; color: var(--gray-600); background: color-mix(in oklab, var(--gray-500) 12%, transparent); }
        .dark .pg-chip { color: var(--gray-300); }
        .pg-chip.dentro { color: var(--primary-700); background: color-mix(in oklab, var(--primary-500) 15%, transparent); }
        .dark .pg-chip.dentro { color: var(--primary-300); }
        .pg-chip.libre { color: var(--warning-700); background: color-mix(in oklab, var(--warning-500) 15%, transparent); }
        .dark .pg-chip.libre { color: var(--warning-300); }
        .pg-nada { margin: 0; padding: 1.5rem 1rem; text-align: center; font-size: 0.85rem; color: var(--pg-tenue); }
        .pg-mas { display: flex; flex-wrap: wrap; gap: 0.5rem; justify-content: center; align-items: center; padding: 0.75rem; font-size: 0.8rem; color: var(--pg-tenue); }
        .pg-pie { display: flex; flex-wrap: wrap; gap: 0.15rem 1rem; justify-content: space-between; align-items: baseline; padding: 0.7rem 0.85rem; background: var(--pg-fondo); border-top: 1px solid var(--pg-borde); }
        .pg-pie strong { font-size: 0.9rem; font-weight: 600; font-variant-numeric: tabular-nums; }
        .pg-pie span { font-size: 0.8rem; color: var(--pg-tenue); font-variant-numeric: tabular-nums; }
        @media (max-width: 640px) {
            .pg-fila { grid-template-columns: auto minmax(0, 1fr) auto; }
            .pg-codigo { display: none; }
        }
    </style>

    <div
        class="pg"
        x-data="{
            marcados: $wire.$entangle(@js($statePath)),
            productos: @js($productos),
            antes: @js($antes),
            grupo: @js($grupo),
            bodega: @js($bodega),
            buscar: '',
            proveedor: '',
            vista: 'todos',
            limite: 300,
            mapa: {},
            init() {
                this.rehacer()
                this.$watch('marcados', () => this.rehacer())
                this.$watch('buscar', () => { this.limite = 300 })
                this.$watch('proveedor', () => { this.limite = 300 })
                this.$watch('vista', () => { this.limite = 300 })
            },
            rehacer() {
                const mapa = {}

                for (const id of (Array.isArray(this.marcados) ? this.marcados : [])) {
                    mapa[Number(id)] = true
                }

                this.mapa = mapa
            },
            normal(texto) {
                return (texto ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim()
            },
            marcado(id) {
                return this.mapa[id] === true
            },
            get visibles() {
                const q = this.normal(this.buscar)

                return this.productos.filter((p) => {
                    const dentro = this.marcado(p.id)

                    if (this.vista === 'grupo' && ! dentro) return false
                    if (this.vista === 'sin' && (dentro || p.otro !== null)) return false
                    if (this.vista === 'otros' && p.otro === null) return false
                    if (this.proveedor !== '' && p.proveedor !== this.proveedor) return false

                    return q === '' || p.buscar.includes(q)
                })
            },
            get mostrados() {
                return this.visibles.slice(0, this.limite)
            },
            alternar(p) {
                if (p.otro !== null) return

                const ids = Object.keys(this.mapa).map(Number)

                this.marcados = this.marcado(p.id) ? ids.filter((id) => id !== p.id) : [...ids, p.id]
            },
            marcarLosQueSeVen(si) {
                const libres = this.visibles.filter((p) => p.otro === null).map((p) => p.id)
                const resto = Object.keys(this.mapa).map(Number).filter((id) => ! libres.includes(id))

                this.marcados = si ? [...resto, ...libres] : resto
            },
            numero(n) {
                return n.toLocaleString('en-US')
            },
            cuantos(n) {
                return n === 1 ? '1 producto' : this.numero(n) + ' productos'
            },
            get enGrupo() {
                return Object.keys(this.mapa).length
            },
            get cambios() {
                const nuevos = Object.keys(this.mapa).map(Number).filter((id) => ! this.antes.includes(id)).length
                const quitados = this.antes.filter((id) => ! this.marcado(id)).length
                const partes = []

                if (nuevos > 0) partes.push('+' + this.numero(nuevos) + (nuevos === 1 ? ' nuevo' : ' nuevos'))
                if (quitados > 0) partes.push('−' + this.numero(quitados) + (quitados === 1 ? ' se quita' : ' se quitan'))

                return partes.length === 0 ? 'Sin cambios' : partes.join(' · ')
            },
            vistas: [
                { clave: 'todos', nombre: 'Todos' },
                { clave: 'grupo', nombre: 'En este grupo' },
                { clave: 'sin', nombre: 'Sin grupo' },
                { clave: 'otros', nombre: 'En otro grupo' },
            ],
        }"
    >
        <div class="pg-barra">
            <div class="fi-input-wrp pg-buscar">
                <div class="fi-input-wrp-prefix fi-input-wrp-prefix-has-content fi-inline">
                    {{ svg('heroicon-m-magnifying-glass', 'fi-icon fi-size-md') }}
                </div>

                <div class="fi-input-wrp-content-ctn">
                    <input
                        x-model.debounce.150ms="buscar"
                        x-on:keydown.enter.prevent
                        type="search"
                        enterkeyhint="search"
                        autocomplete="off"
                        placeholder="Buscar código o producto"
                        aria-label="Buscar por código o producto"
                        class="fi-input"
                    />
                </div>
            </div>

            <div class="fi-input-wrp pg-proveedor">
                <div class="fi-input-wrp-content-ctn">
                    <select x-model="proveedor" aria-label="Proveedor" class="fi-select-input">
                        <option value="">Todos los proveedores</option>
                        @foreach ($proveedores as $nombre)
                            <option value="{{ $nombre }}">{{ $nombre }}</option>
                        @endforeach
                    </select>
                </div>
            </div>

            <div class="pg-vistas" role="group" aria-label="Ver">
                <template x-for="v in vistas" x-bind:key="v.clave">
                    <button
                        type="button"
                        x-text="v.nombre"
                        x-bind:class="{ 'escogida': vista === v.clave }"
                        x-bind:aria-pressed="vista === v.clave"
                        x-on:click="vista = v.clave"
                    ></button>
                </template>
            </div>
        </div>

        <div class="pg-linea">
            <span x-text="'Se ven ' + numero(visibles.length) + ' de ' + cuantos(productos.length) + ' que se venden en ' + bodega"></span>
            <div>
                <x-filament::button type="button" size="sm" color="gray" outlined x-on:click="marcarLosQueSeVen(true)">
                    Marcar los que se ven
                </x-filament::button>

                <x-filament::button type="button" size="sm" color="gray" outlined x-on:click="marcarLosQueSeVen(false)">
                    Quitar los que se ven
                </x-filament::button>
            </div>
        </div>

        <div class="pg-tabla">
            <div class="pg-lista">
                <template x-for="p in mostrados" x-bind:key="p.id">
                    <label
                        class="pg-fila"
                        x-bind:class="{ 'marcada': marcado(p.id), 'ocupada': p.otro !== null }"
                        x-bind:title="p.otro !== null ? 'Ya está en ' + p.otro + ': quítelo de ese grupo primero' : ''"
                    >
                        <input
                            type="checkbox"
                            class="fi-checkbox-input"
                            x-bind:aria-label="'Meter ' + p.descripcion + ' en el grupo'"
                            x-bind:checked="marcado(p.id)"
                            x-bind:disabled="p.otro !== null"
                            x-on:change="alternar(p)"
                        />
                        <span class="pg-codigo" x-text="p.codigo"></span>
                        <span class="pg-datos">
                            <b x-text="p.descripcion"></b>
                            <span x-text="p.proveedor + ' · ' + p.categoria"></span>
                        </span>
                        <span
                            class="pg-chip"
                            x-bind:class="{ 'dentro': p.otro === null && marcado(p.id), 'libre': p.otro === null && ! marcado(p.id) }"
                            x-text="p.otro !== null ? 'En ' + p.otro : (marcado(p.id) ? 'En este grupo' : 'Sin grupo')"
                        ></span>
                    </label>
                </template>

                @if ($productos === [])
                    <p class="pg-nada">No hay productos que se vendan en esta bodega.</p>
                @else
                    <p class="pg-nada" x-cloak x-show="visibles.length === 0">Ningún producto coincide.</p>

                    <div class="pg-mas" x-cloak x-show="visibles.length > limite">
                        <span x-text="'Se muestran ' + numero(limite) + ' de ' + numero(visibles.length) + '.'"></span>
                        <x-filament::button type="button" size="xs" color="gray" outlined x-on:click="limite += 300">
                            Ver más
                        </x-filament::button>
                    </div>
                @endif
            </div>

            <div class="pg-pie">
                <strong x-text="cuantos(enGrupo) + ' en ' + grupo"></strong>
                <span x-text="cambios"></span>
            </div>
        </div>
    </div>
</x-dynamic-component>
