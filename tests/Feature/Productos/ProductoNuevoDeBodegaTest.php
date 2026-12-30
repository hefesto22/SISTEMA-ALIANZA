<?php

declare(strict_types=1);

use App\Domain\Inventario\StockInfinitoEnBodega;
use App\Domain\Precios\ActualizarPrecioProducto;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\MotivoCambioPrecio;
use App\Enums\Rol;
use App\Filament\Resources\Compras\Pages\CreateCompra;
use App\Filament\Resources\Productos\Pages\CreateProducto;
use App\Filament\Resources\Productos\Pages\EditProducto;
use App\Filament\Resources\Productos\Pages\ListProductos;
use App\Filament\Resources\Productos\Pages\ViewProducto;
use App\Models\Bodega;
use App\Models\Categoria;
use App\Models\PrecioBodega;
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

test('el % que se cambia en la ficha llega a la bodega que llevaba el de antes: la compra ya no lo trae con el viejo', function (): void {
    $this->actingAs($this->encargado);
    $undoRepeaterFake = Repeater::fake();
    $margenes = fn (Producto $producto, Bodega $bodega): array => [enBodega(presentacion($producto, 12), $bodega)->margen, enBodega(presentacion($producto), $bodega)->margen];
    $editar = fn (Producto $producto, ?float $margen) => Livewire::test(EditProducto::class, ['record' => $producto->getRouteKey()])
        ->fillForm(['margen' => $margen])
        ->call('save')
        ->assertHasNoFormErrors();

    // Sin costo ni precio, como lo crea bodega; con 0 en el % propio vale el de la categoría.
    $datos = [...$this->datos, 'margen' => 0];
    $datos['otras'][0]['costo'] = $datos['otras'][0]['precio'] = null;
    Livewire::test(CreateProducto::class)->fillForm($datos)->call('create')->assertHasNoFormErrors();
    $producto = Producto::query()->where('codigo', 'NUE-001')->sole();

    expect($producto->margen)->toBeNull()
        ->and($margenes($producto, $this->bodega))->toBe([0.16, 0.16]);

    // Lo cambia en la ficha: su bodega también.
    $editar($producto, 22);
    expect($producto->fresh()?->margen)->toBe(0.22)->and($margenes($producto, $this->bodega))->toBe([0.22, 0.22]);

    $resultados = Livewire::test(CreateCompra::class)
        ->fillForm(['proveedor_id' => $producto->proveedor_id])
        ->instance()
        ->callSchemaComponentMethod('form.lineas', 'buscarProductos', ['buscar' => 'NUE-001']);
    expect(array_column($resultados[0]['presentaciones'], 'margen'))->toBe([0.22, 0.22]);

    // Con costo y «Con %», el precio de su bodega sale con el nuevo: 960 ÷ 0.8.
    app(ActualizarPrecioProducto::class)->ejecutar($producto->fresh(), MotivoCambioPrecio::Compra, $this->encargado, costos: [presentacion($producto, 12)->id => 960.0], bodegaId: $this->bodega->id);
    $editar($producto, 20);
    expect(enBodega(presentacion($producto, 12), $this->bodega)->precio)->toBe(1200.0);

    // El que la bodega puso a mano en la caja se queda.
    app(ActualizarPrecioProducto::class)->ejecutar($producto->fresh(), MotivoCambioPrecio::Manual, $this->encargado, [presentacion($producto, 12)->id => ['margen' => 0.10]], bodegaId: $this->bodega->id);
    $editar($producto, 25);
    expect($margenes($producto, $this->bodega))->toBe([0.10, 0.25]);

    // Administración: la bodega que ya le tiene precio es responsable del suyo; la que todavía no, toma el nuevo.
    PreciosDeBodega::copiarBase($this->otra->id, [$producto->id]);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $this->actingAs($admin);
    $editar($producto, 30);
    $undoRepeaterFake();

    expect($margenes($producto, $this->bodega))->toBe([0.10, 0.25])
        ->and($margenes($producto, $this->otra))->toBe([0.30, 0.30]);
});

test('los que ya habían quedado con 0 % en la bodega toman el de su ficha, sin mover precios ni los que sí tienen costo', function (): void {
    $crear = function (string $codigo, ?float $propio): Producto {
        $producto = Producto::factory()->precio(80.0, 100.0)->create(['categoria_id' => $this->categoria->id, 'proveedor_id' => $this->categoria->proveedor_id, 'codigo' => $codigo, 'margen' => $propio]);
        PreciosDeBodega::copiarBase($this->bodega->id, [$producto->id]);

        return $producto;
    };
    $sinCosto = $crear('CERO-1', null);
    $fijo = $crear('CERO-2', 0.20);
    $conCosto = $crear('CERO-3', null);
    PrecioBodega::query()->update(['margen' => 0, 'precio_fijo' => false]);
    PrecioBodega::query()->whereIn('presentacion_id', $sinCosto->presentaciones->modelKeys())->update(['costo' => 0, 'precio' => 0]);
    PrecioBodega::query()->whereIn('presentacion_id', $fijo->presentaciones->modelKeys())->update(['precio_fijo' => true]);

    (require database_path('migrations/2026_12_31_910000_margen_en_cero_toma_el_de_la_ficha.php'))->up();

    expect(enBodega(presentacion($sinCosto), $this->bodega)->margen)->toBe(0.16)
        ->and(enBodega(presentacion($fijo), $this->bodega)->margen)->toBe(0.20)
        ->and(enBodega(presentacion($fijo), $this->bodega)->precio)->toBe(100.0)
        ->and(enBodega(presentacion($conCosto), $this->bodega)->margen)->toBe(0.0);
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
