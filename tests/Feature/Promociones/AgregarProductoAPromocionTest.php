<?php

declare(strict_types=1);

use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Domain\Promociones\GuardarPlanPromocion;
use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * promociones:agregar-producto (2026-12-19, pedido del cliente): la Raptor
 * 500 ml del sistema anterior (28001095) es la que aquí se vende como
 * 28001247; la línea 261201-12 vale para las dos.
 */
test('el mismo producto con otro código entra a la línea y lo validado sin imprimir y las preventas llevan la bonificación', function (): void {
    $this->travelTo(Carbon::parse('2026-12-19 10:00'));

    $oco = Bodega::factory()->create(['codigo' => 'OCO']);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $encargado = User::factory()->create(['bodega_id' => $oco->id]);
    $encargado->assignRole(Rol::Bodega->value);
    $vendedor = User::factory()->create(['bodega_id' => $oco->id]);
    $vendedor->assignRole(Rol::Vendedor->value);
    $edt = Proveedor::factory()->create(['codigo' => '500016']);
    $ex = Producto::factory()->precio(20.0, 25.0)->conCaja(12)->create(['codigo' => '28001095', 'proveedor_id' => $edt->id]);
    $hn = Producto::factory()->precio(20.0, 25.0)->conCaja(12)->create(['codigo' => '28001247', 'proveedor_id' => $edt->id]);

    foreach ([$ex, $hn] as $producto) {
        $producto->forceFill(['stock_infinito' => true])->save();
    }

    facturacionLista();

    // 2 cajas (24 UN) + 1, solo con la 28001095.
    $linea = app(GuardarPlanPromocion::class)->ejecutar(null, [
        'proveedor_id'  => $edt->id,
        'nombre'        => 'EDT OCOTEPEQUE DICIEMBRE 2026',
        'vigente_desde' => '2026-12-01',
        'vigente_hasta' => '2026-12-31',
        'lineas'        => [['id' => null, 'productos' => [$ex->id], 'compra' => 24, 'regala' => 1, 'mezclar' => false, 'regalo_id' => null, 'tope' => 445, 'topes' => [$oco->id => 445]]],
    ], $admin)->promociones()->sole();

    // 2 cajas de la 28001247: una validada sin imprimir y una preventa pendiente.
    $conDosCajas = function () use ($oco, $vendedor, $hn): Pedido {
        $pedido = Pedido::query()->create([
            'bodega_id'   => $oco->id,
            'cliente_id'  => Cliente::factory()->create(['bodega_id' => $oco->id])->id,
            'vendedor_id' => $vendedor->id,
            'fecha'       => now(),
        ]);
        $pedido->items()->create(['producto_id' => $hn->id, 'presentacion_id' => presentacion($hn, 12)->id, 'cantidad' => 2]);
        app(RecalcularPedido::class)->ejecutar($pedido);

        return $pedido;
    };
    $validado = $conDosCajas();
    app(ValidarDespacho::class)->ejecutar($validado, [], $encargado);
    $pendiente = $conDosCajas();

    $regalo = fn (Pedido $pedido): int => (int) $pedido->items()->where('bonificacion', true)->where('producto_id', $hn->id)->get()->sum(fn (PedidoItem $item): int => $item->cantidadFacturable());

    expect($validado->fresh()?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($regalo($validado))->toBe(0)
        ->and($regalo($pendiente))->toBe(0);

    $this->artisan('promociones:agregar-producto', ['tiene' => '28001095', 'agregar' => '28001247'])->assertSuccessful();

    expect($linea->condiciones()->orderBy('producto_id')->pluck('producto_id')->all())->toBe([$ex->id, $hn->id])
        ->and($validado->fresh()?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($regalo($validado))->toBe(1)
        ->and($regalo($pendiente))->toBe(1);

    // Otra vez: ya está en la línea y ya llevan el regalo.
    $this->artisan('promociones:agregar-producto', ['tiene' => '28001095', 'agregar' => '28001247'])->assertSuccessful();

    expect($linea->condiciones()->count())->toBe(2)
        ->and($regalo($validado))->toBe(1)
        ->and($regalo($pendiente))->toBe(1);
});
