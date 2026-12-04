{{--
    Inventario → Productos y existencias (App\Filament\Pages\Existencias):
    lo que hay de cada producto en la bodega, con "Entrada", "Baja" y
    "Contar" en cada renglón. Arriba, "Producto nuevo" y el kárdex.
--}}
<x-filament-panels::page>
    {{ $this->table }}
</x-filament-panels::page>
