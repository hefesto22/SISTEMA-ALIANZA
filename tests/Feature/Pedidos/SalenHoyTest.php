<?php

declare(strict_types=1);

use App\Domain\Inventario\RegistrarCompra;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\SalenHoy;
use App\Domain\Pedidos\ValidarDespacho;
use App\Enums\AccionBitacora;
use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Filament\Resources\Cargas\Pages\Liquidacion;
use App\Filament\Resources\Cargas\Pages\ViewCarga;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Models\Bitacora;
use App\Models\Bodega;
use App\Models\Carga;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * «Salen hoy» (2026-12-19, pedido del cliente): el encargado de bodega
 * escoge lo que sale hoy en el camión (lo levantado hoy y lo atrasado, de
 * cualquier vendedor) y pasa al manifiesto que sale hoy, para liquidarlo
 * junto. Lo que no se imprimió no detiene la liquidación: pasa solo al que
 * sigue. Ya no hay "Se factura el mismo día" por vendedor.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    config(['pedidos.bodega_ve_las_del_dia_desde' => '23:59']);

    $this->hoy = today()->setTime(10, 0);
    $this->bodega = Bodega::factory()->create(['codigo' => 'COP']);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);
    $this->encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->encargado->assignRole(Rol::Bodega->value);
    $this->vendedor = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);
    $this->humberto = User::factory()->create(['bodega_id' => $this->bodega->id, 'codigo' => 'HO62']);
    $this->humberto->assignRole(Rol::Vendedor->value);

    $this->jabon = Producto::factory()->precio(8.0, 10.0)->create(['margen' => 0.20]);
    $this->un = presentacion($this->jabon);
    app(RegistrarCompra::class)->ejecutar($this->bodega, $this->jabon->proveedor, [
        ['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 100, 'costo' => 9.2],
    ], $this->admin);

    facturacionLista();
    Configuracion::actual()->update(['notas_credito' => false]);
});

/**
 * Una preventa de 2 UN de jabón de $vendedor, con la fecha de ahora (entra al manifiesto de ese día).
 */
function preventaQueSale(object $prueba, User $vendedor): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $prueba->bodega->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $prueba->bodega->id])->id,
        'vendedor_id' => $vendedor->id,
        'fecha'       => now(),
    ]);
    $pedido->items()->create(['producto_id' => $prueba->jabon->id, 'presentacion_id' => $prueba->un->id, 'cantidad' => 2]);

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

test('el encargado escoge lo que sale hoy: lo atrasado y lo de hoy pasan al manifiesto que sale hoy, con la bitácora', function (): void {
    // Antier: una preventa que se validó y no salió. Ayer: lo que sale hoy. Hoy: dos que bodega todavía no ve.
    $this->travelTo($this->hoy->copy()->subDays(2));
    $antier = preventaQueSale($this, $this->humberto);

    $this->travelTo($this->hoy->copy()->subDay());
    $ayer = preventaQueSale($this, $this->vendedor);
    app(ValidarDespacho::class)->ejecutar($antier, [], $this->encargado);

    $this->travelTo($this->hoy);
    $deHumberto = preventaQueSale($this, $this->humberto);
    $deOtro = preventaQueSale($this, $this->vendedor);

    $deAntier = Manifiesto::query()->findOrFail($antier->manifiesto_id);
    $queSale = Manifiesto::query()->findOrFail($ayer->manifiesto_id);
    $deHoy = Manifiesto::query()->findOrFail($deOtro->manifiesto_id);

    expect([$deAntier->codigo, $queSale->codigo, $deHoy->codigo])->toBe(['MAN-COP-00001', 'MAN-COP-00002', 'MAN-COP-00003'])
        ->and(Manifiesto::queSaleHoySinAbrir($this->bodega->id)?->id)->toBe($queSale->id)
        // Lo de ayer ya sale hoy: no hace falta escogerlo.
        ->and(SalenHoy::pedidos($this->encargado)->modelKeys())->toBe([$antier->id, $deHumberto->id, $deOtro->id])
        ->and($deHumberto->esVisiblePara($this->encargado))->toBeFalse();

    $mandados = app(SalenHoy::class)->mandar([$antier->id, $deHumberto->id], $this->encargado);
    $antier->refresh();
    $deHumberto->refresh();
    $deOtro->refresh();

    expect($mandados)->toBe(['pedidos' => 2, 'manifiestos' => ['MAN-COP-00002']])
        ->and([$antier->manifiesto_id, $deHumberto->manifiesto_id, $deOtro->manifiesto_id])->toBe([$queSale->id, $queSale->id, $deHoy->id])
        // Siguen como estaban. El de hoy que escogió ya lo ve bodega; el otro no.
        ->and([$antier->estado, $deHumberto->estado])->toBe([EstadoPedido::PorImprimir, EstadoPedido::Pendiente])
        ->and($deHumberto->esVisiblePara($this->encargado))->toBeTrue()
        ->and($deOtro->esVisiblePara($this->encargado))->toBeFalse()
        ->and($this->encargado->can('validar', $deHumberto))->toBeTrue()
        ->and(SalenHoy::pedidos($this->encargado)->modelKeys())->toBe([$deOtro->id])
        ->and(Bitacora::query()->where('manifiesto_id', $deAntier->id)->where('accion', AccionBitacora::PasoPedido)->pluck('detalle')->all())
        ->toBe([Bitacora::delPedido($antier).' · sale hoy con el MAN-COP-00002'])
        ->and(Bitacora::query()->where('manifiesto_id', $queSale->id)->where('accion', AccionBitacora::SaleHoy)->orderBy('id')->pluck('detalle')->all())
        ->toBe([Bitacora::delPedido($antier).' · venía del MAN-COP-00001', Bitacora::delPedido($deHumberto).' · venía del MAN-COP-00003'])
        // El de antier se quedó sin pedidos: el que sale hoy sigue siendo el de ayer.
        ->and(Manifiesto::queSaleHoySinAbrir($this->bodega->id)?->id)->toBe($queSale->id);

    // Otra vez los mismos: ya salen hoy, se saltan.
    expect(app(SalenHoy::class)->mandar([$antier->id, $deHumberto->id], $this->encargado))->toBe(['pedidos' => 0, 'manifiestos' => []]);
});

test('si no hay uno de antes abierto, lo de hoy que se escoge sale con el de hoy: solo se anota y bodega lo ve', function (): void {
    $this->travelTo($this->hoy);
    $deHoy = preventaQueSale($this, $this->humberto);

    expect(Manifiesto::queSaleHoySinAbrir($this->bodega->id)?->id)->toBe($deHoy->manifiesto_id)
        ->and(SalenHoy::pedidos($this->encargado)->modelKeys())->toBe([$deHoy->id]);

    expect(app(SalenHoy::class)->mandar([$deHoy->id], $this->encargado))->toBe(['pedidos' => 1, 'manifiestos' => ['MAN-COP-00001']])
        ->and($deHoy->fresh()?->manifiesto_id)->toBe($deHoy->manifiesto_id)
        ->and(($deHoy->fresh() ?? $deHoy)->esVisiblePara($this->encargado))->toBeTrue()
        ->and(Bitacora::query()->where('pedido_id', $deHoy->id)->where('accion', AccionBitacora::SaleHoy)->value('detalle'))->toBe(Bitacora::delPedido($deHoy))
        ->and(SalenHoy::pedidos($this->encargado))->toBeEmpty();
});

test('«Salen hoy» en Pedidos (solo en Impreso): el encargado marca los atrasados y los de hoy; si no queda nada, el botón no sale; el vendedor no lo tiene', function (): void {
    $this->travelTo($this->hoy->copy()->subDays(2));
    $antier = preventaQueSale($this, $this->humberto);
    $this->travelTo($this->hoy->copy()->subDay());
    $ayer = preventaQueSale($this, $this->vendedor);
    $this->travelTo($this->hoy);
    $deHoy = preventaQueSale($this, $this->humberto);
    $this->actingAs($this->encargado);

    // En Pendiente y Validado ya no sale: solo en Impreso.
    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Pendiente->value)
        ->assertActionHidden('salenHoy')
        ->set('activeTab', EstadoPedido::PorImprimir->value)
        ->assertActionHidden('salenHoy');

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertActionVisible('salenHoy')
        ->mountAction('salenHoy')
        ->assertMountedActionModalSee(['¿Qué sale hoy?', 'MAN-COP-00002', 'Atrasados', 'Levantadas hoy', (string) $antier->numero, (string) $deHoy->numero])
        ->fillForm(['atrasados' => [$antier->id], 'de_hoy' => [$deHoy->id]])
        ->callMountedAction()
        ->assertNotified('2 pedidos salen hoy: van en el MAN-COP-00002.');

    expect([$antier->fresh()?->manifiesto_id, $deHoy->fresh()?->manifiesto_id])->toBe([$ayer->manifiesto_id, $ayer->manifiesto_id]);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertActionHidden('salenHoy');

    $this->actingAs($this->vendedor);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertActionHidden('salenHoy');
});

test('al liquidar el manifiesto, lo que no se imprimió no lo detiene: pasa solo al que sigue, con la bitácora y el aviso', function (): void {
    // Ayer: tres preventas. Hoy se imprime una, otra se valida y no se imprime, y la tercera ni se valida.
    $this->travelTo($this->hoy->copy()->subDay());
    $impreso = preventaQueSale($this, $this->vendedor);
    $validado = preventaQueSale($this, $this->vendedor);
    $pendiente = preventaQueSale($this, $this->humberto);

    $this->travelTo($this->hoy->copy()->setTime(15, 0));
    app(ValidarDespacho::class)->ejecutar($impreso, [], $this->encargado);
    app(ValidarDespacho::class)->ejecutar($validado, [], $this->encargado);
    imprimir($impreso, $this->encargado);
    $manifiesto = Manifiesto::query()->findOrFail($impreso->manifiesto_id);
    $this->actingAs($this->encargado);

    // El cuadro lo dice, pero Liquidar abre la liquidación.
    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertSee(['MAN-COP-00001', '2 pedidos sin imprimir'])
        ->callAction('liquidarManifiesto', arguments: ['manifiesto' => $manifiesto->id])
        ->assertRedirect();

    $carga = Carga::query()->where('manifiesto_id', $manifiesto->id)->sole();

    Livewire::test(ViewCarga::class, ['record' => $carga->getRouteKey()])
        ->assertSee(['2 pedidos de este manifiesto sin imprimir', 'pasan solos al manifiesto que sigue']);

    Livewire::test(Liquidacion::class, ['record' => $carga->getRouteKey()])
        ->set('data.efectivo', $carga->total_carga)
        ->call('liquidar')
        ->assertHasNoFormErrors()
        ->assertNotified('MAN-COP-00001 liquidado: cuadra');

    $validado->refresh();
    $pendiente->refresh();
    $siguiente = Manifiesto::query()->findOrFail($validado->manifiesto_id);

    expect($manifiesto->fresh()?->liquidado_at)->not->toBeNull()
        ->and([$siguiente->codigo, $siguiente->fecha->isToday(), $siguiente->estaLiquidado()])->toBe(['MAN-COP-00002', true, false])
        ->and($pendiente->manifiesto_id)->toBe($siguiente->id)
        ->and([$validado->estado, $pendiente->estado])->toBe([EstadoPedido::PorImprimir, EstadoPedido::Pendiente])
        ->and(Bitacora::query()->where('manifiesto_id', $manifiesto->id)->where('accion', AccionBitacora::PasoPedido)->orderBy('id')->pluck('detalle')->all())
        ->toBe([Bitacora::delPedido($validado).' · no se imprimió: pasa al MAN-COP-00002', Bitacora::delPedido($pendiente).' · no se imprimió: pasa al MAN-COP-00002'])
        ->and(Bitacora::query()->where('manifiesto_id', $siguiente->id)->where('accion', AccionBitacora::LlegoPedido)->count())->toBe(2)
        // Mañana es el que sale.
        ->and(Manifiesto::queSaleHoySinAbrir($this->bodega->id)?->id)->toBe($siguiente->id);
});
