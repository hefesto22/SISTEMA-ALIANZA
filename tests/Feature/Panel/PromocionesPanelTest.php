<?php

declare(strict_types=1);

use App\Domain\Inventario\AjustarExistencia;
use App\Enums\Rol;
use App\Filament\Resources\Pedidos\Pages\CreatePedido;
use App\Filament\Resources\Pedidos\Pages\EditPedido;
use App\Filament\Resources\Promociones\Pages\ManagePromociones;
use App\Filament\Resources\Promociones\PromocionResource;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Municipio;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Ruta;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->bodega = Bodega::factory()->create(['codigo' => 'COP']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);

    $this->vendedor = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);

    $this->toffee = Producto::factory()->precio(20.0, 30.0)->create(['descripcion' => 'BUTTER TOFFEE 12X100G']);
    $this->nutrine = Producto::factory()->precio(20.0, 25.30)->conCaja(24)->create(['descripcion' => 'BABY NUTRINE 24X50G']);
});

test('administración crea un combo y se le genera el código', function (): void {
    $baby = Producto::factory()->precio(10.0, 18.0)->create(['descripcion' => 'BABY CREMA 12X100ML']);
    $this->actingAs($this->admin);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(ManagePromociones::class)
        ->assertOk()
        ->callAction('create', data: [
            'nombre'      => 'Toffee + Nutrine',
            'condiciones' => [
                ['producto_id' => $this->toffee->id, 'cantidad' => 2, 'presentacion_id' => caja($this->toffee)->id],
                ['producto_id' => $this->nutrine->id, 'cantidad' => 1, 'presentacion_id' => caja($this->nutrine)->id],
            ],
            'producto_beneficio_id'     => $baby->id,
            'cantidad_beneficio'        => 1,
            'beneficio_presentacion_id' => presentacion($baby)->id,
            'tipo'                      => 'mitad',
            'activa'                    => true,
            'bodegas'                   => [$this->bodega->id],
        ])
        ->assertHasNoActionErrors();

    $undoRepeaterFake();

    $promo = Promocion::query()->latest('id')->firstOrFail();

    expect($promo->bodegas->pluck('id')->all())->toBe([$this->bodega->id])
        ->and($promo->codigo)->toBe('PROMO-'.str_pad((string) $promo->id, 4, '0', STR_PAD_LEFT))
        ->and($promo->nombre)->toBe('TOFFEE + NUTRINE')
        ->and($promo->descuento_porcentaje)->toBe(50.0)
        ->and($promo->created_by)->toBe($this->admin->id)
        ->and($promo->activa)->toBeTrue()
        ->and($promo->condiciones->pluck('producto_id')->all())->toBe([$this->toffee->id, $this->nutrine->id])
        ->and($promo->condiciones->pluck('presentacion_id')->all())->toBe([caja($this->toffee)->id, caja($this->nutrine)->id])
        ->and($promo->beneficio_presentacion_id)->toBe(presentacion($baby)->id)
        ->and($promo->resumen())->toBe('Compra 2 cajas de 12 de BUTTER TOFFEE 12X100G + 1 caja de 24 de BABY NUTRINE 24X50G → 1 unidad de BABY CREMA 12X100ML a mitad de precio');
});

test('las promociones las ponen administración y el rol Promociones, en cualquier bodega; el encargado solo las ve', function (): void {
    $encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $encargado->assignRole(Rol::Bodega->value);
    // Como Sophia en Alianza: encargada de su bodega y pone las promociones de todas.
    $sophia = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $sophia->assignRole([Rol::Bodega->value, Rol::Promociones->value]);
    $oco = Bodega::factory()->create(['codigo' => 'OCO']);

    $this->actingAs($encargado);

    Livewire::test(ManagePromociones::class)
        ->assertOk()
        ->assertActionHidden('create');

    $this->actingAs($sophia);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(ManagePromociones::class)
        ->mountAction('create')
        ->assertFormFieldVisible('bodegas');

    Livewire::test(ManagePromociones::class)
        ->callAction('create', data: [
            'nombre'      => 'Toffee de Ocotepeque',
            'condiciones' => [
                ['producto_id' => $this->toffee->id, 'cantidad' => 1, 'presentacion_id' => caja($this->toffee)->id],
            ],
            'producto_beneficio_id'     => $this->nutrine->id,
            'cantidad_beneficio'        => 1,
            'beneficio_presentacion_id' => presentacion($this->nutrine)->id,
            'tipo'                      => 'gratis',
            'activa'                    => true,
            'bodegas'                   => [$oco->id],
        ])
        ->assertHasNoActionErrors();

    $undoRepeaterFake();

    $promo = Promocion::query()->latest('id')->firstOrFail();

    expect($promo->bodegas->pluck('id')->all())->toBe([$oco->id])
        ->and($sophia->can('update', $promo))->toBeTrue()
        ->and($encargado->can('create', Promocion::class))->toBeFalse()
        ->and($encargado->can('update', $promo))->toBeFalse();
});

test('se activa y desactiva con el interruptor', function (): void {
    $promo = Promocion::factory()->para($this->toffee, $this->nutrine)->create();
    $this->actingAs($this->admin);

    Livewire::test(ManagePromociones::class)
        ->call('updateTableColumnState', 'activa', (string) $promo->getKey(), false);

    expect($promo->fresh()?->activa)->toBeFalse();
});

test('el vendedor solo ve promociones cuando hay vigentes', function (): void {
    $this->actingAs($this->vendedor);

    $inactiva = Promocion::factory()->para($this->toffee, $this->nutrine)->inactiva()->create();

    expect(PromocionResource::shouldRegisterNavigation())->toBeFalse();

    $activa = Promocion::factory()->para($this->toffee, $this->nutrine, porcentaje: 50)->create();

    expect(PromocionResource::shouldRegisterNavigation())->toBeTrue();

    Livewire::test(ManagePromociones::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$activa])
        ->assertCanNotSeeTableRecords([$inactiva])
        ->assertActionHidden('create');
});

test('sin promociones la preventa se ve normal', function (): void {
    $this->actingAs($this->vendedor);

    Livewire::test(CreatePedido::class)
        ->assertOk()
        ->assertDontSee('Promociones de hoy');
});

test('la preventa muestra las promociones y el pedido sale con el descuento', function (): void {
    $promo = Promocion::factory()->para($this->toffee, $this->nutrine, porcentaje: 50)->create();
    $municipio = Municipio::factory()->create();
    $cliente = Cliente::factory()->create(['bodega_id' => $this->bodega->id, 'municipio_id' => $municipio->id]);
    Ruta::factory()->cubre($municipio)->para($this->vendedor)->create(['bodega_id' => $this->bodega->id]);
    app(AjustarExistencia::class)->ejecutar($this->bodega->id, presentacion($this->toffee), 10, $this->admin);
    app(AjustarExistencia::class)->ejecutar($this->bodega->id, presentacion($this->nutrine), 10, $this->admin);

    $this->actingAs($this->vendedor);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(CreatePedido::class)
        ->assertSee('Promociones de hoy')
        ->assertSee((string) $promo->codigo)
        ->fillForm([
            'cliente_id' => $cliente->id,
            'fecha'      => now()->toDateString(),
            'items'      => [
                ['producto_id' => $this->toffee->id, 'presentacion_id' => presentacion($this->toffee)->id, 'cantidad' => 1],
                ['producto_id' => $this->nutrine->id, 'presentacion_id' => presentacion($this->nutrine)->id, 'cantidad' => 1],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $undoRepeaterFake();

    $pedido = Pedido::query()->latest('id')->firstOrFail();

    // 30 + 25.30 = 55.30 − 12.65 (nutrine a mitad) = 42.65 + 15% ISV (4.50 + 1.90) = 49.05
    expect($pedido->subtotal)->toBe(55.3)
        ->and($pedido->descuento)->toBe(12.65)
        ->and($pedido->isv)->toBe(6.4)
        ->and($pedido->total)->toBe(49.05);
});

test('gratis: la preventa agrega el regalo sola; al editar no se ve y se acomoda con lo que se cobra', function (): void {
    Promocion::factory()->para($this->toffee, $this->nutrine)->create();
    $municipio = Municipio::factory()->create();
    $cliente = Cliente::factory()->create(['bodega_id' => $this->bodega->id, 'municipio_id' => $municipio->id]);
    Ruta::factory()->cubre($municipio)->para($this->vendedor)->create(['bodega_id' => $this->bodega->id]);

    $this->actingAs($this->vendedor);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(CreatePedido::class)
        ->fillForm([
            'cliente_id' => $cliente->id,
            'fecha'      => now()->toDateString(),
            'items'      => [
                ['producto_id' => $this->toffee->id, 'presentacion_id' => presentacion($this->toffee)->id, 'cantidad' => 1],
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $pedido = Pedido::query()->latest('id')->firstOrFail();
    $paga = $pedido->items()->where('bonificacion', false)->sole();
    $regalo = $pedido->items()->where('bonificacion', true)->sole();

    // Se cobra el toffee (30 + 4.50 ISV); el nutrine de regalo va en cero.
    expect($regalo->presentacion_id)->toBe(presentacion($this->nutrine)->id)
        ->and($regalo->cantidad)->toBe(1)
        ->and($regalo->total)->toBe(0.0)
        ->and($pedido->total)->toBe(34.5);

    // Al editar solo se ve lo que se cobra; con 3 toffee, 3 de regalo.
    Livewire::test(EditPedido::class, ['record' => $pedido->getRouteKey()])
        ->assertFormSet(['items' => [
            ['id' => $paga->id, 'producto_id' => $this->toffee->id, 'presentacion_id' => presentacion($this->toffee)->id, 'cantidad' => 1],
        ]])
        ->fillForm(['items' => [
            ['id' => $paga->id, 'producto_id' => $this->toffee->id, 'presentacion_id' => presentacion($this->toffee)->id, 'cantidad' => 3],
        ]])
        ->call('save')
        ->assertHasNoFormErrors();

    $undoRepeaterFake();

    expect($pedido->items()->count())->toBe(2)
        ->and($pedido->items()->where('bonificacion', true)->sole()->cantidad)->toBe(3)
        ->and($pedido->fresh()?->total)->toBe(103.5);
});
