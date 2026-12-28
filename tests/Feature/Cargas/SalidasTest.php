<?php

declare(strict_types=1);

use App\Domain\Cargas\LiquidacionDelManifiesto;
use App\Domain\Cargas\LiquidarCarga;
use App\Domain\Cargas\Salidas;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\RegistrarCompra;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Enums\AccionBitacora;
use App\Enums\EntregaFactura;
use App\Enums\EstadoCarga;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Enums\FormatoFactura;
use App\Enums\Rol;
use App\Filament\Resources\Cargas\Pages\Liquidacion;
use App\Filament\Resources\Pedidos\Actions\ReimprimirAction;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Models\Bitacora;
use App\Models\Bodega;
use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Salidas (2026-12-19, pedido del cliente): desde Impreso se escogen las
 * facturas impresas que van en el camión (de uno o varios manifiestos) y
 * eso se liquida aparte, con su propio cuadre, su tabulado y su hoja de
 * cobro.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    $this->travelTo(today()->setTime(9, 0));

    $this->bodega = Bodega::factory()->create(['codigo' => 'COP']);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);
    $this->encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->encargado->assignRole(Rol::Bodega->value);
    $this->vendedor = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);

    $this->jabon = Producto::factory()->precio(8.0, 10.0)->create(['margen' => 0.20]);
    $this->un = presentacion($this->jabon);
    app(RegistrarCompra::class)->ejecutar($this->bodega, $this->jabon->proveedor, [
        ['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 100, 'costo' => 9.2],
    ], $this->admin);

    facturacionLista();
    Configuracion::actual()->update(['notas_credito' => false]);
});

/**
 * Una preventa de $cantidad UN de jabón, validada e impresa (con la fecha de ahora: entra al manifiesto de ese día).
 */
function impresoParaSalida(object $prueba, int $cantidad): Factura
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $prueba->bodega->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $prueba->bodega->id])->id,
        'vendedor_id' => $prueba->vendedor->id,
        'fecha'       => now(),
    ]);
    $pedido->items()->create(['producto_id' => $prueba->jabon->id, 'presentacion_id' => $prueba->un->id, 'cantidad' => $cantidad]);
    app(RecalcularPedido::class)->ejecutar($pedido);
    app(ValidarDespacho::class)->ejecutar($pedido, [], $prueba->encargado);
    imprimir($pedido, $prueba->encargado);

    return Factura::query()->where('pedido_id', $pedido->id)->where('estado', EstadoFactura::Vigente)->sole();
}

test('una salida lleva facturas de dos manifiestos; al liquidarla se entregan y el manifiesto que ya no tiene nada se cierra', function (): void {
    $this->travelTo(today()->subDay()->setTime(9, 0));
    $ayer1 = impresoParaSalida($this, 2);
    $ayer2 = impresoParaSalida($this, 3);
    $this->travelTo(today()->addDay()->setTime(9, 0));
    $hoy = impresoParaSalida($this, 1);

    $generalDeAyer = Carga::query()->where('manifiesto_id', $ayer1->manifiesto_id)->whereNull('vendedor_id')->sole();

    expect($ayer1->manifiesto_id)->not->toBe($hoy->manifiesto_id)
        ->and(Salidas::candidatas($this->bodega->id)->orderBy('facturas.id')->pluck('facturas.id')->all())->toBe([$ayer1->id, $ayer2->id, $hoy->id]);

    $salida = app(Salidas::class)->crear($this->encargado, $this->bodega->id, [$ayer1->id, $hoy->id]);

    // Salen de la liquidación de su manifiesto; la del de hoy, que se quedó sin nada y nadie empezó, se borra.
    expect($salida->nombre())->toBe('SAL-COP-0001')
        ->and(Salidas::idsDe($salida))->toBe([$ayer1->id, $hoy->id])
        ->and($salida->fresh()?->total_carga)->toBe(round($ayer1->total + $hoy->total, 2))
        ->and($generalDeAyer->renglones()->pluck('factura_id')->all())->toBe([$ayer2->id])
        ->and(Carga::query()->where('manifiesto_id', $hoy->manifiesto_id)->exists())->toBeFalse()
        ->and(Salidas::candidatas($this->bodega->id)->pluck('facturas.id')->all())->toBe([$ayer2->id])
        ->and(Salidas::manifiestosDe($salida))->toBe([$ayer1->manifiesto_id => 1, $hoy->manifiesto_id => 1])
        ->and(Bitacora::query()->where('manifiesto_id', $hoy->manifiesto_id)->where('accion', AccionBitacora::Salio)->value('detalle'))->toBe('SAL-COP-0001 · 1 factura');

    // La general del manifiesto ya no se la vuelve a llevar.
    app(LiquidacionDelManifiesto::class)->abrirAlImprimir((int) $ayer1->manifiesto_id);

    expect($generalDeAyer->renglones()->pluck('factura_id')->all())->toBe([$ayer2->id]);

    // Mientras la salida va en ruta, el resto del manifiesto de ayer no se liquida: no se cierra con facturas afuera.
    $restoDeAyer = ['entregas' => [], 'efectivo' => round($ayer2->total, 2), 'cheques' => [], 'transferencias' => []];

    expect(fn () => app(LiquidarCarga::class)->ejecutar($generalDeAyer->fresh() ?? $generalDeAyer, $restoDeAyer, $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'van en la salida SAL-COP-0001');

    // Se liquida aparte, con su propio cuadre.
    app(LiquidacionDelManifiesto::class)->sincronizar($salida, $this->encargado);
    $liquidada = app(LiquidarCarga::class)->ejecutar($salida->fresh() ?? $salida, [
        'entregas'       => [],
        'efectivo'       => round($ayer1->total + $hoy->total, 2),
        'cheques'        => [],
        'transferencias' => [],
    ], $this->encargado);

    expect($liquidada->estado)->toBe(EstadoCarga::Liquidada)
        ->and(CargaFactura::query()->where('carga_id', $salida->id)->where('estado', '!=', EntregaFactura::Entregada->value)->exists())->toBeFalse()
        ->and(LiquidacionDelManifiesto::porLiquidar($this->bodega->id)->pluck('facturas.id')->all())->toBe([$ayer2->id])
        // El de hoy ya no tiene nada que liquidar: se cierra solo. El de ayer todavía tiene una.
        ->and(Manifiesto::query()->findOrFail($hoy->manifiesto_id)->estaLiquidado())->toBeTrue()
        ->and(Manifiesto::query()->findOrFail($ayer1->manifiesto_id)->estaLiquidado())->toBeFalse()
        ->and(Bitacora::query()->where('manifiesto_id', $ayer1->manifiesto_id)->where('accion', AccionBitacora::LiquidoSalida)->exists())->toBeTrue();

    // Ya liquidada la salida, se liquida el resto y el de ayer, sin nada afuera, queda cerrado.
    app(LiquidarCarga::class)->ejecutar($generalDeAyer->fresh() ?? $generalDeAyer, $restoDeAyer, $this->encargado);

    expect(Manifiesto::query()->findOrFail($ayer1->manifiesto_id)->estaLiquidado())->toBeTrue()
        ->and(LiquidacionDelManifiesto::porLiquidar($this->bodega->id)->exists())->toBeFalse();
});

test('cambiar facturas: entran las nuevas y las que se desmarcan regresan a su manifiesto; sin ninguna, la salida se quita', function (): void {
    $uno = impresoParaSalida($this, 1);
    $dos = impresoParaSalida($this, 2);
    $tres = impresoParaSalida($this, 3);

    $salida = app(Salidas::class)->crear($this->encargado, $this->bodega->id, [$uno->id, $dos->id]);
    $cambio = app(Salidas::class)->cambiar($salida, $this->encargado, [$uno->id, $tres->id]);
    $general = Carga::query()->where('manifiesto_id', $uno->manifiesto_id)->whereNull('vendedor_id')->sole();

    expect($cambio)->toBe(['entran' => 1, 'salen' => 1, 'borrada' => false])
        ->and(Salidas::idsDe($salida))->toBe([$uno->id, $tres->id])
        ->and($general->renglones()->pluck('factura_id')->all())->toBe([$dos->id]);

    // Otra salida no puede llevar las que ya van en esta.
    expect(fn () => app(Salidas::class)->crear($this->encargado, $this->bodega->id, [$uno->id]))
        ->toThrow(ReglaNegocioException::class, 'ya no puede salir');

    expect(app(Salidas::class)->cambiar($salida, $this->encargado, []))->toBe(['entran' => 0, 'salen' => 2, 'borrada' => true])
        ->and(Carga::query()->whereKey($salida->id)->exists())->toBeFalse()
        // renglones() ya viene en el orden en que entraron: se compara sin importar el orden.
        ->and($general->renglones()->pluck('factura_id')->sort()->values()->all())->toBe([$uno->id, $dos->id, $tres->id]);
});

test('en Impreso: Nueva salida, la tarjeta en ruta, sus hojas (tabulado y sublista de facturas) y la pantalla de liquidar', function (): void {
    $uno = impresoParaSalida($this, 2);
    impresoParaSalida($this, 1);
    $this->actingAs($this->encargado);

    // Antes de crearla se ve el tabulado de lo marcado.
    $this->get(route('salidas.vista-previa', ['facturas' => (string) $uno->id, 'hoja' => 'productos', 'embebido' => 1]))
        ->assertOk()
        ->assertSee('Tabulado de productos')
        ->assertSee('Vista previa')
        ->assertSee($this->jabon->descripcion);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Pendiente->value)
        ->assertActionHidden('nuevaSalida')
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertActionVisible('nuevaSalida')
        ->callAction('nuevaSalida', data: ['facturas' => [$uno->id]])
        ->assertHasNoActionErrors()
        ->assertSee('Salidas en ruta')
        ->assertSee('SAL-COP-0001');

    $salida = Carga::query()->whereNotNull('salida')->sole();

    expect(Salidas::idsDe($salida))->toBe([$uno->id]);

    $this->get(route('cargas.imprimir', ['carga' => $salida, 'hoja' => 'productos']))
        ->assertOk()
        ->assertSee('Tabulado de productos')
        ->assertSee('SAL-COP-0001')
        ->assertSee($this->jabon->descripcion);

    $this->get(route('cargas.imprimir', ['carga' => $salida, 'hoja' => 'facturas']))
        ->assertOk()
        ->assertSee('Sublista de facturas');

    $this->get(route('cargas.imprimir', ['carga' => $salida, 'hoja' => 'cobro']))
        ->assertOk()
        ->assertSee('Hoja de cobro');

    // El tabulado es solo de las salidas: la liquidación de un manifiesto usa las hojas del manifiesto.
    $general = Carga::query()->whereNull('salida')->whereNotNull('manifiesto_id')->sole();
    $this->get(route('cargas.imprimir', ['carga' => $general, 'hoja' => 'productos']))->assertNotFound();

    Livewire::test(Liquidacion::class, ['record' => $salida->getRouteKey()])
        ->assertOk()
        ->assertSee('Liquidar salida SAL-COP-0001');

    // El vendedor no ve la vista previa.
    $this->actingAs($this->vendedor)
        ->get(route('salidas.vista-previa', ['facturas' => (string) $uno->id]))
        ->assertForbidden();
});

test('«Imprimir facturas» de una salida: solo sus facturas, con vista previa; salen como copia las marcadas', function (): void {
    $va = impresoParaSalida($this, 2);
    $noVa = impresoParaSalida($this, 1);
    $salida = app(Salidas::class)->crear($this->encargado, $this->bodega->id, [$va->id]);
    $impresiones = fn (Factura $factura): int => (int) Pedido::query()->whereKey($factura->pedido_id)->value('impresiones');
    $antes = [$impresiones($va), $impresiones($noVa)];

    $this->actingAs($this->encargado);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertSee('Imprimir facturas')
        ->mountAction('imprimirSalida', ['salida' => $salida->id])
        ->assertMountedActionModalSee(['Imprimir facturas · '.$salida->nombre(), '1 factura', $va->numero])
        ->assertMountedActionModalDontSee($noVa->numero)
        // La que no va en la salida no sale aunque llegue marcada.
        ->setActionData([ReimprimirAction::MARCADOS => [$va->pedido_id, $noVa->pedido_id], ReimprimirAction::PAPEL => FormatoFactura::Carta->value])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect([$impresiones($va), $impresiones($noVa)])->toBe([$antes[0] + 1, $antes[1]]);

    // El vendedor no la ve.
    $this->actingAs($this->vendedor);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertActionHidden('imprimirSalida');
});
