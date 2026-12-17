<?php

declare(strict_types=1);

use App\Domain\Inventario\StockInfinitoActivos;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\Producto;
use App\Models\ProductoBodega;
use App\Models\User;

/**
 * inventario:stock-infinito-activos (2026-12-17, para arrancar): en cada
 * bodega, los productos activos que se venden ahí quedan con stock infinito
 * en esa bodega. La bodega que lo tenía entera se lo pasa a cada producto.
 */
beforeEach(function (): void {
    $this->cop = Bodega::factory()->create(['codigo' => 'COP', 'nombre' => 'COPAN']);
    $this->sb = Bodega::factory()->create(['codigo' => 'SB', 'nombre' => 'SANTA BARBARA', 'stock_infinito' => true]);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);

    $this->jabon = Producto::factory()->create();
    $this->arroz = Producto::factory()->create();
    $this->viejo = Producto::factory()->create(['activo' => false]);

    // El arroz no se vende en Copán.
    PreciosDeBodega::marcar($this->cop->id, [$this->arroz->id], false);
});

/**
 * @return list<int>
 */
function conStockInfinitoEn(Bodega $bodega): array
{
    return array_values(array_map(intval(...), ProductoBodega::query()
        ->where('bodega_id', $bodega->id)
        ->where('stock_infinito', true)
        ->orderBy('producto_id')
        ->pluck('producto_id')
        ->all()));
}

test('cada bodega: sus productos activos que se venden ahí quedan con stock infinito; la que lo tenía entera se lo pasa a cada uno', function (): void {
    $productos = Producto::query()->activos()->count();

    $this->artisan('inventario:stock-infinito-activos')
        ->expectsOutputToContain('COPAN: '.($productos - 1).' productos activos que se venden ahí; se les pone a '.($productos - 1).'.')
        ->expectsOutputToContain('SANTA BARBARA: '.$productos.' productos activos que se venden ahí; se les pone a '.$productos.'. La bodega entera ya tenía stock infinito')
        ->expectsConfirmation('¿Poner el stock infinito a los productos activos de cada bodega?', 'yes')
        ->assertSuccessful();

    expect(conStockInfinitoEn($this->cop))->toContain($this->jabon->id)
        ->and(conStockInfinitoEn($this->cop))->not->toContain($this->arroz->id)
        ->and(conStockInfinitoEn($this->cop))->not->toContain($this->viejo->id)
        ->and(conStockInfinitoEn($this->sb))->toContain($this->arroz->id)
        ->and(conStockInfinitoEn($this->sb))->not->toContain($this->viejo->id)
        ->and($this->sb->fresh()?->stock_infinito)->toBeFalse()
        // El arroz sigue sin venderse en Copán.
        ->and(PreciosDeBodega::noSeVendenEn($this->cop->id))->toBe([$this->arroz->id])
        ->and(ProductoBodega::query()->where('bodega_id', $this->cop->id)->where('producto_id', $this->jabon->id)->value('stock_infinito_motivo'))
        ->toBe(mb_strtoupper(StockInfinitoActivos::MOTIVO));

    // Otra vez: ya no hay nada que cambiar.
    $this->artisan('inventario:stock-infinito-activos')
        ->expectsOutputToContain('No hay nada que cambiar.')
        ->assertSuccessful();
});

test('si dice que no, no cambia nada', function (): void {
    $this->artisan('inventario:stock-infinito-activos')
        ->expectsConfirmation('¿Poner el stock infinito a los productos activos de cada bodega?', 'no')
        ->expectsOutputToContain('No se cambió nada.')
        ->assertSuccessful();

    expect(conStockInfinitoEn($this->cop))->toBe([])
        ->and($this->sb->fresh()?->stock_infinito)->toBeTrue();
});
