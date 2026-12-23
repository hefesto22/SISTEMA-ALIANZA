{{--
    Escoger las facturas de una salida: «Nueva salida» y «Cambiar facturas» de
    Pedidos → Impreso (App\Filament\Resources\Pedidos\Pages\Concerns\ConSalidas;
    App\Domain\Cargas\Salidas). Las facturas impresas que pueden salir, por
    manifiesto; dentro de cada uno, por ruta, por vendedor o una por una. Se
    marca todo un manifiesto, una ruta o un vendedor de un solo, o factura por
    factura, y se pueden mezclar manifiestos. A la derecha, lo que lleva la
    salida. Arriba se puede dejar ver solo lo de unas rutas y unos vendedores
    (varios a la vez) y ver el tabulado (o la sublista de facturas) de lo
    marcado antes de guardar (VistaPreviaSalidaController). Marcar no va al
    servidor: se manda al guardar.
    Datos: $filas (Salidas::filas: id, numero, cliente, ruta, vendedor,
    vendedorNombre, total, credito, manifiestoId, manifiesto, dia, marcada) y
    $clave (para volver a armarla si cambia la bodega). El estado es la lista
    de ids marcados.
--}}
@php
    /** @var list<array<string, mixed>> $filas */
    $filas ??= [];
    $clave ??= 'salida';
    $vistaPrevia = route('salidas.vista-previa');
@endphp

<style>
    .es { --es-tenue: var(--gray-500); --es-borde: var(--gray-200); --es-fondo: #fff; --es-suave: var(--gray-50); --es-marcada: color-mix(in oklab, var(--primary-500) 8%, transparent); display: grid; grid-template-columns: minmax(0, 1fr) 18rem; gap: 1rem; min-height: 26rem; }
    .dark .es { --es-tenue: var(--gray-400); --es-borde: rgb(255 255 255 / 0.1); --es-fondo: var(--gray-900); --es-suave: rgb(255 255 255 / 0.03); --es-marcada: color-mix(in oklab, var(--primary-400) 12%, transparent); }
    .es-izq { min-width: 0; display: flex; flex-direction: column; gap: 0.75rem; }
    .es-barra { display: flex; flex-wrap: wrap; align-items: center; gap: 0.5rem 0.75rem; }
    .es-etq { font-size: 0.7rem; font-weight: 700; letter-spacing: 0.06em; color: var(--es-tenue); text-transform: uppercase; }
    .es-modos { display: inline-flex; gap: 2px; padding: 3px; border-radius: 0.6rem; border: 1px solid var(--es-borde); background: var(--es-suave); }
    .es-modo { height: 2rem; padding: 0 0.8rem; border-radius: 0.45rem; font-size: 0.82rem; font-weight: 700; color: var(--es-tenue); }
    .es-modo.activo { background: var(--es-fondo); color: inherit; box-shadow: 0 1px 2px rgb(0 0 0 / 0.08); }
    .es-buscar { flex: 1; min-width: 7rem; height: 2.35rem; padding: 0 0.75rem; border-radius: 0.6rem; border: 1px solid var(--es-borde); background: var(--es-fondo); font-size: 0.875rem; }
    .es-boton { height: 2.15rem; padding: 0 0.75rem; border-radius: 0.55rem; border: 1px solid var(--es-borde); font-size: 0.82rem; font-weight: 600; }
    .es-lista { display: flex; flex-direction: column; gap: 0.65rem; max-height: 60vh; overflow: auto; padding-inline-end: 0.15rem; }
    .es-man { flex-shrink: 0; border: 1px solid var(--es-borde); border-radius: 0.75rem; overflow: hidden; background: var(--es-fondo); }
    .es-vistas { display: inline-flex; gap: 2px; padding: 3px; border-radius: 0.6rem; border: 1px solid var(--es-borde); background: var(--es-suave); }
    .es-filtro { position: relative; }
    .es-filtro-boton { height: 2.35rem; max-width: 14rem; padding: 0 0.75rem; display: inline-flex; align-items: center; gap: 0.4rem; border-radius: 0.6rem; border: 1px solid var(--es-borde); background: var(--es-fondo); font-size: 0.84rem; font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
    .es-filtro-boton.activo { border-color: var(--primary-500); color: var(--primary-600); }
    .dark .es-filtro-boton.activo { color: var(--primary-400); }
    .es-flecha { width: 1rem; height: 1rem; flex-shrink: 0; }
    .es-filtro-lista { position: absolute; z-index: 30; top: calc(100% + 0.3rem); left: 0; width: 20rem; max-height: 22rem; overflow: auto; padding: 0.5rem; border-radius: 0.65rem; border: 1px solid var(--es-borde); background: var(--es-fondo); box-shadow: 0 10px 30px rgb(0 0 0 / 0.25); }
    .es-filtro-grupo { margin: 0.4rem 0.35rem 0.2rem; font-size: 0.7rem; font-weight: 700; letter-spacing: 0.06em; color: var(--es-tenue); text-transform: uppercase; }
    .es-filtro-op { display: flex; align-items: center; gap: 0.5rem; padding: 0.35rem 0.4rem; border-radius: 0.4rem; font-size: 0.84rem; cursor: pointer; }
    .es-filtro-op:hover { background: var(--es-suave); }
    .es-filtro-todo { width: 100%; text-align: start; padding: 0.4rem; border-radius: 0.4rem; font-size: 0.84rem; font-weight: 600; }
    .es-filtro-nota { margin: 0.4rem 0.35rem 0.1rem; font-size: 0.75rem; color: var(--es-tenue); }
    .es-previa { position: relative; height: 60vh; border-radius: 0.75rem; overflow: hidden; border: 1px solid var(--es-borde); background: var(--gray-100); }
    .dark .es-previa { background: var(--gray-950); }
    .es-previa iframe { width: 100%; height: 100%; border: 0; background: #fff; }
    .es-previa-cargando { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; gap: 0.5rem; font-size: 0.875rem; color: var(--es-tenue); background: color-mix(in oklab, var(--es-fondo) 80%, transparent); }
    .es-man-cab { display: flex; align-items: center; gap: 0.75rem; padding: 0.6rem 0.9rem; background: var(--es-suave); }
    .es-man-cod { font-family: ui-monospace, Menlo, monospace; font-weight: 700; }
    .es-man-dia { font-size: 0.8rem; color: var(--es-tenue); }
    .es-man-res { margin-inline-start: auto; font-size: 0.8rem; color: var(--es-tenue); font-variant-numeric: tabular-nums; white-space: nowrap; }
    .es-abrir { width: 1.9rem; height: 1.9rem; display: inline-flex; align-items: center; justify-content: center; border-radius: 0.4rem; color: var(--es-tenue); }
    .es-abrir svg { width: 1.1rem; height: 1.1rem; transition: transform 0.15s; }
    .es-grupo { display: flex; align-items: center; gap: 0.65rem; padding: 0.45rem 0.9rem 0.45rem 1.6rem; border-top: 1px solid var(--es-borde); font-size: 0.82rem; }
    .es-grupo b { font-weight: 700; }
    .es-grupo span { color: var(--es-tenue); }
    .es-fila { display: grid; grid-template-columns: 1.4rem 5.5rem minmax(0, 1fr) 4.5rem minmax(0, 9rem) 6.5rem; align-items: center; gap: 0.6rem; padding: 0.45rem 0.9rem 0.45rem 2.2rem; border-top: 1px solid var(--es-borde); font-size: 0.84rem; cursor: pointer; }
    .es-fila.marcada { background: var(--es-marcada); }
    .es-num { font-family: ui-monospace, Menlo, monospace; color: var(--es-tenue); }
    .es-cli { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .es-cli small { margin-inline-start: 0.35rem; padding: 0 0.35rem; border-radius: 0.3rem; font-size: 0.68rem; font-weight: 700; color: var(--warning-700); background: color-mix(in oklab, var(--warning-500) 15%, transparent); }
    .es-ten { color: var(--es-tenue); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .es-tot { text-align: end; font-weight: 700; font-variant-numeric: tabular-nums; }
    .es-check { width: 1.05rem; height: 1.05rem; border-radius: 0.3rem; cursor: pointer; }
    .es-vacio { padding: 2rem 1rem; text-align: center; color: var(--es-tenue); border: 1px dashed var(--es-borde); border-radius: 0.75rem; }
    .es-der { display: flex; flex-direction: column; gap: 1rem; padding: 1rem; border-radius: 0.75rem; border: 1px solid var(--es-borde); background: var(--es-suave); align-self: start; position: sticky; top: 0; }
    .es-der h4 { margin: 0; font-size: 0.7rem; font-weight: 700; letter-spacing: 0.06em; color: var(--es-tenue); text-transform: uppercase; }
    .es-cuantas { font-size: 2rem; font-weight: 800; line-height: 1.1; font-variant-numeric: tabular-nums; }
    .es-cuantas small { font-size: 0.9rem; font-weight: 600; color: var(--es-tenue); }
    .es-total { font-size: 1.1rem; font-weight: 700; font-variant-numeric: tabular-nums; }
    .es-renglon { display: flex; justify-content: space-between; gap: 0.5rem; font-size: 0.82rem; }
    .es-renglon span:first-child { font-family: ui-monospace, Menlo, monospace; }
    .es-chips { display: flex; flex-wrap: wrap; gap: 0.35rem; }
    .es-chip { padding: 0.1rem 0.5rem; border-radius: 0.4rem; border: 1px solid var(--es-borde); font-size: 0.76rem; font-weight: 600; }
    .es-ver { width: 100%; display: flex; align-items: center; gap: 0.7rem; padding: 0.65rem 0.75rem; border-radius: 0.65rem; border: 1px solid var(--es-borde); background: var(--es-fondo); text-align: start; transition: border-color 0.15s, background 0.15s; }
    .es-ver:not(:disabled):hover { border-color: color-mix(in oklab, var(--primary-500) 60%, var(--es-borde)); }
    .es-ver.activa { border-color: var(--primary-500); background: color-mix(in oklab, var(--primary-500) 10%, var(--es-fondo)); }
    .es-ver:disabled { opacity: 0.45; cursor: not-allowed; }
    .es-ver-icono { width: 2rem; height: 2rem; flex-shrink: 0; display: inline-flex; align-items: center; justify-content: center; border-radius: 0.5rem; color: var(--primary-600); background: color-mix(in oklab, var(--primary-500) 12%, transparent); }
    .dark .es-ver-icono { color: var(--primary-400); }
    .es-ver-icono svg { width: 1.1rem; height: 1.1rem; }
    .es-ver-texto { min-width: 0; display: grid; gap: 0.05rem; line-height: 1.25; }
    .es-ver-texto b { font-size: 0.84rem; font-weight: 700; }
    .es-ver-texto small { font-size: 0.74rem; color: var(--es-tenue); }
    .es-volver { display: inline-flex; align-items: center; gap: 0.35rem; font-size: 0.82rem; font-weight: 600; color: var(--primary-600); }
    .dark .es-volver { color: var(--primary-400); }
    .es-previa-cab { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.5rem; margin-bottom: 0.6rem; }
    .es-previa-cab b { font-size: 0.95rem; }
    .es-nota { font-size: 0.78rem; color: var(--es-tenue); line-height: 1.45; }
    @media (max-width: 900px) { .es { grid-template-columns: 1fr; } .es-fila { grid-template-columns: 1.4rem 4.5rem minmax(0, 1fr) 6rem; } .es-fila .es-ocultable { display: none; } }
</style>

<div
    class="es"
    wire:key="escoger-salida-{{ $clave }}"
    x-data="{
        estado: $wire.$entangle(@js($getStatePath())),
        filas: @js($filas),
        modo: 'ruta',
        vista: 'facturas',
        buscar: '',
        cerrados: {},
        rutas: [],
        vendedores: [],
        zonas: [],
        abierto: false,
        cargando: false,
        previa: @js($vistaPrevia),
        init() {
            if (! Array.isArray(this.estado)) {
                this.estado = [];
            }

            this.estado = this.estado.map((id) => Number(id));
            // Al cambiar rutas o vendedores, las zonas que ya no son de ellos se quitan.
            this.$watch('rutas', () => this.podarZonas());
            this.$watch('vendedores', () => this.podarZonas());
        },
        norm(texto) {
            return (texto ?? '').toString().toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
        },
        visibles() {
            const q = this.norm(this.buscar).trim();

            return this.filas.filter((f) => (this.rutas.length === 0 || this.rutas.includes(f.ruta))
                && (this.vendedores.length === 0 || this.vendedores.includes(f.vendedor))
                && (this.zonas.length === 0 || this.zonas.includes(f.zona))
                && (q === '' || this.norm(f.numero + ' ' + f.cliente + ' ' + f.ruta + ' ' + f.vendedor + ' ' + f.vendedorNombre + ' ' + f.zona + ' ' + f.manifiesto).includes(q)));
        },
        // Las zonas (municipio del cliente) de lo que dejan las rutas y los vendedores escogidos.
        opcionesZonas() {
            return [...new Set(this.filas
                .filter((f) => (this.rutas.length === 0 || this.rutas.includes(f.ruta)) && (this.vendedores.length === 0 || this.vendedores.includes(f.vendedor)))
                .map((f) => f.zona))].sort((a, b) => a.localeCompare(b, 'es'));
        },
        podarZonas() {
            const hay = this.opcionesZonas();

            this.zonas = this.zonas.filter((z) => hay.includes(z));
        },
        opcionesRutas() {
            return [...new Set(this.filas.map((f) => f.ruta))].sort((a, b) => a.localeCompare(b, 'es', { numeric: true }));
        },
        opcionesVendedores() {
            const nombres = {};

            for (const f of this.filas) {
                nombres[f.vendedor] = f.vendedor + ' · ' + f.vendedorNombre;
            }

            return Object.keys(nombres).sort().map((clave) => ({ clave: clave, nombre: nombres[clave] }));
        },
        filtrando() {
            return this.rutas.length + this.vendedores.length + this.zonas.length > 0;
        },
        resumenFiltro() {
            if (! this.filtrando()) {
                return 'Rutas, vendedores y zonas';
            }

            const partes = [...this.rutas.map((r) => 'Ruta ' + r), ...this.vendedores, ...this.zonas];

            return partes.length <= 2 ? partes.join(', ') : partes.length + ' escogidos';
        },
        urlPrevia() {
            return this.previa + '?embebido=1&hoja=' + (this.vista === 'sublista' ? 'facturas' : 'productos') + '&facturas=' + this.estado.join(',');
        },
        verVista(cual) {
            if (cual !== this.vista) {
                this.vista = cual;
                this.cargando = cual !== 'facturas' && this.estado.length > 0;
            }
        },
        manifiestos() {
            const lista = [];
            const por = {};

            for (const f of this.visibles()) {
                if (! por[f.manifiestoId]) {
                    por[f.manifiestoId] = { id: f.manifiestoId, codigo: f.manifiesto, dia: f.dia, filas: [] };
                    lista.push(por[f.manifiestoId]);
                }

                por[f.manifiestoId].filas.push(f);
            }

            return lista;
        },
        grupos(m) {
            if (this.modo === 'uno') {
                return [{ clave: m.id + '-todas', titulo: '', filas: m.filas }];
            }

            const lista = [];
            const por = {};

            for (const f of m.filas) {
                const clave = this.modo === 'ruta' ? f.ruta : f.vendedor;

                if (! por[clave]) {
                    por[clave] = { clave: m.id + '-' + clave, titulo: this.modo === 'ruta' ? 'Ruta ' + f.ruta : f.vendedor + ' · ' + f.vendedorNombre, filas: [] };
                    lista.push(por[clave]);
                }

                por[clave].filas.push(f);
            }

            return lista.sort((a, b) => a.titulo.localeCompare(b.titulo, 'es', { numeric: true }));
        },
        va(f) {
            return this.estado.includes(f.id);
        },
        cuantasDe(filas) {
            return filas.filter((f) => this.va(f)).length;
        },
        estadoDe(filas) {
            const n = this.cuantasDe(filas);

            return n === 0 ? 'nada' : (n === filas.length ? 'todo' : 'parte');
        },
        poner(filas, si) {
            const ids = filas.map((f) => f.id);

            this.estado = si ? [...new Set([...this.estado, ...ids])] : this.estado.filter((id) => ! ids.includes(id));
        },
        alternar(filas) {
            this.poner(filas, this.estadoDe(filas) !== 'todo');
        },
        marcadas() {
            return this.filas.filter((f) => this.va(f));
        },
        suma(filas) {
            return filas.reduce((t, f) => t + Number(f.total), 0);
        },
        dinero(n) {
            return 'L. ' + Number(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        },
        facturas(n) {
            return n === 1 ? '1 factura' : n + ' facturas';
        },
        deManifiestos() {
            const lista = [];
            const por = {};

            for (const f of this.marcadas()) {
                if (! por[f.manifiesto]) {
                    por[f.manifiesto] = { codigo: f.manifiesto, n: 0 };
                    lista.push(por[f.manifiesto]);
                }

                por[f.manifiesto].n++;
            }

            return lista;
        },
        chips() {
            const rutas = [...new Set(this.marcadas().map((f) => 'Ruta ' + f.ruta))].sort((a, b) => a.localeCompare(b, 'es', { numeric: true }));
            const vendedores = [...new Set(this.marcadas().map((f) => f.vendedor))].sort();

            return [...rutas, ...vendedores];
        },
        aCredito() {
            return this.marcadas().filter((f) => f.credito).length;
        },
    }"
>
    <div class="es-izq">
        <div class="es-barra">
            <div class="es-modos" role="group" aria-label="Escoger por">
                <button type="button" class="es-modo" x-on:click="modo = 'ruta'" x-bind:class="{ 'activo': modo === 'ruta' }" x-bind:aria-pressed="modo === 'ruta' ? 'true' : 'false'">Ruta</button>
                <button type="button" class="es-modo" x-on:click="modo = 'vendedor'" x-bind:class="{ 'activo': modo === 'vendedor' }" x-bind:aria-pressed="modo === 'vendedor' ? 'true' : 'false'">Vendedor</button>
                <button type="button" class="es-modo" x-on:click="modo = 'uno'" x-bind:class="{ 'activo': modo === 'uno' }" x-bind:aria-pressed="modo === 'uno' ? 'true' : 'false'">Una por una</button>
            </div>
            <div class="es-filtro" x-on:click.outside="abierto = false" x-on:keydown.escape="abierto = false">
                <button type="button" class="es-filtro-boton" x-bind:class="{ 'activo': filtrando() }" x-on:click="abierto = ! abierto" x-bind:aria-expanded="abierto ? 'true' : 'false'">
                    <span x-text="resumenFiltro()"></span>
                    {{ svg('heroicon-m-chevron-down', 'es-flecha') }}
                </button>
                <div class="es-filtro-lista" x-cloak x-show="abierto">
                    <button type="button" class="es-filtro-todo" x-on:click="rutas = []; vendedores = []; zonas = []; abierto = false">Todas las rutas, vendedores y zonas</button>
                    <p class="es-filtro-grupo">Rutas</p>
                    <template x-for="r in opcionesRutas()" x-bind:key="'r-' + r">
                        <label class="es-filtro-op"><input type="checkbox" class="es-check" x-bind:value="r" x-model="rutas"><span x-text="'Ruta ' + r"></span></label>
                    </template>
                    <p class="es-filtro-grupo">Vendedores</p>
                    <template x-for="v in opcionesVendedores()" x-bind:key="'v-' + v.clave">
                        <label class="es-filtro-op"><input type="checkbox" class="es-check" x-bind:value="v.clave" x-model="vendedores"><span x-text="v.nombre"></span></label>
                    </template>
                    <p class="es-filtro-grupo" x-show="opcionesZonas().length > 0">Zonas</p>
                    <template x-for="z in opcionesZonas()" x-bind:key="'z-' + z">
                        <label class="es-filtro-op"><input type="checkbox" class="es-check" x-bind:value="z" x-model="zonas"><span x-text="z"></span></label>
                    </template>
                    <p class="es-filtro-nota">Marque una o varias. Con vendedor y zona, se ven las de ese vendedor en esa zona (las zonas son las de lo escogido). «Marcar todo» marca lo que se ve.</p>
                </div>
            </div>
            <input type="search" class="es-buscar" x-model.debounce.200ms="buscar" placeholder="Buscar cliente, número, ruta, vendedor o zona" aria-label="Buscar factura">
            <button type="button" class="es-boton" x-on:click="poner(visibles(), true)">Marcar todo</button>
            <button type="button" class="es-boton" x-on:click="poner(visibles(), false)">Quitar todo</button>
        </div>

        <template x-if="vista !== 'facturas'">
            <div>
                <div class="es-previa-cab">
                    <b x-text="(vista === 'tabulado' ? 'Tabulado de productos' : 'Sublista de facturas') + ' · ' + facturas(estado.length) + ' marcadas'"></b>
                    <button type="button" class="es-volver" x-on:click="verVista('facturas')">{{ svg('heroicon-m-arrow-uturn-left', 'es-flecha') }} Volver a escoger facturas</button>
                </div>
                <div class="es-vacio" x-show="estado.length === 0">Marque las facturas que van para ver aquí lo que saldría.</div>
                <div class="es-previa" x-show="estado.length > 0">
                    <div class="es-previa-cargando" x-show="cargando">Preparando la hoja…</div>
                    <iframe title="Vista previa de la salida" x-bind:src="urlPrevia()" x-on:load="cargando = false"></iframe>
                </div>
            </div>
        </template>

        <div x-show="vista === 'facturas'">
        @if ($filas === [])
            <div class="es-vacio">No hay facturas impresas por salir en esta bodega: las que faltan de liquidar ya van en una salida.</div>
        @else
            <div class="es-vacio" x-show="manifiestos().length === 0" x-cloak>Ninguna factura coincide con la búsqueda o las rutas, vendedores y zonas escogidos.</div>

            <div class="es-lista">
                <template x-for="m in manifiestos()" x-bind:key="m.id">
                    <div class="es-man">
                        <div class="es-man-cab">
                            <input type="checkbox" class="es-check" x-bind:checked="estadoDe(m.filas) === 'todo'" x-effect="$el.indeterminate = estadoDe(m.filas) === 'parte'" x-on:change="alternar(m.filas)" x-bind:aria-label="'Todo el ' + m.codigo">
                            <span class="es-man-cod" x-text="m.codigo"></span>
                            <span class="es-man-dia" x-text="m.dia"></span>
                            <span class="es-man-res" x-text="cuantasDe(m.filas) + ' de ' + facturas(m.filas.length) + ' · ' + dinero(suma(m.filas))"></span>
                            <button type="button" class="es-abrir" x-on:click="cerrados[m.id] = ! cerrados[m.id]" x-bind:aria-expanded="cerrados[m.id] ? 'false' : 'true'" x-bind:aria-label="'Abrir o cerrar ' + m.codigo">
                                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" x-bind:style="cerrados[m.id] ? 'transform: rotate(-90deg)' : ''"><path d="m6 9 6 6 6-6"/></svg>
                            </button>
                        </div>

                        <div x-show="! cerrados[m.id]">
                            <template x-for="g in grupos(m)" x-bind:key="g.clave">
                                <div>
                                    <div class="es-grupo" x-show="g.titulo !== ''">
                                        <input type="checkbox" class="es-check" x-bind:checked="estadoDe(g.filas) === 'todo'" x-effect="$el.indeterminate = estadoDe(g.filas) === 'parte'" x-on:change="alternar(g.filas)" x-bind:aria-label="'Todo ' + g.titulo">
                                        <b x-text="g.titulo"></b>
                                        <span x-text="cuantasDe(g.filas) + ' de ' + facturas(g.filas.length) + ' · ' + dinero(suma(g.filas))"></span>
                                    </div>

                                    <template x-for="f in g.filas" x-bind:key="f.id">
                                        <label class="es-fila" x-bind:class="{ 'marcada': va(f) }">
                                            <input type="checkbox" class="es-check" x-bind:checked="va(f)" x-on:change="alternar([f])" x-bind:aria-label="'Factura ' + f.numero">
                                            <span class="es-num" x-text="f.numero"></span>
                                            <span class="es-cli"><span x-text="f.cliente"></span><small x-show="f.credito">Crédito</small></span>
                                            <span class="es-ten es-ocultable" x-text="f.ruta"></span>
                                            <span class="es-ten es-ocultable" x-text="f.vendedor + ' · ' + f.vendedorNombre"></span>
                                            <span class="es-tot" x-text="dinero(f.total)"></span>
                                        </label>
                                    </template>
                                </div>
                            </template>
                        </div>
                    </div>
                </template>
            </div>
        @endif
        </div>
    </div>

    <aside class="es-der" aria-label="Lo que lleva la salida">
        <div>
            <h4>Esta salida</h4>
            <div class="es-cuantas"><span x-text="marcadas().length"></span> <small x-text="marcadas().length === 1 ? 'factura' : 'facturas'"></small></div>
            <div class="es-total" x-text="dinero(suma(marcadas()))"></div>
            <div class="es-nota" x-show="aCredito() > 0" x-text="aCredito() === 1 ? '1 a crédito (no se cobra)' : aCredito() + ' a crédito (no se cobran)'"></div>
        </div>

        <div style="display: grid; gap: 0.4rem">
            <h4>De qué manifiestos</h4>
            <template x-for="d in deManifiestos()" x-bind:key="d.codigo">
                <div class="es-renglon"><span x-text="d.codigo"></span><span x-text="facturas(d.n)"></span></div>
            </template>
            <span class="es-nota" x-show="marcadas().length === 0">Todavía no marca ninguna factura.</span>
        </div>

        <div style="display: grid; gap: 0.4rem" x-show="chips().length > 0">
            <h4>Rutas y vendedores</h4>
            <div class="es-chips">
                <template x-for="c in chips()" x-bind:key="c">
                    <span class="es-chip" x-text="c"></span>
                </template>
            </div>
        </div>

        <div style="display: grid; gap: 0.5rem">
            <h4>Previsualizar</h4>
            <button type="button" class="es-ver" x-bind:class="{ 'activa': vista === 'tabulado' }" x-on:click="verVista('tabulado')" x-bind:disabled="estado.length === 0">
                <span class="es-ver-icono">{{ svg('heroicon-o-cube') }}</span>
                <span class="es-ver-texto"><b>Tabulado de productos</b><small>Lo que llevaría el camión</small></span>
            </button>
            <button type="button" class="es-ver" x-bind:class="{ 'activa': vista === 'sublista' }" x-on:click="verVista('sublista')" x-bind:disabled="estado.length === 0">
                <span class="es-ver-icono">{{ svg('heroicon-o-document-text') }}</span>
                <span class="es-ver-texto"><b>Sublista de facturas</b><small>Por ruta, para el cobro</small></span>
            </button>
            <button type="button" class="es-volver" x-show="vista !== 'facturas'" x-on:click="verVista('facturas')">{{ svg('heroicon-m-arrow-uturn-left', 'es-flecha') }} Volver a escoger facturas</button>
            <span class="es-nota" x-show="estado.length === 0">Marque facturas para previsualizar.</span>
        </div>

        <p class="es-nota" style="margin: 0">Ya creada, el tabulado, la sublista de facturas y la hoja de cobro salen en «Hojas» de la salida. Cuando regrese el camión, se liquida con un solo cuadre.</p>
    </aside>
</div>
