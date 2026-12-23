{{--
    Vista de impresión con opciones, dentro de un modal: arriba qué hoja
    (si hay varias: Sublista de productos, de facturas, Resumen del manifiesto, Bitácora) y de
    qué sacarla (todo, o las rutas y los vendedores que se marquen: varias
    rutas y varios vendedores a la vez, desde el 2026-12-19); abajo la hoja como papel. Al
    cambiar algo se vuelve a cargar la hoja; "Imprimir o guardar PDF" del modal
    imprime este marco (App\Filament\Support\VistaImpresion::MARCO).
    La usa ListPedidos::hojasManifiestoAction (los cuadros de las cuatro
    pestañas; la bitácora, solo administración y super admin).
    Datos: $hojas (list<array{clave, nombre, url, filtra: bool}>, la url ya con
    embebido=1), $hoja (la que abre), $filtro (con qué abre: "ruta:3,vendedor:7",
    lo de arriba de los cuadros, o ''), $opciones (['rutas' => [clave => nombre],
    'vendedores' => [...]]) y $marco.
--}}
@php
    /** @var list<array{clave: string, nombre: string, url: string, filtra: bool}> $hojas */
    $rutas = $opciones['rutas'] ?? [];
    $vendedores = $opciones['vendedores'] ?? [];
    // Zonas: el municipio del cliente (2026-12-23).
    $zonas = $opciones['zonas'] ?? [];
    $hayFiltro = $rutas !== [] || $vendedores !== [] || $zonas !== [];
    $filtro ??= '';
    // Solo las que son de las opciones (si no queda ninguna, todo).
    $elegidos = array_values(array_filter(explode(',', $filtro), fn (string $clave): bool => isset($rutas[$clave]) || isset($vendedores[$clave]) || isset($zonas[$clave])));
@endphp

<div
    class="hj"
    wire:ignore
    x-data="{
        hojas: @js($hojas),
        hoja: @js($hoja),
        elegidos: @js($elegidos),
        nombres: @js((object) ($rutas + $vendedores + $zonas)),
        abierto: false,
        cargando: true,
        filtro() {
            return this.elegidos.join(',');
        },
        resumen() {
            if (this.elegidos.length === 0) {
                return 'Todo (todas las rutas, vendedores y zonas)';
            }

            return this.elegidos.length === 1 ? (this.nombres[this.elegidos[0]] ?? '') : this.elegidos.length + ' escogidos: ' + this.elegidos.map((c) => this.nombres[c] ?? '').join(', ');
        },
        poner(lista) {
            this.elegidos = lista;
            this.cargando = true;
        },
        actual() {
            return this.hojas.find((h) => h.clave === this.hoja) ?? this.hojas[0];
        },
        url() {
            const h = this.actual();

            return h.url + (h.filtra && this.filtro() !== '' ? '&filtro=' + encodeURIComponent(this.filtro()) : '');
        },
        cambiar(clave) {
            if (clave !== this.hoja) {
                this.hoja = clave;
                this.cargando = true;
            }
        },
    }"
>
    <div class="hj-barra">
        @if (count($hojas) > 1)
            <div class="hj-hojas" role="group" aria-label="Qué hoja">
                @foreach ($hojas as $h)
                    <button
                        type="button"
                        class="hj-hoja"
                        x-on:click="cambiar(@js($h['clave']))"
                        x-bind:class="{ 'activa': hoja === @js($h['clave']) }"
                        x-bind:aria-pressed="hoja === @js($h['clave']) ? 'true' : 'false'"
                    >{{ $h['nombre'] }}</button>
                @endforeach
            </div>
        @endif

        @if ($hayFiltro)
            <div class="hj-filtro" x-bind:class="{ 'apagado': ! actual().filtra }" x-on:click.outside="abierto = false" x-on:keydown.escape="abierto = false">
                <span>Sacar de</span>
                <div class="hj-varios">
                    <button type="button" class="hj-varios-boton" x-on:click="abierto = ! abierto" x-bind:disabled="! actual().filtra" x-bind:aria-expanded="abierto ? 'true' : 'false'">
                        <span x-text="resumen()">Todo (todas las rutas, vendedores y zonas)</span>
                        {{ svg('heroicon-m-chevron-down', 'hj-varios-flecha') }}
                    </button>
                    <div class="hj-varios-lista" x-cloak x-show="abierto">
                        <button type="button" class="hj-varios-todo" x-on:click="poner([]); abierto = false" x-bind:class="{ 'activa': elegidos.length === 0 }">Todo (todas las rutas, vendedores y zonas)</button>
                        @if ($rutas !== [])
                            <p class="hj-varios-grupo">Rutas</p>
                            @foreach ($rutas as $clave => $nombre)
                                <label class="hj-varios-opcion">
                                    <input type="checkbox" value="{{ $clave }}" x-model="elegidos" x-on:change="cargando = true" />
                                    <span>{{ $nombre }}</span>
                                </label>
                            @endforeach
                        @endif
                        @if ($vendedores !== [])
                            <p class="hj-varios-grupo">Vendedores</p>
                            @foreach ($vendedores as $clave => $nombre)
                                <label class="hj-varios-opcion">
                                    <input type="checkbox" value="{{ $clave }}" x-model="elegidos" x-on:change="cargando = true" />
                                    <span>{{ $nombre }}</span>
                                </label>
                            @endforeach
                        @endif
                        @if ($zonas !== [])
                            <p class="hj-varios-grupo">Zonas</p>
                            @foreach ($zonas as $clave => $nombre)
                                <label class="hj-varios-opcion">
                                    <input type="checkbox" value="{{ $clave }}" x-model="elegidos" x-on:change="cargando = true" />
                                    <span>{{ $nombre }}</span>
                                </label>
                            @endforeach
                        @endif
                        <p class="hj-varios-nota">Marque una o varias. Con vendedor y zona, salen las de ese vendedor en esa zona.</p>
                    </div>
                </div>
            </div>
        @endif
    </div>

    <div class="vista-impresion">
        <div class="vi-cargando" x-show="cargando">
            {{ svg('heroicon-o-arrow-path', 'vi-giro') }}
            <span>Preparando la hoja…</span>
        </div>
        <iframe
            id="{{ $marco }}"
            x-bind:src="url()"
            title="Vista de impresión"
            x-on:load="cargando = false"
        ></iframe>
    </div>
</div>

<style>
    .hj { display: grid; gap: 0.75rem; }
    .hj-barra { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.6rem 1rem; }
    .hj-hojas { display: inline-flex; flex-wrap: wrap; gap: 0.25rem; padding: 0.25rem; border-radius: 0.65rem; border: 1px solid var(--gray-200); background: #fff; }
    .dark .hj-hojas { border-color: rgb(255 255 255 / 0.1); background: var(--gray-900); }
    .hj-hoja { padding: 0.4rem 0.85rem; border-radius: 0.45rem; font-size: 0.85rem; font-weight: 600; color: var(--gray-500); }
    .dark .hj-hoja { color: var(--gray-400); }
    .hj-hoja:hover { color: var(--gray-950); }
    .dark .hj-hoja:hover { color: #fff; }
    .hj-hoja.activa { color: var(--primary-700); background: color-mix(in oklab, var(--primary-500) 14%, transparent); }
    .dark .hj-hoja.activa { color: var(--primary-300); }
    .hj-filtro { display: inline-flex; align-items: center; gap: 0.5rem; font-size: 0.85rem; font-weight: 600; color: var(--gray-500); }
    .dark .hj-filtro { color: var(--gray-400); }
    .hj-varios { position: relative; }
    .hj-varios-boton { display: inline-flex; align-items: center; justify-content: space-between; gap: 0.5rem; width: min(30rem, 70vw); min-width: 16rem; padding: 0.45rem 0.7rem; border-radius: 0.5rem; border: 1px solid var(--gray-300); font-size: 0.875rem; font-weight: 500; color: var(--gray-950); background-color: #fff; text-align: left; }
    .hj-varios-boton > span { overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
    .dark .hj-varios-boton { border-color: rgb(255 255 255 / 0.15); color: #fff; background-color: var(--gray-900); }
    .hj-varios-flecha { width: 1rem; height: 1rem; flex: none; color: var(--gray-400); }
    .hj-varios-lista { position: absolute; right: 0; z-index: 30; width: max(100%, 20rem); max-height: 22rem; overflow-y: auto; margin-top: 0.3rem; padding: 0.35rem; border-radius: 0.6rem; border: 1px solid var(--gray-200); background: #fff; box-shadow: 0 10px 25px -5px rgb(0 0 0 / 0.15); }
    .dark .hj-varios-lista { border-color: rgb(255 255 255 / 0.1); background: var(--gray-900); }
    .hj-varios-todo { display: block; width: 100%; padding: 0.4rem 0.6rem; border-radius: 0.4rem; font-size: 0.85rem; font-weight: 600; text-align: left; color: var(--gray-700); }
    .dark .hj-varios-todo { color: var(--gray-200); }
    .hj-varios-todo.activa { color: var(--primary-700); background: color-mix(in oklab, var(--primary-500) 12%, transparent); }
    .dark .hj-varios-todo.activa { color: var(--primary-300); }
    .hj-varios-grupo { margin: 0.5rem 0.6rem 0.2rem; font-size: 0.68rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.04em; color: var(--gray-400); }
    .hj-varios-opcion { display: flex; align-items: center; gap: 0.55rem; padding: 0.35rem 0.6rem; border-radius: 0.4rem; font-size: 0.85rem; font-weight: 500; color: var(--gray-800); cursor: pointer; }
    .dark .hj-varios-opcion { color: var(--gray-100); }
    .hj-varios-opcion:hover { background: var(--gray-50); }
    .dark .hj-varios-opcion:hover { background: rgb(255 255 255 / 0.05); }
    .hj-varios-opcion input { width: 1rem; height: 1rem; accent-color: var(--primary-600); }
    .hj-varios-nota { margin: 0.4rem 0.6rem 0.2rem; font-size: 0.72rem; font-weight: 400; color: var(--gray-500); }
    .hj-filtro.apagado { opacity: 0.5; }
    @media (max-width: 640px) {
        .hj-filtro { width: 100%; }
        .hj-varios { flex: 1; min-width: 0; }
        .hj-varios-boton { width: 100%; min-width: 0; }
    }
    .hj .vista-impresion { position: relative; border-radius: 0.75rem; overflow: hidden; border: 1px solid var(--gray-200); background: #eef0f3; }
    .dark .hj .vista-impresion { border-color: rgb(255 255 255 / 0.1); }
    .hj .vista-impresion iframe { display: block; width: 100%; height: min(72vh, 900px); border: 0; background: #eef0f3; }
    .hj .vi-cargando { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 0.5rem; font-size: 0.9rem; color: #4b5563; background: #eef0f3; }
    .hj .vi-giro { width: 1.1rem; height: 1.1rem; animation: hj-girar 1s linear infinite; }
    @keyframes hj-girar { to { transform: rotate(360deg); } }
    @media (prefers-reduced-motion: reduce) { .hj .vi-giro { animation: none; } }
    @media (max-width: 640px) { .hj .vista-impresion iframe { height: 68vh; } }
</style>
