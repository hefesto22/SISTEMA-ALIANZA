{{--
    La tabla de productos del formulario de devolución (campo "lineas" de
    App\Filament\Resources\Pedidos\Actions\DevolucionAction; diseño aprobado
    del 2026-12-07): Producto · Salió · CJ · UN · ¿A stock? · Valor.
    Lo que se anota en CJ y UN va al estado del formulario; la casilla que no
    aplica sale con una raya. En ¿A stock?, marcado regresa a la bodega y sin
    marcar es pérdida (solo se puede tocar en la línea con algo anotado). La
    línea con algo anotado se marca y dice lo que vale. Los estilos están en
    filament/devoluciones/formulario.blade.php.
--}}
@php
    $statePath = $getStatePath();
    $filas = is_array($getState()) ? $getState() : [];
    $lleno = fn (mixed $cantidad): bool => is_numeric($cantidad) && (int) $cantidad > 0;
    $casillas = [
        'cj' => ['aplica' => 'con_cj', 'nombre' => 'Cajas'],
        'un' => ['aplica' => 'con_un', 'nombre' => 'Unidades'],
    ];
@endphp

<div class="dev-productos">
    <div class="dev-productos-titulo">
        <span class="dev-titulo"><span class="dev-paso" aria-hidden="true">2</span>¿Qué regresó o no recibió?</span>
        <span class="dev-ayuda">Anote lo que regresó y marque lo que vuelve a stock. Lo que no se marca es pérdida.</span>
    </div>

    <div class="dev-tabla" role="table" aria-label="Productos de la factura">
        <div class="dev-fila dev-cabeza" role="row">
            <span role="columnheader">Producto</span>
            <span role="columnheader" class="dev-col-salio">Salió</span>
            <span role="columnheader" class="dev-centro">CJ</span>
            <span role="columnheader" class="dev-centro">UN</span>
            <span role="columnheader">¿A stock?</span>
            <span role="columnheader" class="dev-derecha dev-col-valor">Valor</span>
        </div>

        @forelse ($filas as $i => $fila)
            @php
                $conAlgo = $lleno($fila['cj'] ?? null) || $lleno($fila['un'] ?? null);
                $valor = \App\Filament\Resources\Pedidos\Actions\DevolucionAction::valor($fila);
            @endphp

            <div @class(['dev-fila', 'dev-con-algo' => $conAlgo]) role="row" wire:key="dev-fila-{{ $fila['id'] ?? $i }}">
                <span class="dev-prod" role="cell">
                    <span class="dev-nombre" title="{{ $fila['producto'] ?? '' }}">{{ $fila['producto'] ?? '' }}</span>
                    <span class="dev-codigo">{{ $fila['codigo'] ?? '' }}<span class="dev-salio-movil"> · salió {{ $fila['salio'] ?? '' }}</span></span>
                </span>

                <span class="dev-salio dev-col-salio" role="cell">
                    <span>{{ $fila['salio'] ?? '' }}</span>
                    @if (filled($fila['puede'] ?? null))
                        <span class="dev-puede">{{ $fila['puede'] }}</span>
                    @endif
                </span>

                @foreach ($casillas as $campo => $casilla)
                    <span role="cell">
                        @if ($fila[$casilla['aplica']] ?? false)
                            <input
                                type="number"
                                min="0"
                                step="1"
                                inputmode="numeric"
                                placeholder="0"
                                aria-label="{{ $casilla['nombre'] }} de {{ $fila['producto'] ?? '' }}"
                                wire:model.live.debounce.500ms="{{ $statePath }}.{{ $i }}.{{ $campo }}"
                                @class(['dev-cantidad', 'dev-lleno' => $lleno($fila[$campo] ?? null)])
                            >
                        @else
                            <span class="dev-no-aplica" title="Esta línea no se anota en {{ strtoupper($campo) }}">—</span>
                        @endif
                    </span>
                @endforeach

                <span role="cell">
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
                    @else
                        <span class="dev-stock dev-stock-vacio" title="Anote primero cuánto regresó"><span class="dev-switch-apagado"></span>—</span>
                    @endif
                </span>

                <span class="dev-valor dev-col-valor" role="cell">{{ $valor > 0 ? lempiras($valor) : '—' }}</span>
            </div>
        @empty
            <div class="dev-vacio">Ya no queda nada de esta factura por devolver.</div>
        @endforelse
    </div>
</div>
