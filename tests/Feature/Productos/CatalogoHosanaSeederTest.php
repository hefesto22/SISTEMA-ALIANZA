<?php

declare(strict_types=1);

use App\Models\CambioPrecio;
use App\Models\Categoria;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Proveedor;
use Database\Seeders\CatalogoHosanaSeeder;
use Illuminate\Support\Facades\File;

test('el catálogo de Hosana carga sus siete proveedores con cada producto, su caja y su precio, y correrlo otra vez no repite nada', function (): void {
    /** @var array<string, array{archivo: string, categorias: list<array{nombre: string, margen: float}>, productos: list<array{codigo: string, unidades_por_caja: int, costo_unidad: float, precio_unidad: float}>}> $catalogo */
    $catalogo = json_decode(File::get(database_path('seeders/data/hosana/catalogo.json')), true, flags: JSON_THROW_ON_ERROR);
    $productos = array_sum(array_map(fn (array $p): int => count($p['productos']), $catalogo));
    $categorias = array_sum(array_map(fn (array $p): int => count($p['categorias']), $catalogo));

    $this->seed(CatalogoHosanaSeeder::class);
    $this->seed(CatalogoHosanaSeeder::class);

    $saba = Producto::query()->where('codigo', 'E1030302')->with('presentaciones')->sole();
    $unidad = $saba->presentaciones->firstWhere('es_base', true);
    $caja = $saba->presentaciones->firstWhere('es_base', false);

    expect(Proveedor::query()->count())->toBe(7)
        ->and(Proveedor::query()->where('codigo', '500015')->value('nombre_corto'))->toBe('ROSA VALLE')
        ->and(Categoria::query()->count())->toBe($categorias)
        ->and(Producto::query()->count())->toBe($productos)
        ->and(Presentacion::query()->where('es_base', true)->count())->toBe($productos)
        ->and(CambioPrecio::query()->count())->toBe($productos)
        // La caja de 24 (el Excel decía 25) y la UN con el costo de la caja entre 24.
        ->and($caja?->contenido)->toBe(24)
        ->and(round((float) $unidad?->costo, 4))->toBe(13.4069)
        // Los códigos viejos de SABA no se cargan: van los nuevos (E103…).
        ->and(Producto::query()->whereIn('codigo', ['1700000999', '1700000963'])->exists())->toBeFalse()
        ->and((float) Producto::query()->where('codigo', '7401001693575')->value('margen'))->toBe(0.12);
});
