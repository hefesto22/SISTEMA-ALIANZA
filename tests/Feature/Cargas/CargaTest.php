<?php

declare(strict_types=1);

use App\Domain\Cargas\CuentaCarga;
use App\Domain\Cargas\HojaDeCarga;
use App\Domain\Cargas\LiquidacionDelManifiesto;
use App\Domain\Cargas\LiquidarCarga;
use App\Domain\Devoluciones\RegistrarDevolucion;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Facturacion\DiaDeFacturacion;
use App\Domain\Facturacion\DiasDeFacturacion;
use App\Domain\Inventario\RegistrarCompra;
use App\Domain\Pedidos\CorregirPedido;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Domain\Reportes\NoEntregadasDelPeriodo;
use App\Domain\Reportes\Periodo;
use App\Enums\EntregaFactura;
use App\Enums\EstadoCarga;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Enums\ModoImpresion;
use App\Enums\MotivoDiferencia;
use App\Enums\MotivoNoEntrega;
use App\Enums\Rol;
use App\Enums\TipoDevolucion;
use App\Exports\HojaReporte;
use App\Exports\ReporteDevolucionesExcel;
use App\Filament\Pages\ReporteDevoluciones;
use App\Filament\Resources\Cargas\CargaResource;
use App\Filament\Resources\Cargas\Pages\Liquidacion;
use App\Filament\Resources\Cargas\Pages\ListCargas;
use App\Filament\Resources\Cargas\Pages\ViewCarga;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Models\Bitacora;
use App\Models\Bodega;
use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\Existencia;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Liquidar el manifiesto (2026-11-30: ya no se carga el camión en el
 * sistema): el manifiesto son los pedidos de un día de la bodega; se liquida
 * completo, con un solo cuadre: entregada o no se entregó (se anula), lo que
 * trajo y el cuadre. Liquidado, sus pedidos pasan a Pedidos → Liquidado.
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

    $this->jabon = Producto::factory()->precio(8.0, 10.0)->create(['margen' => 0.20]);
    $this->un = presentacion($this->jabon);
    app(RegistrarCompra::class)->ejecutar($this->bodega, $this->jabon->proveedor, [
        ['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 100, 'costo' => 9.2],
    ], $this->admin);

    facturacionLista();
    Configuracion::actual()->update(['notas_credito' => false]);
});

/**
 * Una preventa de $cantidad UN de jabón, pendiente (entra al manifiesto del día).
 */
function preventaParaLiquidar(object $prueba, int $cantidad): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $prueba->bodega->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $prueba->bodega->id])->id,
        'vendedor_id' => $prueba->vendedor->id,
        'fecha'       => now(),
    ]);
    $pedido->items()->create(['producto_id' => $prueba->jabon->id, 'presentacion_id' => $prueba->un->id, 'cantidad' => $cantidad]);

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

/**
 * La preventa, validada e impresa (con su factura).
 */
function pedidoParaCarga(object $prueba, int $cantidad): Pedido
{
    $pedido = preventaParaLiquidar($prueba, $cantidad);
    app(ValidarDespacho::class)->ejecutar($pedido, [], $prueba->encargado);
    imprimir($pedido, $prueba->encargado);

    return $pedido->fresh() ?? $pedido;
}

function facturaDe(Pedido $pedido): Factura
{
    return Factura::query()->where('pedido_id', $pedido->id)->where('estado', EstadoFactura::Vigente)->sole();
}

function manifiestoDe(Pedido $pedido): Manifiesto
{
    return Manifiesto::query()->findOrFail($pedido->manifiesto_id);
}

test('el manifiesto se liquida completo: lleva sus facturas, no se abre con pedidos sin imprimir y es de su bodega', function (): void {
    $uno = pedidoParaCarga($this, 10);
    $dos = pedidoParaCarga($this, 5);
    $tres = preventaParaLiquidar($this, 4);
    $manifiesto = manifiestoDe($uno);
    $preparar = fn (?User $quien = null): Carga => app(LiquidacionDelManifiesto::class)->preparar($manifiesto, $quien ?? $this->encargado);

    // Al imprimir, su liquidación se abrió sola con lo impreso (sale en Liquidaciones → Por liquidar), sin empezar:
    // lo que sigue (una orden de cambio) todavía va con este manifiesto.
    $abierta = Carga::query()->sole();

    expect([$abierta->manifiesto_id, $abierta->renglones()->count(), $abierta->empezada()])->toBe([$manifiesto->id, 2, false])
        ->and(Manifiesto::paraLoQueSigue($this->bodega->id)->id)->toBe($manifiesto->id);

    expect([$dos->manifiesto_id, $tres->manifiesto_id])->toBe([$manifiesto->id, $manifiesto->id])
        ->and($preparar)->toThrow(ReglaNegocioException::class, 'Falta 1 pedido del manifiesto MAN-COP-00001 por validar o imprimir')
        ->and($abierta->fresh()?->empezada())->toBeFalse();

    app(ValidarDespacho::class)->ejecutar($tres, [], $this->encargado);
    imprimir($tres, $this->encargado);

    $carga = $preparar();

    expect([$carga->id, $carga->empezada()])->toBe([$abierta->id, true])
        ->and([$carga->manifiesto_id, $carga->estado, $carga->repartidor_id, $carga->nombre()])->toBe([$manifiesto->id, EstadoCarga::EnRuta, null, 'MAN-COP-00001'])
        ->and($carga->renglones()->pluck('factura_id')->all())->toBe([facturaDe($uno)->id, facturaDe($dos)->id, facturaDe($tres)->id])
        ->and($carga->total_carga)->toBe(round(facturaDe($uno)->total + facturaDe($dos)->total + facturaDe($tres)->total, 2))
        // Abrirla otra vez retoma la misma.
        ->and($preparar()->id)->toBe($carga->id);

    // El encargado de otra bodega no lo liquida.
    $otro = User::factory()->create(['bodega_id' => Bodega::factory()->create()->id]);
    $otro->assignRole(Rol::Bodega->value);

    expect(fn () => $preparar($otro))->toThrow(ReglaNegocioException::class, 'no es de su bodega');
});

test('las facturas de un vendedor se liquidan aparte aunque falten pedidos de otros; la general no las lleva y es la que cierra el manifiesto', function (): void {
    $humberto = User::factory()->create(['bodega_id' => $this->bodega->id, 'codigo' => 'HO48']);
    $humberto->assignRole(Rol::Vendedor->value);
    $deSiempre = $this->vendedor;
    $this->vendedor = $humberto;
    $suyo = pedidoParaCarga($this, 10);
    $this->vendedor = $deSiempre;
    $ajeno = preventaParaLiquidar($this, 4);
    $manifiesto = manifiestoDe($suyo);
    $liquidacion = app(LiquidacionDelManifiesto::class);

    // Todo el manifiesto no: falta el pedido del otro. Solo las de HO48 sí.
    expect(fn () => $liquidacion->preparar($manifiesto, $this->encargado))->toThrow(ReglaNegocioException::class, 'Falta 1 pedido');

    $aparte = $liquidacion->preparar($manifiesto, $this->encargado, $humberto->id);

    expect([$aparte->vendedor_id, $aparte->esDeUnVendedor(), str_starts_with($aparte->nombre(), 'MAN-COP-00001 · HO48')])->toBe([$humberto->id, true, true])
        ->and($aparte->renglones()->pluck('factura_id')->all())->toBe([facturaDe($suyo)->id]);

    app(LiquidarCarga::class)->ejecutar($aparte, ['entregas' => [], 'efectivo' => facturaDe($suyo)->total, 'cheques' => [], 'transferencias' => []], $this->encargado);

    // Liquidada la de él, el manifiesto sigue abierto.
    expect(manifiestoDe($suyo)->liquidado_at)->toBeNull();

    // La general lleva solo lo de los demás y cierra el manifiesto.
    app(ValidarDespacho::class)->ejecutar($ajeno, [], $this->encargado);
    imprimir($ajeno, $this->encargado);
    $general = $liquidacion->preparar($manifiesto, $this->encargado);

    expect([$general->vendedor_id, $general->renglones()->pluck('factura_id')->all()])->toBe([null, [facturaDe($ajeno)->id]]);

    app(LiquidarCarga::class)->ejecutar($general, ['entregas' => [], 'efectivo' => facturaDe($ajeno)->total, 'cheques' => [], 'transferencias' => []], $this->encargado);

    expect(manifiestoDe($suyo)->liquidado_at)->not->toBeNull();
});

test('la que sustituye a una corregida entra en la misma liquidación; una factura nueva entra sola, pero la pantalla abierta pide volver a abrirla', function (): void {
    $pedido = pedidoParaCarga($this, 10);
    $carga = app(LiquidacionDelManifiesto::class)->preparar(manifiestoDe($pedido), $this->encargado);
    $vieja = facturaDe($pedido);

    app(CorregirPedido::class)->ejecutar($pedido, [$pedido->items()->sole()->id => 6], $this->encargado, 'no había');
    imprimir($pedido->fresh() ?? $pedido, $this->encargado, ModoImpresion::Originales);
    $nueva = facturaDe($pedido);

    expect($carga->renglones()->pluck('factura_id')->all())->toBe([$vieja->id, $nueva->id])
        ->and($carga->fresh()?->total_carga)->toBe($nueva->total);

    // Otra preventa del mismo día, impresa con la pantalla de liquidar abierta: entra sola a la liquidación,
    // pero esa pantalla no guarda hasta volver a abrirla (para que se vea).
    $this->actingAs($this->encargado);
    $pantalla = Livewire::test(Liquidacion::class, ['record' => $carga->getRouteKey()])
        ->set('data.efectivo', $nueva->total)
        ->set('data.motivo', MotivoDiferencia::Otro->value)
        ->set('data.nota', 'PRUEBA');
    $tarde = pedidoParaCarga($this, 1);

    expect($tarde->manifiesto_id)->toBe($carga->manifiesto_id)
        ->and($carga->renglones()->count())->toBe(3);

    $pantalla->call('liquidar')
        ->assertNotified('Se imprimió 1 factura del manifiesto mientras liquidaba: vuelva a abrir la liquidación para que se vea.');

    expect($carga->fresh()?->estado)->toBe(EstadoCarga::EnRuta);

    $liquidada = app(LiquidarCarga::class)->ejecutar($carga, ['entregas' => [], 'efectivo' => 0.0, 'cheques' => [], 'transferencias' => [], 'motivo' => MotivoDiferencia::Otro, 'nota' => 'PRUEBA'], $this->encargado);

    expect($liquidada->estado)->toBe(EstadoCarga::Liquidada);
});

test('liquidar: lo entregado menos lo devuelto; la que no se entregó se anula y regresa; si no cuadra pide el motivo y la nota', function (): void {
    $uno = pedidoParaCarga($this, 10);
    $dos = pedidoParaCarga($this, 5);
    $tres = pedidoParaCarga($this, 4);

    // En la ruta, el cliente del primero devuelve 2 (crédito): entra en el cuadre al abrir la liquidación.
    $devolucion = app(RegistrarDevolucion::class)->ejecutar($uno, TipoDevolucion::Credito, [$uno->items()->sole()->id => ['buenas' => 2]], $this->encargado);
    $carga = app(LiquidacionDelManifiesto::class)->preparar(manifiestoDe($uno), $this->encargado);

    expect($devolucion->fresh()?->carga_id)->toBe($carga->id);

    $entregas = [facturaDe($tres)->id => CuentaCarga::ANULAR];
    $porQue = [facturaDe($tres)->id => ['motivo' => MotivoNoEntrega::ClienteCerrado]];
    $debe = round(facturaDe($uno)->total + facturaDe($dos)->total - $devolucion->total, 2);
    $cuenta = CuentaCarga::de($carga, $entregas, 0.0, [], []);

    expect($cuenta['debe_traer'])->toBe($debe)
        ->and($cuenta['no_entregado'])->toBe(facturaDe($tres)->total)
        ->and($cuenta['devuelto'])->toBe($devolucion->total);

    $liquidar = app(LiquidarCarga::class);

    // La que no se entregó lleva por qué; "Otro", con la explicación.
    expect(fn () => $liquidar->ejecutar($carga, ['entregas' => $entregas, 'efectivo' => $debe, 'cheques' => [], 'transferencias' => []], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'Factura '.HojaDeCarga::corto(facturaDe($tres)->numero).' ('.facturaDe($tres)->cliente_nombre.'): escoja por qué no se entregó.')
        ->and(fn () => $liquidar->ejecutar($carga, ['entregas' => $entregas, 'no_entregas' => [facturaDe($tres)->id => ['motivo' => 'otro', 'nota' => ' ']], 'efectivo' => $debe, 'cheques' => [], 'transferencias' => []], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'explique por qué no se entregó')
        ->and(fn () => $liquidar->ejecutar($carga, ['entregas' => $entregas, 'no_entregas' => $porQue, 'efectivo' => $debe - 10, 'cheques' => [], 'transferencias' => []], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'escoja por qué falta')
        ->and(fn () => $liquidar->ejecutar($carga, ['entregas' => $entregas, 'no_entregas' => $porQue, 'efectivo' => $debe - 10, 'cheques' => [], 'transferencias' => [], 'motivo' => MotivoDiferencia::ClienteDebe], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'explique en la nota');

    $antes = Existencia::de($this->bodega->id, $this->un->id);
    $facturaTres = facturaDe($tres);

    $carga = $liquidar->ejecutar($carga, [
        'entregas'       => $entregas,
        'no_entregas'    => $porQue,
        'efectivo'       => $debe - 50,
        'cheques'        => [['factura_id' => facturaDe($dos)->id, 'banco' => 'bac', 'referencia' => '000123', 'monto' => 30.0]],
        'transferencias' => [['banco' => 'atlántida', 'referencia' => 'tr-9', 'monto' => 20.0]],
    ], $this->encargado);

    expect($carga->estado)->toBe(EstadoCarga::Liquidada)
        ->and([$carga->debe_traer, $carga->trajo, $carga->diferencia, $carga->diferenciaTexto()])->toBe([$debe, $debe, 0.0, 'Cuadra'])
        ->and($carga->renglones()->pluck('estado')->all())->toBe([EntregaFactura::Entregada, EntregaFactura::Entregada, EntregaFactura::Anulada])
        ->and($tres->fresh()?->estado)->toBe(EstadoPedido::Anulado)
        ->and($facturaTres->fresh()?->estado)->toBe(EstadoFactura::Anulada)
        ->and($facturaTres->fresh()?->motivo_anulacion)->toBe('NO SE ENTREGÓ: CLIENTE CERRADO · MANIFIESTO MAN-COP-00001')
        ->and($carga->renglones()->where('factura_id', $facturaTres->id)->sole()->porQueNoSeEntrego())->toBe('Cliente cerrado')
        ->and(Existencia::de($this->bodega->id, $this->un->id))->toBe($antes + 4)
        ->and($carga->pagos()->pluck('banco')->all())->toBe(['BAC', 'ATLÁNTIDA'])
        ->and(manifiestoDe($uno)->estaLiquidado())->toBeTrue()
        ->and(fn () => $liquidar->ejecutar($carga, ['entregas' => [], 'efectivo' => 0.0, 'cheques' => [], 'transferencias' => []], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'ya se liquidó')
        ->and(fn () => app(LiquidacionDelManifiesto::class)->preparar(manifiestoDe($uno), $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'ya se liquidó');

    // La hoja suma lo que salió (también lo que regresó sin entregarse): un renglón por producto.
    expect(HojaDeCarga::datos($carga->fresh() ?? $carga)['productos'])->toBe([[
        'codigo'      => $this->jabon->codigo,
        'descripcion' => $this->jabon->descripcion,
        'cajas'       => [],
        'unidades'    => 19,
        'suelta'      => 'UN',
        'regalo'      => null,
        'cambio'      => null,
    ]]);
});

test('liquidado: ya no se corrige y la siguiente preventa de ese día abre otro manifiesto', function (): void {
    $pedido = pedidoParaCarga($this, 3);
    $carga = app(LiquidacionDelManifiesto::class)->preparar(manifiestoDe($pedido), $this->encargado);

    expect($pedido->seCorrigeTodavia())->toBeTrue();

    app(LiquidarCarga::class)->ejecutar($carga, ['entregas' => [], 'efectivo' => facturaDe($pedido)->total, 'cheques' => [], 'transferencias' => []], $this->encargado);

    $otra = preventaParaLiquidar($this, 1);

    expect(($pedido->fresh() ?? $pedido)->seCorrigeTodavia())->toBeFalse()
        ->and(facturaDe($pedido)->seEntrego())->toBeTrue()
        ->and([manifiestoDe($otra)->codigo, manifiestoDe($otra)->fecha->toDateString()])->toBe(['MAN-COP-00002', today()->toDateString()])
        ->and(Manifiesto::delDia($this->bodega->id)->id)->toBe($otra->manifiesto_id);
});

test('una factura que iba en una carga de antes, sin liquidar, pasa a la liquidación de su manifiesto; la carga de antes vacía se borra', function (): void {
    $pedido = pedidoParaCarga($this, 3);
    // Como antes de que la liquidación se abriera al imprimir: el manifiesto sin liquidación y la factura en una carga de antes.
    Carga::query()->where('manifiesto_id', $pedido->manifiesto_id)->sole()->delete();
    $deAntes = Carga::query()->create(['bodega_id' => $this->bodega->id, 'fecha' => today()->toDateString(), 'estado' => EstadoCarga::EnRuta]);
    $deAntes->renglones()->create(['factura_id' => facturaDe($pedido)->id, 'estado' => EntregaFactura::EnRuta]);

    $carga = app(LiquidacionDelManifiesto::class)->preparar(manifiestoDe($pedido), $this->encargado);

    expect($carga->id)->not->toBe($deAntes->id)
        ->and($carga->renglones()->pluck('factura_id')->all())->toBe([facturaDe($pedido)->id])
        ->and(CargaFactura::query()->where('carga_id', $deAntes->id)->count())->toBe(0)
        ->and(Carga::query()->find($deAntes->id))->toBeNull();
});

test('bodega liquida el manifiesto desde Pedidos → Impreso, lo ve, imprime sus hojas y pasa a Liquidado', function (): void {
    $uno = pedidoParaCarga($this, 10);
    $dos = pedidoParaCarga($this, 5);
    $pendiente = preventaParaLiquidar($this, 1);
    $manifiesto = manifiestoDe($uno);
    $this->actingAs($this->encargado);

    // Con un pedido sin validar no se liquida: el cuadro lo dice y el botón avisa.
    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertSee(['MAN-COP-00001', 'Falta 1 pedido por validar o imprimir', 'Liquidar'])
        ->callAction('liquidarManifiesto', arguments: ['manifiesto' => $manifiesto->id])
        ->assertNotified('Falta 1 pedido del manifiesto MAN-COP-00001 por validar o imprimir: termínelos (o anúlelos) antes de liquidar.')
        ->assertNoRedirect();

    app(ValidarDespacho::class)->ejecutar($pendiente, [], $this->encargado);
    imprimir($pendiente, $this->encargado);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->callAction('liquidarManifiesto', arguments: ['manifiesto' => $manifiesto->id])
        ->assertRedirect();

    $carga = Carga::query()->where('manifiesto_id', $manifiesto->id)->sole();
    $total = $carga->total_carga;

    expect($carga->renglones()->count())->toBe(3);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertSee(['Liquidación empezada', 'Seguir liquidando']);

    // Sin la columna Cuadre: el cuadre se ve al abrir la liquidación.
    Livewire::test(ListCargas::class)->assertOk()->assertSee('Por liquidar')->assertCanSeeTableRecords([$carga])->assertTableColumnDoesNotExist('diferencia');
    // Ver liquidación: el resumen (total cargado − a crédito − devoluciones = debe traer; facturas,
    // clientes, productos), las facturas; lo que se subió al camión, en las hojas del manifiesto.
    Livewire::test(ViewCarga::class, ['record' => $carga->getRouteKey()])
        ->assertOk()
        ->assertSee(['Liquidación MAN-COP-00001', 'Pedidos del', 'Seguir liquidando', 'Total cargado', 'A crédito', 'Debe traer', 'Clientes', 'Productos', 'Las facturas', 'hojas del manifiesto'])
        ->assertDontSee('Lo que se sube al camión')
        ->assertActionVisible('hojasManifiesto')
        ->mountAction('hojasManifiesto')
        ->assertMountedActionModalSee(['Sublista de productos', 'Sublista de facturas']);

    $this->get(route('cargas.imprimir', ['carga' => $carga, 'hoja' => 'cobro']))->assertOk()->assertSee(['Hoja de cobro', 'MAN-COP-00001']);
    $this->get(route('cargas.imprimir', ['carga' => $carga, 'hoja' => 'liquidacion']))->assertNotFound();

    // Si falta L 1.00 o más no se liquida sin el motivo y la explicación; "Otra carga" ya no existe.
    Livewire::test(Liquidacion::class, ['record' => $carga->getRouteKey()])
        ->assertOk()
        ->assertSee(['Liquidar manifiesto MAN-COP-00001', 'Entregada', 'No se entregó', 'Cuadre'])
        ->assertDontSee('Otra carga')
        ->set('data.efectivo', $total - 5)
        ->call('liquidar')
        ->assertHasFormErrors(['motivo', 'nota']);

    expect($carga->fresh()?->estado)->toBe(EstadoCarga::EnRuta);

    Livewire::test(Liquidacion::class, ['record' => $carga->getRouteKey()])
        ->set('data.efectivo', $total)
        ->call('liquidar')
        ->assertHasNoFormErrors()
        ->assertNotified('MAN-COP-00001 liquidado: cuadra')
        ->assertRedirect(CargaResource::getUrl('view', ['record' => $carga]));

    $carga->refresh();

    expect([$carga->estado, $carga->trajo, $carga->diferenciaTexto()])->toBe([EstadoCarga::Liquidada, $total, 'Cuadra']);

    $this->get(route('cargas.imprimir', ['carga' => $carga, 'hoja' => 'liquidacion']))->assertOk()->assertSee(['Liquidación', 'Manifiesto', 'MAN-COP-00001']);
    $this->get(CargaResource::getUrl('liquidar', ['record' => $carga]))->assertForbidden();

    // En Pedidos: Impreso queda sin él; en Liquidado está con su cuadre y sus pedidos.
    expect(DiasDeFacturacion::impresas($this->encargado, 12)['dias'])->toBe([])
        ->and(array_map(fn (DiaDeFacturacion $d): array => [$d->manifiesto, $d->liquidadas(), $d->cuadre(), $d->cargaId], DiasDeFacturacion::impresas($this->encargado, 12, true)['dias']))
        ->toBe([['MAN-COP-00001', 3, 'Cuadra', $carga->id]]);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', ListPedidos::LIQUIDADO)
        ->assertSee(['Liquidado', 'MAN-COP-00001', 'Cuadra', 'Ver liquidación'])
        ->set('vista', 'lista')
        ->assertCanSeeTableRecords([$uno, $dos, $pendiente])
        ->assertSee('Liquidado')
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->set('vista', 'lista')
        ->assertCanNotSeeTableRecords([$uno, $dos, $pendiente]);
});

test('el vendedor no ve las liquidaciones y el encargado no ve las de otra bodega', function (): void {
    $pedido = pedidoParaCarga($this, 2);
    $carga = app(LiquidacionDelManifiesto::class)->preparar(manifiestoDe($pedido), $this->encargado);

    $this->actingAs($this->vendedor);
    $this->get(CargaResource::getUrl('index'))->assertForbidden();
    $this->get(route('cargas.imprimir', ['carga' => $carga, 'hoja' => 'cobro']))->assertForbidden();

    $otra = Bodega::factory()->create();
    $encargadoOtra = User::factory()->create(['bodega_id' => $otra->id]);
    $encargadoOtra->assignRole(Rol::Bodega->value);
    $this->actingAs($encargadoOtra);

    $this->get(CargaResource::getUrl('index'))->assertOk();
    $this->get(CargaResource::getUrl('view', ['record' => $carga]))->assertNotFound();
    $this->get(route('cargas.imprimir', ['carga' => $carga, 'hoja' => 'cobro']))->assertForbidden();
});

test('al liquidar, los centavos se redondean sin motivo; si falta o sobra L 1.00 o más se dice por qué y queda en la liquidación y en la bitácora', function (): void {
    $uno = pedidoParaCarga($this, 10);
    $dos = pedidoParaCarga($this, 5);
    $carga = app(LiquidacionDelManifiesto::class)->preparar(manifiestoDe($uno), $this->encargado);
    $debe = CuentaCarga::de($carga, [], 0.0, [], [])['debe_traer'];

    expect([CuentaCarga::tipo(0.0), CuentaCarga::tipo(-0.4), CuentaCarga::tipo(0.99), CuentaCarga::tipo(-1.0), CuentaCarga::tipo(1.0)])
        ->toBe([CuentaCarga::CUADRA, CuentaCarga::REDONDEADA, CuentaCarga::REDONDEADA, CuentaCarga::FALTA, CuentaCarga::SOBRA])
        ->and([CuentaCarga::texto(-0.4), CuentaCarga::texto(-0.01), CuentaCarga::texto(-120.0)])
        ->toBe(['Cuadra (redondeo de 40 centavos)', 'Cuadra (redondeo de 1 centavo)', 'Falta '.lempiras(120)])
        ->and(array_keys(MotivoDiferencia::opciones(-5.0)))->toBe(['cliente_debe', 'vuelto', 'billete', 'gasto_ruta', 'otro'])
        ->and(array_keys(MotivoDiferencia::opciones(5.0)))->toBe(['abono', 'pago_de_mas', 'otro_dia', 'otro']);

    $this->actingAs($this->encargado);

    // Falta L 5.00: pide por qué (los de faltante) y la explicación; el botón dice con cuánto se liquida.
    $pantalla = Livewire::test(Liquidacion::class, ['record' => $carga->getRouteKey()])
        ->set('data.efectivo', $debe - 5)
        ->assertSee(['¿Por qué falta?', 'Un cliente quedó debiendo', 'Gasto en la ruta', 'Liquidar con faltante de '.lempiras(5)])
        ->assertDontSee('Le pagaron de más')
        ->call('liquidar')
        ->assertHasFormErrors(['motivo', 'nota']);

    // Un motivo de sobrante no sirve cuando falta.
    expect(fn () => app(LiquidarCarga::class)->ejecutar($carga, ['entregas' => [], 'efectivo' => $debe - 5, 'cheques' => [], 'transferencias' => [], 'motivo' => MotivoDiferencia::PagoDeMas, 'nota' => 'X'], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'escoja por qué falta');

    $pantalla->set('data.motivo', MotivoDiferencia::ClienteDebe->value)
        ->set('data.nota', 'La pulpería pagó menos; el resto lo paga el lunes')
        ->call('liquidar')
        ->assertHasNoFormErrors()
        ->assertRedirect(CargaResource::getUrl('view', ['record' => $carga]));

    $carga->refresh();

    expect([$carga->diferencia, $carga->diferenciaTexto(), $carga->colorDiferencia(), $carga->motivo_diferencia, $carga->nota])
        ->toBe([-5.0, 'Falta '.lempiras(5), 'danger', MotivoDiferencia::ClienteDebe, 'LA PULPERÍA PAGÓ MENOS; EL RESTO LO PAGA EL LUNES'])
        ->and(Bitacora::query()->where('manifiesto_id', $carga->manifiesto_id)->latest('id')->value('detalle'))
        ->toContain('Falta '.lempiras(5).' · Un cliente quedó debiendo · LA PULPERÍA PAGÓ MENOS');

    Livewire::test(ViewCarga::class, ['record' => $carga->getRouteKey()])
        ->assertSee(['Por qué faltó', 'Un cliente quedó debiendo', 'LA PULPERÍA PAGÓ MENOS']);

    $this->get(route('cargas.imprimir', ['carga' => $carga, 'hoja' => 'liquidacion']))->assertOk()->assertSee(['Por qué faltó', 'Un cliente quedó debiendo']);

    // El filtro Diferencia de Liquidaciones.
    Livewire::test(ListCargas::class)
        ->filterTable('diferencia', CuentaCarga::FALTA)
        ->assertCanSeeTableRecords([$carga])
        ->filterTable('diferencia', CuentaCarga::CUADRA)
        ->assertCanNotSeeTableRecords([$carga]);

    // Otro viaje del día (el manifiesto ya se liquidó: abre otro). Faltan 40 centavos: cuadra con redondeo, sin motivo ni nota.
    $tres = pedidoParaCarga($this, 4);
    $otra = app(LiquidacionDelManifiesto::class)->preparar(manifiestoDe($tres), $this->encargado);
    $debeOtra = CuentaCarga::de($otra, [], 0.0, [], [])['debe_traer'];

    expect($otra->id)->not->toBe($carga->id);

    Livewire::test(Liquidacion::class, ['record' => $otra->getRouteKey()])
        ->set('data.efectivo', $debeOtra - 0.4)
        ->assertSee(['Cuadra con redondeo', 'Faltan 40 centavos', 'Liquidar con redondeo de 40 centavos'])
        ->assertDontSee('¿Por qué falta?')
        ->call('liquidar')
        ->assertHasNoFormErrors()
        ->assertNotified("{$otra->nombre()} liquidado: cuadra (redondeo de 40 centavos)");

    $otra->refresh();

    expect([$otra->diferencia, $otra->diferenciaTexto(), $otra->colorDiferencia(), $otra->motivo_diferencia, $otra->nota])
        ->toBe([-0.4, 'Cuadra (redondeo de 40 centavos)', 'success', null, null]);

    Livewire::test(ListCargas::class)
        ->filterTable('diferencia', CuentaCarga::CUADRA)
        ->assertCanSeeTableRecords([$otra])
        ->assertCanNotSeeTableRecords([$carga]);
});

test('«No se entregó» pide por qué (y la explicación si es Otro); queda en la factura anulada, en la hoja de liquidación y en el reporte de no entregadas', function (): void {
    $uno = pedidoParaCarga($this, 90);
    $dos = pedidoParaCarga($this, 4);
    // Al primero le devolvieron 2: se entregó una parte, así que esa no se puede marcar «No se entregó».
    $devolucion = app(RegistrarDevolucion::class)->ejecutar($uno, TipoDevolucion::Credito, [$uno->items()->sole()->id => ['buenas' => 2]], $this->encargado);
    $carga = app(LiquidacionDelManifiesto::class)->preparar(manifiestoDe($uno), $this->encargado);
    $facturaUno = facturaDe($uno);
    $facturaDos = facturaDe($dos);
    $debe = round($facturaUno->total - $devolucion->total, 2);
    $this->actingAs($this->encargado);

    $pantalla = Livewire::test(Liquidacion::class, ['record' => $carga->getRouteKey()]);
    /** @var array<string, array<string, mixed>> $filas */
    $filas = $pantalla->get('data.facturas');
    $clave = (string) collect($filas)->search(fn (array $fila): bool => $fila['id'] === $facturaDos->id);

    expect($debe)->toBeGreaterThan(1000.0);

    // Sin el motivo no se liquida; con "Otro", tampoco sin la explicación. La que no se entregó no lleva
    // devolución y la que tiene devolución no se marca «No se entregó». El efectivo va con separador de miles.
    $pantalla->assertSee(['2 entregadas', '1 con devolución', 'Tiene devolución: se entregó una parte, no se anula.'])
        ->assertActionEnabled(TestAction::make('devolucion')->arguments(['factura' => $facturaDos->id]))
        ->set("data.facturas.{$clave}.entrega", CuentaCarga::ANULAR)
        ->assertSee(['1 entregada', '1 no se entregó', 'Cliente cerrado', 'No tenía dinero', 'No quiso el producto', 'No lo pidió (error del vendedor)', 'No se encontró la dirección'])
        ->assertActionDisabled(TestAction::make('devolucion')->arguments(['factura' => $facturaDos->id]))
        ->assertActionEnabled(TestAction::make('devolucion')->arguments(['factura' => $facturaUno->id]))
        ->set('data.efectivo', number_format($debe, 2))
        ->assertSee('Lo justo: '.lempiras($debe))
        ->call('liquidar')
        ->assertHasFormErrors(["facturas.{$clave}.motivo_no_entrega"])
        ->set("data.facturas.{$clave}.motivo_no_entrega", MotivoNoEntrega::Otro->value)
        ->call('liquidar')
        ->assertHasFormErrors(["facturas.{$clave}.nota_no_entrega"])
        ->set("data.facturas.{$clave}.nota_no_entrega", 'el dueño estaba de viaje')
        ->call('liquidar')
        ->assertHasNoFormErrors()
        ->assertNotified('MAN-COP-00001 liquidado: cuadra');

    $renglon = $carga->renglones()->where('factura_id', $facturaDos->id)->sole();

    expect([$renglon->estado, $renglon->motivo_no_entrega, $renglon->nota_no_entrega, $renglon->porQueNoSeEntrego()])
        ->toBe([EntregaFactura::Anulada, MotivoNoEntrega::Otro, 'EL DUEÑO ESTABA DE VIAJE', 'Otro: EL DUEÑO ESTABA DE VIAJE'])
        ->and($facturaDos->fresh()?->motivo_anulacion)->toBe('NO SE ENTREGÓ: EL DUEÑO ESTABA DE VIAJE · MANIFIESTO MAN-COP-00001')
        ->and($dos->fresh()?->estado)->toBe(EstadoPedido::Anulado);

    $this->get(route('cargas.imprimir', ['carga' => $carga, 'hoja' => 'liquidacion']))
        ->assertOk()
        // El sello de la factura va en mayúsculas.
        ->assertSee('NO SE ENTREGÓ: SE ANULÓ · OTRO: EL DUEÑO ESTABA DE VIAJE');

    // El reporte: por motivo (primero los que tienen), por vendedor y una por una; lo que salió, para compararlo.
    $reporte = new NoEntregadasDelPeriodo(Periodo::de('mes'), $this->bodega);
    $salio = $carga->refresh()->total_carga;

    expect($reporte->totales())->toBe([
        'facturas'    => 1,
        'total'       => round($facturaDos->total, 2),
        'salio'       => round($salio, 2),
        'manifiestos' => 1,
        'porcentaje'  => round($facturaDos->total / $salio * 100, 1),
    ])
        ->and(array_map(fn (array $f): array => [$f['manifiesto'], $f['factura'], $f['cliente'], $f['vendedor'], $f['motivo'], $f['nota']], $reporte->facturas()))->toBe([
            ['MAN-COP-00001', HojaDeCarga::corto($facturaDos->numero), $facturaDos->cliente_nombre, $this->vendedor->name, 'Otro', 'EL DUEÑO ESTABA DE VIAJE'],
        ])
        ->and($reporte->porMotivo()[0])->toBe(['motivo' => 'Otro', 'facturas' => 1, 'total' => round($facturaDos->total, 2)])
        ->and(array_column($reporte->porMotivo(), 'motivo'))->toBe(['Otro', 'Cliente cerrado', 'No tenía dinero', 'No quiso el producto', 'No lo pidió (error del vendedor)', 'No se encontró la dirección'])
        ->and($reporte->porVendedor())->toBe([['vendedor' => $this->vendedor->name, 'rutas' => '', 'facturas' => 1, 'total' => round($facturaDos->total, 2)]])
        ->and((new NoEntregadasDelPeriodo(Periodo::de('otro', now()->addWeek()->toDateString(), now()->addWeeks(2)->toDateString()), $this->bodega))->facturas())->toBe([]);

    // En Reportes → Devoluciones y pérdidas → Ver: No entregadas (sin proveedor ni motivo de devolución), y en Excel.
    Excel::fake();

    Livewire::test(ReporteDevoluciones::class)
        ->assertSee('No se entregaron')
        ->fillForm(['ver' => 'no_entregadas'])
        ->assertFormFieldHidden('proveedor_id')
        ->assertFormFieldHidden('motivo_id')
        ->assertSee(['EL DUEÑO ESTABA DE VIAJE', 'Vendedor con más', 'De lo que salió'])
        ->assertDontSee('Pérdidas por proveedor')
        ->callAction('excel');

    Excel::assertDownloaded('devoluciones-no-entregadas-cop-'.Periodo::de('mes')->enArchivo().'.xlsx', function (ReporteDevolucionesExcel $excel): bool {
        return array_map(fn (HojaReporte $hoja): string => $hoja->title(), $excel->sheets()) === ['No entregadas'];
    });

    $this->get(route('reportes.devoluciones.imprimir', ['desde' => now()->startOfMonth()->toDateString(), 'hasta' => now()->toDateString(), 'ver' => 'no_entregadas']))
        ->assertOk()
        ->assertSee('Devoluciones y pérdidas · No entregadas')
        ->assertSee('EL DUEÑO ESTABA DE VIAJE');
});
