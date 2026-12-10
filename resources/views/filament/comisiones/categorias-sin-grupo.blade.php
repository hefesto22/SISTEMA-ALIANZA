{{--
    Las categorías que no están en ningún grupo de comisión (lo que se vende
    de ellas no paga), por proveedor y con cuántos productos activos tienen.
    Botón "Sin grupo" de Grupos de comisión (ManageComisionGrupos).
    Datos: ComisionGrupoResource::categoriasSinGrupo().
--}}
@php
    /** @var \Illuminate\Database\Eloquent\Collection<int, \App\Models\Categoria> $categorias */
    $porProveedor = $categorias->groupBy(fn (\App\Models\Categoria $c): string => $c->proveedor->etiqueta());
@endphp

<style>
    .sg { --sg-tenue: var(--gray-500); --sg-suave: var(--gray-50); --sg-acento: var(--primary-600); display: grid; gap: 0.75rem; font-size: 0.85rem; }
    .dark .sg { --sg-tenue: var(--gray-400); --sg-suave: rgb(255 255 255 / 0.05); --sg-acento: var(--primary-400); }
    .sg-prov { margin-bottom: 0.25rem; font-size: 0.7rem; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--sg-acento); }
    .sg ul { display: grid; gap: 0.2rem; margin: 0; padding: 0; list-style: none; }
    .sg li { display: flex; align-items: baseline; justify-content: space-between; gap: 0.75rem; padding: 0.25rem 0.5rem; border-radius: 0.4rem; background: var(--sg-suave); }
    .sg li b { font-weight: 600; }
    .sg li span { font-size: 0.75rem; color: var(--sg-tenue); white-space: nowrap; }
</style>

<div class="sg">
    @foreach ($porProveedor as $proveedor => $suyas)
        <div>
            <div class="sg-prov">{{ $proveedor }}</div>
            <ul>
                @foreach ($suyas as $categoria)
                    @php($n = (int) $categoria->getAttribute('productos_count'))
                    <li>
                        <b>{{ $categoria->nombre }}</b>
                        <span>{{ $n === 1 ? '1 producto' : $n.' productos' }}</span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endforeach
</div>
