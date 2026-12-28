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
 * promociones:agregar-producto, a pedido del cliente:
 *  - 2026-12-19: la Raptor 500 ml del sistema anterior (28001095) es la que
 *    aquí se vende como 28001247; la línea 261201-12 vale para las dos.
 *  - 2026-12-21: el 18+1 del néctar 330 ml FCA (261201-22, manzana y
 *    melocotón, se mezclan) también vale para la pera 28000251.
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

test('otro sabor entra a la línea que se mezcla: lo validado que con él junta la compra y las preventas sin stock infinito llevan el regalo', function (): void {
    $this->travelTo(Carbon::parse('2026-12-21 10:00'));

    $oco = Bodega::factory()->create(['codigo' => 'OCO']);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $encargado = User::factory()->create(['bodega_id' => $oco->id]);
    $encargado->assignRole(Rol::Bodega->value);
    $vendedor = User::factory()->create(['bodega_id' => $oco->id]);
    $vendedor->assignRole(Rol::Vendedor->value);
    $edt = Proveedor::factory()->create(['codigo' => '500016']);
    $manzana = Producto::factory()->precio(7.38, 8.69)->conCaja(18)->create(['codigo' => '28000249', 'proveedor_id' => $edt->id]);
    $melocoton = Producto::factory()->precio(7.38, 8.69)->conCaja(18)->create(['codigo' => '28000250', 'proveedor_id' => $edt->id]);
    $pera = Producto::factory()->precio(7.38, 8.69)->conCaja(18)->create(['codigo' => '28000251', 'proveedor_id' => $edt->id]);
    $regalo = Producto::factory()->precio(5.51, 6.48)->conCaja(24)->create(['codigo' => '28001395', 'proveedor_id' => $edt->id]);

    facturacionLista();

    // 18 + 1 de melocotón 200 ml, mezclando manzana y melocotón.
    $linea = app(GuardarPlanPromocion::class)->ejecutar(null, [
        'proveedor_id'  => $edt->id,
        'nombre'        => 'EDT OCOTEPEQUE DICIEMBRE 2026',
        'vigente_desde' => '2026-12-01',
        'vigente_hasta' => '2026-12-31',
        'lineas'        => [['id' => null, 'productos' => [$manzana->id, $melocoton->id], 'compra' => 18, 'regala' => 1, 'mezclar' => true, 'regalo_id' => $regalo->id, 'tope' => 419, 'topes' => [$oco->id => 419]]],
    ], $admin)->promociones()->sole();

    $nuevo = fn (): Pedido => Pedido::query()->create([
        'bodega_id'   => $oco->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $oco->id])->id,
        'vendedor_id' => $vendedor->id,
        'fecha'       => now(),
    ]);

    // 9 de manzana y 9 de pera, validado: sin la pera no llega a 18.
    $validado = $nuevo();
    $validado->items()->create(['producto_id' => $manzana->id, 'presentacion_id' => presentacion($manzana)->id, 'cantidad' => 9]);
    $validado->items()->create(['producto_id' => $pera->id, 'presentacion_id' => presentacion($pera)->id, 'cantidad' => 9]);
    app(RecalcularPedido::class)->ejecutar($validado);
    app(ValidarDespacho::class)->ejecutar($validado, [], $encargado);

    // Una caja de pera, pendiente y sin stock infinito.
    $pendiente = $nuevo();
    $pendiente->items()->create(['producto_id' => $pera->id, 'presentacion_id' => presentacion($pera, 18)->id, 'cantidad' => 1]);
    app(RecalcularPedido::class)->ejecutar($pendiente);

    $regalado = fn (Pedido $pedido): int => (int) $pedido->items()->where('bonificacion', true)->where('producto_id', $regalo->id)->get()->sum(fn (PedidoItem $item): int => $item->cantidadFacturable());

    expect($validado->fresh()?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($regalado($validado))->toBe(0)
        ->and($regalado($pendiente))->toBe(0);

    $this->artisan('promociones:agregar-producto', ['tiene' => '28000249', 'agregar' => '28000251'])->assertSuccessful();

    expect($linea->condiciones()->orderBy('producto_id')->pluck('producto_id')->all())->toBe([$manzana->id, $melocoton->id, $pera->id])
        ->and($validado->fresh()?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($regalado($validado))->toBe(1)
        ->and($regalado($pendiente))->toBe(1);

    // Otra vez: ya está en la línea y ya llevan el regalo.
    $this->artisan('promociones:agregar-producto', ['tiene' => '28000249', 'agregar' => '28000251'])->assertSuccessful();

    expect($linea->condiciones()->count())->toBe(3)
        ->and($regalado($validado))->toBe(1)
        ->and($regalado($pendiente))->toBe(1);
});

test('con --mezclar los otros sabores entran a la línea del melocotón y se pueden mezclar: 12 de melocotón + 12 de pera llevan el regalo', function (): void {
    $this->travelTo(Carbon::parse('2026-12-28 10:00'));

    $oco = Bodega::factory()->create(['codigo' => 'OCO']);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $vendedor = User::factory()->create(['bodega_id' => $oco->id]);
    $vendedor->assignRole(Rol::Vendedor->value);
    $edt = Proveedor::factory()->create(['codigo' => '500016']);
    $melocoton = Producto::factory()->precio(9.0, 10.0)->conCaja(24)->create(['codigo' => '28001298', 'proveedor_id' => $edt->id]);
    $pera = Producto::factory()->precio(9.0, 10.0)->conCaja(24)->create(['codigo' => '28001301', 'proveedor_id' => $edt->id]);

    foreach ([$melocoton, $pera] as $producto) {
        $producto->forceFill(['stock_infinito' => true])->save();
    }

    facturacionLista();

    // 24 + 1 de melocotón, solo.
    $linea = app(GuardarPlanPromocion::class)->ejecutar(null, [
        'proveedor_id'  => $edt->id,
        'nombre'        => 'EDT OCOTEPEQUE DICIEMBRE 2026',
        'vigente_desde' => '2026-12-01',
        'vigente_hasta' => '2026-12-31',
        'lineas'        => [['id' => null, 'productos' => [$melocoton->id], 'compra' => 24, 'regala' => 1, 'mezclar' => false, 'regalo_id' => null, 'tope' => 100, 'topes' => [$oco->id => 100]]],
    ], $admin)->promociones()->sole();

    // 12 de melocotón + 12 de pera: sin mezclar no alcanza.
    $pedido = Pedido::query()->create([
        'bodega_id'   => $oco->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $oco->id])->id,
        'vendedor_id' => $vendedor->id,
        'fecha'       => now(),
    ]);
    $pedido->items()->create(['producto_id' => $melocoton->id, 'presentacion_id' => presentacion($melocoton)->id, 'cantidad' => 12]);
    $pedido->items()->create(['producto_id' => $pera->id, 'presentacion_id' => presentacion($pera)->id, 'cantidad' => 12]);
    app(RecalcularPedido::class)->ejecutar($pedido);

    expect($pedido->items()->where('bonificacion', true)->count())->toBe(0);

    $this->artisan('promociones:agregar-producto', ['tiene' => '28001298', 'agregar' => '28001301', '--mezclar' => true])->assertSuccessful();

    expect($linea->fresh()?->se_mezclan)->toBeTrue()
        ->and($linea->condiciones()->orderBy('producto_id')->pluck('producto_id')->all())->toBe([$melocoton->id, $pera->id])
        ->and((int) $pedido->items()->where('bonificacion', true)->get()->sum(fn (PedidoItem $item): int => $item->cantidadFacturable()))->toBe(1);

    // Otra vez: ya está, no repite nada.
    $this->artisan('promociones:agregar-producto', ['tiene' => '28001298', 'agregar' => '28001301', '--mezclar' => true])->assertSuccessful();

    expect($linea->condiciones()->count())->toBe(2)
        ->and($pedido->items()->where('bonificacion', true)->count())->toBe(1);
});
