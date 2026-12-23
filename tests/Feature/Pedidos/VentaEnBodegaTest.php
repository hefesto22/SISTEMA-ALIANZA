<?php

declare(strict_types=1);

use App\Domain\Cargas\LiquidacionDelManifiesto;
use App\Domain\Comisiones\ComisionesDelPeriodo;
use App\Domain\Comisiones\PeriodoComision;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Facturacion\DiaDeFacturacion;
use App\Domain\Facturacion\DiasDeFacturacion;
use App\Domain\Inventario\RegistrarCompra;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Domain\Pedidos\VentaEnBodega;
use App\Domain\Reportes\Periodo;
use App\Domain\Reportes\VentasDelPeriodo;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Filament\Resources\Clientes\Schemas\ClienteForm;
use App\Filament\Resources\Pedidos\Pages\CreatePedido;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Filament\Resources\Pedidos\Schemas\PedidoForm;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\Existencia;
use App\Models\Factura;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Proveedor;
use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

/**
 * Venta en bodega (mayoreo): el usuario de bodega le vende al cliente que
 * llega y le puede dar un % a todo el pedido, hasta su tope (Usuarios), en
 * las líneas sin promoción y nunca por debajo del costo. Queda validada al
 * guardar; si se lo lleva no va en camión. No cuenta para comisiones. No
 * se vende lo apartado en preventas pendientes.
 *
 * El jabón cuesta L 8 la UN y L 96 la CJ12 y se vende a L 10 y L 120 (sin
 * ISV). Hay 12 UN y 3 CJ12.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->bodega = Bodega::factory()->create(['codigo' => 'COP']);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);
    $this->encargado = User::factory()->create(['bodega_id' => $this->bodega->id, 'descuento_maximo' => 10]);
    $this->encargado->assignRole(Rol::Bodega->value);
    $this->vendedor = User::factory()->create(['bodega_id' => $this->bodega->id, 'descuento_maximo' => 10]);
    $this->vendedor->assignRole(Rol::Vendedor->value);

    $this->jabon = Producto::factory()->precio(8.0, 10.0)->create(['margen' => 0.20]);
    $this->un = presentacion($this->jabon);
    $this->cj12 = presentacion($this->jabon, 12);
    app(RegistrarCompra::class)->ejecutar($this->bodega, $this->jabon->proveedor, [
        ['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 12, 'costo' => 9.2],
        ['producto_id' => $this->jabon->id, 'presentacion_id' => $this->cj12->id, 'cantidad' => 3, 'costo' => 110.4],
    ], $this->admin);

    facturacionLista();
    Configuracion::actual()->update(['notas_credito' => false]);
    $this->cliente = Cliente::factory()->create(['bodega_id' => $this->bodega->id]);
});

/**
 * Un pedido del vendedor $vendedor con el % pedido, revisado como en la pantalla.
 *
 * @param list<array{0: int, 1: int}> $lineas [presentacion_id, cantidad]
 */
function pedidoEnBodega(object $prueba, User $vendedor, array $lineas, float $porcentaje, bool $seLoLleva = true): Pedido
{
    $datos = VentaEnBodega::datos(['vendedor_id' => $vendedor->id, 'cliente_id' => $prueba->cliente->id, 'descuento_mayoreo_porcentaje' => $porcentaje, 'se_lo_lleva' => $seLoLleva]);

    $pedido = Pedido::query()->create([
        'bodega_id'                    => $prueba->bodega->id,
        'cliente_id'                   => $prueba->cliente->id,
        'vendedor_id'                  => $vendedor->id,
        'fecha'                        => now(),
        'en_bodega'                    => $datos['en_bodega'],
        'se_lo_lleva'                  => $datos['se_lo_lleva'],
        'descuento_mayoreo_porcentaje' => $datos['descuento_mayoreo_porcentaje'],
    ]);

    foreach ($lineas as [$presentacion, $cantidad]) {
        $pedido->items()->create(['producto_id' => $prueba->jabon->id, 'presentacion_id' => $presentacion, 'cantidad' => $cantidad]);
    }

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

/**
 * @return list<float>
 */
function descuentosDeBodega(Pedido $pedido): array
{
    return array_values($pedido->items()->orderBy('id')->get()->map(fn (PedidoItem $item): float => $item->descuento_mayoreo)->all());
}

test('el % va a todo el pedido hasta el tope del usuario y nunca por debajo del costo; el vendedor de ruta no da descuento a quien no es mayorista', function (): void {
    expect([$this->encargado->vendeEnBodega(), $this->vendedor->vendeEnBodega()])->toBe([true, false])
        ->and(VentaEnBodega::datos(['vendedor_id' => $this->encargado->id, 'descuento_mayoreo_porcentaje' => 25, 'se_lo_lleva' => '1']))
        ->toMatchArray(['en_bodega' => true, 'descuento_mayoreo_porcentaje' => 10.0, 'se_lo_lleva' => true])
        ->and(VentaEnBodega::datos(['vendedor_id' => $this->vendedor->id, 'descuento_mayoreo_porcentaje' => 5, 'se_lo_lleva' => true]))
        ->toMatchArray(['en_bodega' => false, 'descuento_mayoreo_porcentaje' => 0.0, 'se_lo_lleva' => false]);

    // 5 UN a L 10 = 50 → 5; 1 CJ12 a L 120 → 12.
    $pedido = pedidoEnBodega($this, $this->encargado, [[$this->un->id, 5], [$this->cj12->id, 1]], 10);

    expect(descuentosDeBodega($pedido))->toBe([5.0, 12.0])
        ->and([$pedido->subtotal, $pedido->descuento, $pedido->descuento_mayoreo, $pedido->descuentoPromociones()])->toBe([170.0, 17.0, 17.0, 0.0]);

    // Al 30 % quedaría bajo el costo (L 8 y L 96): se rebaja solo hasta el costo.
    $this->encargado->update(['descuento_maximo' => 30]);
    $pedido = pedidoEnBodega($this, $this->encargado->fresh(), [[$this->un->id, 5], [$this->cj12->id, 1]], 30);

    expect(descuentosDeBodega($pedido))->toBe([10.0, 24.0])
        ->and($pedido->descuento_mayoreo)->toBe(34.0);

    // El vendedor de ruta, aunque tenga tope: a un cliente que no es mayorista, sin descuento.
    expect(pedidoEnBodega($this, $this->vendedor, [[$this->un->id, 5]], 10)->descuento_mayoreo)->toBe(0.0);
});

test('el vendedor de ruta con descuento en Usuarios se lo da al cliente mayorista, hasta su tope; el pedido sigue siendo de preventa', function (): void {
    $this->vendedor->update(['descuento_maximo' => 3]);
    $vendedor = $this->vendedor->fresh() ?? $this->vendedor;

    // A uno que no es mayorista, nada; al mayorista, hasta el 3 %. Va en camión.
    expect(VentaEnBodega::datos(['vendedor_id' => $vendedor->id, 'cliente_id' => $this->cliente->id, 'descuento_mayoreo_porcentaje' => 3])['descuento_mayoreo_porcentaje'])->toBe(0.0);

    $this->cliente->update(['mayorista' => true]);

    expect(VentaEnBodega::datos(['vendedor_id' => $vendedor->id, 'cliente_id' => $this->cliente->id, 'descuento_mayoreo_porcentaje' => 5, 'se_lo_lleva' => true]))
        ->toMatchArray(['en_bodega' => false, 'descuento_mayoreo_porcentaje' => 3.0, 'se_lo_lleva' => false]);

    // 5 UN a L 10 = 50 → 3 % = 1.50.
    $pedido = pedidoEnBodega($this, $vendedor, [[$this->un->id, 5]], 3);

    expect([$pedido->en_bodega, $pedido->descuento_mayoreo_porcentaje, $pedido->descuento_mayoreo, $pedido->subtotal])->toBe([false, 3.0, 1.5, 50.0]);

    // En su preventa (no escoge vendedor: es él) el total ya lo trae.
    $this->actingAs($vendedor);

    // Al mayorista va su tope, solo: aunque escriban menos (2026-12-22).
    expect(PedidoForm::porcentajeDe(null, 5, $this->cliente->id))->toBe(3.0)
        ->and(PedidoForm::porcentajeDe(null, 2, $this->cliente->id))->toBe(3.0);

    // Al validar se vuelve a calcular con el mismo %.
    $validado = app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);

    expect($validado->descuento_mayoreo)->toBe(1.5);
});

test('al mayorista el 3 % va siempre, venda quien venda (aunque tenga 0 en Usuarios), y cualquier recálculo lo pone solo', function (): void {
    $this->vendedor->update(['descuento_maximo' => 0]);
    $vendedor = $this->vendedor->fresh() ?? $this->vendedor;
    $this->cliente->update(['mayorista' => true]);

    // Venda quien venda: el vendedor sin descuento en Usuarios, o el encargado con 10 %, el 3 %.
    expect(VentaEnBodega::datos(['vendedor_id' => $vendedor->id, 'cliente_id' => $this->cliente->id, 'descuento_mayoreo_porcentaje' => 0])['descuento_mayoreo_porcentaje'])->toBe(3.0)
        ->and(VentaEnBodega::datos(['vendedor_id' => $this->encargado->id, 'cliente_id' => $this->cliente->id, 'descuento_mayoreo_porcentaje' => 1])['descuento_mayoreo_porcentaje'])->toBe(3.0)
        ->and(VentaEnBodega::datos(['vendedor_id' => $this->encargado->id, 'cliente_id' => $this->cliente->id, 'descuento_mayoreo_porcentaje' => 10])['descuento_mayoreo_porcentaje'])->toBe(3.0);

    // Levantado sin descuento (5 UN a L 10 = 50): al recalcular ya lleva el 3 %.
    $pedido = Pedido::query()->create([
        'bodega_id'                    => $this->bodega->id,
        'cliente_id'                   => $this->cliente->id,
        'vendedor_id'                  => $vendedor->id,
        'fecha'                        => now(),
        'descuento_mayoreo_porcentaje' => 0,
    ]);
    $pedido->items()->create(['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 5]);
    app(RecalcularPedido::class)->ejecutar($pedido);

    expect([$pedido->fresh()?->descuento_mayoreo_porcentaje, $pedido->fresh()?->descuento_mayoreo])->toBe([3.0, 1.5]);

    // Al validar, igual.
    $validado = app(ValidarDespacho::class)->ejecutar($pedido->fresh() ?? $pedido, [], $this->encargado);

    expect($validado->descuento_mayoreo)->toBe(1.5);

    // Aunque en Usuarios su descuento sea solo de otro proveedor, al mayorista va a todos los productos.
    $vendedor->update(['descuento_proveedor_id' => Proveedor::factory()->create()->id]);

    expect(VentaEnBodega::datos(['vendedor_id' => $vendedor->id, 'cliente_id' => $this->cliente->id])['descuento_proveedor_id'])->toBeNull();

    // Ya lo tiene: el comando no cambia nada.
    $this->artisan('pedidos:descuento-mayorista')->expectsOutput('Ningún pedido de mayorista cambió.')->assertSuccessful();

    // Al que no es mayorista, el vendedor de ruta no le da nada.
    $this->cliente->update(['mayorista' => false]);

    expect(VentaEnBodega::datos(['vendedor_id' => $vendedor->id, 'cliente_id' => $this->cliente->id, 'descuento_mayoreo_porcentaje' => 3])['descuento_mayoreo_porcentaje'])->toBe(0.0);
});

test('el descuento puede ser solo en los productos de un proveedor (Usuarios)', function (): void {
    $otro = Producto::factory()->precio(8.0, 10.0)->create(['margen' => 0.20]);
    $unOtro = presentacion($otro);
    $this->encargado->update(['descuento_proveedor_id' => $this->jabon->proveedor_id]);

    $datos = VentaEnBodega::datos(['vendedor_id' => $this->encargado->id, 'cliente_id' => $this->cliente->id, 'descuento_mayoreo_porcentaje' => 10]);

    expect([$otro->proveedor_id !== $this->jabon->proveedor_id, $datos['descuento_proveedor_id']])->toBe([true, $this->jabon->proveedor_id]);

    $pedido = Pedido::query()->create([
        'bodega_id'                    => $this->bodega->id,
        'cliente_id'                   => $this->cliente->id,
        'vendedor_id'                  => $this->encargado->id,
        'fecha'                        => now(),
        'en_bodega'                    => true,
        'descuento_mayoreo_porcentaje' => $datos['descuento_mayoreo_porcentaje'],
        'descuento_proveedor_id'       => $datos['descuento_proveedor_id'],
    ]);
    $pedido->items()->create(['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 5]);
    $pedido->items()->create(['producto_id' => $otro->id, 'presentacion_id' => $unOtro->id, 'cantidad' => 5]);

    // 5 UN de jabón a L 10 → 5 de descuento; el del otro proveedor, nada.
    expect(descuentosDeBodega(app(RecalcularPedido::class)->ejecutar($pedido)))->toBe([5.0, 0.0]);
});

test('mayorista lo marcan administración, el encargado y el vendedor con descuento', function (): void {
    $sinDescuento = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $sinDescuento->assignRole(Rol::Vendedor->value);

    expect([$this->admin->marcaMayoristas(), $this->encargado->marcaMayoristas(), $this->vendedor->marcaMayoristas(), $sinDescuento->marcaMayoristas()])
        ->toBe([true, true, true, false]);

    $this->actingAs($sinDescuento);

    expect(ClienteForm::completar(['nombre' => 'X', 'mayorista' => true]))->not->toHaveKey('mayorista');
});

test('la promoción queda sola: a esa línea no se le da descuento, a las demás sí', function (): void {
    // Compre 1 UN y lleve otra a mitad de precio.
    Promocion::factory()->para($this->jabon, $this->jabon, porcentaje: 50)->create();

    $pedido = pedidoEnBodega($this, $this->encargado, [[$this->un->id, 2], [$this->cj12->id, 1]], 10);
    $un = $pedido->items()->where('presentacion_id', $this->un->id)->sole();

    expect($un->descuento)->toBeGreaterThan(0.0)
        ->and($un->descuento_mayoreo)->toBe(0.0)
        ->and($pedido->descuento_mayoreo)->toBe(12.0)
        ->and($pedido->descuentoPromociones())->toBe($un->descuento);
});

test('bodega la vende desde Nueva preventa: queda validada al guardar, si se lo lleva no va en camión y no cuenta en comisiones', function (): void {
    $this->actingAs($this->encargado);
    $undoRepeaterFake = Repeater::fake();

    $datos = [
        'cliente_id'                   => $this->cliente->id,
        'vendedor_id'                  => $this->encargado->id,
        'fecha'                        => now()->toDateString(),
        'descuento_mayoreo_porcentaje' => 15,
        'se_lo_lleva'                  => true,
        'items'                        => [['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 5]],
    ];

    // Más que su tope no se puede.
    Livewire::test(CreatePedido::class)
        ->fillForm($datos)
        ->assertSee('Venta en bodega')
        ->call('create')
        ->assertHasFormErrors(['descuento_mayoreo_porcentaje']);

    Livewire::test(CreatePedido::class)
        ->fillForm([...$datos, 'descuento_mayoreo_porcentaje' => 10])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $undoRepeaterFake();
    $pedido = Pedido::query()->sole();

    expect([$pedido->estado, $pedido->en_bodega, $pedido->se_lo_lleva, $pedido->vendedor_id, $pedido->descuento_mayoreo])
        ->toBe([EstadoPedido::PorImprimir, true, true, $this->encargado->id, 5.0])
        ->and(Existencia::de($this->bodega->id, $this->un->id))->toBe(7);

    imprimir($pedido, $this->encargado);
    $factura = Factura::query()->where('pedido_id', $pedido->id)->where('estado', EstadoFactura::Vigente)->sole();

    // No va en camión: no sale en Impreso ni en Liquidado (sí en Todos, con "Se lo llevó") ni entra en la liquidación de su manifiesto.
    expect([ListPedidos::impresos(Pedido::query(), liquidados: false)->count(), ListPedidos::impresos(Pedido::query(), liquidados: true)->count()])->toBe([0, 0])
        ->and(DiasDeFacturacion::impresas($this->encargado, 12)['dias'])->toBe([])
        ->and(LiquidacionDelManifiesto::porLiquidar($this->bodega->id)->pluck('facturas.id')->all())->not->toContain($factura->id)
        ->and(fn () => app(LiquidacionDelManifiesto::class)->preparar($pedido->manifiesto()->firstOrFail(), $this->encargado))->toThrow(ReglaNegocioException::class, 'no tiene facturas que liquidar');

    // Una del vendedor de ruta, para comparar: esa sí cuenta en comisiones.
    $ruta = pedidoEnBodega($this, $this->vendedor, [[$this->un->id, 1]], 0);
    app(ValidarDespacho::class)->ejecutar($ruta, [], $this->encargado);
    imprimir($ruta->fresh(), $this->encargado);

    // La de ruta sí: impresa, queda en Impreso para liquidarla con su manifiesto.
    expect(ListPedidos::impresos(Pedido::query(), liquidados: false)->pluck('pedidos.id')->all())->toBe([$ruta->id])
        ->and(array_map(fn (DiaDeFacturacion $dia): int => $dia->cuantas, DiasDeFacturacion::impresas($this->encargado, 12, false)['dias']))->toBe([1]);

    expect(array_column((new ComisionesDelPeriodo(PeriodoComision::actual()))->detalle()['ventas'], 'vendedor_id'))->toBe([$this->vendedor->id]);

    // En el reporte de ventas, las promociones y los descuentos van aparte.
    $totales = (new VentasDelPeriodo(Periodo::de('hoy'), null))->totales();

    expect([$totales->promociones, $totales->descuentos, $totales->venta])->toBe([0.0, 5.0, 55.0]);
});

test('va en camión: queda en Impreso para liquidarlo; sueltas que no alcanzan abren una caja solas', function (): void {
    // 15 UN: hay 12 sueltas, se abre una CJ12.
    $pedido = pedidoEnBodega($this, $this->encargado, [[$this->un->id, 15]], 0, seLoLleva: false);
    app(VentaEnBodega::class)->validar($pedido, $this->encargado);
    imprimir($pedido->fresh(), $this->encargado);

    expect([Existencia::de($this->bodega->id, $this->un->id), Existencia::de($this->bodega->id, $this->cj12->id)])->toBe([9, 2])
        ->and(LiquidacionDelManifiesto::porLiquidar($this->bodega->id)->pluck('pedido_id')->all())->toBe([$pedido->id]);
});

test('en bodega no se vende lo ya vendido en preventa, aunque no se controlen existencias', function (): void {
    Configuracion::actual()->update(['controlar_existencias' => false]);

    expect([VentaEnBodega::esDe($this->encargado->id), VentaEnBodega::esDe($this->vendedor->id), VentaEnBodega::esDe(null)])->toBe([true, false, false])
        ->and(VentaEnBodega::vendedores())->toContain($this->encargado->id)->not->toContain($this->vendedor->id);

    // En preventa ya se vendieron 2 de las 3 CJ12: en bodega solo queda 1.
    $preventa = pedidoEnBodega($this, $this->vendedor, [[$this->cj12->id, 2]], 0);

    $this->actingAs($this->encargado);
    $undoRepeaterFake = Repeater::fake();

    $datos = [
        'cliente_id'  => $this->cliente->id,
        'vendedor_id' => $this->encargado->id,
        'fecha'       => now()->toDateString(),
        'se_lo_lleva' => true,
        'items'       => [['producto_id' => $this->jabon->id, 'presentacion_id' => $this->cj12->id, 'cantidad' => 2]],
    ];

    Livewire::test(CreatePedido::class)
        ->fillForm($datos)
        ->call('create')
        ->assertHasFormErrors(['items']);

    Livewire::test(CreatePedido::class)
        ->fillForm([...$datos, 'items' => [['producto_id' => $this->jabon->id, 'presentacion_id' => $this->cj12->id, 'cantidad' => 1]]])
        ->call('create')
        ->assertHasNoFormErrors();

    $undoRepeaterFake();

    expect(Pedido::query()->where('en_bodega', true)->sole()->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($preventa->fresh()?->estado)->toBe(EstadoPedido::Pendiente)
        ->and(Existencia::de($this->bodega->id, $this->cj12->id))->toBe(2);
});

test('con stock infinito la bodega vende sin límite y no descuenta nada', function (): void {
    Configuracion::actual()->update(['controlar_existencias' => true]);
    $this->bodega->update(['stock_infinito' => true]);

    $this->actingAs($this->encargado);
    $undoRepeaterFake = Repeater::fake();

    // Hay 3 CJ12 y se venden 5.
    Livewire::test(CreatePedido::class)
        ->fillForm([
            'cliente_id'  => $this->cliente->id,
            'vendedor_id' => $this->encargado->id,
            'fecha'       => now()->toDateString(),
            'se_lo_lleva' => true,
            'items'       => [['producto_id' => $this->jabon->id, 'presentacion_id' => $this->cj12->id, 'cantidad' => 5]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $undoRepeaterFake();

    $venta = Pedido::query()->where('en_bodega', true)->sole();

    expect($venta->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($venta->items()->sole()->cantidad)->toBe(5)
        ->and(Existencia::de($this->bodega->id, $this->cj12->id))->toBe(3);
});

test('el tope se pone en Usuarios: a los de bodega (venta en bodega) y a los vendedores (a mayoristas)', function (): void {
    // Edita usuarios de cualquier rama.
    $superAdmin = User::factory()->create();
    $superAdmin->assignRole(Utils::getSuperAdminName());
    $this->actingAs($superAdmin);

    Livewire::test(EditUser::class, ['record' => $this->encargado->getRouteKey()])
        ->assertSee('Venta en bodega (mayoreo)')
        ->fillForm(['descuento_maximo' => 12.5])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->encargado->fresh()?->descuento_maximo)->toBe(12.5);

    Livewire::test(EditUser::class, ['record' => $this->vendedor->getRouteKey()])
        ->assertDontSee('Venta en bodega (mayoreo)')
        ->assertSee('pedido de un cliente mayorista')
        ->fillForm(['descuento_maximo' => 3])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->vendedor->fresh()?->descuento_maximo)->toBe(3.0);
});
