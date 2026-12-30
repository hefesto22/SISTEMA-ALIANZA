<?php

declare(strict_types=1);

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Jaremar\FacturarServicio;
use App\Domain\Jaremar\ServicioJaremar;
use App\Enums\EstadoFactura;
use App\Enums\Rol;
use App\Filament\Resources\FacturasJaremar\FacturaJaremarResource;
use App\Filament\Resources\FacturasJaremar\Pages\CreateFacturaJaremar;
use App\Filament\Resources\FacturasJaremar\Pages\ListFacturasJaremar;
use App\Filament\Resources\Pedidos\Actions\ImprimirPedidoAction;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Http\Controllers\ImprimirFacturaServicioController;
use App\Models\Bodega;
use App\Models\Cai;
use App\Models\DatosFiscales;
use App\Models\Factura;
use App\Models\FacturaServicio;
use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Once;
use Livewire\Livewire;

/**
 * La factura mensual de servicios a Jaremar (2026-12-30): los montos de la
 * hoja, el número del CAI de Copán, una por mes, y que solo la ve Sophia.
 * Los datos son los de noviembre 2026: su factura fue de L 1,423,166.40.
 */
const VENTAS_DE_NOVIEMBRE = ['DALI0002' => '3,113,349', 'DALI0001' => '4,119,259', 'DALI0003' => '3,543,704', 'DALI0004' => '1,009,743'];

const TARIFAS_DE_NOVIEMBRE = ['DALI0002' => '10.5', 'DALI0001' => '10.5', 'DALI0003' => '10.5', 'DALI0004' => '10.5'];

beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    $this->travelTo(CarbonImmutable::parse('2026-12-14 09:15:00'));

    $this->cop = Bodega::factory()->create(['codigo' => 'COP', 'nombre' => 'Santa Rosa de Copán']);
    $this->cai = Cai::factory()->para($this->cop)->rango(100, 200)->create(['establecimiento' => '001', 'punto_emision' => '001']);

    $this->sophia = User::factory()->create(['name' => 'SOPHIA DENISSE CARDONA', 'codigo' => 'HO53', 'bodega_id' => $this->cop->id]);
    $this->sophia->assignRole([Rol::Bodega->value, Rol::Promociones->value, Rol::FacturasJaremar->value]);

    DatosFiscales::actual()->update([
        'razon_social' => 'Distribuciones Alianza S. de R.L.',
        'rtn'          => '04019015773411',
        'direccion'    => 'Santa Rosa de Copán, Col. Villa Belén, calle hacia el CUROC, 1 cuadra delante de Importadora Leo',
        'telefono'     => '3314-5426',
        'correo'       => 'distribucionesalianza@gmail.com',
    ]);

    $this->noviembre = CarbonImmutable::parse('2026-11-01');
    $this->facturar = fn (): FacturaServicio => app(FacturarServicio::class)->emitir($this->noviembre, VENTAS_DE_NOVIEMBRE, TARIFAS_DE_NOVIEMBRE, $this->sophia);
});

test('con la hoja de noviembre da lo mismo que la factura que se le hizo a Jaremar, y toma el siguiente número del CAI de Copán', function (): void {
    $factura = ($this->facturar)();

    expect($factura->numero)->toBe('001-001-01-00000100')
        ->and($this->cai->fresh()?->siguiente)->toBe(101)
        ->and($factura->importe_gravado)->toBe(1237536.0)
        ->and($factura->isv)->toBe(185630.4)
        ->and($factura->total)->toBe(1423166.4)
        ->and($factura->emitida_por)->toBe($this->sophia->id)
        ->and($factura->items->map(fn ($item): array => [$item->codigo, $item->subtotal, $item->isv, $item->total])->all())->toBe([
            ['DALI0001', 432522.0, 64878.3, 497400.3],
            ['DALI0002', 326902.0, 49035.3, 375937.3],
            ['DALI0003', 372089.0, 55813.35, 427902.35],
            ['DALI0004', 106023.0, 15903.45, 121926.45],
        ])
        ->and(ServicioJaremar::cuadra($factura->total, 1423166.2))->toBeTrue()
        ->and(ServicioJaremar::cuadra($factura->total, 1423266.2))->toBeFalse()
        // No es una venta de producto.
        ->and(Factura::query()->count())->toBe(0);
});

test('se imprime en la LX-350 con el mismo formato que las demás facturas', function (): void {
    $factura = ($this->facturar)();
    $this->actingAs($this->sophia);

    $this->get(ImprimirFacturaServicioController::url($factura))
        ->assertOk()
        ->assertSeeText('FACTURA No. 001-001-01-00000100')
        ->assertSeeText('DISTRIBUCIONES ALIANZA S. DE R.L.')
        ->assertSeeText('Establecimiento: SANTA ROSA DE COPAN')
        ->assertSeeText($this->cai->cai)
        ->assertSeeText('GRUPO JAREMAR DE HONDURAS S.A. DE C.V.')
        ->assertSeeText('RTN: 08019017952895   Tel: 2238-2484')
        ->assertSeeText('Bulto Unid. Codigo')
        ->assertSeeText('OTROS SERVICIOS DE OPERACION')
        ->assertSeeText('SANTA BARBARA - NOV-2026')
        ->assertSeeText('INTIBUCA - NOV-2026')
        ->assertSeeText('Pago: CONTADO')
        ->assertSeeText('Fin del Detalle de la Factura')
        ->assertSeeText('SON: UN MILLON CUATROCIENTOS VEINTITRES MIL CIENTO SESENTA Y SEIS LEMPIRAS CON 40/100')
        ->assertSeeText('Firma de Recibido')
        ->assertDontSee('SIN VALOR FISCAL')
        ->assertDontSee('Pagina 1 de')
        ->assertSee('id="escp"', escape: false);

    // Sin el enlace firmado sale como copia.
    $this->get(route('facturas-jaremar.imprimir', $factura))->assertOk()->assertSee('COPIA - SIN VALOR FISCAL');
});

test('una por mes: si está mala se anula, y la nueva sale con otro número y dice a cuál sustituye', function (): void {
    $mala = ($this->facturar)();

    expect(fn () => ($this->facturar)())->toThrow(ReglaNegocioException::class, 'Noviembre 2026 ya tiene factura (001-001-01-00000100)');
    expect($this->cai->fresh()?->siguiente)->toBe(101);

    app(FacturarServicio::class)->anular($mala, $this->sophia, 'La venta de Ocotepeque estaba mal');
    $nueva = ($this->facturar)();

    expect($mala->fresh()?->estado)->toBe(EstadoFactura::Anulada)
        ->and($mala->fresh()?->motivo_anulacion)->toBe('LA VENTA DE OCOTEPEQUE ESTABA MAL')
        ->and($nueva->numero)->toBe('001-001-01-00000101')
        ->and($nueva->reemplaza_a_id)->toBe($mala->id);

    $this->actingAs($this->sophia)->get(ImprimirFacturaServicioController::url($nueva))->assertSeeText('Sustituye a la factura No. 001-001-01-00000100, ANULADA');
    $this->get(ImprimirFacturaServicioController::url($mala))->assertSeeText('ANULADA');
    expect(fn () => app(FacturarServicio::class)->reimprimir($mala->refresh()))->toThrow(ReglaNegocioException::class, 'está anulada');
});

test('sin ventas, sin CAI o sin datos fiscales no se factura ni se gasta un número', function (): void {
    expect(fn () => app(FacturarServicio::class)->emitir($this->noviembre, [], TARIFAS_DE_NOVIEMBRE, $this->sophia))->toThrow(ReglaNegocioException::class, 'Escriba la venta');

    $this->cai->update(['activo' => false]);
    expect(fn () => ($this->facturar)())->toThrow(ReglaNegocioException::class, 'no tiene un CAI vigente');

    $this->cai->update(['activo' => true]);
    DatosFiscales::actual()->update(['direccion' => null]);
    expect(fn () => ($this->facturar)())->toThrow(ReglaNegocioException::class, 'Faltan los datos fiscales');

    expect(FacturaServicio::query()->count())->toBe(0)->and($this->cai->fresh()?->siguiente)->toBe(100);
});

test('Sophia escribe las ventas, ve si cuadra con la hoja, y factura e imprime de una vez', function (): void {
    $this->actingAs($this->sophia);

    $pagina = Livewire::test(CreateFacturaJaremar::class)
        ->assertOk()
        ->assertSet('mes', '2026-12')
        ->set('mes', '2026-11')
        ->assertSet('tarifas.DALI0001', '10.5')
        ->assertSee('Escríbalo para comparar');

    // Sin ventas no abre la hoja.
    $pagina->mountAction('facturar')->assertNotified('Todavía no se puede facturar');

    foreach (VENTAS_DE_NOVIEMBRE as $codigo => $venta) {
        $pagina->set("ventas.{$codigo}", $venta);
    }

    $pagina->assertSee('1,423,166.40')
        ->set('hoja', '1,423,166.2')
        ->assertSee('Cuadra')
        ->set('hoja', '1,500,000')
        ->assertSee('No cuadra')
        ->set('hoja', '1,423,166.2')
        ->mountAction('facturar')
        ->assertMountedActionModalSee(['Facturar e imprimir', 'Factura a Jaremar · Noviembre 2026', 'Así sale en la Epson LX-350'])
        ->callMountedAction()
        ->assertDispatched(ImprimirPedidoAction::EVENTO)
        ->dispatch('hoja-impresa')
        ->assertRedirect(FacturaJaremarResource::getUrl());

    expect(FacturaServicio::query()->sole()->total)->toBe(1423166.4);

    // El mismo mes otra vez: avisa.
    Livewire::test(CreateFacturaJaremar::class)->assertDontSee('ya tiene factura')->set('mes', '2026-11')->assertSee('ya tiene factura');

    $factura = FacturaServicio::query()->sole();

    Livewire::test(ListFacturasJaremar::class)
        ->assertCanSeeTableRecords([$factura])
        ->assertSee('Noviembre 2026')
        ->mountTableAction('ver', $factura)
        ->assertMountedActionModalSee('Así sale en la Epson LX-350')
        ->unmountTableAction()
        ->callTableAction('reimprimir', $factura)
        ->assertDispatched(ImprimirPedidoAction::EVENTO)
        ->callTableAction('anular', $factura, data: ['motivo' => 'Estaba mal'])
        ->assertHasNoTableActionErrors()
        ->assertTableActionHidden('reimprimir', $factura)
        ->assertTableActionHidden('anular', $factura);

    expect($factura->fresh()?->impresiones)->toBe(2)->and($factura->fresh()?->estaAnulada())->toBeTrue();
});

test('la tarifa que se cambia queda para la siguiente factura', function (): void {
    app(FacturarServicio::class)->emitir($this->noviembre, VENTAS_DE_NOVIEMBRE, ['DALI0001' => '11'] + TARIFAS_DE_NOVIEMBRE, $this->sophia);

    $this->actingAs($this->sophia);
    Livewire::test(CreateFacturaJaremar::class)->assertSet('tarifas.DALI0001', '11')->assertSet('tarifas.DALI0002', '10.5');
});

test('solo la ven Sophia y el super admin; administración y los demás no, y en hosana nadie', function (): void {
    $factura = ($this->facturar)();
    $url = FacturaJaremarResource::getUrl();

    $administracion = User::factory()->create();
    $administracion->assignRole(Rol::Administrador->value);
    $encargado = User::factory()->create(['bodega_id' => $this->cop->id]);
    $encargado->assignRole(Rol::Bodega->value);
    $super = User::factory()->create();
    $super->assignRole(Utils::getSuperAdminName());

    foreach ([$administracion, $encargado] as $usuario) {
        $this->actingAs($usuario)->get($url)->assertForbidden();
        $this->get(FacturaJaremarResource::getUrl('create'))->assertForbidden();
        $this->get(ImprimirFacturaServicioController::url($factura))->assertForbidden();
    }

    foreach ([$this->sophia, $super] as $usuario) {
        $this->actingAs($usuario)->get($url)->assertOk()->assertSee('Facturas a Jaremar');
        $this->get(FacturaJaremarResource::getUrl('create'))->assertOk();
    }

    DatosFiscales::actual()->update(['rtn' => '04019015749280']);
    Once::flush();

    $this->actingAs($super)->get($url)->assertForbidden();
});

test('el rol solo lo da el super admin, y Sophia no lo pierde si administración la edita', function (): void {
    $administracion = User::factory()->create();
    $administracion->assignRole(Rol::Administrador->value);
    $this->sophia->forceFill(['created_by' => $administracion->id])->save();

    $this->actingAs($administracion);
    Livewire::test(EditUser::class, ['record' => $this->sophia->getRouteKey()])
        ->assertDontSee('Hace la factura mensual de servicios a Jaremar')
        ->fillForm(['phone' => '99887766'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($this->sophia->fresh()?->hasRole(Rol::FacturasJaremar->value))->toBeTrue()
        ->and($this->sophia->fresh()?->hasRole(Rol::Bodega->value))->toBeTrue();
});
