<?php

declare(strict_types=1);

use App\Models\Categoria;
use App\Models\Producto;
use App\Models\Proveedor;
use Database\Seeders\CatalogoAlianzaSeeder;

test('el catálogo de Alianza carga EDT Honduras con el precio de más abajo de la hoja y el costo al 85 %', function (): void {
    $this->seed(CatalogoAlianzaSeeder::class);
    $this->seed(CatalogoAlianzaSeeder::class);

    $gallo = Producto::query()->where('codigo', '28000052')->with('presentaciones')->sole();
    $unidad = $gallo->presentaciones->firstWhere('es_base', true);
    $caja = $gallo->presentaciones->firstWhere('es_base', false);

    expect(Proveedor::query()->pluck('nombre')->all())->toBe(['EDT HONDURAS'])
        ->and(Producto::query()->count())->toBe(161)
        ->and(Categoria::query()->count())->toBe(9)
        ->and((float) Categoria::query()->max('margen'))->toBe(0.15)
        // CR GALLO viene dos veces: va el precio de abajo (21.28, antes 17.60).
        ->and((float) $unidad?->precio)->toBe(21.28)
        ->and((float) $unidad?->costo)->toBe(18.088)
        ->and($caja?->contenido)->toBe(24)
        ->and($gallo->gravado)->toBeFalse();
});
