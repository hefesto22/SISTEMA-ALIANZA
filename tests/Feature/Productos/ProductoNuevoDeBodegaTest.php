<?php

declare(strict_types=1);

use App\Domain\Inventario\StockInfinitoEnBodega;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\Rol;
use App\Filament\Resources\Productos\Pages\CreateProducto;
use App\Filament\Resources\Productos\Pages\EditProducto;
use App\Filament\Resources\Productos\Pages\ListProductos;
use App\Filament\Resources\Productos\Pages\ViewProducto;
use App\Models\Bodega;
use App\Models\Categoria;
use App\Models\Producto;
use App\Models\UnidadMedida;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

/**
 * El encargado de bodega crea el producto que no está (2026-12-29): se vende
 * solo en su bodega, en las otras queda como "no se vende" y se guarda quién
 * lo creó.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->bodega = Bodega::factory()->create(['codigo' => 'OCO', 'nombre' => 'OCOTEPEQUE']);
    $this->otra = Bodega::factory()->create(['codigo' => 'COP', 'nombre' => 'SANTA ROSA']);

    $this->encargado = User::factory()->create(['name' => 'Darleny Morales', 'bodega_id' => $this->bodega->id]);
    $this->encargado->assignRole(Rol::Bodega->value);

    $this->categoria = Categoria::factory()->create(['margen' => 0.16]);

    // CJ12 a L 1,104 de costo (960 sin ISV: 80 la unidad) y L 1,380 de venta (1,200 sin ISV).
    $this->datos = [
        'proveedor_id'     => $this->categoria->proveedor_id,
        'categoria_id'     => $this->categoria->id,
        'codigo'           => 'NUE-001',
        'unidad_medida_id' => UnidadMedida::query()->where('codigo', 'UN')->valueOrFail('id'),
        'descripcion'      => 'jabon nuevo 12x90g',
        'gravado'          => true,
        'stock_infinito'   => true,
        'otras'            => [
            ['unidad_medida_id' => UnidadMedida::query()->where('codigo', 'CJ')->valueOrFail('id'), 'contenido' => 12, 'activo' => true, 'costo' => 1104, 'precio' => 1380],
        ],
    ];
});

test('el encargado crea un producto: se vende solo en su bodega, con sus precios y stock infinito solo ahí, y queda quién lo creó', function (): void {
    $this->actingAs($this->encargado);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(ListProductos::class)->assertActionVisible('create');

    Livewire::test(CreateProducto::class)
        ->assertSee('búsquelo en Productos y precios')
        ->assertSee('a la venta solo en OCOTEPEQUE')
        ->assertSee('Stock infinito en su bodega')
        ->fillForm($this->datos)
        ->call('create')
        ->assertHasNoFormErrors();

    $producto = Producto::query()->where('codigo', 'NUE-001')->sole();
    $caja = presentacion($producto, 12);

    expect($producto->descripcion)->toBe('JABON NUEVO 12X90G')
        ->and($producto->created_by)->toBe($this->encargado->id)
        ->and(PreciosDeBodega::seVende($producto->id, $this->bodega->id))->toBeTrue()
        ->and(PreciosDeBodega::seVende($producto->id, $this->otra->id))->toBeFalse()
        // El stock infinito, solo en la suya.
        ->and($producto->stock_infinito)->toBeFalse()
        ->and(StockInfinitoEnBodega::de($this->bodega->id, [$producto->id]))->toBe([$producto->id])
        ->and(StockInfinitoEnBodega::de($this->otra->id, [$producto->id]))->toBe([])
        // El precio escrito queda fijo; la UN sale de su costo (80 ÷ 0.84).
        ->and(PreciosDeBodega::tienePropios($this->bodega->id, $producto->id))->toBeTrue()
        ->and(enBodega($caja, $this->bodega)->precio)->toBe(1200.0)
        ->and(enBodega($caja, $this->bodega)->precio_fijo)->toBeTrue()
        ->and(enBodega($caja, $this->bodega)->costo)->toBe(960.0)
        ->and(enBodega(presentacion($producto), $this->bodega)->precio)->toBe(95.2381);

    Livewire::test(ViewProducto::class, ['record' => $producto->getRouteKey()])
        ->assertOk()
        ->assertSee('Creado por')
        ->assertSee('DARLENY MORALES');

    // Al editarlo después, el precio que escribió no se mueve; el stock infinito de todas las bodegas no lo ve.
    Livewire::test(EditProducto::class, ['record' => $producto->getRouteKey()])
        ->assertDontSee('Stock infinito en')
        ->fillForm(['descripcion' => 'JABON NUEVO 12X100G'])
        ->call('save')
        ->assertHasNoFormErrors();

    $undoRepeaterFake();

    expect($producto->fresh()?->descripcion)->toBe('JABON NUEVO 12X100G')
        ->and($producto->fresh()?->created_by)->toBe($this->encargado->id)
        ->and(enBodega($caja, $this->bodega)->precio)->toBe(1200.0)
        ->and(PreciosDeBodega::seVende($producto->id, $this->otra->id))->toBeFalse();
});

test('un código que ya está con ese proveedor no se crea otra vez: dice que lo busque y lo encienda', function (): void {
    Producto::factory()->create(['proveedor_id' => $this->categoria->proveedor_id, 'categoria_id' => $this->categoria->id, 'codigo' => 'NUE-001']);
    $this->actingAs($this->encargado);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(CreateProducto::class)
        ->fillForm($this->datos)
        ->call('create')
        ->assertHasFormErrors(['codigo'])
        ->assertSee('Ese código ya está en el sistema');

    $undoRepeaterFake();

    expect(Producto::query()->where('codigo', 'NUE-001')->count())->toBe(1);
});

test('el que crea administración se vende en todas las bodegas, como siempre; el encargado sin bodega no crea y el vendedor no entra', function (): void {
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $this->actingAs($admin);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(CreateProducto::class)
        ->assertDontSee('a la venta solo en')
        ->assertSee('Stock infinito en todas las bodegas')
        ->fillForm($this->datos)
        ->call('create')
        ->assertHasNoFormErrors();

    $producto = Producto::query()->where('codigo', 'NUE-001')->sole();

    expect($producto->created_by)->toBe($admin->id)
        ->and($producto->stock_infinito)->toBeTrue()
        ->and(PreciosDeBodega::noSeVendenEn($this->bodega->id))->toBe([])
        ->and(PreciosDeBodega::noSeVendenEn($this->otra->id))->toBe([])
        ->and(PreciosDeBodega::bodegasConPropios($producto->id))->toBe([]);

    $sinBodega = User::factory()->create(['bodega_id' => null]);
    $sinBodega->assignRole(Rol::Bodega->value);
    $this->actingAs($sinBodega);

    Livewire::test(CreateProducto::class)
        ->fillForm([...$this->datos, 'codigo' => 'NUE-002'])
        ->call('create')
        ->assertNotified('Su usuario no tiene bodega: pídale a administración que se la ponga.');

    $undoRepeaterFake();

    expect(Producto::query()->where('codigo', 'NUE-002')->exists())->toBeFalse();

    $vendedor = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $vendedor->assignRole(Rol::Vendedor->value);
    $this->actingAs($vendedor);

    Livewire::test(CreateProducto::class)->assertForbidden();
});
