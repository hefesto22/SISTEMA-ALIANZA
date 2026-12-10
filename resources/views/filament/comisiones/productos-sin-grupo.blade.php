{{--
    Los productos que se venden en la bodega y no están en ningún grupo de
    comisión de ella (lo que se vende de ellos no paga), por proveedor, con su
    código y su categoría. Botón "Sin grupo" de Grupos de comisión (ManageComisionGrupos).
    Datos: ComisionGrupoResource::productosSinGrupo().
--}}
@php
    /** @var \Illuminate\Database\Eloquent\Collection<int, \App\Models\Producto> $productos */
    $porProveedor = $productos->groupBy(fn (\App\Models\Producto $p): string => $p->proveedor->etiqueta())->sortKeys();
@endphp

<style>
    .sg { --sg-tenue: var(--gray-500); --sg-suave: var(--gray-50); --sg-acento: var(--primary-600); display: grid; gap: 0.75rem; max-height: min(30rem, 60vh); overflow-y: auto; font-size: 0.85rem; }
    .dark .sg { --sg-tenue: var(--gray-400); --sg-suave: rgb(255 255 255 / 0.05); --sg-acento: var(--primary-400); }
    .sg-prov { margin-bottom: 0.25rem; font-size: 0.7rem; font-weight: 700; letter-spacing: 0.05em; text-transform: uppercase; color: var(--sg-acento); }
    .sg ul { display: grid; gap: 0.2rem; margin: 0; padding: 0; list-style: none; }
    .sg li { display: flex; align-items: baseline; justify-content: space-between; gap: 0.75rem; padding: 0.25rem 0.5rem; border-radius: 0.4rem; background: var(--sg-suave); }
    .sg li b { min-width: 0; font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .sg li span { flex: none; font-size: 0.75rem; color: var(--sg-tenue); white-space: nowrap; }
</style>

<div class="sg">
    @foreach ($porProveedor as $proveedor => $suyos)
        <div>
            <div class="sg-prov">{{ $proveedor }} · {{ \App\Filament\Resources\ComisionGrupos\ComisionGrupoResource::cuantosProductos($suyos->count()) }}</div>
            <ul>
                @foreach ($suyos->sortBy('descripcion') as $producto)
                    <li>
                        <b title="{{ $producto->descripcion }}">{{ $producto->descripcion }}</b>
                        <span>{{ $producto->codigo }} · {{ $producto->categoria->nombre }}</span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endforeach
</div>
