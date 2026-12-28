<?php

declare(strict_types=1);

use App\Domain\Cargas\CuentaCarga;
use App\Domain\Cargas\LiquidacionDelManifiesto;
use App\Domain\Cargas\LiquidarCarga;
use App\Domain\Creditos\AnularAbono;
use App\Domain\Creditos\CambiarCondicion;
use App\Domain\Creditos\CuentaDelCliente;
use App\Domain\Creditos\RegistrarAbono;
use App\Domain\Devoluciones\RegistrarDevolucion;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\RegistrarCompra;
use App\Domain\Pedidos\CorregirPedido;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Enums\FormaDePago;
use App\Enums\FormatoFactura;
use App\Enums\Rol;
use App\Enums\TipoDevolucion;
use App\Filament\Pages\CuentasPorCobrar;
use App\Filament\Resources\Pedidos\Pages\CreatePedido;
use App\Filament\Resources\Pedidos\Pages\ViewPedido;
use App\Models\Abono;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\Factura;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Ventas a crédito: 30 días de plazo (sin marcar, al contado). Al cliente
 * que debe, o que tiene otro pedido a crédito sin facturar, solo se le vende
 * al contado hasta que termine de pagar; los abonos se anotan en Cuentas por cobrar y
 * se aplican de la factura más vieja a la más nueva. En la carga, lo de
 * crédito no se cobra.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    $this->travelTo(now()->setDate(2026, 11, 10)->setTime(9, 0));

    $this->bodega = Bodega::factory()->create(['codigo' => 'COP']);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);
    $this->encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->encargado->assignRole(Rol::Bodega->value);
    $this->vendedor = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);

    // L 100 la UN, exento.
    $this->jabon = Producto::factory()->exento()->precio(80.0, 100.0)->create(['margen' => 0.20]);
    $this->un = presentacion($this->jabon);
    app(RegistrarCompra::class)->ejecutar($this->bodega, $this->jabon->proveedor, [
        ['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 200, 'costo' => 80.0],
    ], $this->admin);

    $this->cliente = Cliente::factory()->create(['bodega_id' => $this->bodega->id, 'nombre' => 'PULPERIA LA FE']);

    facturacionLista();
    Configuracion::actual()->update(['notas_credito' => false]);
});

/**
 * Un pedido pendiente de $cantidad UN de jabón.
 */
function pedidoDeCredito(object $prueba, Cliente $cliente, int $cantidad, bool $aCredito = true): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $prueba->bodega->id,
        'cliente_id'  => $cliente->id,
        'vendedor_id' => $prueba->vendedor->id,
        'fecha'       => now(),
        'a_credito'   => $aCredito,
    ]);
    $pedido->items()->create(['producto_id' => $prueba->jabon->id, 'presentacion_id' => $prueba->un->id, 'cantidad' => $cantidad]);

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

/**
 * Validado e impreso (con su factura).
 */
function vendidoACredito(object $prueba, Cliente $cliente, int $cantidad, bool $aCredito = true): Pedido
{
    $pedido = pedidoDeCredito($prueba, $cliente, $cantidad, $aCredito);
    app(ValidarDespacho::class)->ejecutar($pedido, [], $prueba->encargado);
    imprimir($pedido, $prueba->encargado);

    return $pedido->fresh();
}

function facturaACreditoDe(Pedido $pedido): Factura
{
    return Factura::query()->where('pedido_id', $pedido->id)->where('estado', EstadoFactura::Vigente)->sole();
}

test('sin marcar es al contado; a crédito la factura vence a los 30 días y el cliente queda debiendo', function (): void {
    $contado = vendidoACredito($this, $this->cliente, 2, aCredito: false);

    expect($contado->a_credito)->toBeFalse()
        ->and(facturaACreditoDe($contado)->a_credito)->toBeFalse()
        ->and(facturaACreditoDe($contado)->vence_el)->toBeNull()
        ->and(CuentaDelCliente::saldo($this->cliente->id))->toBe(0.0)
        ->and(CuentaDelCliente::impedimento($this->cliente->id))->toBeNull();

    $pedido = pedidoDeCredito($this, $this->cliente, 3);
    app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);
    $resultado = imprimir($pedido, $this->encargado);
    $factura = facturaACreditoDe($pedido);

    expect($factura->a_credito)->toBeTrue()
        ->and($factura->vence_el?->toDateString())->toBe('2026-12-10')
        ->and(CuentaDelCliente::saldo($this->cliente->id))->toBe(300.0);

    $this->actingAs($this->encargado)
        ->get($resultado->url(FormatoFactura::Carta))
        ->assertOk()
        ->assertSee('CRÉDITO 30 DÍAS')
        ->assertSee('Vence: 10/12/2026');
});

test('al que debe solo al contado: el de contado se toma y se valida; a crédito no (ni nuevo, ni validarlo, ni pasarlo)', function (): void {
    $antes = pedidoDeCredito($this, $this->cliente, 1, aCredito: false);
    $credito = vendidoACredito($this, $this->cliente, 3);

    $impedimento = CuentaDelCliente::impedimento($this->cliente->id);

    expect($impedimento)->toContain('PULPERIA LA FE debe')
        ->toContain(facturaACreditoDe($credito)->numero)
        ->toContain('vence el 10/12/2026')
        ->toContain('al contado sí se le vende')
        ->and(CuentaDelCliente::impedimento($this->cliente->id, aCredito: false))->toBeNull()
        ->and(fn () => app(CambiarCondicion::class)->ejecutar($antes, true))
        ->toThrow(ReglaNegocioException::class, 'A crédito no se le puede dar hasta que termine de pagar');

    // El de contado sí se valida.
    app(ValidarDespacho::class)->ejecutar($antes->fresh(), [], $this->encargado);

    expect($antes->fresh()->estado)->toBe(EstadoPedido::PorImprimir);

    // Pasarlo a crédito en el modal de Validar, no: queda pendiente y al contado.
    $otro = pedidoDeCredito($this, $this->cliente, 1, aCredito: false);

    expect(fn () => app(ValidarDespacho::class)->ejecutar($otro, [], $this->encargado, aCredito: true))
        ->toThrow(ReglaNegocioException::class, 'A crédito no se le puede dar')
        ->and($otro->fresh()->estado)->toBe(EstadoPedido::Pendiente)
        ->and($otro->fresh()->a_credito)->toBeFalse();

    $this->actingAs($this->encargado);

    // Nuevo a crédito no se guarda.
    Livewire::test(CreatePedido::class)
        ->fillForm([
            'cliente_id'  => $this->cliente->id,
            'vendedor_id' => $this->vendedor->id,
            'fecha'       => now()->toDateString(),
            'a_credito'   => true,
            'items'       => [['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 1]],
        ])
        ->assertSee('A crédito no se le puede dar hasta que termine de pagar')
        ->call('create')
        ->assertHasFormErrors(['cliente_id']);

    // Al contado sí, con el aviso.
    Livewire::test(CreatePedido::class)
        ->fillForm([
            'cliente_id'  => $this->cliente->id,
            'vendedor_id' => $this->vendedor->id,
            'fecha'       => now()->toDateString(),
            'a_credito'   => false,
            'items'       => [['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 1]],
        ])
        ->assertSee('Solo al contado.')
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Pedido::query()->count())->toBe(4)
        ->and(Pedido::query()->latest('id')->first()?->a_credito)->toBeFalse();
});

test('un pedido a crédito sin facturar no deja tomar otro a crédito (al contado sí); ese mismo sí se valida y se puede pasar a contado', function (): void {
    $pedido = pedidoDeCredito($this, $this->cliente, 2);

    expect(CuentaDelCliente::impedimento($this->cliente->id))->toContain("el pedido {$pedido->numero} a crédito sin facturar")
        ->and(CuentaDelCliente::impedimento($this->cliente->id, $pedido->id))->toBeNull()
        ->and(CuentaDelCliente::impedimento($this->cliente->id, aCredito: false))->toBeNull();

    $this->actingAs($this->encargado);

    Livewire::test(CreatePedido::class)
        ->fillForm([
            'cliente_id'  => $this->cliente->id,
            'vendedor_id' => $this->vendedor->id,
            'fecha'       => now()->toDateString(),
            'a_credito'   => true,
            'items'       => [['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 1]],
        ])
        ->call('create')
        ->assertHasFormErrors(['cliente_id']);

    Livewire::test(CreatePedido::class)
        ->fillForm([
            'cliente_id'  => $this->cliente->id,
            'vendedor_id' => $this->vendedor->id,
            'fecha'       => now()->toDateString(),
            'a_credito'   => false,
            'items'       => [['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 1]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Pedido::query()->count())->toBe(2);

    // Bodega lo pasa a contado desde el pedido: ya se le puede tomar otro.
    Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
        ->assertActionVisible('condicionDePago')
        ->callAction('condicionDePago');

    expect($pedido->fresh()->a_credito)->toBeFalse()
        ->and(CuentaDelCliente::impedimento($this->cliente->id))->toBeNull();

    // Y otra vez a crédito; validarlo no lo bloquea (no debe nada todavía).
    app(CambiarCondicion::class)->ejecutar($pedido, true);
    app(ValidarDespacho::class)->ejecutar($pedido->fresh(), [], $this->encargado);

    expect($pedido->fresh()->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($pedido->fresh()->a_credito)->toBeTrue();

    // Ya impreso, la condición no se cambia.
    imprimir($pedido->fresh(), $this->encargado);

    expect(fn () => app(CambiarCondicion::class)->ejecutar($pedido->fresh(), false))
        ->toThrow(ReglaNegocioException::class, 'antes de imprimir');
});

test('en Validar viene contado o crédito como lo marcó el vendedor y bodega lo cambia ahí; validado, con Pasar a contado; ya impreso no', function (): void {
    $pedido = pedidoDeCredito($this, $this->cliente, 2, aCredito: false);

    $this->actingAs($this->encargado);

    // Al validar, bodega lo pasa a crédito en el mismo modal (el botón manda 0 / 1).
    Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
        ->callAction('validarDespacho', data: ['a_credito' => 1])
        ->assertHasNoActionErrors();

    expect($pedido->fresh()->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($pedido->fresh()->a_credito)->toBeTrue();

    // Validado (ya no sale Corregir, 2026-12-28), con «Pasar a contado»: sigue igual y sin corregido.
    Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
        ->assertActionHidden('corregir')
        ->callAction('condicionDePago')
        ->assertHasNoActionErrors();

    expect($pedido->fresh()->a_credito)->toBeFalse()
        ->and($pedido->fresh()->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($pedido->fresh()->corregido_at)->toBeNull();

    // Ya impreso, la condición no se cambia (tampoco corrigiendo).
    imprimir($pedido->fresh(), $this->encargado);

    expect($this->encargado->can('cambiarCondicion', $pedido->fresh()))->toBeFalse();

    expect(fn () => app(CorregirPedido::class)->ejecutar($pedido->fresh(), [], $this->encargado, 'se equivocó', aCredito: true))
        ->toThrow(ReglaNegocioException::class, 'antes de imprimir');

    expect($pedido->fresh()->a_credito)->toBeFalse();
});

test('el crédito se crea en el formulario: el vendedor lo marca y sin marcar queda al contado', function (): void {
    $this->actingAs($this->encargado);

    Livewire::test(CreatePedido::class)
        ->fillForm([
            'cliente_id'  => $this->cliente->id,
            'vendedor_id' => $this->vendedor->id,
            'fecha'       => now()->toDateString(),
            'a_credito'   => true,
            'items'       => [['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 2]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $otro = Cliente::factory()->create(['bodega_id' => $this->bodega->id]);

    Livewire::test(CreatePedido::class)
        ->fillForm([
            'cliente_id'  => $otro->id,
            'vendedor_id' => $this->vendedor->id,
            'fecha'       => now()->toDateString(),
            'items'       => [['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 1]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Pedido::query()->orderBy('id')->pluck('a_credito')->all())->toBe([true, false]);
});

test('abonos: hasta lo que debe, el cheque lleva número; al terminar de pagar se le vende y anular lo hace deber otra vez', function (): void {
    vendidoACredito($this, $this->cliente, 3);
    $abonar = app(RegistrarAbono::class);

    expect(fn () => $abonar->ejecutar($this->cliente, ['monto' => 0, 'forma' => 'efectivo'], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'mayor que cero')
        ->and(fn () => $abonar->ejecutar($this->cliente, ['monto' => 300.01, 'forma' => 'efectivo'], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'más de lo que debe')
        ->and(fn () => $abonar->ejecutar($this->cliente, ['monto' => 50, 'forma' => 'cheque'], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'número del cheque')
        ->and(fn () => $abonar->ejecutar($this->cliente, ['monto' => 50, 'forma' => 'efectivo', 'fecha' => '2026-11-11'], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'no ha llegado');

    $primero = $abonar->ejecutar($this->cliente, ['monto' => 120, 'forma' => FormaDePago::Cheque, 'banco' => 'bac', 'referencia' => 'ch-001'], $this->encargado);

    expect($primero->fresh()->numero)->toBe('ABO-'.str_pad((string) $primero->id, 6, '0', STR_PAD_LEFT))
        ->and([$primero->banco, $primero->referencia, $primero->bodega_id])->toBe(['BAC', 'CH-001', $this->bodega->id])
        ->and(CuentaDelCliente::saldo($this->cliente->id))->toBe(180.0)
        ->and(CuentaDelCliente::impedimento($this->cliente->id))->toContain('debe '.lempiras(180));

    $resto = $abonar->ejecutar($this->cliente, ['monto' => 180, 'forma' => 'efectivo'], $this->encargado);

    expect(CuentaDelCliente::saldo($this->cliente->id))->toBe(0.0)
        ->and(CuentaDelCliente::impedimento($this->cliente->id))->toBeNull()
        ->and(fn () => $abonar->ejecutar($this->cliente, ['monto' => 1, 'forma' => 'efectivo'], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'no debe nada');

    expect(fn () => app(AnularAbono::class)->ejecutar($resto, ' ', $this->admin))->toThrow(ReglaNegocioException::class, 'por qué');

    app(AnularAbono::class)->ejecutar($resto, 'era de otro cliente', $this->admin);

    expect($resto->fresh()->estaAnulado())->toBeTrue()
        ->and($resto->fresh()->motivo_anulacion)->toBe('ERA DE OTRO CLIENTE')
        ->and($resto->fresh()->anulado_por)->toBe($this->admin->id)
        ->and(CuentaDelCliente::saldo($this->cliente->id))->toBe(180.0)
        ->and(fn () => app(AnularAbono::class)->ejecutar($resto, 'otra vez', $this->admin))
        ->toThrow(ReglaNegocioException::class, 'ya está anulado');
});

test('los abonos van de la factura más vieja a la más nueva; la devolución con crédito baja lo que debe; se vence a los 30 días', function (): void {
    // Los dos se validan antes de imprimir el primero (al validar, todavía no debía).
    $viejo = pedidoDeCredito($this, $this->cliente, 4);
    $nuevo = pedidoDeCredito($this, $this->cliente, 6);
    app(ValidarDespacho::class)->ejecutar($viejo, [], $this->encargado);
    app(ValidarDespacho::class)->ejecutar($nuevo, [], $this->encargado);
    imprimir($viejo, $this->encargado);
    $this->travelTo(now()->setDate(2026, 11, 20));
    imprimir($nuevo->fresh(), $this->encargado);

    // Devuelve 1 del primero (crédito): le baja 100. Un cambio no le baja nada.
    app(RegistrarDevolucion::class)->ejecutar($viejo->fresh(), TipoDevolucion::Credito, [$viejo->items()->sole()->id => ['buenas' => 1]], $this->encargado);
    app(RegistrarDevolucion::class)->ejecutar($viejo->fresh(), TipoDevolucion::Cambio, [$viejo->items()->sole()->id => ['buenas' => 1]], $this->encargado);

    app(RegistrarAbono::class)->ejecutar($this->cliente, ['monto' => 320, 'forma' => 'efectivo'], $this->encargado);

    $estado = CuentaDelCliente::estado($this->cliente);

    expect(array_map(fn (array $f): array => [$f['total'], $f['devuelto'], $f['abonado'], $f['saldo'], $f['vence']], $estado['facturas']))->toBe([
        [400.0, 100.0, 300.0, 0.0, '10/12/2026'],
        [600.0, 0.0, 20.0, 580.0, '20/12/2026'],
    ])
        ->and([$estado['credito'], $estado['devuelto'], $estado['abonado'], $estado['saldo'], $estado['vencido'], $estado['vence']])
        ->toBe([1000.0, 100.0, 320.0, 580.0, 0.0, '20/12/2026'])
        ->and(CuentaDelCliente::saldo($this->cliente->id))->toBe(580.0);

    // La lista (SQL) cuadra con el estado de cuenta.
    $fila = CuentaDelCliente::conSaldos(Cliente::query())->whereKey($this->cliente->id)->sole();

    expect([(float) $fila->getAttribute('credito'), (float) $fila->getAttribute('devuelto'), (float) $fila->getAttribute('abonado'), (float) $fila->getAttribute('saldo')])
        ->toBe([1000.0, 100.0, 320.0, 580.0])
        ->and(substr((string) $fila->getAttribute('vence'), 0, 10))->toBe('2026-12-20');

    $this->travelTo(now()->setDate(2026, 12, 23));
    $estado = CuentaDelCliente::estado($this->cliente);

    expect($estado['facturas'][1]['diasVencida'])->toBe(3)
        ->and($estado['vencido'])->toBe(580.0);
});

test('al liquidar el manifiesto, lo de crédito no se cobra: debe traer sin las facturas a crédito ni sus devoluciones', function (): void {
    $contado = vendidoACredito($this, Cliente::factory()->create(['bodega_id' => $this->bodega->id]), 5, aCredito: false);
    $credito = vendidoACredito($this, $this->cliente, 3);

    // En la ruta: el de crédito devuelve 1 (le baja lo que debe, no lo que trae el camión); el de contado, 1 (sí).
    app(RegistrarDevolucion::class)->ejecutar($credito, TipoDevolucion::Credito, [$credito->items()->sole()->id => ['buenas' => 1]], $this->encargado);
    app(RegistrarDevolucion::class)->ejecutar($contado, TipoDevolucion::Credito, [$contado->items()->sole()->id => ['buenas' => 1]], $this->encargado);

    // Los dos son del mismo manifiesto (el de hoy): un solo cuadre.
    expect($credito->manifiesto_id)->toBe($contado->manifiesto_id);
    $carga = app(LiquidacionDelManifiesto::class)->preparar($contado->manifiesto()->firstOrFail(), $this->encargado);
    $cuenta = CuentaCarga::de($carga->fresh(), [], 0.0, [], []);

    expect([$cuenta['entregado'], $cuenta['credito'], $cuenta['devuelto'], $cuenta['debe_traer']])->toBe([800.0, 300.0, 100.0, 400.0])
        ->and(CuentaDelCliente::saldo($this->cliente->id))->toBe(200.0);

    $this->actingAs($this->encargado)
        ->get(route('cargas.imprimir', ['carga' => $carga, 'hoja' => 'cobro']))
        ->assertOk()
        ->assertSee('A CRÉDITO · vence 10/12/2026 · no se cobra')
        ->assertSee('A crédito (no se cobra)');

    $carga = app(LiquidarCarga::class)->ejecutar($carga->fresh(), ['entregas' => [], 'efectivo' => 400.0, 'cheques' => [], 'transferencias' => []], $this->encargado);

    expect([$carga->credito, $carga->debe_traer, $carga->diferenciaTexto()])->toBe([300.0, 400.0, 'Cuadra']);
});

test('Cuentas por cobrar: administración ve, abona y anula; el encargado ve su bodega; el vendedor no entra', function (): void {
    vendidoACredito($this, $this->cliente, 3);
    $otraBodega = Bodega::factory()->create(['codigo' => 'OCO']);
    $deOtra = User::factory()->create(['bodega_id' => $otraBodega->id]);
    $deOtra->assignRole(Rol::Bodega->value);
    $alContado = Cliente::factory()->create(['bodega_id' => $this->bodega->id]);
    vendidoACredito($this, $alContado, 1, aCredito: false);

    $this->actingAs($this->vendedor)->get(CuentasPorCobrar::getUrl())->assertForbidden();

    $this->actingAs($deOtra);
    Livewire::test(CuentasPorCobrar::class)->assertOk()->assertCanNotSeeTableRecords([$this->cliente]);

    $this->actingAs($this->encargado)->get(CuentasPorCobrar::getUrl())->assertOk()->assertSee('Cuentas por cobrar');

    $this->actingAs($this->admin);

    Livewire::test(CuentasPorCobrar::class)
        ->assertCanSeeTableRecords([$this->cliente])
        ->assertCanNotSeeTableRecords([$alContado])
        ->assertSee(lempiras(300))
        ->assertSee('Vence en 30 días')
        ->callTableAction('abonar', $this->cliente, data: ['monto' => 500, 'fecha' => today()->toDateString(), 'forma' => FormaDePago::Efectivo->value])
        ->assertHasTableActionErrors(['monto']);

    // La transferencia pide el número.
    Livewire::test(CuentasPorCobrar::class)
        ->callTableAction('abonar', $this->cliente, data: ['monto' => 100, 'fecha' => today()->toDateString(), 'forma' => FormaDePago::Transferencia->value, 'banco' => 'atlántida'])
        ->assertHasTableActionErrors(['referencia']);

    expect(Abono::query()->count())->toBe(0);

    Livewire::test(CuentasPorCobrar::class)
        ->callTableAction('abonar', $this->cliente, data: ['monto' => 100, 'fecha' => today()->toDateString(), 'forma' => FormaDePago::Transferencia->value, 'banco' => 'atlántida', 'referencia' => 'tr-9'])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Abono '.Abono::query()->sole()->numero.' de '.lempiras(100).' anotado');

    $abono = Abono::query()->sole();

    expect([$abono->forma, $abono->banco, $abono->referencia, $abono->user_id])->toBe([FormaDePago::Transferencia, 'ATLÁNTIDA', 'TR-9', $this->admin->id])
        ->and(CuentaDelCliente::saldo($this->cliente->id))->toBe(200.0);

    // El estado de cuenta va en la ventana (se pinta aparte de la página).
    Livewire::test(CuentasPorCobrar::class)
        ->mountTableAction('estado', $this->cliente)
        ->assertMountedActionModalSee(['Facturas a crédito', $abono->numero, 'TR-9', 'Anular'])
        ->callAction('anularAbono', data: ['motivo' => 'mal anotado'], arguments: ['abono' => $abono->id])
        ->assertHasNoActionErrors()
        ->assertNotified('Abono '.$abono->numero.' anulado')
        ->assertActionNotMounted();

    expect($abono->fresh()->estaAnulado())->toBeTrue()
        ->and(CuentaDelCliente::saldo($this->cliente->id))->toBe(300.0);

    // Pagado todo: sale de la lista de los que deben y queda en las pagadas.
    app(RegistrarAbono::class)->ejecutar($this->cliente, ['monto' => 300, 'forma' => 'efectivo'], $this->admin);

    Livewire::test(CuentasPorCobrar::class)
        ->assertCanNotSeeTableRecords([$this->cliente])
        ->filterTable('debe', false)
        ->assertCanSeeTableRecords([$this->cliente]);
});
