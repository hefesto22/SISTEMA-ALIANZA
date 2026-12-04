<?php

declare(strict_types=1);

namespace App\Filament\Resources\Productos\Pages;

use App\Domain\Precios\PreciosDeBodega;
use App\Filament\Resources\Productos\ProductoResource;
use App\Models\Producto;
use App\Models\Proveedor;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Lista de precios con una pestaña por proveedor (cada uno por separado),
 * con los costos y precios de la bodega del encargado o, para
 * administración, de la escogida en el filtro «Precios» (sin escoger, los
 * de base del catálogo).
 */
class ListProductos extends ListRecords
{
    protected static string $resource = ProductoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Nuevo producto'),
        ];
    }

    public function getSubheading(): string
    {
        $bodega = ProductoResource::bodegaDePrecios($this);

        if ($bodega !== null) {
            return 'Precio de venta de cada presentación (con ISV si paga ISV) en '.ProductoResource::nombreDePrecios($bodega).'.';
        }

        return 'Precio de venta de cada presentación (con ISV si paga ISV): los de base, que usan las bodegas que todavía no tienen los suyos. Para ver los de una bodega, escójala en el filtro «Precios».';
    }

    /**
     * Los productos de la página con los costos y precios de la bodega que
     * se ve (PreciosDeBodega; sin bodega, los de base).
     */
    public function getTableRecords(): Collection|Paginator|CursorPaginator
    {
        $registros = parent::getTableRecords();
        $productos = [];

        foreach ($registros instanceof Collection ? $registros->all() : $registros->items() as $registro) {
            if ($registro instanceof Producto) {
                $productos[] = $registro;
            }
        }

        PreciosDeBodega::aProductos($productos, ProductoResource::bodegaDePrecios($this));

        return $registros;
    }

    /**
     * @return array<string|int, Tab>
     */
    public function getTabs(): array
    {
        $tabs = ['todos' => Tab::make('Todos')];

        $proveedores = Proveedor::query()
            ->whereHas('productos')
            ->withCount('productos')
            ->orderBy('nombre')
            ->get();

        foreach ($proveedores as $proveedor) {
            $tabs['p'.$proveedor->id] = Tab::make($proveedor->etiqueta())
                ->badge((string) $proveedor->productos_count)
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('proveedor_id', $proveedor->id));
        }

        return $tabs;
    }
}
