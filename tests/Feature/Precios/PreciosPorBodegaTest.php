<?php

declare(strict_types=1);

use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Precios\ActualizarPrecioProducto;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\MotivoCambioPrecio;
use App\Enums\Rol;
use App\Filament\Resources\Pedidos\Pages\CreatePedido;
use App\Filament\Resources\Productos\Pages\ListProductos;
use App\Filament\Resources\Productos\Pages\ViewProducto;
use App\Models\Bodega;
use App\Models\CambioPrecio;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * Cada bodega maneja sus costos, precios y % de utilidad (PreciosDeBodega);
 * la que no tiene los suyos usa los de base del catálogo. Y cada una dice
 * qué productos no vende.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->copan = Bodega::factory()->create(['codigo' => 'COP', 'nombre' => 'BODEGA COPÁN']);
    $this->ocote = Bodega::factory()->create(['codigo' => 'OCO', 'nombre' => 'BODEGA OCOTEPEQUE']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);

    $this->encargado = User::factory()->create(['bodega_id' => $this->copan->id]);
    $this->encargado->assignRole(Rol::Bodega->value);

    $this->vendedor = User::factory()->create(['bodega_id' => $this->copan->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);

    // UN: costo 8 con el 20 % → 10 (11.50 con ISV). CJ12: 96 → 120.
    $this->jabon = Producto::factory()->precio(8.0, 10.0)->create(['margen' => 0.20, 'codigo' => 'J1', 'descripcion' => 'JABON BEST']);
    $this->un = presentacion($this->jabon);
    $this->cj12 = presentacion($this->jabon, 12);
});

/**
 * Pedido pendiente en la bodega con una línea, con sus precios ya puestos.
 */
function pedidoConPreciosDe(Bodega $bodega, User $vendedor, Presentacion $presentacion, int $cantidad): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $bodega->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $bodega->id])->id,
        'vendedor_id' => $vendedor->id,
        'fecha'       => now(),
    ]);

    $pedido->items()->create(['producto_id' => $presentacion->producto_id, 'presentacion_id' => $presentacion->id, 'cantidad' => $cantidad]);

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

test('cada bodega vende con sus precios: se cambian los de una y la otra sigue con los de base', function (): void {
    app(ActualizarPrecioProducto::class)->ejecutar($this->jabon, MotivoCambioPrecio::Manual, $this->encargado, [$this->un->id => ['precio' => 12.0, 'fijo' => true]], bodegaId: $this->copan->id);

    expect(pedidoConPreciosDe($this->copan, $this->vendedor, $this->un, 2)->items()->sole()->precio)->toBe(12.0)
        ->and(pedidoConPreciosDe($this->ocote, User::factory()->create(['bodega_id' => $this->ocote->id]), $this->un, 2)->items()->sole()->precio)->toBe(10.0)
        ->and($this->un->fresh()?->precio)->toBe(10.0)
        ->and(enBodega($this->un, $this->copan)->precio_fijo)->toBeTrue()
        // La CJ12 también queda en la bodega, con su costo y su % escrito.
        ->and([enBodega($this->cj12, $this->copan)->costo, enBodega($this->cj12, $this->copan)->precio, enBodega($this->cj12, $this->copan)->margen])->toBe([96.0, 120.0, 0.2])
        ->and(CambioPrecio::query()->where('presentacion_id', $this->un->id)->sole()->bodega_id)->toBe($this->copan->id);

    // Abrir y guardar sin cambiar nada no le da precios propios a una bodega.
    app(ActualizarPrecioProducto::class)->ejecutar($this->jabon->fresh() ?? $this->jabon, MotivoCambioPrecio::Manual, $this->admin, bodegaId: $this->ocote->id);

    expect(PreciosDeBodega::tienePropios($this->ocote->id, $this->jabon->id))->toBeFalse()
        ->and(PreciosDeBodega::bodegasConPropios($this->jabon->id))->toBe([$this->copan->id]);
});

test('lo que no se vende en una bodega no sale en su preventa; en las otras sí', function (): void {
    $this->actingAs($this->vendedor);

    $buscar = function (): array {
        /** @var list<array<string, mixed>> $resultados */
        $resultados = Livewire::test(CreatePedido::class)->instance()->callSchemaComponentMethod('form.items', 'buscarProductos', ['buscar' => 'J1']);

        return array_column($resultados, 'id');
    };

    expect($buscar())->toBe([$this->jabon->id]);

    expect(PreciosDeBodega::marcar($this->copan->id, [$this->jabon->id], false))->toBe(1)
        ->and(PreciosDeBodega::marcar($this->copan->id, [$this->jabon->id], false))->toBe(0);

    expect($buscar())->toBe([])
        ->and(Producto::query()->seVendeEn($this->copan->id)->pluck('id')->all())->toBe([])
        ->and(Producto::query()->seVendeEn($this->ocote->id)->pluck('id')->all())->toBe([$this->jabon->id])
        ->and(PreciosDeBodega::seVende($this->jabon->id, $this->copan->id))->toBeFalse()
        ->and(PreciosDeBodega::seVende($this->jabon->id, $this->ocote->id))->toBeTrue();
});

test('con los precios de una bodega puestos la presentación no se guarda como base', function (): void {
    app(ActualizarPrecioProducto::class)->ejecutar($this->jabon, MotivoCambioPrecio::Manual, precios: [$this->un->id => ['precio' => 12.0, 'fijo' => true]], bodegaId: $this->copan->id);

    $un = enBodega($this->un, $this->copan);

    expect($un->precio)->toBe(12.0)
        ->and($un->isDirty())->toBeFalse()
        ->and(fn () => $un->forceFill(['precio' => 15.0])->save())->toThrow(LogicException::class);

    // Sin bodega vuelve a los de base.
    PreciosDeBodega::aplicar([$un], null);

    expect($un->precio)->toBe(10.0)
        ->and($un->isDirty())->toBeFalse()
        ->and($this->un->fresh()?->precio)->toBe(10.0);
});

test('en Productos y precios el encargado ve los de su bodega y apaga lo que no vende; administración escoge la bodega', function (): void {
    app(ActualizarPrecioProducto::class)->ejecutar($this->jabon, MotivoCambioPrecio::Manual, precios: [$this->un->id => ['precio' => 12.0, 'fijo' => true]], bodegaId: $this->copan->id);

    $this->actingAs($this->encargado);

    Livewire::test(ListProductos::class)
        ->assertSee('L. 13.80')
        ->assertTableColumnVisible('se_vende_aqui')
        ->call('updateTableColumnState', 'se_vende_aqui', (string) $this->jabon->getKey(), false)
        ->assertNotified('Ya no se vende en BODEGA COPÁN: JABON BEST');

    expect(PreciosDeBodega::noSeVendenEn($this->copan->id))->toBe([$this->jabon->id]);

    $this->actingAs($this->admin);

    Livewire::test(ListProductos::class)
        ->assertSee('L. 11.50')
        ->assertDontSee('L. 13.80')
        ->filterTable('precios', ['bodega' => $this->copan->id])
        ->assertSee('L. 13.80')
        ->assertTableColumnVisible('se_vende_aqui')
        ->filterTable('precios', ['bodega' => $this->copan->id, 'venta' => 'si'])
        ->assertCanNotSeeTableRecords([$this->jabon])
        ->filterTable('precios', ['bodega' => $this->copan->id, 'venta' => 'no'])
        ->assertCanSeeTableRecords([$this->jabon]);
});

test('administración cambia los precios de la bodega que escoge en «Precios de»', function (): void {
    $this->actingAs($this->admin);

    // Filas: CJ12 y UN (la más grande primero). La UN a 11 sin ISV, fija, solo en Ocotepeque.
    Livewire::test(ViewProducto::class, ['record' => $this->jabon->getRouteKey()])
        ->mountAction('actualizarPrecio')
        ->assertSchemaStateSet(['bodega_precios' => null])
        ->fillForm(['bodega_precios' => $this->ocote->id])
        ->fillForm([
            'precios.filas.0.modo'        => 'calculado',
            'precios.filas.1.modo'        => 'fijo',
            'precios.filas.1.precio_base' => 11.0,
        ])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Precios actualizados en BODEGA OCOTEPEQUE');

    expect(enBodega($this->un, $this->ocote)->precio)->toBe(11.0)
        ->and(enBodega($this->un, $this->copan)->precio)->toBe(10.0)
        ->and($this->un->fresh()?->precio)->toBe(10.0);
});

test('en Productos y precios salen primero los que se venden en la bodega y después los apagados', function (): void {
    // El aceite va antes por nombre, pero no se vende en Copán: baja al final.
    $aceite = Producto::factory()->precio(30.0, 40.0)->create(['codigo' => 'A1', 'descripcion' => 'ACEITE CLOVER']);
    $zanahoria = Producto::factory()->precio(3.0, 4.0)->create(['codigo' => 'Z1', 'descripcion' => 'ZANAHORIA']);
    PreciosDeBodega::marcar($this->copan->id, [$aceite->id], false);

    $this->actingAs($this->encargado);

    Livewire::test(ListProductos::class)
        ->assertCanSeeTableRecords([$this->jabon, $zanahoria, $aceite], inOrder: true);

    // Administración con la base del catálogo: por nombre.
    $this->actingAs($this->admin);

    Livewire::test(ListProductos::class)
        ->assertCanSeeTableRecords([$aceite, $this->jabon, $zanahoria], inOrder: true);
});
