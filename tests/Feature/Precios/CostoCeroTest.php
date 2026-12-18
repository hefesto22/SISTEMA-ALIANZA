<?php

declare(strict_types=1);

use App\Domain\Precios\ActualizarPrecioProducto;
use App\Domain\Precios\CostoCero;
use App\Enums\MotivoCambioPrecio;
use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\CambioPrecio;
use App\Models\PrecioBodega;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\User;

/**
 * Para arrancar (pedido del cliente, 18/12/2026): todos con costo 0 y solo
 * el precio de venta, fijo, en base y en cada bodega (precios:costo-cero).
 */
test('todos quedan con costo 0 y su precio de venta fijo, en base y en cada bodega, y queda en el historial', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $bodega = Bodega::factory()->create(['codigo' => 'SB']);
    $jabon = Producto::factory()->precio(8.0, 10.0)->create();
    $un = presentacion($jabon);
    // Santa Bárbara tiene los suyos (con costo, no fijos).
    app(ActualizarPrecioProducto::class)->ejecutar($jabon, MotivoCambioPrecio::Manual, $admin, [$un->id => ['precio' => 12.0]], bodegaId: $bodega->id);

    expect(CostoCero::revisar()['productos'])->toBe(1);

    $this->artisan('precios:costo-cero', ['--force' => true])->assertSuccessful();

    $presentaciones = $jabon->presentaciones()->get();
    $deSb = PrecioBodega::query()->where('bodega_id', $bodega->id)->where('presentacion_id', $un->id)->sole();

    expect($presentaciones->every(fn (Presentacion $p): bool => $p->costo === 0.0 && $p->precio_fijo))->toBeTrue()
        ->and($un->fresh()?->precio)->toBe(10.0)
        ->and([$deSb->costo, $deSb->precio, $deSb->precio_fijo])->toBe([0.0, 12.0, true])
        ->and(PrecioBodega::query()->where('costo', '>', 0)->exists())->toBeFalse()
        ->and(CambioPrecio::query()->where('nota', 'like', CostoCero::NOTA.'%')->whereNull('bodega_id')->exists())->toBeTrue()
        ->and(CambioPrecio::query()->where('nota', 'like', CostoCero::NOTA.'%')->where('bodega_id', $bodega->id)->exists())->toBeTrue()
        // Otra vez: ya no hay nada que cambiar.
        ->and(CostoCero::revisar()['productos'])->toBe(0);

    $this->artisan('precios:costo-cero', ['--force' => true])->expectsOutputToContain('No hay nada que cambiar')->assertSuccessful();
});
