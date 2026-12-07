{{--
    La tabla de productos del formulario de devolución (campo "lineas" de
    App\Filament\Resources\Pedidos\Actions\DevolucionAction; diseño aprobado
    del 2026-12-07): Producto · Cuánto regresa · Motivo · ¿A stock? · Valor.
    - Producto: el nombre y, debajo, el código, en qué salió y cuánto queda.
    - Cuánto regresa: solo las casillas de la línea, cada una con su medida
      al lado, como en la factura: la del empaque (CJ24, FB6…; campo cj) y la
      de las sueltas o la de la línea si ya es por unidad (UN, SQ, BT…;
      campo un). Van vacías.
    - Motivo (de la lista, uno por producto), ¿A stock? (marcado regresa a la
      bodega; sin marcar es pérdida) y Valor: solo en la línea con algo
      anotado. Sin motivo, el selector se marca.
    Lo que se anota va al estado del formulario. Los estilos están en
    filament/devoluciones/formulario.blade.php.
--}}
@php
    $statePath = $getStatePath();
    $filas = is_array($getState()) ? $getState() : [];
    $lleno = fn (mixed $cantidad): bool => is_numeric($cantidad) && (int) $cantidad > 0;
    $motivos = \App\Models\MotivoDevolucion::opciones();
    $casillas = [
        'cj' => ['aplica' => 'con_cj', 'medida' => 'en_cj'],
        'un' => ['aplica' => 'con_un', 'medida' => 'en_un'],
    ];
@endphp

<div class="dev-productos">
    <div class="dev-productos-titulo">
        <span class="dev-titulo"><span class="dev-paso" aria-hidden="true">1</span>¿Qué regresó o no recibió?</span>
        <span class="dev-ayuda">Anote cuánto, escoja el motivo y marque lo que vuelve a stock. Lo que no se marca es pérdida.</span>
    </div>

    <div class="dev-tabla" role="table" aria-label="Productos de la factura">
        <div class="dev-fila dev-cabeza" role="row">
            <span role="columnheader">Producto</span>
            <span role="columnheader">Cuánto regresa</span>
            <span role="columnheader" class="dev-col-motivo">Motivo</span>
            <span role="columnheader">¿A stock?</span>
            <span role="columnheader" class="dev-derecha dev-col-valor">Valor</span>
        </div>

        @forelse ($filas as $i => $fila)
            @php
                $conAlgo = $lleno($fila['cj'] ?? null) || $lleno($fila['un'] ?? null);
                $sinMotivo = ! is_numeric($fila['motivo'] ?? null);
                $valor = \App\Filament\Resources\Pedidos\Actions\DevolucionAction::valor($fila);
                $salio = 'salió '.($fila['salio'] ?? '').(filled($fila['puede'] ?? null) ? ' · '.$fila['puede'] : '');
            @endphp

            <div @class(['dev-fila', 'dev-con-algo' => $conAlgo]) role="row" wire:key="dev-fila-{{ $fila['id'] ?? $i }}">
                <span class="dev-prod" role="cell">
                    <span class="dev-nombre" title="{{ $fila['producto'] ?? '' }}">{{ $fila['producto'] ?? '' }}</span>
                    <span class="dev-sub">{{ $fila['codigo'] ?? '' }} · {{ $salio }}</span>
                </span>

                <span class="dev-cant" role="cell">
                    @foreach ($casillas as $campo => $casilla)
                        @if ($fila[$casilla['aplica']] ?? false)
                            @if ($campo === 'un' && ($fila['con_cj'] ?? false))
                                <span class="dev-mas" aria-hidden="true">+</span>
                            @endif
                            <span class="dev-par">
                                <input
                                    type="number"
                                    min="0"
                                    step="1"
                                    inputmode="numeric"
                                    aria-label="{{ $fila[$casilla['medida']] ?? strtoupper($campo) }} de {{ $fila['producto'] ?? '' }}"
                                    wire:model.live.debounce.500ms="{{ $statePath }}.{{ $i }}.{{ $campo }}"
                                    @class(['dev-cantidad', 'dev-lleno' => $lleno($fila[$campo] ?? null)])
                                >
                                <span class="dev-sigla">{{ $fila[$casilla['medida']] ?? strtoupper($campo) }}</span>
                            </span>
                        @endif
                    @endforeach
                </span>

                <span class="dev-col-motivo" role="cell">
                    @if ($conAlgo)
                        <select
                            aria-label="Motivo de {{ $fila['producto'] ?? '' }}"
                            wire:model.live="{{ $statePath }}.{{ $i }}.motivo"
                            @class(['dev-select', 'dev-sin-motivo' => $sinMotivo])
                        >
                            <option value="">Escoja el motivo</option>
                            @foreach ($motivos as $id => $motivo)
                                <option value="{{ $id }}">{{ $motivo }}</option>
                            @endforeach
                        </select>
                    @endif
                </span>

                <span class="dev-col-stock" role="cell">
                    @if ($conAlgo)
                        <label class="dev-stock">
                            <input
                                type="checkbox"
                                class="dev-switch"
                                aria-label="{{ $fila['producto'] ?? '' }} regresa a stock"
                                wire:model.live="{{ $statePath }}.{{ $i }}.stock"
                            >
                            <span class="dev-stock-si">Regresa</span>
                            <span class="dev-stock-no">Pérdida</span>
                        </label>
                    @endif
                </span>

                <span class="dev-valor dev-col-valor" role="cell">{{ $conAlgo && $valor > 0 ? lempiras($valor) : '' }}</span>
            </div>
        @empty
            <div class="dev-vacio">Ya no queda nada de esta factura por devolver.</div>
        @endforelse
    </div>

    @error($statePath)
        <p class="dev-error">{{ $message }}</p>
    @enderror
</div>
