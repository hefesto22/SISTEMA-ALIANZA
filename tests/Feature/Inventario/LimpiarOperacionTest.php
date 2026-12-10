<?php

declare(strict_types=1);

use App\Domain\Inventario\AjustarExistencia;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Existencia;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Ruta;
use App\Models\User;

test('limpiar la operación deja el catálogo, los clientes, las rutas y el stock infinito, con existencia 0; las promociones solo con --promociones; pregunta antes y en producción no corre', function (): void {
    $bodega = Bodega::factory()->create(['stock_infinito' => true]);
    $usuario = User::factory()->create(['bodega_id' => $bodega->id]);
    $producto = Producto::factory()->create();
    Cliente::factory()->create(['bodega_id' => $bodega->id]);
    Ruta::factory()->create(['bodega_id' => $bodega->id]);
    Promocion::factory()->create();
    app(AjustarExistencia::class)->ejecutar($bodega->id, $producto->presentaciones()->where('es_base', true)->sole(), 300, $usuario);

    $this->artisan('datos:limpiar-operacion')
        ->expectsConfirmation('¿Borrar la operación? No se puede deshacer.', 'no')
        ->expectsOutputToContain('No se borró nada.')
        ->assertSuccessful();

    expect(MovimientoInventario::query()->count())->toBe(1);

    $this->artisan('datos:limpiar-operacion', ['--force' => true])->assertSuccessful();

    expect(MovimientoInventario::query()->count())->toBe(0)
        ->and(Existencia::query()->count())->toBe(0)
        ->and(Producto::query()->whereKey($producto->id)->exists())->toBeTrue()
        ->and(Cliente::query()->count())->toBe(1)
        ->and(Ruta::query()->count())->toBe(1)
        ->and(Promocion::query()->count())->toBe(1)
        ->and(User::query()->whereKey($usuario->id)->exists())->toBeTrue()
        ->and($bodega->fresh()?->stock_infinito)->toBeTrue();

    $this->artisan('datos:limpiar-operacion', ['--force' => true, '--promociones' => true])->assertSuccessful();

    expect(Promocion::query()->count())->toBe(0)
        ->and(Producto::query()->whereKey($producto->id)->exists())->toBeTrue();

    app()->instance('env', 'production');

    $this->artisan('datos:limpiar-operacion', ['--force' => true])
        ->expectsOutputToContain('Esto es producción')
        ->assertFailed();
});
