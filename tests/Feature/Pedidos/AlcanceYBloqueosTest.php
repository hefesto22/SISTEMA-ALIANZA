<?php

declare(strict_types=1);

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\AnularPedido;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\SalenHoy;
use App\Domain\Pedidos\ValidarDespacho;
use App\Enums\EstadoPedido;
use App\Enums\ModoImpresion;
use App\Enums\Rol;
use App\Filament\Resources\Pedidos\Actions\LineasPedido;
use App\Filament\Resources\Pedidos\Pages\CreatePedido;
use App\Filament\Resources\Pedidos\Pages\EditPedido;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Filament\Resources\Pedidos\Pages\ViewPedido;
use App\Filament\Resources\Pedidos\PedidoResource;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

/**
 * A qué bodega le toca cada pedido (la del pedido, no la que tenga hoy el
 * vendedor) y que nadie pise lo que bodega ya validó.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->bodega = Bodega::factory()->create(['codigo' => 'COP']);
    $this->otraBodega = Bodega::factory()->create(['codigo' => 'OCO']);

    $this->vendedor = User::factory()->create(['name' => 'MARIO VENDEDOR', 'bodega_id' => $this->bodega->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);

    $this->encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->encargado->assignRole(Rol::Bodega->value);

    $this->encargadoOtra = User::factory()->create(['bodega_id' => $this->otraBodega->id]);
    $this->encargadoOtra->assignRole(Rol::Bodega->value);

    $this->producto = Producto::factory()->precio(80.0, 100.0)->create();
});

/**
 * Pedido pendiente de 2 unidades (L 230 con ISV).
 */
function pedidoDeAlcance(Bodega $bodega, User $vendedor, Producto $producto): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $bodega->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $bodega->id])->id,
        'vendedor_id' => $vendedor->id,
        'fecha'       => now(),
    ]);

    $pedido->items()->create(['producto_id' => $producto->id, 'presentacion_id' => presentacion($producto)->id, 'cantidad' => 2]);

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

test('si el vendedor se pasa a otra bodega, sus pedidos se quedan con la bodega que los despacha', function (): void {
    $pedido = pedidoDeAlcance($this->bodega, $this->vendedor, $this->producto);

    $this->vendedor->update(['bodega_id' => $this->otraBodega->id]);

    expect(Pedido::query()->visiblePara($this->encargado)->pluck('id')->all())->toBe([$pedido->id])
        ->and(Pedido::query()->visiblePara($this->encargadoOtra)->count())->toBe(0)
        ->and($this->encargado->can('validar', $pedido))->toBeTrue()
        ->and($this->encargadoOtra->can('validar', $pedido))->toBeFalse()
        ->and(Pedido::query()->visiblePara($this->vendedor)->pluck('id')->all())->toBe([$pedido->id]);
});

test('el encargado solo escoge vendedores de su bodega', function (): void {
    $deOtra = User::factory()->create(['bodega_id' => $this->otraBodega->id]);
    $deOtra->assignRole(Rol::Vendedor->value);
    $cliente = Cliente::factory()->create(['bodega_id' => $this->bodega->id]);

    $this->actingAs($this->encargado);
    $undoRepeaterFake = Repeater::fake();

    $datos = fn (User $vendedor): array => [
        'cliente_id'  => $cliente->id,
        'vendedor_id' => $vendedor->id,
        'fecha'       => now()->toDateString(),
        'items'       => [
            ['producto_id' => $this->producto->id, 'presentacion_id' => presentacion($this->producto)->id, 'cantidad' => 1],
        ],
    ];

    Livewire::test(CreatePedido::class)
        ->fillForm($datos($deOtra))
        ->call('create')
        ->assertHasFormErrors(['vendedor_id']);

    expect(Pedido::query()->count())->toBe(0);

    Livewire::test(CreatePedido::class)
        ->fillForm($datos($this->vendedor))
        ->call('create')
        ->assertHasNoFormErrors();

    $undoRepeaterFake();

    expect(Pedido::query()->sole()->bodega_id)->toBe($this->bodega->id);
});

test('el pedido de un vendedor dado de baja se sigue viendo e imprimiendo con su nombre', function (): void {
    facturacionLista();

    $pedido = app(ValidarDespacho::class)->ejecutar(pedidoDeAlcance($this->bodega, $this->vendedor, $this->producto), [], $this->encargado);

    $this->vendedor->delete();

    $resultado = imprimir($pedido, $this->encargado, ModoImpresion::Originales);

    expect($resultado->facturas)->toHaveCount(1)
        ->and($pedido->fresh()?->vendedor?->name)->toBe('MARIO VENDEDOR');

    $this->actingAs($this->encargado);

    Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
        ->assertOk()
        ->assertSee('MARIO VENDEDOR');

    $this->get($resultado->url())
        ->assertOk()
        ->assertSee('MARIO VENDEDOR');
});

test('lo que bodega ya validó no se guarda desde una edición abierta antes', function (): void {
    $pedido = pedidoDeAlcance($this->bodega, $this->vendedor, $this->producto);

    $this->actingAs($this->vendedor);
    $undoRepeaterFake = Repeater::fake();

    // El vendedor abre la edición; mientras tanto bodega lo valida.
    $edicion = Livewire::test(EditPedido::class, ['record' => $pedido->getRouteKey()]);

    app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);

    // Al guardar, la página vuelve a buscar el pedido entre los suyos y ya no
    // está (validado, el vendedor ya no lo ve): no se guarda nada.
    $edicion
        ->call('save')
        ->assertNotFound();

    $undoRepeaterFake();

    $guardado = $pedido->fresh();

    expect($guardado?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($guardado?->notas)->toBeNull()
        ->and($guardado?->total)->toBe(230.0);
});

test('no se anula un pedido que bodega validó un instante antes', function (): void {
    $pedido = pedidoDeAlcance($this->bodega, $this->vendedor, $this->producto);

    // $pedido se quedó con el estado de antes (Pendiente), como la pantalla
    // de quien le dio Anular.
    app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);

    expect($pedido->estaPendiente())->toBeTrue()
        ->and(fn () => app(AnularPedido::class)->ejecutar($pedido, 'Cliente cerrado'))
        ->toThrow(ReglaNegocioException::class, 'Solo se pueden anular pedidos pendientes')
        ->and($pedido->fresh()?->estado)->toBe(EstadoPedido::PorImprimir);
});

test('el vendedor ve sus pedidos solo mientras están pendientes; ya validados solo bodega los corrige', function (): void {
    $pendiente = pedidoDeAlcance($this->bodega, $this->vendedor, $this->producto);
    $validado = app(ValidarDespacho::class)->ejecutar(pedidoDeAlcance($this->bodega, $this->vendedor, $this->producto), [], $this->encargado);
    $anulado = app(AnularPedido::class)->ejecutar(pedidoDeAlcance($this->bodega, $this->vendedor, $this->producto));

    expect(Pedido::query()->visiblePara($this->vendedor)->pluck('id')->all())->toBe([$pendiente->id])
        ->and(Pedido::query()->delAlcanceDe($this->vendedor)->count())->toBe(3)
        ->and(Pedido::query()->visiblePara($this->encargado)->count())->toBe(3)
        ->and($this->vendedor->can('view', $validado))->toBeFalse()
        ->and($this->vendedor->can('update', $validado))->toBeFalse()
        ->and($this->vendedor->can('view', $anulado))->toBeFalse()
        ->and($this->vendedor->can('update', $pendiente))->toBeTrue()
        ->and($this->vendedor->can('delete', $pendiente))->toBeTrue()
        ->and($this->encargado->can('view', $validado))->toBeTrue()
        ->and($this->encargado->can('regresarAPendiente', $validado))->toBeTrue()
        ->and($this->vendedor->can('regresarAPendiente', $validado))->toBeFalse();

    $this->actingAs($this->vendedor);

    Livewire::test(ListPedidos::class)
        ->assertCanSeeTableRecords([$pendiente])
        ->assertCanNotSeeTableRecords([$validado, $anulado])
        ->assertSee('1 pedido por validar')
        // Por día: cuántos y cuánto, al lado del día.
        ->assertSee('1 · '.lempiras((float) $pendiente->fresh()?->total))
        ->assertTableActionVisible('cambiar', $pendiente);

    // Si lo anula desde la pantalla del pedido, vuelve a la lista: ya no lo ve.
    Livewire::test(ViewPedido::class, ['record' => $pendiente->getRouteKey()])
        ->callAction('anular')
        ->assertRedirect(PedidoResource::getUrl('index'));

    expect($pendiente->fresh()?->estado)->toBe(EstadoPedido::Anulado)
        ->and(Pedido::query()->visiblePara($this->vendedor)->count())->toBe(0);

    // El pendiente que levantó ayer ya no le sale (2026-12-17: solo los del día; bodega los está validando).
    $deAyer = pedidoDeAlcance($this->bodega, $this->vendedor, $this->producto);
    $deAyer->forceFill(['created_at' => now()->subDay()])->saveQuietly();

    expect(Pedido::query()->visiblePara($this->vendedor)->count())->toBe(0)
        ->and($this->vendedor->can('update', $deAyer))->toBeFalse()
        ->and($this->encargado->can('view', $deAyer))->toBeTrue();

    // Sin pedidos: qué es esta lista y cómo tomar uno.
    Livewire::test(ListPedidos::class)
        ->assertSee('No tiene pedidos de hoy por validar')
        ->assertSee('Nueva preventa')
        ->assertSee('Ir a Clientes');
});

test('el encargado busca y agrega al validar un producto que no venía en el pedido', function (): void {
    $pedido = pedidoDeAlcance($this->bodega, $this->vendedor, $this->producto);

    // Gravado: L 30 la unidad, CJ6 = L 180. No hay en la bodega: sale 1 CJ6 (la más grande).
    $sal = Producto::factory()->precio(20.0, 30.0)->conCaja(6)->create(['descripcion' => 'ZZSAL DE MESA 6X1KG']);

    $this->actingAs($this->encargado);

    $prueba = Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
        ->mountAction('validarDespacho');

    /** @var list<array{producto_id: int, filas: list<array<string, mixed>>}> $resultados */
    $resultados = $prueba->instance()->callSchemaComponentMethod('mountedActionSchema0.items', 'buscarProductos', ['buscar' => 'zzsal']);

    expect(array_column($resultados, 'producto_id'))->toBe([$sal->id]);

    // Lo que hace el modal al tocarlo: sus filas entran al final de la lista.
    $prueba->fillForm(['items' => [...LineasPedido::datos($pedido, segunExistencia: true)['items'], ...$resultados[0]['filas']]])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $agregada = $pedido->items()->where('producto_id', $sal->id)->sole();

    // 2 × 100 = 200 (+30 ISV) y 1 caja × 180 = 180 (+27 ISV) → 437
    expect($pedido->fresh()?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($agregada->cantidad)->toBe(0)
        ->and($agregada->presentacion_id)->toBe(caja($sal)->id)
        ->and($agregada->contenido)->toBe(6)
        ->and($agregada->cantidad_despachada)->toBe(1)
        ->and($pedido->fresh()?->total)->toBe(437.0);
});

test('las preventas de hoy, bodega las ve hasta las 11:59 pm; las que escoge en «Salen hoy» y las que levanta el encargado, de una vez', function (): void {
    config(['pedidos.bodega_ve_las_del_dia_desde' => '23:59']);
    $this->travelTo(today()->setTime(10, 0));

    $humberto = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $humberto->assignRole(Rol::Vendedor->value);

    $deHoy = pedidoDeAlcance($this->bodega, $this->vendedor, $this->producto);
    $saleHoy = pedidoDeAlcance($this->bodega, $humberto, $this->producto);
    // Con fecha de ayer: el manifiesto de ayer, que bodega ya está despachando.
    $deAyer = pedidoDeAlcance($this->bodega, $this->vendedor, $this->producto);
    $deAyer->forceFill(['fecha' => today()->subDay(), 'created_at' => now()->subDay()])->saveQuietly();

    // El encargado le levanta una al vendedor (se le olvidó): la ve aunque sea de hoy.
    $this->actingAs($this->encargado);
    $porElEncargado = pedidoDeAlcance($this->bodega, $this->vendedor, $this->producto);

    // Las de hoy no las ve hasta que escoge que salen hoy (ya no depende del vendedor).
    expect($saleHoy->esVisiblePara($this->encargado))->toBeFalse()
        ->and(SalenHoy::pedidos($this->encargado)->modelKeys())->toContain($deHoy->id, $saleHoy->id);

    app(SalenHoy::class)->mandar([$saleHoy->id], $this->encargado);

    expect(Pedido::query()->visiblePara($this->encargado)->orderBy('id')->pluck('id')->all())->toBe([$saleHoy->id, $deAyer->id, $porElEncargado->id])
        ->and($deHoy->esVisiblePara($this->encargado))->toBeFalse()
        ->and($saleHoy->esVisiblePara($this->encargado))->toBeTrue()
        ->and($porElEncargado->esVisiblePara($this->encargado))->toBeTrue()
        ->and($this->encargado->can('validar', $deHoy))->toBeFalse()
        ->and($this->encargado->can('validar', $saleHoy))->toBeTrue()
        ->and(SalenHoy::pedidos($this->encargado)->modelKeys())->not->toContain($saleHoy->id)
        ->and(PedidoResource::getNavigationBadge())->toBe('3')
        ->and(Pedido::query()->visiblePara($this->vendedor)->orderBy('id')->pluck('id')->all())->toBe([$deHoy->id, $porElEncargado->id]);

    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);

    expect(Pedido::query()->visiblePara($admin)->count())->toBe(4);

    $this->travelTo(today()->setTime(23, 59));

    expect(Pedido::query()->visiblePara($this->encargado)->count())->toBe(4)
        ->and($this->encargado->can('validar', $deHoy))->toBeTrue();
});
