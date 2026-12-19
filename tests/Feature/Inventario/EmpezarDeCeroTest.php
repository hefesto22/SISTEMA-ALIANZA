<?php

declare(strict_types=1);

use App\Domain\Inventario\StockInfinitoEnBodega;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\Ruta;
use App\Models\User;

test('empezar de cero borra el catálogo, los clientes y las rutas, deja usuarios y bodegas y apaga el stock infinito; pregunta antes y en producción no corre', function (): void {
    $bodega = Bodega::factory()->create(['stock_infinito' => true]);
    $usuario = User::factory()->create(['bodega_id' => $bodega->id]);
    $producto = Producto::factory()->conCaja(12)->create(['stock_infinito' => true]);
    // Con descuento solo en los productos de ese proveedor (users.descuento_proveedor_id).
    $conDescuento = User::factory()->create(['bodega_id' => $bodega->id, 'descuento_proveedor_id' => $producto->proveedor_id]);
    Cliente::factory()->create(['bodega_id' => $bodega->id]);
    Ruta::factory()->create(['bodega_id' => $bodega->id])->vendedores()->attach($usuario->id);

    $this->artisan('datos:empezar-de-cero')
        ->expectsConfirmation('¿Borrar todo eso? No se puede deshacer.', 'no')
        ->expectsOutputToContain('No se borró nada.')
        ->assertSuccessful();

    expect(Producto::query()->count())->toBe(1);

    $this->artisan('datos:empezar-de-cero', ['--force' => true])->assertSuccessful();

    expect(Producto::query()->count())->toBe(0)
        ->and(Proveedor::query()->count())->toBe(0)
        ->and(Cliente::query()->count())->toBe(0)
        ->and(Ruta::query()->count())->toBe(0)
        ->and(User::query()->whereKey($usuario->id)->exists())->toBeTrue()
        // El usuario se queda; sin el proveedor, su descuento es en todo.
        ->and(User::query()->whereKey($conDescuento->id)->value('descuento_proveedor_id'))->toBeNull()
        // La numeración de los proveedores vuelve a 1.
        ->and(Proveedor::query()->create(['nombre' => 'PROVEEDOR NUEVO', 'activo' => true])->id)->toBe(1)
        ->and($bodega->fresh()?->stock_infinito)->toBeFalse();

    app()->instance('env', 'production');

    $this->artisan('datos:empezar-de-cero', ['--force' => true])
        ->expectsOutputToContain('Esto es producción')
        ->assertFailed();
});

test('sin stock infinito lo apaga en las bodegas y en los productos', function (): void {
    $bodega = Bodega::factory()->create(['codigo' => 'ZZZ', 'stock_infinito' => true]);
    $producto = Producto::factory()->create(['stock_infinito' => true]);

    $this->artisan('inventario:sin-stock-infinito')
        ->expectsOutputToContain('Stock infinito apagado en las bodegas ZZZ y en 1 producto.')
        ->assertSuccessful();

    expect($bodega->fresh()?->stock_infinito)->toBeFalse()
        ->and($producto->fresh()?->stock_infinito)->toBeFalse();

    // También el de un producto en una sola bodega (Productos y existencias).
    app(StockInfinitoEnBodega::class)->poner($bodega->id, [$producto->id], null, User::factory()->create());

    $this->artisan('inventario:sin-stock-infinito')
        ->expectsOutputToContain('Stock infinito apagado en 1 producto de una sola bodega.')
        ->assertSuccessful();

    expect(StockInfinitoEnBodega::de($bodega->id, [$producto->id]))->toBe([]);

    $this->artisan('inventario:sin-stock-infinito')
        ->expectsOutputToContain('ya estaba apagado')
        ->assertSuccessful();
});
