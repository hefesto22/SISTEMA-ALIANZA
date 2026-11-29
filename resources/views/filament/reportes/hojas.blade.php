{{--
    Vista de impresión con opciones, dentro de un modal: arriba qué hoja
    (si hay varias: Sublista de productos, de facturas, Resumen del manifiesto) y de
    qué sacarla (todo, una ruta o un vendedor); abajo la hoja como papel. Al
    cambiar algo se vuelve a cargar la hoja; "Imprimir o guardar PDF" del modal
    imprime este marco (App\Filament\Support\VistaImpresion::MARCO).
    La usan ListPedidos::hojasManifiestoAction (Impreso y Cargado) y
    HojaDeAlistoAction (Pendiente).
    Datos: $hojas (list<array{clave, nombre, url, filtra: bool}>, la url ya con
    embebido=1), $hoja (la que abre), $filtro (con qué abre: "ruta:3", el de
    arriba de los cuadros, o ''), $opciones (['rutas' => [clave => nombre],
    'vendedores' => [...], 'conductores' => [...]]) y $marco.
--}}
@php
    /** @var list<array{clave: string, nombre: string, url: string, filtra: bool}> $hojas */
    $rutas = $opciones['rutas'] ?? [];
    $vendedores = $opciones['vendedores'] ?? [];
    $conductores = $opciones['conductores'] ?? [];
    $hayFiltro = $rutas !== [] || $vendedores !== [] || $conductores !== [];
    $filtro ??= '';
    // Solo si es una de las opciones (si no, todo).
    $filtro = isset($rutas[$filtro]) || isset($vendedores[$filtro]) || isset($conductores[$filtro]) ? $filtro : '';
@endphp

<div
    class="hj"
    wire:ignore
    x-data="{
        hojas: @js($hojas),
        hoja: @js($hoja),
        filtro: @js($filtro),
        cargando: true,
        actual() {
            return this.hojas.find((h) => h.clave === this.hoja) ?? this.hojas[0];
        },
        url() {
            const h = this.actual();

            return h.url + (h.filtra && this.filtro !== '' ? '&filtro=' + encodeURIComponent(this.filtro) : '');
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
            <label class="hj-filtro" x-bind:class="{ 'apagado': ! actual().filtra }">
                <span>Sacar de</span>
                <select x-model="filtro" x-on:change="cargando = true" x-bind:disabled="! actual().filtra">
                    <option value="">Todo (todas las rutas)</option>
                    @if ($rutas !== [])
                        <optgroup label="Una ruta">
                            @foreach ($rutas as $clave => $nombre)
                                <option value="{{ $clave }}">{{ $nombre }}</option>
                            @endforeach
                        </optgroup>
                    @endif
                    @if ($vendedores !== [])
                        <optgroup label="Un vendedor">
                            @foreach ($vendedores as $clave => $nombre)
                                <option value="{{ $clave }}">{{ $nombre }}</option>
                            @endforeach
                        </optgroup>
                    @endif
                    @if ($conductores !== [])
                        <optgroup label="Un conductor">
                            @foreach ($conductores as $clave => $nombre)
                                <option value="{{ $clave }}">{{ $nombre }}</option>
                            @endforeach
                        </optgroup>
                    @endif
                </select>
            </label>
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
    .hj-filtro select { width: auto; min-width: 16rem; max-width: min(30rem, 100%); padding: 0.45rem 2rem 0.45rem 0.7rem; border-radius: 0.5rem; border: 1px solid var(--gray-300); font-size: 0.875rem; font-weight: 500; color: var(--gray-950); background-color: #fff; }
    .dark .hj-filtro select { border-color: rgb(255 255 255 / 0.15); color: #fff; background-color: var(--gray-900); }
    .hj-filtro.apagado { opacity: 0.5; }
    @media (max-width: 640px) {
        .hj-filtro { width: 100%; }
        .hj-filtro select { flex: 1; min-width: 0; }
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
