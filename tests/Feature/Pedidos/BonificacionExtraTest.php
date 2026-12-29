<?php

declare(strict_types=1);

use App\Domain\Inventario\RegistrarCompra;
use App\Domain\Pedidos\BonificacionExtra;
use App\Domain\Pedidos\ValidarDespacho;
use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Filament\Resources\Pedidos\Pages\CreateBonificacionExtra;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\User;
use Database\Seeders\VendedorBonificacionesExtraHosanaSeeder;
use Database\Seeders\VendedorBonificacionesExtraSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * «Bonificación extra» (2026-12-19, pedido del cliente): lo que se regala
 * aparte de las promociones se levanta como una preventa, a nombre del
 * vendedor de bonificaciones (Usuarios), y todo sale en L 0.00.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->bodega = Bodega::factory()->create(['codigo' => 'OCO']);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);
    $this->encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->encargado->assignRole(Rol::Bodega->value);
    $this->vendedor = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);
    $this->lenin = User::factory()->create(['bodega_id' => $this->bodega->id, 'name' => 'LENIN AQUINO', 'bonificaciones_extra' => true]);
    $this->lenin->assignRole(Rol::Vendedor->value);

    // L 100 la UN, exento.
    $this->jabon = Producto::factory()->exento()->precio(80.0, 100.0)->create(['margen' => 0.20]);
    $this->un = presentacion($this->jabon);
    app(RegistrarCompra::class)->ejecutar($this->bodega, $this->jabon->proveedor, [
        ['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 50, 'costo' => 80.0],
    ], $this->admin);

    $this->cliente = Cliente::factory()->create(['bodega_id' => $this->bodega->id]);

    facturacionLista();
    Configuracion::actual()->update(['notas_credito' => false]);
});

test('va a nombre del vendedor de bonificaciones, todo en L 0.00 con el precio a la vista, y se valida como cualquier pedido', function (): void {
    $this->actingAs($this->encargado);

    expect(BonificacionExtra::vendedor()?->id)->toBe($this->lenin->id)
        ->and(BonificacionExtra::vendedor($this->vendedor->id)?->id)->toBe($this->lenin->id);

    Livewire::test(CreateBonificacionExtra::class)
        ->assertSee('Bonificación extra')
        ->fillForm([
            'cliente_id'  => $this->cliente->id,
            'vendedor_id' => $this->lenin->id,
            'fecha'       => now()->toDateString(),
            'items'       => [['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 3]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $pedido = Pedido::query()->sole();

    expect($pedido->bonificacion_extra)->toBeTrue()
        ->and($pedido->vendedor_id)->toBe($this->lenin->id)
        ->and($pedido->a_credito)->toBeFalse()
        ->and($pedido->en_bodega)->toBeFalse()
        ->and($pedido->subtotal)->toBe(300.0)
        ->and($pedido->descuento)->toBe(300.0)
        ->and($pedido->total)->toBe(0.0);

    // Al validar sigue en 0 (con los precios de hoy, igual va regalado).
    $pedido = app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);

    expect($pedido->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($pedido->total)->toBe(0.0)
        ->and($pedido->items()->sole()->descuento)->toBe(300.0);
});

test('en el formulario el total es 0 y no se ofrecen promociones', function (): void {
    $this->actingAs($this->encargado);

    $pagina = Livewire::test(CreateBonificacionExtra::class)->instance();

    /** @var array{total: float, descuentos: array<int, float>, promociones: string} $resumen */
    $resumen = $pagina->callSchemaComponentMethod('form.items', 'resumen', ['lineas' => [
        ['id' => null, 'producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 2],
    ]]);

    /** @var array{promos: list<array<string, mixed>>} $hoy */
    $hoy = $pagina->callSchemaComponentMethod('form.items', 'promocionesDeHoy', []);

    expect($resumen['total'])->toBe(0.0)
        ->and($resumen['descuentos'][$this->jabon->id])->toBe(200.0)
        ->and($resumen['promociones'])->toBe('')
        ->and($hoy['promos'])->toBe([]);
});

test('el botón «Bonificación extra» lo tienen bodega y administración; el vendedor no', function (): void {
    $this->actingAs($this->encargado);

    Livewire::test(ListPedidos::class)->assertActionVisible('bonificacionExtra');

    expect(CreateBonificacionExtra::canAccess())->toBeTrue();

    $this->actingAs($this->vendedor);

    Livewire::test(ListPedidos::class)->assertActionHidden('bonificacionExtra');

    expect(CreateBonificacionExtra::canAccess())->toBeFalse();
});

test('el seeder deja a LENIN AQUINO como vendedor de bonificaciones, sin bodega y en todas; corrido otra vez no lo repite', function (): void {
    $this->lenin->forceDelete();

    $this->seed(VendedorBonificacionesExtraSeeder::class);
    $this->seed(VendedorBonificacionesExtraSeeder::class);

    $lenin = User::query()->where('name', 'LENIN AQUINO')->sole();

    expect($lenin->codigo)->toBe('BONIF')
        ->and($lenin->bodega_id)->toBeNull()
        ->and($lenin->is_active)->toBeTrue()
        ->and($lenin->bonificaciones_extra)->toBeTrue()
        ->and($lenin->hasRole(Rol::Vendedor->value))->toBeTrue()
        ->and(BonificacionExtra::vendedor()?->id)->toBe($lenin->id);
});

test('en hosana el vendedor de bonificaciones es DISTRIBUIDORA HOSANA: el LENIN AQUINO de código BONIF se renombra y sigue siendo el mismo', function (): void {
    $this->lenin->forceDelete();
    $this->seed(VendedorBonificacionesExtraSeeder::class);
    $antes = User::query()->where('codigo', 'BONIF')->sole();

    $this->seed(VendedorBonificacionesExtraHosanaSeeder::class);
    $this->seed(VendedorBonificacionesExtraHosanaSeeder::class);

    $vendedor = User::query()->where('codigo', 'BONIF')->sole();

    expect($vendedor->id)->toBe($antes->id)
        ->and($vendedor->name)->toBe('DISTRIBUIDORA HOSANA')
        ->and(User::query()->where('name', 'LENIN AQUINO')->exists())->toBeFalse()
        ->and($vendedor->bonificaciones_extra)->toBeTrue()
        ->and($vendedor->bodega_id)->toBeNull()
        ->and(BonificacionExtra::vendedor()?->id)->toBe($vendedor->id);
});
