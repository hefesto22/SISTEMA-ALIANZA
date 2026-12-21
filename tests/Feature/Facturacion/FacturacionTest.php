<?php

declare(strict_types=1);

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Facturacion\AnularFacturaEnBodega;
use App\Domain\Facturacion\FacturaMatricial;
use App\Domain\Facturacion\RenglonFactura;
use App\Domain\Pedidos\CorregirPedido;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Enums\EstadoFactura;
use App\Enums\EstadoPedido;
use App\Enums\FormatoFactura;
use App\Enums\ModoImpresion;
use App\Enums\Rol;
use App\Filament\Resources\Bodegas\Pages\ManageBodegas;
use App\Filament\Resources\Cais\Pages\ManageCais;
use App\Filament\Resources\Facturas\Pages\ListFacturas;
use App\Filament\Resources\Pedidos\Actions\ImprimirPedidoAction;
use App\Filament\Resources\Pedidos\Pages\ViewPedido;
use App\Http\Controllers\ImprimirPedidoController;
use App\Models\Bodega;
use App\Models\Cai;
use App\Models\Cliente;
use App\Models\DatosFiscales;
use App\Models\Factura;
use App\Models\MovimientoInventario;
use App\Models\Municipio;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Ruta;
use App\Models\UnidadMedida;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

/**
 * Facturación con CAI: número al imprimir, CAI por bodega / global /
 * compartido, anulación al corregir y datos fiscales.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->cop = Bodega::factory()->create(['codigo' => 'COP', 'nombre' => 'Santa Rosa']);
    $this->oco = Bodega::factory()->create(['codigo' => 'OCO', 'nombre' => 'Ocotepeque']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);

    $this->vendedores = [];
    $this->encargados = [];

    foreach ([$this->cop, $this->oco] as $bodega) {
        $vendedor = User::factory()->create(['bodega_id' => $bodega->id]);
        $vendedor->assignRole(Rol::Vendedor->value);
        $this->vendedores[$bodega->codigo] = $vendedor;

        $encargado = User::factory()->create(['bodega_id' => $bodega->id]);
        $encargado->assignRole(Rol::Bodega->value);
        $this->encargados[$bodega->codigo] = $encargado;
    }

    // Gravado: L 100 la unidad. Exento: caja de 10 a L 50 = L 500.
    $this->gravado = Producto::factory()->precio(80.0, 100.0)->create();
    $this->exento = Producto::factory()->exento()->precio(40.0, 50.0)->conCaja(10)->create();

    DatosFiscales::actual()->update([
        'razon_social'     => 'Distribuidora Alianza S. de R.L.',
        'nombre_comercial' => 'Alianza Hozana',
        'rtn'              => '05019000123456',
        'direccion'        => 'Barrio El Centro, Santa Rosa de Copán',
        'telefono'         => '2662-0000',
    ]);
});

/**
 * Pedido validado: 2 unidades del gravado + 1 caja del exento.
 * Total L 730 (200 + 30 de ISV + 500 exento).
 */
function pedidoValidado(Bodega $bodega, User $vendedor, Producto $gravado, Producto $exento): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $bodega->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $bodega->id, 'rtn' => '04011960001000'])->id,
        'vendedor_id' => $vendedor->id,
        'fecha'       => now(),
    ]);

    $pedido->items()->create(['producto_id' => $gravado->id, 'presentacion_id' => presentacion($gravado)->id, 'cantidad' => 2]);
    $pedido->items()->create(['producto_id' => $exento->id, 'presentacion_id' => caja($exento)->id, 'cantidad' => 1]);

    $pedido = app(RecalcularPedido::class)->ejecutar($pedido);

    return app(ValidarDespacho::class)->ejecutar($pedido, [], User::query()->role(Rol::Administrador->value)->firstOrFail());
}

test('al imprimir se emite la factura con el CAI de la bodega; las copias usan el mismo número', function (): void {
    $cai = Cai::factory()->para($this->cop)->rango(120, 130)->create(['establecimiento' => '000', 'punto_emision' => '001']);

    $primero = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);
    $segundo = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);
    Ruta::factory()->create(['bodega_id' => $this->cop->id, 'nombre' => 'RUTA 001 SRC'])->vendedores()->attach($this->vendedores['COP']->id);

    $this->actingAs($this->encargados['COP']);

    $this->get(imprimir($primero, $this->encargados['COP'], ModoImpresion::Originales)->url())
        ->assertOk()
        ->assertSee('FACTURA')
        ->assertSee('CO1')
        ->assertSee('CONTADO')
        ->assertSee('Adquiriente Exonerado')
        ->assertSee('Fin del Detalle de la Factura')
        ->assertSee('000-001-01-00000120')
        ->assertSee($cai->cai)
        ->assertSeeText('Rango autorizado: 000-001-01-00000120 al 000-001-01-00000130')
        ->assertSee($cai->fecha_limite->format('d/m/Y'))
        ->assertSee('05019000123456')
        ->assertSee('ALIANZA HOZANA')
        ->assertSee('SON: SETECIENTOS TREINTA LEMPIRAS CON 00/100')
        ->assertDontSee('REIMPRESIÓN');

    $this->get(imprimir($primero, $this->encargados['COP'], ModoImpresion::Copia)->url())
        ->assertOk()
        ->assertSee('000-001-01-00000120')
        ->assertDontSee('REIMPRESIÓN')
        ->assertDontSee('SIN VALOR FISCAL');

    $this->get(imprimir($segundo, $this->encargados['COP'], ModoImpresion::Originales)->url())
        ->assertOk()
        ->assertSee('000-001-01-00000121');

    $factura = Factura::query()->where('pedido_id', $primero->id)->sole();

    expect(Factura::query()->count())->toBe(2)
        ->and($cai->fresh()?->siguiente)->toBe(122)
        ->and($factura->impresiones)->toBe(2)
        ->and($factura->estado)->toBe(EstadoFactura::Vigente)
        ->and($factura->cliente_rtn)->toBe('04011960001000')
        ->and($factura->importe_exento)->toBe(500.0)
        ->and($factura->importe_gravado)->toBe(200.0)
        ->and($factura->isv)->toBe(30.0)
        ->and($factura->total)->toBe(730.0);
});

test('el CAI puede ser de una bodega, global para las demás, o compartido por varias', function (): void {
    $sb = Bodega::factory()->create(['codigo' => 'SB']);
    $vendedorSb = User::factory()->create(['bodega_id' => $sb->id]);
    $vendedorSb->assignRole(Rol::Vendedor->value);
    $lucerna = Bodega::factory()->create(['codigo' => 'LUC']);
    $vendedorLuc = User::factory()->create(['bodega_id' => $lucerna->id]);
    $vendedorLuc->assignRole(Rol::Vendedor->value);

    Cai::factory()->create(['punto_emision' => '001']);
    Cai::factory()->para($this->cop)->create(['punto_emision' => '002']);
    Cai::factory()->para($sb, $lucerna)->create(['punto_emision' => '003']);

    $deCop = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);
    $deOco = pedidoValidado($this->oco, $this->vendedores['OCO'], $this->gravado, $this->exento);
    $deSb = pedidoValidado($sb, $vendedorSb, $this->gravado, $this->exento);
    $deLuc = pedidoValidado($lucerna, $vendedorLuc, $this->gravado, $this->exento);

    foreach ([$deCop, $deOco, $deSb, $deLuc] as $pedido) {
        imprimir($pedido, $this->admin, ModoImpresion::Originales);
    }

    $numero = fn (Pedido $pedido): string => Factura::query()->where('pedido_id', $pedido->id)->sole()->numero;

    expect($numero($deCop))->toBe('000-002-01-00000001')     // el suyo
        ->and($numero($deOco))->toBe('000-001-01-00000001')  // global
        ->and($numero($deSb))->toBe('000-003-01-00000001')   // compartido…
        ->and($numero($deLuc))->toBe('000-003-01-00000002'); // …sigue la misma numeración
});

test('si el CAI se acaba o vence se usa otro que sirva; sin ninguno no se imprime ni cambia nada', function (): void {
    $corto = Cai::factory()->para($this->cop)->rango(1, 1)->create(['punto_emision' => '010']);
    Cai::factory()->para($this->cop)->vencido()->create(['punto_emision' => '011']);

    $primero = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);
    $segundo = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);

    $this->actingAs($this->encargados['COP']);

    $this->get(imprimir($primero, $this->encargados['COP'], ModoImpresion::Originales)->url())->assertOk()->assertSee('000-010-01-00000001');

    expect(fn () => imprimir($segundo, $this->encargados['COP'], ModoImpresion::Originales))
        ->toThrow(ReglaNegocioException::class, 'no tiene un CAI vigente');

    // En pantalla sale como aviso, sin romper nada.
    Livewire::test(ViewPedido::class, ['record' => $segundo->getRouteKey()])
        ->callAction('imprimir')
        ->assertNotified('No se imprimió')
        ->assertNotDispatched(ImprimirPedidoAction::EVENTO);

    expect($segundo->fresh()?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($segundo->fresh()?->impresiones)->toBe(0)
        ->and(Factura::query()->where('pedido_id', $segundo->id)->exists())->toBeFalse()
        ->and($corto->fresh()?->estaAgotado())->toBeTrue();

    Cai::factory()->create(['punto_emision' => '020']);

    $this->get(imprimir($segundo, $this->encargados['COP'], ModoImpresion::Originales)->url())->assertOk()->assertSee('000-020-01-00000001');
});

test('sin datos fiscales completos no se emite la factura', function (): void {
    Cai::factory()->create();
    DatosFiscales::actual()->update(['rtn' => null]);

    $pedido = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);

    expect(fn () => imprimir($pedido, $this->encargados['COP'], ModoImpresion::Originales))
        ->toThrow(ReglaNegocioException::class, 'Faltan los datos fiscales');

    expect(Factura::query()->count())->toBe(0);
});

test('imprimir varios es todo o nada: si una bodega no tiene CAI no se gasta ningún número', function (): void {
    $cai = Cai::factory()->para($this->cop)->create();

    $deCop = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);
    $deOco = pedidoValidado($this->oco, $this->vendedores['OCO'], $this->gravado, $this->exento);

    expect(fn () => imprimir([$deCop, $deOco], $this->admin, ModoImpresion::Originales))
        ->toThrow(ReglaNegocioException::class, 'OCOTEPEQUE');

    expect(Factura::query()->count())->toBe(0)
        ->and($cai->fresh()?->siguiente)->toBe(1)
        ->and($deCop->fresh()?->estado)->toBe(EstadoPedido::PorImprimir);
});

test('corregir un impreso anula su factura; la nueva la sustituye y todo queda en el historial', function (): void {
    Cai::factory()->create(['punto_emision' => '001']);

    $pedido = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);
    $lineas = $pedido->items()->orderBy('id')->pluck('id')->all();

    $this->actingAs($this->encargados['COP']);
    imprimir($pedido, $this->encargados['COP'], ModoImpresion::Originales);

    // Sin cambiar nada no se corrige: no se anula ni se gasta un número.
    expect(fn () => app(CorregirPedido::class)->ejecutar($pedido, [], $this->encargados['COP'], 'nada'))
        ->toThrow(ReglaNegocioException::class);

    $original = Factura::query()->where('pedido_id', $pedido->id)->sole();
    expect($original->estado)->toBe(EstadoFactura::Vigente);

    app(CorregirPedido::class)->ejecutar($pedido, [$lineas[0] => 1], $this->encargados['COP'], 'devolvió una unidad');

    expect($original->fresh()?->estado)->toBe(EstadoFactura::Anulada)
        ->and($original->fresh()?->anulada_por)->toBe($this->encargados['COP']->id)
        ->and($original->fresh()?->motivo_anulacion)->toBe('PEDIDO CORREGIDO: DEVOLVIÓ UNA UNIDAD')
        ->and($pedido->fresh()?->facturaPorSustituir()?->id)->toBe($original->id)
        ->and($pedido->fresh()?->factura)->toBeNull();

    $this->get(imprimir($pedido, $this->encargados['COP'], ModoImpresion::Originales)->url())
        ->assertOk()
        ->assertSee('000-001-01-00000002')
        ->assertSee('Sustituye a la factura No. 000-001-01-00000001');

    $nueva = Factura::query()->where('pedido_id', $pedido->id)->where('estado', EstadoFactura::Vigente)->sole();

    expect($nueva->reemplaza_a_id)->toBe($original->id)
        ->and($nueva->total)->toBe(615.0)
        ->and($pedido->fresh()?->facturaPorSustituir())->toBeNull();

    Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
        ->assertSee('000-001-01-00000001')
        ->assertSee('Sustituida por 000-001-01-00000002');

    Livewire::test(ListFacturas::class)
        ->set('activeTab', 'anuladas')
        ->assertCanSeeTableRecords([$original])
        ->assertCanNotSeeTableRecords([$nueva]);
});

test('el encargado anula desde Facturas una factura impresa sin liquidar: lo que salió regresa, el pedido vuelve a pendiente y la nueva factura la sustituye', function (): void {
    Cai::factory()->create(['punto_emision' => '001']);

    $pedido = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);

    $this->actingAs($this->encargados['COP']);
    imprimir($pedido, $this->encargados['COP'], ModoImpresion::Originales);

    $factura = Factura::query()->where('pedido_id', $pedido->id)->sole();

    Livewire::test(ListFacturas::class)
        ->callAction(TestAction::make('anular')->table($factura), data: ['pedido' => 'pendiente', 'motivo' => 'No se revisó bien'])
        ->assertNotified("Factura {$factura->numero} anulada");

    expect($factura->fresh()?->estado)->toBe(EstadoFactura::Anulada)
        ->and($factura->fresh()?->anulada_por)->toBe($this->encargados['COP']->id)
        ->and($factura->fresh()?->motivo_anulacion)->toBe('ANULADA EN BODEGA: NO SE REVISÓ BIEN')
        ->and($pedido->fresh()?->estado)->toBe(EstadoPedido::Pendiente)
        ->and($pedido->fresh()?->facturaPorSustituir()?->id)->toBe($factura->id)
        ->and((int) MovimientoInventario::query()->where('pedido_id', $pedido->id)->sum('cantidad'))->toBe(0);

    // Se valida y se imprime otra vez: sale otra factura que sustituye a la anulada.
    app(ValidarDespacho::class)->ejecutar($pedido->fresh() ?? $pedido, [], $this->admin);
    imprimir($pedido, $this->encargados['COP'], ModoImpresion::Originales);

    $nueva = Factura::query()->where('pedido_id', $pedido->id)->where('estado', EstadoFactura::Vigente)->sole();

    expect($nueva->reemplaza_a_id)->toBe($factura->id)
        ->and($nueva->numero)->not->toBe($factura->numero);

    // La anulada ya no se vuelve a anular.
    Livewire::test(ListFacturas::class)
        ->set('activeTab', 'todas')
        ->assertActionHidden(TestAction::make('anular')->table($factura))
        ->assertActionVisible(TestAction::make('anular')->table($nueva));
});

test('al anular la factura el pedido también se puede anular; sin motivo no se anula', function (): void {
    Cai::factory()->create(['punto_emision' => '001']);

    $pedido = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);
    imprimir($pedido, $this->encargados['COP'], ModoImpresion::Originales);
    $factura = Factura::query()->where('pedido_id', $pedido->id)->sole();

    expect(fn () => app(AnularFacturaEnBodega::class)->ejecutar($factura, $this->encargados['COP'], '  ', false))
        ->toThrow(ReglaNegocioException::class, 'Escriba por qué se anula la factura.');

    app(AnularFacturaEnBodega::class)->ejecutar($factura, $this->encargados['COP'], 'El cliente ya no lo quiso', false);

    expect($factura->fresh()?->estado)->toBe(EstadoFactura::Anulada)
        ->and($pedido->fresh()?->estado)->toBe(EstadoPedido::Anulado)
        ->and(fn () => app(AnularFacturaEnBodega::class)->ejecutar($factura, $this->encargados['COP'], 'otra vez', false))
        ->toThrow(ReglaNegocioException::class, 'ya está anulada');
});

test('en Facturas el encargado ve solo las de su bodega', function (): void {
    Cai::factory()->create();

    $deCop = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);
    $deOco = pedidoValidado($this->oco, $this->vendedores['OCO'], $this->gravado, $this->exento);

    imprimir([$deCop, $deOco], $this->admin, ModoImpresion::Originales);

    $facturaCop = Factura::query()->where('pedido_id', $deCop->id)->sole();
    $facturaOco = Factura::query()->where('pedido_id', $deOco->id)->sole();

    $this->actingAs($this->encargados['COP']);

    Livewire::test(ListFacturas::class)
        ->assertCanSeeTableRecords([$facturaCop])
        ->assertCanNotSeeTableRecords([$facturaOco]);

    // Administración ve las dos y las busca también por el número del pedido.
    $this->actingAs($this->admin);

    Livewire::test(ListFacturas::class)
        ->assertCanSeeTableRecords([$facturaCop, $facturaOco])
        ->searchTable((string) $deOco->numero)
        ->assertCanSeeTableRecords([$facturaOco])
        ->assertCanNotSeeTableRecords([$facturaCop]);
});

test('el CAI se valida: formato, rango que no choque con otro; queda asignado a sus bodegas', function (): void {
    Cai::factory()->rango(1, 100)->create(['establecimiento' => '000', 'punto_emision' => '001']);

    $this->actingAs($this->admin);

    $datos = [
        'cai'             => 'a1b2c3-d4e5f6-a7b8c9-d0e1f2-a3b4c5-d6',
        'establecimiento' => '000',
        'punto_emision'   => '001',
        'tipo_documento'  => Cai::FACTURA,
        'rango_desde'     => 50,
        'rango_hasta'     => 200,
        'fecha_limite'    => today()->addMonths(6)->format('Y-m-d'),
        'bodegas'         => [$this->cop->id],
        'activo'          => true,
    ];

    Livewire::test(ManageCais::class)
        ->callAction('create', data: [...$datos, 'cai' => 'NO-ES-UN-CAI'])
        ->assertHasActionErrors(['cai']);

    Livewire::test(ManageCais::class)
        ->callAction('create', data: $datos)
        ->assertHasActionErrors(['rango_hasta']);

    Livewire::test(ManageCais::class)
        ->callAction('create', data: [...$datos, 'rango_desde' => 101, 'rango_hasta' => 600])
        ->assertHasNoActionErrors();

    $nuevo = Cai::query()->where('cai', 'A1B2C3-D4E5F6-A7B8C9-D0E1F2-A3B4C5-D6')->sole();

    expect($nuevo->siguiente)->toBe(101)
        ->and($nuevo->bodegas->pluck('id')->all())->toBe([$this->cop->id])
        ->and(Cai::paraBodega($this->cop->id)?->id)->toBe($nuevo->id)
        ->and(Cai::paraBodega($this->oco->id)?->id)->not->toBe($nuevo->id);
});

test('los datos fiscales se guardan desde la pantalla de CAI', function (): void {
    $this->actingAs($this->admin);

    $datos = [
        'razon_social'     => 'Inversiones Hozana S.A.',
        'nombre_comercial' => 'Alianza Hozana',
        'rtn'              => '123',
        'direccion'        => 'Barrio Mercedes, Santa Rosa de Copán',
        'telefono'         => '2662-1111',
        'correo'           => 'facturas@alianza.hn',
        'leyenda'          => null,
    ];

    Livewire::test(ManageCais::class)
        ->callAction('datosFiscales', data: $datos)
        ->assertHasActionErrors(['rtn']);

    Livewire::test(ManageCais::class)
        ->callAction('datosFiscales', data: [...$datos, 'rtn' => '05019000999999'])
        ->assertHasNoActionErrors();

    $fiscales = DatosFiscales::actual();

    expect($fiscales->razon_social)->toBe('INVERSIONES HOZANA S.A.')
        ->and($fiscales->rtn)->toBe('05019000999999')
        ->and($fiscales->correo)->toBe('facturas@alianza.hn')
        ->and($fiscales->estanCompletos())->toBeTrue();
});

test('la pantalla de CAI muestra los datos fiscales y avisa del CAI de prueba y de las bodegas sin CAI; el CAI ya usado no se borra', function (): void {
    $propio = Cai::factory()->para($this->cop)->create(['punto_emision' => '001']);
    $prueba = Cai::factory()->create(['cai' => Cai::PRUEBA, 'punto_emision' => '999']);
    $prueba->forceFill(['siguiente' => $prueba->rango_desde + 3])->save();

    $this->actingAs($this->admin);

    Livewire::test(ManageCais::class)
        ->assertOk()
        ->assertSee('RTN 0501-9000-123456')
        ->assertSee('Se factura con un CAI de prueba')
        ->assertDontSee('Sin CAI de facturas vigente')
        ->assertSee('Sin CAI de notas de crédito vigente')
        ->assertSee('000-001-01')
        ->assertSee('sigue 00000004')
        ->assertActionVisible(TestAction::make('delete')->table($propio))
        ->assertActionHidden(TestAction::make('delete')->table($prueba));

    $propio->update(['activo' => false]);
    $prueba->update(['activo' => false]);

    Livewire::test(ManageCais::class)
        ->assertSee('Sin CAI de facturas vigente')
        ->assertDontSee('Se factura con un CAI de prueba');
});

test('dos bodegas imprimiendo con el mismo CAI global sacan números seguidos, sin repetir ni saltar', function (): void {
    $cai = Cai::factory()->create(['punto_emision' => '001']);

    $deCop = [];
    $deOco = [];

    foreach (range(1, 3) as $n) {
        $deCop[] = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);
        $deOco[] = pedidoValidado($this->oco, $this->vendedores['OCO'], $this->gravado, $this->exento);
    }

    // Lotes que se cruzan: cada bodega imprime lo suyo, una y otra vez.
    imprimir([$deCop[0], $deCop[1]], $this->encargados['COP'], ModoImpresion::Originales);
    imprimir([$deOco[0]], $this->encargados['OCO'], ModoImpresion::Originales);
    imprimir([$deCop[2]], $this->encargados['COP'], ModoImpresion::Originales);
    imprimir([$deOco[1], $deOco[2]], $this->encargados['OCO'], ModoImpresion::Originales);

    $correlativos = Factura::query()->orderBy('correlativo')->pluck('correlativo')->all();

    expect($correlativos)->toBe([1, 2, 3, 4, 5, 6])
        ->and($cai->fresh()?->siguiente)->toBe(7)
        ->and(Factura::query()->distinct()->count('numero'))->toBe(6);
});

test('si se corrige el inicio del rango antes de usarlo, el primer número sale de ahí', function (): void {
    $cai = Cai::factory()->rango(1, 5000)->create(['punto_emision' => '001']);

    $cai->update(['rango_desde' => 501, 'rango_hasta' => 1000]);

    expect($cai->fresh()?->siguiente)->toBe(501);

    $pedido = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);
    imprimir($pedido, $this->encargados['COP'], ModoImpresion::Originales);

    expect(Factura::query()->sole()->numero)->toBe('000-001-01-00000501');
});

test('la ruta de la factura es la del vendedor que lleva el municipio del cliente; si ninguna, la primera suya', function (): void {
    $pedido = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);
    $municipio = Municipio::query()->findOrFail($pedido->cliente->municipio_id);
    $vendedor = $this->vendedores['COP']->id;

    expect(Ruta::delPedido($pedido))->toBeNull();

    Ruta::factory()->create(['bodega_id' => $this->cop->id, 'nombre' => 'RUTA A'])->vendedores()->attach($vendedor);
    expect(Ruta::delPedido($pedido)?->nombre)->toBe('RUTA A');

    Ruta::factory()->cubre($municipio)->create(['bodega_id' => $this->cop->id, 'nombre' => 'RUTA B'])->vendedores()->attach($vendedor);
    expect(Ruta::delPedido($pedido->fresh() ?? $pedido)?->nombre)->toBe('RUTA B');
});

test('la factura sale en el papel de la bodega (media carta para la LX-350 o carta); ?hoja= lo cambia y el original lo sigue siendo', function (): void {
    Cai::factory()->para($this->cop)->rango(1, 50)->create();
    $pedido = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);

    $this->actingAs($this->encargados['COP']);
    $url = imprimir($pedido, $this->encargados['COP'], ModoImpresion::Originales)->url();

    // De fábrica: papel continuo media carta, con los botones para cambiarlo.
    $this->get($url)
        ->assertOk()
        ->assertSee('size: 8.5in 5.5in', false)
        ->assertSee('hoja=carta', false)
        ->assertDontSee('REIMPRESIÓN')
        ->assertDontSee('SIN VALOR FISCAL');

    // Cambiado en la hoja: la firma no cuenta ?hoja=, sigue saliendo como original.
    $this->get($url.'&hoja=carta')
        ->assertOk()
        ->assertSee('size: 8.5in 11in', false)
        ->assertDontSee('REIMPRESIÓN')
        ->assertDontSee('SIN VALOR FISCAL');

    // Bodega con impresora normal: carta sin escoger nada.
    $this->cop->update(['formato_factura' => FormatoFactura::Carta]);

    $this->get(route('pedidos.imprimir', $pedido))->assertOk()->assertSee('size: 8.5in 11in', false);
    $this->get(route('pedidos.imprimir', ['pedido' => $pedido, 'hoja' => 'continuo']))->assertOk()->assertSee('size: 8.5in 5.5in', false);
    $this->get(route('pedidos.imprimir', ['pedido' => $pedido, 'hoja' => 'otro']))->assertOk()->assertSee('size: 8.5in 11in', false);
});

test('cada bodega escoge en qué papel salen sus facturas', function (): void {
    expect($this->cop->fresh()?->formato_factura)->toBe(FormatoFactura::Continuo);

    $this->actingAs($this->admin);

    Livewire::test(ManageBodegas::class)
        ->callTableAction('edit', $this->cop, data: ['formato_factura' => FormatoFactura::Carta->value])
        ->assertHasNoTableActionErrors();

    expect($this->cop->fresh()?->formato_factura)->toBe(FormatoFactura::Carta)
        ->and($this->oco->fresh()?->formato_factura)->toBe(FormatoFactura::Continuo);
});

test('en la factura las cajas y las unidades de un producto van en un renglón (Bulto y Unid.); el regalo de la promoción, en el suyo', function (): void {
    // Por cada unidad de toalla, 1 unidad del exento gratis.
    $toalla = Producto::factory()->precio(20.0, 25.0)->create();
    $promo = Promocion::factory()->para($toalla, $this->exento)->create();

    $pedido = Pedido::query()->create([
        'bodega_id'   => $this->cop->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $this->cop->id])->id,
        'vendedor_id' => $this->vendedores['COP']->id,
        'fecha'       => now(),
    ]);
    $pedido->items()->create(['producto_id' => $this->exento->id, 'presentacion_id' => caja($this->exento)->id, 'cantidad' => 3]);
    $pedido->items()->create(['producto_id' => $this->exento->id, 'presentacion_id' => presentacion($this->exento)->id, 'cantidad' => 4]);
    $pedido->items()->create(['producto_id' => $toalla->id, 'presentacion_id' => presentacion($toalla)->id, 'cantidad' => 2]);
    $pedido->items()->create(['producto_id' => $this->gravado->id, 'presentacion_id' => presentacion($this->gravado)->id, 'cantidad' => 1]);
    app(RecalcularPedido::class)->ejecutar($pedido);

    $renglones = RenglonFactura::delPedido($pedido->fresh(ImprimirPedidoController::RELACIONES) ?? $pedido, validado: false);

    // 3 CJ y 4 UN en un renglón; la toalla solo en UN (CJ vacía); el regalo
    // (2 UN del exento) aparte, debajo de la toalla que lo ganó, sin cobro.
    expect(array_map(fn (RenglonFactura $renglon): array => [$renglon->producto()->id, $renglon->cajas(), $renglon->unidades(), $renglon->esRegalo()], $renglones))->toBe([
        [$this->exento->id, 3, 4, false],
        [$toalla->id, null, 2, false],
        [$this->exento->id, null, 2, true],
        [$this->gravado->id, null, 1, false],
    ])
        // Un solo precio por unidad: 3 CJ10 + 4 UN son 34 unidades a 50.
        ->and($renglones[0]->precioUnidad())->toBe(50.0)
        ->and($renglones[0]->total())->toBe(1700.0)
        ->and($renglones[1]->precioUnidad())->toBe(25.0)
        ->and($renglones[2]->total())->toBe(0.0)
        ->and($renglones[2]->notas())->toBe(["Gratis por la promoción {$promo->codigo}"]);

    $this->actingAs($this->encargados['COP'])
        ->get(route('pedidos.imprimir', ['pedido' => $pedido, 'hoja' => 'carta']))
        ->assertOk()
        ->assertSeeInOrder(['Bulto', 'Unid.', 'Código', $this->exento->descripcion, $toalla->descripcion, "Gratis por la promoción {$promo->codigo}", $this->gravado->descripcion]);
});

test('cada cantidad va con su medida: en Bulto las cajas, los sacos y los fardos (SQ, FB), en Unid. las unidades; abajo qué es cada una', function (): void {
    // Un saco que se vende solo en saco (su base es SQ) y un fardo de 6 que también se vende por unidad.
    $azucar = Producto::factory()->exento()->precio(900.0, 1000.0)->create(['descripcion' => 'AZUCAR SACO 50 LB']);
    presentacion($azucar)->forceFill(['unidad_medida_id' => UnidadMedida::query()->where('codigo', 'SQ')->valueOrFail('id')])->save();
    $papel = Producto::factory()->precio(20.0, 25.0)->conPresentacion('FB', 6)->create(['descripcion' => 'PAPEL HIGIENICO 4 ROLLOS']);

    $pedido = Pedido::query()->create([
        'bodega_id'   => $this->cop->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $this->cop->id])->id,
        'vendedor_id' => $this->vendedores['COP']->id,
        'fecha'       => now(),
    ]);
    $pedido->items()->create(['producto_id' => $this->exento->id, 'presentacion_id' => caja($this->exento)->id, 'cantidad' => 3]);
    $pedido->items()->create(['producto_id' => $azucar->id, 'presentacion_id' => presentacion($azucar)->id, 'cantidad' => 2]);
    $pedido->items()->create(['producto_id' => $papel->id, 'presentacion_id' => presentacion($papel, 6)->id, 'cantidad' => 5]);
    $pedido->items()->create(['producto_id' => $papel->id, 'presentacion_id' => presentacion($papel)->id, 'cantidad' => 4]);
    app(RecalcularPedido::class)->ejecutar($pedido);

    $pedido = $pedido->fresh(ImprimirPedidoController::RELACIONES) ?? $pedido;
    $renglones = RenglonFactura::delPedido($pedido, validado: false);
    $leyenda = 'CJ = caja, SQ = saco, FB = fardo, UN = unidad';

    expect(array_map(fn (RenglonFactura $renglon): array => [$renglon->bulto(), $renglon->suelto()], $renglones))->toBe([
        ['3 CJ', null],
        ['2 SQ', null],
        ['5 FB', '4 UN'],
    ])
        ->and(RenglonFactura::leyenda($renglones))->toBe($leyenda);

    // En carta y en la matricial.
    $this->actingAs($this->encargados['COP'])
        ->get(route('pedidos.imprimir', ['pedido' => $pedido, 'hoja' => 'carta']))
        ->assertOk()
        ->assertSeeInOrder(['Bulto', 'Unid.', 'Código', '3 CJ', '2 SQ', '5 FB', '4 UN', $leyenda]);

    $texto = implode("\n", (new FacturaMatricial(DatosFiscales::actual()))->paginas($pedido)[0]);

    expect($texto)->toContain('Bulto')
        ->toContain('Unid.')
        ->toContain('2 SQ')
        ->toContain($leyenda);
});

test('en la LX-350 la factura sale en texto para QZ Tray: lo mismo en pantalla y en el ESC/P, con un salto de página por forma', function (): void {
    $cai = Cai::factory()->para($this->cop)->rango(1, 50)->create();
    $pedido = pedidoValidado($this->cop, $this->vendedores['COP'], $this->gravado, $this->exento);

    $this->actingAs($this->encargados['COP']);
    $resultado = imprimir($pedido, $this->encargados['COP'], ModoImpresion::Originales);
    $factura = Factura::query()->where('pedido_id', $pedido->id)->sole();

    $html = $this->get($resultado->url())
        ->assertOk()
        ->assertSee('size: 8.5in 5.5in', false)
        ->assertSee('id="escp"', false)
        ->assertSee('qz-tray', false)
        ->assertSee('CAI: '.$cai->cai)
        ->assertSee('SON: SETECIENTOS TREINTA LEMPIRAS CON 00/100')
        ->getContent();

    $bytes = (string) base64_decode(trim(Str::betweenFirst(Str::after((string) $html, 'id="escp"'), '>', '</script>')), true);
    $paginas = (new FacturaMatricial(DatosFiscales::actual()))->paginas($pedido->fresh(ImprimirPedidoController::RELACIONES) ?? $pedido);

    // El mismo texto: arranca con ESC @, cada forma termina con su salto de página.
    expect($bytes)->toStartWith("\x1B@")
        // 12 cpi sin letra comprimida, aunque la impresora la traiga de fábrica.
        ->and($bytes)->toContain("\x1BM\x12\x1BW\x00")
        ->and($bytes)->toEndWith("\x0C\x1B@")
        ->and(substr_count($bytes, "\x0C"))->toBe(1)
        ->and($paginas)->toHaveCount(1)
        ->and($bytes)->toContain(implode("\r\n", $paginas[0]))
        ->and($bytes)->toContain($factura->numero)
        ->and(count($paginas[0]))->toBeLessThanOrEqual(42)
        ->and(max(0, ...array_map(strlen(...), $paginas[0])))->toBeLessThanOrEqual(92);

    // Por partes: el negocio cierra con la raya del establecimiento y el cliente abre con la suya.
    // Los importes van alineados ("L." en una columna, los montos por el punto), con una raya encima del TOTAL.
    $texto = implode("\n", $paginas[0]);
    $importes = array_values(array_filter($paginas[0], fn (string $linea): bool => preg_match('/(Importe [A-Za-z0-9% ]+|Sub Total|Descuento|I\.S\.V\. 1[58]%|TOTAL): +L\./', $linea) === 1));

    expect($texto)->toMatch('/=+ Establecimiento: [^\n]+ =+/')
        ->toMatch('/-+ Cliente -+/')
        ->toContain('FACTURA No. '.$factura->numero)
        ->toContain('Rango autorizado: '.$factura->rango_desde.' al '.$factura->rango_hasta)
        ->toMatch('/ -{20,}\n[^\n]*TOTAL: +L\. +[\d,]+\.\d\d/')
        ->and($importes)->toHaveCount(9)
        ->and(array_unique(array_map(fn (string $linea): int|false => strpos($linea, 'L.'), $importes)))->toHaveCount(1)
        ->and(array_unique(array_map(strlen(...), $importes)))->toBe([92]);

    // En carta (impresora normal) no lleva ESC/P: se imprime con el diálogo del navegador.
    $this->get($resultado->url(FormatoFactura::Carta))->assertOk()->assertDontSee('id="escp"', false);

    // La vista previa del modal muestra el texto, sin mandar nada a la impresora.
    $this->get(route('pedidos.vista-previa', ['pedido' => $pedido->id, 'modo' => 'copia', 'hoja' => 'continuo']))
        ->assertOk()
        ->assertSee($factura->numero)
        ->assertDontSee('id="escp"', false);
});

test('en la LX-350 una factura larga sigue en otra forma: el encabezado en la primera, "Continua en la pagina…", "Pagina X de Y" y los totales en la última', function (): void {
    $pedido = Pedido::query()->create([
        'bodega_id'   => $this->cop->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $this->cop->id])->id,
        'vendedor_id' => $this->vendedores['COP']->id,
        'fecha'       => now(),
    ]);
    $codigos = [];

    foreach (range(1, 30) as $i) {
        $producto = Producto::factory()->precio(80.0, 100.0)->create();
        $pedido->items()->create(['producto_id' => $producto->id, 'presentacion_id' => presentacion($producto)->id, 'cantidad' => $i]);
        $codigos[] = $producto->codigo;
    }

    app(RecalcularPedido::class)->ejecutar($pedido);

    $paginas = (new FacturaMatricial(DatosFiscales::actual()))->paginas($pedido->fresh(ImprimirPedidoController::RELACIONES) ?? $pedido);
    $todas = count($paginas);
    $primera = implode("\n", $paginas[0]);
    $ultima = implode("\n", $paginas[$todas - 1]);
    $texto = implode("\n", array_merge(...$paginas));

    expect($todas)->toBeGreaterThan(1)
        ->and($primera)->toContain('PEDIDO No. ')->toContain('Pagina 1 de '.$todas)->toContain(' Continua en la pagina 2 ')->not->toContain('TOTAL:')
        ->and($ultima)->toContain('(continuacion)')->toContain("Pagina {$todas} de {$todas}")->toContain('TOTAL:')
        ->not->toContain('Establecimiento:')->not->toContain('Continua en la pagina');

    foreach ($paginas as $lineas) {
        expect(count($lineas))->toBeLessThanOrEqual(42)
            ->and(max(0, ...array_map(strlen(...), $lineas)))->toBeLessThanOrEqual(92);
    }

    // Cada producto sale una sola vez.
    foreach ($codigos as $codigo) {
        expect(substr_count($texto, $codigo))->toBe(1);
    }

    $bytes = (new FacturaMatricial(DatosFiscales::actual()))->escp($paginas);

    expect(substr_count($bytes, "\x0C"))->toBe($todas);
});

test('en la LX-350 el texto va sin tildes ni eñes', function (): void {
    expect(FacturaMatricial::ascii('PULPERÍA LA PEÑA · N° 5, ¿Qué? ¡Sí!'))->toBe('PULPERIA LA PENA - No. 5, Que? Si!');
});
