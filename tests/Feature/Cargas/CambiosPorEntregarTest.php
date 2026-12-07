<?php

declare(strict_types=1);

use App\Domain\Cargas\CuentaCarga;
use App\Domain\Cargas\HojaDeCarga;
use App\Domain\Cargas\LiquidacionDelManifiesto;
use App\Domain\Cargas\LiquidarCarga;
use App\Domain\Devoluciones\CambiosDelCamion;
use App\Domain\Devoluciones\OrdenesDeCambio;
use App\Domain\Devoluciones\RegistrarDevolucion;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\RegistrarCompra;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Domain\Reportes\Sublista;
use App\Enums\EntregaFactura;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Enums\EstadoReposicion;
use App\Enums\Rol;
use App\Enums\TipoDevolucion;
use App\Filament\Resources\Cargas\CargaResource;
use App\Filament\Resources\Cargas\Pages\Liquidacion;
use App\Filament\Resources\Cargas\Pages\ListCargas;
use App\Filament\Resources\Cargas\Pages\ViewCarga;
use App\Filament\Resources\Pedidos\Actions\ImprimirPedidoAction;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Filament\Resources\Pedidos\Pages\ViewPedido;
use App\Models\Bodega;
use App\Models\Carga;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\Devolucion;
use App\Models\Existencia;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\MotivoDevolucion;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Reposicion;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;

/**
 * Cambios por entregar: lo que se le debe a un cliente por un cambio por
 * cambio queda Por entregar (a su nombre o, si ya se le dio con producto
 * del pedido de otro cliente, a nombre de ese otro) como orden de cambio
 * (CAM-000001). Al imprimir la orden sale de la bodega y va con el
 * manifiesto abierto de ese día (si ya se está liquidando, con el del día
 * siguiente): sale en sus hojas y, al liquidarlo, entregada o pasa al
 * manifiesto que sigue (sigue apartada, no regresa a la bodega).
 *
 * Hay 12 UN y 3 CJ12 de jabón.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->bodega = Bodega::factory()->create(['codigo' => 'COP']);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);
    $this->encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->encargado->assignRole(Rol::Bodega->value);
    $this->vendedor = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);

    $this->jabon = Producto::factory()->precio(8.0, 10.0)->create(['margen' => 0.20, 'descripcion' => 'JABON BEST 250G']);
    $this->un = presentacion($this->jabon);
    $this->cj12 = presentacion($this->jabon, 12);
    app(RegistrarCompra::class)->ejecutar($this->bodega, $this->jabon->proveedor, [
        ['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 12, 'costo' => 9.2],
        ['producto_id' => $this->jabon->id, 'presentacion_id' => $this->cj12->id, 'cantidad' => 3, 'costo' => 110.4],
    ], $this->admin);

    facturacionLista();
    Configuracion::actual()->update(['notas_credito' => false]);
});

/**
 * Un pedido de $cantidad UN de jabón de un cliente nuevo, validado e impreso.
 */
function pedidoDeCambios(object $prueba, int $cantidad, string $cliente): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $prueba->bodega->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $prueba->bodega->id, 'nombre' => $cliente])->id,
        'vendedor_id' => $prueba->vendedor->id,
        'fecha'       => now(),
    ]);
    $pedido->items()->create(['producto_id' => $prueba->jabon->id, 'presentacion_id' => $prueba->un->id, 'cantidad' => $cantidad]);
    app(ValidarDespacho::class)->ejecutar(app(RecalcularPedido::class)->ejecutar($pedido), [], $prueba->encargado);
    imprimir($pedido, $prueba->encargado);

    return $pedido->fresh() ?? $pedido;
}

/**
 * Cambio de $danadas UN dañadas del pedido, con su orden de cambio ya
 * impresa (salió de la bodega y va con el manifiesto de hoy).
 */
function cambioDe(object $prueba, Pedido $pedido, int $danadas, ?Pedido $seLeDebeA = null): Reposicion
{
    $devolucion = app(RegistrarDevolucion::class)->ejecutar($pedido, TipoDevolucion::Cambio, [$pedido->items()->sole()->id => ['danadas' => $danadas]], $prueba->encargado, seLeDebeA: $seLeDebeA);
    $cambio = $devolucion->reposicion()->firstOrFail();
    app(OrdenesDeCambio::class)->imprimir([$cambio->id], $prueba->encargado);

    return $cambio->fresh() ?? $cambio;
}

/**
 * Abre la liquidación del manifiesto del pedido.
 */
function liquidacionDe(object $prueba, Pedido $pedido): Carga
{
    return app(LiquidacionDelManifiesto::class)->preparar(Manifiesto::query()->findOrFail($pedido->manifiesto_id), $prueba->encargado);
}

test('el cambio queda por entregar a nombre del cliente; al imprimir su orden sale de la bodega y va con el manifiesto de hoy', function (): void {
    $pedido = pedidoDeCambios($this, 10, 'PULPERIA LA BENDICION');

    expect(Existencia::de($this->bodega->id, $this->un->id))->toBe(2);

    $devolucion = app(RegistrarDevolucion::class)->ejecutar($pedido, TipoDevolucion::Cambio, [$pedido->items()->sole()->id => ['buenas' => 1, 'danadas' => 2]], $this->encargado);
    $uno = $devolucion->reposicion()->firstOrFail();

    // Solo entra la buena: lo del cambio todavía no sale (su orden no se ha impreso).
    expect(Existencia::de($this->bodega->id, $this->un->id))->toBe(3)
        ->and([$uno->estado, $uno->cliente_id, $uno->pedido_id, $uno->nota, $uno->manifiesto_id])->toBe([EstadoReposicion::PorEntregar, $pedido->cliente_id, $pedido->id, null, null])
        ->and($uno->texto())->toBe('3 UN JABON BEST 250G')
        ->and([$uno->numero, $uno->estaImpresa()])->toBe([sprintf('CAM-%06d', $uno->id), false])
        ->and(OrdenesDeCambio::de($this->encargado, OrdenesDeCambio::POR_IMPRIMIR)->modelKeys())->toBe([$uno->id]);

    // Otro cambio, impreso de una vez: salen 2 de las 3 sueltas.
    $dos = cambioDe($this, $pedido, 2);

    expect(Existencia::de($this->bodega->id, $this->un->id))->toBe(1);

    // Al imprimir el primero salen 3: hay 1 suelta y se abre una CJ12. Reimprimir no vuelve a sacar.
    expect(app(OrdenesDeCambio::class)->imprimir([$uno->id], $this->encargado))->toBe([$uno->id])
        ->and(Existencia::de($this->bodega->id, $this->un->id))->toBe(10)
        ->and(Existencia::de($this->bodega->id, $this->cj12->id))->toBe(2);

    app(OrdenesDeCambio::class)->imprimir([$uno->id], $this->encargado);

    expect(Existencia::de($this->bodega->id, $this->un->id))->toBe(10)
        ->and($uno->fresh()?->impresiones)->toBe(2)
        // Van con el manifiesto de hoy (el del pedido) y quedan por entregar.
        ->and([$uno->fresh()?->manifiesto_id, $dos->manifiesto_id])->toBe([$pedido->manifiesto_id, $pedido->manifiesto_id])
        ->and(OrdenesDeCambio::de($this->encargado, OrdenesDeCambio::POR_IMPRIMIR)->exists())->toBeFalse()
        ->and(OrdenesDeCambio::de($this->encargado, OrdenesDeCambio::POR_ENTREGAR)->modelKeys())->toBe([$uno->id, $dos->id]);

    // Al abrir la liquidación del manifiesto entran, en ruta.
    $carga = liquidacionDe($this, $pedido);

    expect($carga->cambios()->pluck('estado')->all())->toBe([EntregaFactura::EnRuta, EntregaFactura::EnRuta])
        ->and([$uno->fresh()?->estado, $dos->fresh()?->estado])->toBe([EstadoReposicion::EnRuta, EstadoReposicion::EnRuta])
        ->and(OrdenesDeCambio::de($this->encargado, OrdenesDeCambio::POR_ENTREGAR)->modelKeys())->toBe([$uno->id, $dos->id]);
});

test('ya se le dio con producto del pedido de otro cliente: lo que queda por entregar es para ese otro', function (): void {
    $bendicion = pedidoDeCambios($this, 4, 'PULPERIA LA BENDICION');
    $roca = pedidoDeCambios($this, 3, 'PULPERIA LA ROCA');

    expect(RegistrarDevolucion::paraDeberle($bendicion)->pluck('id')->all())->toBe([$roca->id]);

    $cambio = cambioDe($this, $bendicion, 1, seLeDebeA: $roca);

    expect([$cambio->cliente_id, $cambio->pedido_id, $cambio->estado])->toBe([$roca->cliente_id, $roca->id, EstadoReposicion::PorEntregar])
        ->and($cambio->nota)->toBe("SE LE QUEDÓ DEBIENDO: LO DE SU PEDIDO SE LE DIO A PULPERIA LA BENDICION ({$cambio->devolucion->numero})")
        ->and($cambio->texto())->toBe('1 UN JABON BEST 250G');

    // No sirve el mismo pedido ni uno sin entregar; en un crédito no aplica.
    $pendiente = Pedido::query()->create(['bodega_id' => $this->bodega->id, 'cliente_id' => $roca->cliente_id, 'vendedor_id' => $this->vendedor->id, 'fecha' => now()]);
    $credito = app(RegistrarDevolucion::class)->ejecutar($bendicion, TipoDevolucion::Credito, [$bendicion->items()->sole()->id => ['buenas' => 1]], $this->encargado, seLeDebeA: $roca);

    expect(fn () => cambioDe($this, $bendicion, 1, seLeDebeA: $bendicion))->toThrow(ReglaNegocioException::class, 'Escoja el pedido del otro cliente')
        ->and(fn () => cambioDe($this, $bendicion, 1, seLeDebeA: $pendiente))->toThrow(ReglaNegocioException::class, 'ya entregado (impreso)')
        ->and($credito->reposicion()->exists())->toBeFalse()
        ->and(Reposicion::query()->count())->toBe(1);
});

test('liquidar: la orden entregada queda entregada y la que no se entregó pasa al manifiesto que sigue, sin regresar a la bodega', function (): void {
    $bendicion = pedidoDeCambios($this, 4, 'PULPERIA LA BENDICION');
    $roca = pedidoDeCambios($this, 3, 'PULPERIA LA ROCA');
    $nuevo = pedidoDeCambios($this, 2, 'PULPERIA EL SOL');
    $uno = cambioDe($this, $bendicion, 1);
    $dos = cambioDe($this, $roca, 2);
    $manifiesto = Manifiesto::query()->findOrFail($nuevo->manifiesto_id);

    // Salen en las sublistas del manifiesto, para cargarlas y entregarlas.
    expect(array_map(fn (array $c): array => [$c['numero'], $c['cliente'], $c['lleva']], Sublista::delManifiesto($this->encargado, $manifiesto, null)['cambios']))->toBe([
        [$uno->numero, 'PULPERIA LA BENDICION', '1 UN JABON BEST 250G'],
        [$dos->numero, 'PULPERIA LA ROCA', '2 UN JABON BEST 250G'],
    ]);

    $this->actingAs($this->encargado);
    $this->get(route('manifiestos.hoja', [$manifiesto, 'productos']))
        ->assertOk()
        ->assertSeeInOrder(['Órdenes de cambio que van', (string) $uno->numero, 'PULPERIA LA BENDICION', (string) $dos->numero, 'PULPERIA LA ROCA']);

    $carga = liquidacionDe($this, $nuevo);
    $hoja = HojaDeCarga::datos($carga->fresh() ?? $carga);

    // La hoja de la liquidación suma lo de los cambios y dice a quién se le da cada uno.
    expect($hoja['productos'])->toBe([[
        'codigo'      => $this->jabon->codigo,
        'descripcion' => 'JABON BEST 250G',
        'cajas'       => [],
        'unidades'    => 12,
        'suelta'      => 'UN',
        'regalo'      => null,
        'cambio'      => '3 UN',
    ]])
        ->and(array_map(fn (array $c): array => [$c['cliente'], $c['lleva']], $hoja['cambios']))->toBe([
            ['PULPERIA LA BENDICION', ['1 UN JABON BEST 250G']],
            ['PULPERIA LA ROCA', ['2 UN JABON BEST 250G']],
        ]);

    $antes = Existencia::de($this->bodega->id, $this->un->id);

    app(LiquidarCarga::class)->ejecutar($carga, [
        'entregas'       => [],
        'cambios'        => [$dos->id => CuentaCarga::OTRA_CARGA],
        'efectivo'       => $carga->total_carga,
        'cheques'        => [],
        'transferencias' => [],
    ], $this->encargado);

    $siguiente = Manifiesto::query()->findOrFail($dos->fresh()?->manifiesto_id);

    expect($uno->fresh()?->estado)->toBe(EstadoReposicion::Entregada)
        ->and($uno->fresh()?->entregada_at)->not->toBeNull()
        ->and($dos->fresh()?->estado)->toBe(EstadoReposicion::PorEntregar)
        ->and([$siguiente->codigo, $siguiente->fecha->toDateString(), $siguiente->estaLiquidado()])->toBe(['MAN-COP-00002', today()->toDateString(), false])
        ->and($carga->cambios()->pluck('estado')->all())->toBe([EntregaFactura::Entregada, EntregaFactura::OtraCarga])
        ->and(Existencia::de($this->bodega->id, $this->un->id))->toBe($antes)
        ->and(OrdenesDeCambio::de($this->encargado, OrdenesDeCambio::POR_ENTREGAR)->modelKeys())->toBe([$dos->id]);

    $this->get(route('cargas.imprimir', ['carga' => $carga, 'hoja' => 'liquidacion']))
        ->assertOk()
        ->assertSee('Órdenes de cambio que iban')
        ->assertSee('No se entregó: pasó al manifiesto siguiente');

    // En Pedidos → Impreso sale el manifiesto que sigue, por esa orden.
    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertSee(['Órdenes de cambio por entregar', (string) $dos->numero, 'MAN-COP-00002']);
});

test('en la ruta el dinero se devuelve en el acto con el motivo de la lista (sin "próximo viaje" ni orden de cambio); las órdenes de cambio que hay se imprimen, van con el manifiesto, salen en sus hojas y se liquidan en pantalla', function (): void {
    $bendicion = pedidoDeCambios($this, 4, 'PULPERIA LA BENDICION');
    $roca = pedidoDeCambios($this, 3, 'PULPERIA LA ROCA');
    $this->actingAs($this->encargado);
    $undoRepeaterFake = Repeater::fake();
    $aOtro = MotivoDevolucion::query()->where('codigo', 'MD-203')->sole();

    // El formulario (2026-12-07): motivo, la tabla con ¿A stock? y la nota. Ya no se pregunta qué pasó
    // ni qué se le da; "lo mismo en el próximo viaje" y "Ya se le cambió del camión" ya no existen.
    Livewire::test(ViewPedido::class, ['record' => $bendicion->getRouteKey()])
        ->mountAction('devolucion')
        ->assertMountedActionModalSee(['Motivo', '¿A stock?', 'Lo que no se marca es pérdida'])
        ->assertMountedActionModalDontSee(['Lo mismo, en el próximo viaje', 'Le faltó producto', 'Ya se le cambió del camión']);

    // A la Roca, al final, le faltó 1 (se le dio a la Bendición en un cambio y lo dañado regresó con el
    // camión: no regresa a stock, es pérdida). Se le devuelve el dinero, sin orden de cambio, y su
    // constancia (o nota) se manda a imprimir de una vez.
    Livewire::test(ViewPedido::class, ['record' => $roca->getRouteKey()])
        ->callAction('devolucion', data: [
            'motivo_devolucion_id' => $aOtro->id,
            'lineas'               => [['id' => $roca->items()->sole()->id, 'un' => 1]],
        ])
        ->assertHasNoActionErrors()
        ->assertDispatched(ImprimirPedidoAction::EVENTO)
        ->assertNotified();

    $undoRepeaterFake();
    $devuelta = Devolucion::query()->where('pedido_id', $roca->id)->sole();

    expect([$devuelta->tipo, $devuelta->items->sole()->faltante, $devuelta->items->sole()->danado, $devuelta->reposicion()->exists()])->toBe([TipoDevolucion::Credito, false, true, false])
        ->and($devuelta->total)->toBeGreaterThan(0.0)
        ->and([$devuelta->motivo_devolucion_id, $devuelta->motivo])->toBe([$aOtro->id, 'MD-203 SE LE DIO A OTRO CLIENTE'])
        ->and(Reposicion::query()->exists())->toBeFalse();

    // Una orden de cambio (las de antes y las que hace el sistema) ya impresa: va con el manifiesto de
    // hoy y queda en Impreso, por entregar (ahí se reimprime).
    $cambio = cambioDe($this, $bendicion, 1);
    $manifiesto = Manifiesto::query()->findOrFail($bendicion->manifiesto_id);

    expect([$cambio->cliente_id, $cambio->estaImpresa(), $cambio->manifiesto_id])->toBe([$bendicion->cliente_id, true, $manifiesto->id])
        ->and(OrdenesDeCambio::de($this->encargado, OrdenesDeCambio::POR_IMPRIMIR)->exists())->toBeFalse();

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertSee(['Órdenes de cambio por entregar', (string) $cambio->numero, $manifiesto->codigo])
        ->callAction('imprimirCambios', arguments: ['ids' => [$cambio->id]])
        ->assertDispatched(ImprimirPedidoAction::EVENTO)
        ->assertNotified('Orden de cambio enviada a imprimir');

    $this->get(route('cambios.imprimir', ['ids' => $cambio->id]))
        ->assertOk()
        ->assertSee('ORDEN DE CAMBIO')
        ->assertSee((string) $cambio->numero)
        ->assertSee('PULPERIA LA BENDICION')
        ->assertSee(['Va con el manifiesto', $manifiesto->codigo])
        ->assertSee('Recibió conforme');

    // Liquidar el manifiesto desde Impreso: la orden va en la liquidación y la devolución se descuenta.
    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertSee('Órdenes de cambio')
        ->callAction('liquidarManifiesto', arguments: ['manifiesto' => $manifiesto->id])
        ->assertRedirect();

    $carga = Carga::query()->where('manifiesto_id', $manifiesto->id)->sole();
    $cuenta = CuentaCarga::de($carga, [], 0.0, [], []);

    expect([$carga->renglones()->count(), $carga->cambios()->sole()->reposicion_id, $cuenta['devuelto']])->toBe([2, $cambio->id, $devuelta->total]);

    Livewire::test(ViewCarga::class, ['record' => $carga->getRouteKey()])
        ->assertOk()
        ->assertSee('Órdenes de cambio que van');

    Livewire::test(Liquidacion::class, ['record' => $carga->getRouteKey()])
        ->assertOk()
        ->assertSee('Órdenes de cambio que iban')
        ->assertSee('PULPERIA LA BENDICION')
        ->set('data.efectivo', $cuenta['debe_traer'])
        ->call('liquidar')
        ->assertHasNoFormErrors()
        ->assertRedirect(CargaResource::getUrl('view', ['record' => $carga]));

    expect($cambio->fresh()?->estado)->toBe(EstadoReposicion::Entregada);
});

test('la devolución se registra al liquidar, por factura: en Ver liquidación y en Liquidar; se descuenta de lo que debe traer y la orden de cambio que salga va con el manifiesto siguiente', function (): void {
    $bendicion = pedidoDeCambios($this, 4, 'PULPERIA LA BENDICION');
    $roca = pedidoDeCambios($this, 3, 'PULPERIA LA ROCA');
    $carga = liquidacionDe($this, $bendicion);
    $facturaDe = fn (Pedido $pedido): Factura => Factura::query()->where('pedido_id', $pedido->id)->where('estado', EstadoFactura::Vigente)->sole();
    $motivo = fn (string $codigo): int => MotivoDevolucion::query()->where('codigo', $codigo)->sole()->id;

    $this->actingAs($this->encargado);
    $undoRepeaterFake = Repeater::fake();

    // Ver liquidación: cada factura trae Devolución; solo de las facturas que lleva. Lo marcado en ¿A stock? regresa a la bodega.
    Livewire::test(ViewCarga::class, ['record' => $carga->getRouteKey()])
        ->assertSee('Devolución')
        ->assertActionVisible('devolucion', ['factura' => $facturaDe($bendicion)->id])
        ->assertActionHidden('devolucion', ['factura' => 999999])
        ->callAction('devolucion', data: [
            'motivo_devolucion_id' => $motivo('MD-301'),
            'lineas'               => [['id' => $bendicion->items()->sole()->id, 'un' => 1, 'stock' => true]],
        ], arguments: ['factura' => $facturaDe($bendicion)->id])
        ->assertHasNoActionErrors()
        ->assertNotified();

    $primera = Devolucion::query()->where('pedido_id', $bendicion->id)->sole();

    expect([$primera->carga_id, $primera->tipo, $primera->items->sole()->danado])->toBe([$carga->id, TipoDevolucion::Credito, false]);

    Livewire::test(ViewCarga::class, ['record' => $carga->getRouteKey()])
        ->assertSee('Devolución: '.$primera->numero.' · '.$primera->tipo->getLabel());

    // Una orden de cambio que se imprima mientras se liquida va con el manifiesto de mañana.
    $cambio = cambioDe($this, $bendicion, 1);
    $siguiente = Manifiesto::query()->findOrFail($cambio->manifiesto_id);

    expect([$cambio->devolucion->carga_id, $cambio->cliente_id, $cambio->estaImpresa()])->toBe([$carga->id, $bendicion->cliente_id, true])
        ->and([$siguiente->codigo, $siguiente->fecha->toDateString()])->toBe(['MAN-COP-00002', today()->addDay()->toDateString()])
        ->and(OrdenesDeCambio::de($this->encargado, OrdenesDeCambio::POR_ENTREGAR)->modelKeys())->toBe([$cambio->id]);

    // Liquidar: lo devuelto se descuenta de lo que debe traer; la orden no entra en esta liquidación.
    Livewire::test(Liquidacion::class, ['record' => $carga->getRouteKey()])
        ->assertDontSee('Órdenes de cambio que iban')
        ->callAction('devolucion', data: [
            'motivo_devolucion_id' => $motivo('MD-102'),
            'lineas'               => [['id' => $roca->items()->sole()->id, 'un' => 1]],
        ], arguments: ['factura' => $facturaDe($roca)->id])
        ->assertHasNoActionErrors()
        ->assertNotified()
        ->assertSee('Devoluciones que se descuentan');

    $undoRepeaterFake();
    $segunda = Devolucion::query()->where('pedido_id', $roca->id)->sole();

    expect([$segunda->carga_id, $segunda->tipo, $segunda->items->sole()->danado])->toBe([$carga->id, TipoDevolucion::Credito, true])
        ->and($carga->cambios()->exists())->toBeFalse()
        ->and(CuentaCarga::de($carga->fresh() ?? $carga, [], 0.0, [], [])['devuelto'])->toBe(round($primera->total + $segunda->total, 2));
});

test('en la lista de liquidaciones ya no sale Devolución: solo Liquidar (la devolución va en Ver liquidación y al liquidar)', function (): void {
    $bendicion = pedidoDeCambios($this, 4, 'PULPERIA LA BENDICION');
    $carga = liquidacionDe($this, $bendicion);

    $this->actingAs($this->encargado);

    Livewire::test(ListCargas::class)
        ->assertCanSeeTableRecords([$carga])
        ->assertActionDoesNotExist(TestAction::make('devolver')->table($carga))
        ->assertActionVisible(TestAction::make('liquidar')->table($carga));
});

test('del camión y faltante: lo que se dio del camión le faltó a otro; el faltante no regresa a la bodega ni es pérdida y al liquidar se revisa que cuadre', function (): void {
    $bendicion = pedidoDeCambios($this, 4, 'PULPERIA LA BENDICION');
    $roca = pedidoDeCambios($this, 3, 'PULPERIA LA ROCA');
    $carga = liquidacionDe($this, $bendicion);
    $registrar = app(RegistrarDevolucion::class);
    $antes = Existencia::de($this->bodega->id, $this->un->id);

    // A la Bendición le llegaron 2 dañadas y se le cambiaron con lo que llevaba el camión.
    $delCamion = $registrar->ejecutar($bendicion, TipoDevolucion::Cambio, [$bendicion->items()->sole()->id => ['danadas' => 2]], $this->encargado, delCamion: true);

    expect([$delCamion->del_camion, $delCamion->carga_id, $delCamion->reposicion()->exists()])->toBe([true, $carga->id, false])
        ->and(CambiosDelCamion::sinCuadrar($carga))->toBe([['producto' => 'JABON BEST 250G', 'dado' => 2, 'falto' => 0]]);

    $this->actingAs($this->encargado);

    Livewire::test(Liquidacion::class, ['record' => $carga->getRouteKey()])
        ->assertSee('Lo que se dio del camión en cambios no cuadra')
        ->assertSee('del camión se dieron 2 unidades en cambios y no se anotó a quién le faltó');

    // A la Roca, la última, le faltaron esas 2: se le da crédito.
    $falto = $registrar->ejecutar($roca, TipoDevolucion::Credito, [$roca->items()->sole()->id => ['faltan' => 2]], $this->encargado, falto: true);

    expect([$falto->falto, $falto->items->sole()->faltante, $falto->items->sole()->danado])->toBe([true, true, false])
        ->and(CambiosDelCamion::sinCuadrar($carga))->toBe([])
        // Ni lo dañado ni lo que le faltó regresan a la bodega.
        ->and(Existencia::de($this->bodega->id, $this->un->id))->toBe($antes)
        ->and(CuentaCarga::de($carga->fresh() ?? $carga, [], 0.0, [], [])['devuelto'])->toBe($falto->total);

    Livewire::test(Liquidacion::class, ['record' => $carga->getRouteKey()])
        ->assertDontSee('Lo que se dio del camión en cambios no cuadra');

    $this->get(route('devoluciones.imprimir', $falto))
        ->assertOk()
        ->assertSee('CONSTANCIA DE FALTANTE')
        ->assertSee('Se le dio a otro');

    // Lo que se le dio a otro solo va en un faltante; un faltante no se da del camión.
    expect(fn () => $registrar->ejecutar($roca, TipoDevolucion::Credito, [$roca->items()->sole()->id => ['faltan' => 1]], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'como faltante')
        ->and(fn () => $registrar->ejecutar($roca, TipoDevolucion::Cambio, [$roca->items()->sole()->id => ['faltan' => 1]], $this->encargado, falto: true, delCamion: true))
        ->toThrow(ReglaNegocioException::class, 'crédito o se le lleva');
});
