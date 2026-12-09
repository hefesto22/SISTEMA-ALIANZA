<?php

declare(strict_types=1);

use App\Domain\Inventario\AjustarExistencia;
use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Municipio;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Ruta;
use App\Models\User;

/*
 * demo:preventas: preventas pendientes de hoy en una bodega, para enseñar o
 * grabar cómo se trabaja (2026-12-08).
 */
test('demo:preventas crea las preventas de hoy de los vendedores de la bodega, a clientes de sus rutas y con lo que hay', function (): void {
    $bodega = Bodega::factory()->create(['codigo' => 'COP']);
    Bodega::factory()->create(['codigo' => 'OCO']);

    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);

    $vendedores = [];

    foreach (['HO40', 'HO41'] as $codigo) {
        $municipio = Municipio::factory()->create();
        $vendedor = User::factory()->create(['bodega_id' => $bodega->id, 'codigo' => $codigo]);
        $vendedor->assignRole(Rol::Vendedor->value);
        Ruta::factory()->cubre($municipio)->create(['bodega_id' => $bodega->id])->vendedores()->attach($vendedor->id);
        Cliente::factory()->count(3)->create(['bodega_id' => $bodega->id, 'municipio_id' => $municipio->id]);
        $vendedores[] = $vendedor;
    }

    // 6 productos con 10 CJ12 y 20 UN cada uno.
    for ($i = 0; $i < 6; $i++) {
        $producto = Producto::factory()->precio(8.0, 10.0)->create(['margen' => 0.20]);
        app(AjustarExistencia::class)->ejecutar($bodega->id, presentacion($producto, 12), 10, $admin, 'conteo');
        app(AjustarExistencia::class)->ejecutar($bodega->id, presentacion($producto), 20, $admin, 'conteo');
    }

    $this->artisan('demo:preventas', ['--cantidad' => 3])
        ->expectsOutputToContain('3 preventas de hoy en')
        ->assertSuccessful();

    $pedidos = Pedido::query()->with(['items', 'vendedor'])->orderBy('id')->get();

    expect($pedidos)->toHaveCount(3)
        ->and($pedidos->pluck('bodega_id')->unique()->all())->toBe([$bodega->id])
        ->and($pedidos->pluck('estado')->unique()->all())->toBe([EstadoPedido::Pendiente])
        ->and($pedidos->every(fn (Pedido $pedido): bool => $pedido->fecha->isToday() && $pedido->total > 0 && $pedido->items->count() >= 3))->toBeTrue()
        // Uno por vendedor y vuelve a empezar.
        ->and($pedidos->pluck('vendedor_id')->all())->toBe([$vendedores[0]->id, $vendedores[1]->id, $vendedores[0]->id])
        // Cada uno a un cliente de las rutas de su vendedor, sin repetir.
        ->and($pedidos->every(fn (Pedido $pedido): bool => ! $pedido->fuera_de_ruta && Cliente::query()->visiblePara($pedido->vendedor)->whereKey($pedido->cliente_id)->exists()))->toBeTrue()
        ->and($pedidos->pluck('cliente_id')->unique()->count())->toBe(3);

    // Con lo que hay: sumando las tres, ninguna presentación pasa de lo que había (10 CJ12, 20 UN).
    $porPresentacion = [];

    foreach ($pedidos as $pedido) {
        foreach ($pedido->items as $item) {
            $porPresentacion[$item->presentacion_id] = ($porPresentacion[$item->presentacion_id] ?? 0) + $item->cantidad;
        }
    }

    expect($porPresentacion)->each->toBeLessThanOrEqual(20);

    // --dias: las de ayer van a otro manifiesto, el de ayer, con la hora de esa mañana.
    $ayer = today()->subDay();

    $this->artisan('demo:preventas', ['--cantidad' => 2, '--dias' => 1])
        ->expectsOutputToContain('2 preventas del '.$ayer->format('d/m/Y').' en')
        ->assertSuccessful();

    $deAyer = Pedido::query()->whereDate('fecha', $ayer)->orderBy('id')->get();

    expect($deAyer)->toHaveCount(2)
        ->and($deAyer->pluck('manifiesto_id')->unique()->all())->toHaveCount(1)
        ->and($deAyer->first()?->manifiesto_id)->not->toBe($pedidos->first()?->manifiesto_id)
        ->and($deAyer->every(fn (Pedido $pedido): bool => $pedido->created_at?->isSameDay($ayer) === true && $pedido->estado === EstadoPedido::Pendiente))->toBeTrue();

    // Si ese manifiesto ya tiene uno validado, no se mezclan: se pide otro día.
    $deAyer->first()?->forceFill(['estado' => EstadoPedido::PorImprimir])->saveQuietly();

    $this->artisan('demo:preventas', ['--dias' => 1])
        ->expectsOutputToContain('escoja otro día')
        ->assertFailed();

    // Una bodega que no existe, no; en producción, tampoco.
    $this->artisan('demo:preventas', ['--bodega' => 'XYZ'])->assertFailed();

    app()->instance('env', 'production');

    $this->artisan('demo:preventas')
        ->expectsOutputToContain('Esto es producción')
        ->assertFailed();

    expect(Pedido::query()->count())->toBe(5);
});
