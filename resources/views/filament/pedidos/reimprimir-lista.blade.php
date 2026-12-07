{{--
    El modal de Reimprimir (Reimprimir del cuadro de Impreso y Reimprimir de
    "Uno por uno"; App\Filament\Resources\Pedidos\Actions\ReimprimirAction):
      - a la izquierda, la lista de las facturas impresas, por número: la
        casilla, el número y cuántas copias lleva, el cliente, el pedido y el
        vendedor, y el total. Ninguna va marcada de entrada. Arriba, un
        buscador (número, cliente, pedido o vendedor) y Marcar todas / Quitar
        (de las que se ven con la búsqueda); abajo, cuántas van y por cuánto,
        y la impresora (Epson LX-350 media carta o impresora normal carta);
      - a la derecha, la vista previa de las marcadas, una por hoja, en el
        papel de la impresora escogida (pedidos.vista-previa-lote). Se vuelve
        a cargar un momento después de marcar o quitar.
    Todo se cuenta aquí (Alpine), sin ir al servidor: lo marcado (el estado de
    este campo) y la impresora (el campo oculto "papel") se mandan al darle
    Reimprimir, con entangle. El botón del modal dice "Reimprimir 3 facturas"
    por Alpine.store('reimprimirFacturas') y sin ninguna marcada no se puede.
--}}
@php
    /** @var list<array{id: int, factura: string, copias: int, cliente: string, pedido: string, vendedor: string, total: float, buscar: string}> $facturas */
    $facturas ??= [];
    /** @var array<string, array{impresora: string, corto: string, aviso: string, icono: string}> $papeles */
    $papeles ??= [];
    $papelPath ??= 'papel';
    $previa ??= '';
    $maximo ??= 200;
    $statePath = $getStatePath();
    $papelStatePath = \Illuminate\Support\Str::beforeLast($statePath, '.').'.'.$papelPath;
    $estado = $getState();
    $marcados = is_array($estado) ? array_map('intval', array_filter($estado, 'is_numeric')) : [];
    // Para contar y buscar sin ir al servidor.
    $paraAlpine = array_map(fn (array $factura): array => [
        'id'     => $factura['id'],
        'total'  => $factura['total'],
        'buscar' => $factura['buscar'],
    ], $facturas);
@endphp

<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <style>
        .rf { --rf-borde: var(--gray-200); --rf-fondo: var(--gray-50); --rf-tenue: var(--gray-500); --rf-linea: var(--gray-100); display: grid; grid-template-columns: minmax(0, 30rem) minmax(0, 1fr); gap: 1.25rem; align-items: start; min-width: 0; }
        .dark .rf { --rf-borde: rgb(255 255 255 / 0.1); --rf-fondo: rgb(255 255 255 / 0.03); --rf-tenue: var(--gray-400); --rf-linea: rgb(255 255 255 / 0.05); }
        .rf-izquierda, .rf-derecha { display: grid; gap: 0.9rem; min-width: 0; }
        .rf-texto { margin: 0; font-size: 0.875rem; line-height: 1.55; color: var(--gray-600); }
        .dark .rf-texto { color: var(--gray-300); }
        .rf-texto strong { color: var(--gray-950); font-weight: 600; }
        .dark .rf-texto strong { color: #fff; }
        .rf-tabla { border: 1px solid var(--rf-borde); border-radius: 0.65rem; overflow: hidden; }
        .rf-barra { display: flex; flex-wrap: wrap; gap: 0.5rem; align-items: center; padding: 0.65rem; border-bottom: 1px solid var(--rf-borde); background: var(--rf-fondo); }
        .rf-barra .fi-input-wrp { flex: 1 1 12rem; }
        .rf-lista { max-height: 24rem; overflow-y: auto; }
        .rf-fila { display: flex; align-items: center; gap: 0.75rem; width: 100%; min-height: 3.6rem; padding: 0.55rem 0.85rem; border: 0; border-bottom: 1px solid var(--rf-linea); background: transparent; color: inherit; text-align: left; font: inherit; cursor: pointer; }
        .rf-fila:hover { background: var(--rf-fondo); }
        .rf-fila.marcada { background: color-mix(in oklab, var(--primary-500) 7%, transparent); }
        .rf-fila .fi-checkbox-input { flex: none; }
        .rf-datos { flex: 1; min-width: 0; display: grid; gap: 0.1rem; }
        .rf-arriba { display: flex; align-items: center; gap: 0.5rem; min-width: 0; }
        .rf-numero { font-family: var(--mono-font-family, ui-monospace, monospace); font-size: 0.8rem; color: var(--primary-600); white-space: nowrap; }
        .dark .rf-numero { color: var(--primary-400); }
        .rf-chip { flex: none; font-size: 0.68rem; font-weight: 600; padding: 0.05rem 0.45rem; border-radius: 999px; color: var(--gray-600); background: color-mix(in oklab, var(--gray-500) 12%, transparent); }
        .dark .rf-chip { color: var(--gray-300); }
        .rf-chip.copias { color: var(--info-700); background: color-mix(in oklab, var(--info-500) 15%, transparent); }
        .dark .rf-chip.copias { color: var(--info-300); }
        .rf-cliente { font-size: 0.875rem; font-weight: 600; }
        .rf-pedido { font-size: 0.75rem; color: var(--rf-tenue); }
        .rf-corta { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .rf-total { flex: none; font-size: 0.875rem; font-weight: 600; text-align: right; font-variant-numeric: tabular-nums; }
        .rf-nada { margin: 0; padding: 1.5rem 1rem; text-align: center; font-size: 0.875rem; color: var(--rf-tenue); }
        .rf-pie { display: flex; flex-wrap: wrap; gap: 0.25rem 1rem; justify-content: space-between; align-items: center; padding: 0.7rem 0.85rem; background: var(--rf-fondo); font-size: 0.875rem; }
        .rf-pie span { color: var(--rf-tenue); }
        .rf-pie strong { font-weight: 600; font-variant-numeric: tabular-nums; }
        .rf-pie .rf-demasiadas { flex-basis: 100%; color: var(--danger-600); font-size: 0.8rem; }
        .dark .rf-pie .rf-demasiadas { color: var(--danger-400); }
        .rf-titulo { margin: 0; font-size: 0.875rem; font-weight: 600; color: var(--gray-950); }
        .dark .rf-titulo { color: #fff; }
        .rf-papeles { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 0.5rem; }
        .rf-papel { display: flex; align-items: center; justify-content: center; gap: 0.5rem; min-height: 2.5rem; padding: 0.45rem 0.75rem; border-radius: 0.5rem; border: 1px solid var(--rf-borde); background: transparent; color: var(--gray-700); font: inherit; font-size: 0.8rem; font-weight: 600; cursor: pointer; }
        .dark .rf-papel { color: var(--gray-200); }
        .rf-papel:hover { background: var(--rf-fondo); }
        .rf-papel.escogido { border-color: var(--primary-500); background: color-mix(in oklab, var(--primary-500) 10%, transparent); color: var(--primary-700); box-shadow: 0 0 0 1px var(--primary-500); }
        .dark .rf-papel.escogido { color: var(--primary-300); }
        .rf-ayuda { margin: 0; font-size: 0.75rem; line-height: 1.5; color: var(--rf-tenue); }
        .rf-cabeza { display: flex; flex-wrap: wrap; gap: 0.25rem 0.75rem; justify-content: space-between; align-items: baseline; }
        .rf-cabeza span { font-size: 0.8rem; color: var(--rf-tenue); }
        .rf-hojas { position: relative; border-radius: 0.75rem; border: 1px solid var(--rf-borde); background: #e5e7eb; overflow: hidden; }
        .dark .rf-hojas { background: rgb(0 0 0 / 0.25); }
        .rf-hojas iframe { display: block; width: 100%; border: 0; background: #e5e7eb; height: 34rem; }
        .rf-hojas.carta iframe { height: min(70vh, 1100px); }
        .rf-cargando { position: absolute; top: 0.75rem; right: 0.75rem; padding: 0.2rem 0.6rem; border-radius: 999px; font-size: 0.72rem; font-weight: 600; color: var(--gray-700); background: rgb(255 255 255 / 0.9); }
        .rf-vacia { display: grid; place-items: center; gap: 0.5rem; min-height: 20rem; padding: 2rem; border-radius: 0.75rem; border: 1px dashed var(--rf-borde); background: var(--rf-fondo); text-align: center; font-size: 0.875rem; color: var(--rf-tenue); }
        .rf-vacia .fi-icon { width: 2rem; height: 2rem; }
        @media (max-width: 1024px) {
            .rf { grid-template-columns: minmax(0, 1fr); }
            .rf-hojas iframe, .rf-hojas.carta iframe { height: 28rem; }
        }
    </style>

    <div
        class="rf"
        x-data="{
            marcados: $wire.$entangle(@js($statePath)),
            papel: $wire.$entangle(@js($papelStatePath)),
            buscar: '',
            facturas: @js($paraAlpine),
            papeles: @js($papeles),
            previa: @js($previa),
            maximo: @js($maximo),
            src: '',
            cargando: false,
            espera: null,
            init() {
                Alpine.store('reimprimirFacturas') ?? Alpine.store('reimprimirFacturas', { boton: 'Reimprimir', vacio: true })
                this.src = this.url
                this.$watch('url', (url) => {
                    clearTimeout(this.espera)
                    this.espera = setTimeout(() => {
                        if (url !== this.src) {
                            this.cargando = url !== ''
                            this.src = url
                        }
                    }, 450)
                })
            },
            normal(texto) {
                return (texto ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().trim()
            },
            get ids() {
                return (Array.isArray(this.marcados) ? this.marcados : []).map(Number)
            },
            marcada(id) {
                return this.ids.includes(id)
            },
            seVe(id) {
                const q = this.normal(this.buscar)

                return q === '' || (this.facturas.find((f) => f.id === id)?.buscar ?? '').includes(q)
            },
            get visibles() {
                return this.facturas.filter((f) => this.seVe(f.id))
            },
            get elegidas() {
                const ids = this.ids

                return this.facturas.filter((f) => ids.includes(f.id))
            },
            alternar(id) {
                this.marcados = this.marcada(id) ? this.ids.filter((x) => x !== id) : [...this.ids, id]
            },
            marcarLasQueSeVen(si) {
                const v = this.visibles.map((f) => f.id)
                const resto = this.ids.filter((id) => ! v.includes(id))

                this.marcados = si ? [...resto, ...v] : resto
            },
            get hoja() {
                return this.papeles[this.papel] ? this.papel : Object.keys(this.papeles)[0]
            },
            get url() {
                const ids = this.elegidas.map((f) => f.id).sort((a, b) => a - b)

                if (ids.length === 0 || this.previa === '') {
                    return ''
                }

                return this.previa + '?' + new URLSearchParams({ ids: ids.join(','), hoja: this.hoja }).toString()
            },
            lempiras(monto) {
                return 'L. ' + monto.toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
            },
            cuantas(n) {
                return n === 1 ? '1 factura' : n + ' facturas'
            },
            get suma() {
                return this.elegidas.reduce((s, f) => s + f.total, 0)
            },
            get demasiadas() {
                return this.elegidas.length > this.maximo
            },
            get boton() {
                const n = this.elegidas.length

                if (n === 0) {
                    return 'Marque las facturas'
                }

                if (this.demasiadas) {
                    return 'Hasta ' + this.maximo + ' de un solo'
                }

                return 'Reimprimir ' + this.cuantas(n)
            },
        }"
        x-effect="const s = Alpine.store('reimprimirFacturas'); if (s) { s.boton = boton; s.vacio = elegidas.length === 0 || demasiadas }"
    >
        <div class="rf-izquierda">
            <p class="rf-texto">
                Marque las facturas que quiere volver a imprimir. Salen <strong>igual al original</strong> y cuentan como <strong>copia</strong>. A la derecha ve cómo van a salir.
            </p>

            <div class="rf-tabla">
                <div class="rf-barra">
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
                                aria-label="Buscar por número, cliente, pedido o vendedor"
                                class="fi-input"
                            />
                        </div>
                    </div>

                    <x-filament::button type="button" size="sm" color="gray" outlined x-on:click="marcarLasQueSeVen(true)">
                        Marcar todas
                    </x-filament::button>

                    <x-filament::button type="button" size="sm" color="gray" outlined x-on:click="marcarLasQueSeVen(false)">
                        Quitar
                    </x-filament::button>
                </div>

                <div class="rf-lista">
                    @forelse ($facturas as $factura)
                        @php($id = $factura['id'])
                        <label
                            wire:key="rf-{{ $id }}"
                            class="rf-fila @if (in_array($id, $marcados, true)) marcada @endif"
                            x-show="seVe({{ $id }})"
                            x-bind:class="{ 'marcada': marcada({{ $id }}) }"
                        >
                            <input
                                type="checkbox"
                                class="fi-checkbox-input"
                                aria-label="Reimprimir la factura {{ $factura['factura'] }}"
                                @checked(in_array($id, $marcados, true))
                                x-bind:checked="marcada({{ $id }})"
                                x-on:change="alternar({{ $id }})"
                            />
                            <span class="rf-datos">
                                <span class="rf-arriba">
                                    <span class="rf-numero">{{ $factura['factura'] }}</span>
                                    <span @class(['rf-chip', 'copias' => $factura['copias'] > 0])>
                                        {{ $factura['copias'] === 0 ? 'Sin copias' : ($factura['copias'] === 1 ? '1 copia' : $factura['copias'].' copias') }}
                                    </span>
                                </span>
                                <span class="rf-cliente rf-corta" title="{{ $factura['cliente'] }}">{{ $factura['cliente'] }}</span>
                                <span class="rf-pedido rf-corta">{{ $factura['pedido'] }} · {{ $factura['vendedor'] }}</span>
                            </span>
                            <span class="rf-total">{{ lempiras($factura['total']) }}</span>
                        </label>
                    @empty
                        <p class="rf-nada">No hay facturas impresas para reimprimir.</p>
                    @endforelse

                    @if ($facturas !== [])
                        <p class="rf-nada" x-cloak x-show="visibles.length === 0">Ninguna factura coincide con la búsqueda.</p>
                    @endif
                </div>

                <div class="rf-pie">
                    <span>Marcadas</span>
                    <strong x-text="elegidas.length === 0 ? 'Ninguna' : cuantas(elegidas.length) + ' · ' + lempiras(suma)">Ninguna</strong>
                    <span class="rf-demasiadas" x-cloak x-show="demasiadas" x-text="'Se pueden reimprimir hasta ' + maximo + ' de un solo: quite algunas.'"></span>
                </div>
            </div>

            <div class="rf-izquierda" style="gap: 0.5rem">
                <p class="rf-titulo">Impresora</p>
                <div class="rf-papeles" role="radiogroup" aria-label="Impresora">
                    @foreach ($papeles as $valor => $papel)
                        <button
                            type="button"
                            role="radio"
                            class="rf-papel"
                            x-bind:class="{ 'escogido': hoja === @js($valor) }"
                            x-bind:aria-checked="hoja === @js($valor)"
                            x-on:click="papel = @js($valor)"
                        >
                            {{ svg($papel['icono'], 'fi-icon fi-size-md') }}
                            <span>{{ $papel['impresora'] }}</span>
                        </button>
                    @endforeach
                </div>
                <p class="rf-ayuda" x-text="papeles[hoja]?.aviso ?? ''"></p>
                <p class="rf-ayuda">Si la impresora falla, en el aviso sale «No salió»: se imprime otra vez sin contarla como copia.</p>
            </div>
        </div>

        <div class="rf-derecha">
            <div class="rf-cabeza">
                <p class="rf-titulo">Vista previa</p>
                <span x-text="elegidas.length === 0 ? '' : cuantas(elegidas.length) + ' · ' + (papeles[hoja]?.corto ?? '')"></span>
            </div>

            <div wire:ignore>
                <div class="rf-vacia" x-show="src === ''">
                    {{ svg('heroicon-o-document-duplicate', 'fi-icon') }}
                    <span>Marque facturas a la izquierda para ver cómo van a salir, una por hoja.</span>
                </div>

                <div class="rf-hojas" x-cloak x-show="src !== ''" x-bind:class="hoja">
                    <span class="rf-cargando" x-show="cargando">Cargando…</span>
                    <iframe x-bind:src="src === '' ? 'about:blank' : src" x-on:load="cargando = false" title="Vista previa de las facturas"></iframe>
                </div>
            </div>
        </div>
    </div>
</x-dynamic-component>
