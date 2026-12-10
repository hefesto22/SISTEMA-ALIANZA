<?php

declare(strict_types=1);

use App\Domain\Comisiones\CerrarPeriodoComision;
use App\Domain\Comisiones\ComisionesDelPeriodo;
use App\Domain\Comisiones\Escala;
use App\Domain\Comisiones\FilaComision;
use App\Domain\Comisiones\GuardarEscalaBodega;
use App\Domain\Comisiones\GuardarGrupoComision;
use App\Domain\Comisiones\GuardarMetaComision;
use App\Domain\Comisiones\GuardarProductosDelGrupo;
use App\Domain\Comisiones\PeriodoComision;
use App\Domain\Comisiones\ReabrirPeriodoComision;
use App\Domain\Comisiones\ResumenVendedor;
use App\Domain\Devoluciones\RegistrarDevolucion;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Facturacion\AnularFactura;
use App\Domain\Pedidos\CorregirPedido;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Domain\Reportes\KpisVentas;
use App\Domain\Reportes\Periodo;
use App\Enums\FrecuenciaComision;
use App\Enums\ModoImpresion;
use App\Enums\Rol;
use App\Enums\TipoDevolucion;
use App\Exports\ComisionesExcel;
use App\Filament\Pages\Comisiones;
use App\Filament\Pages\KpisVentas as PaginaKpis;
use App\Filament\Pages\MisMetas;
use App\Filament\Resources\ComisionGrupos\ComisionGrupoResource;
use App\Filament\Resources\ComisionGrupos\Pages\ManageComisionGrupos;
use App\Filament\Resources\ComisionMetas\ComisionMetaResource;
use App\Filament\Widgets\MisMetasWidget;
use App\Models\Bodega;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\ComisionEscalaBodega;
use App\Models\ComisionGrupo;
use App\Models\ComisionGrupoProducto;
use App\Models\ComisionLiquidacion;
use App\Models\ComisionPeriodo;
use App\Models\Configuracion;
use App\Models\Municipio;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Ruta;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Comisiones por grupo sobre la venta neta FACTURADA (sin ISV, ya con
 * descuentos): se paga el % del escalón alcanzado sobre toda la venta del
 * grupo. Quincenal (1-14 y 15-fin de mes) o mensual; al cerrar queda lo
 * pagado y lo anulado después se descuenta en el siguiente. La meta es del
 * mes: la primera quincena es adelanto y la segunda completa el mes. Las
 * devoluciones con crédito bajan la venta (se paga del 1 al 5 del mes
 * siguiente para descontarlas); las de después del cierre, en el siguiente.
 *
 * LIMPIEZA: 0.5% desde 0, 1% desde 800, 2% desde 1,000 (montos chicos para
 * las cuentas). El jabón (LIMPIEZA en las dos bodegas, gravado) a L 100 sin
 * ISV; el arroz (sin grupo, exento) a L 50.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');
    $this->travelTo(CarbonImmutable::parse('2026-11-10 09:00:00'));
    facturacionLista();
    // El sistema paga mensual (de fábrica); aquí se prueba también la cuenta por quincena.
    Configuracion::actual()->update(['comision_frecuencia' => FrecuenciaComision::Quincenal]);

    $this->copan = Bodega::factory()->create(['codigo' => 'COP', 'nombre' => 'BODEGA COPÁN']);
    $this->ocote = Bodega::factory()->create(['codigo' => 'OCO', 'nombre' => 'BODEGA OCOTEPEQUE']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);
    $this->encargado = User::factory()->create(['bodega_id' => $this->copan->id]);
    $this->encargado->assignRole(Rol::Bodega->value);

    $this->ana = vendedorDeComision('ANA', 'V01', $this->copan);
    $this->beto = vendedorDeComision('BETO', 'V02', $this->copan);
    $this->carla = vendedorDeComision('CARLA', 'V03', $this->ocote);

    $detergentes = Categoria::factory()->create(['nombre' => 'DETERGENTES']);
    $alimentos = Categoria::factory()->create(['nombre' => 'ALIMENTOS']);
    $this->jabon = Producto::factory()->precio(80.0, 100.0)->create(['categoria_id' => $detergentes->id]);
    $this->arroz = Producto::factory()->exento()->precio(40.0, 50.0)->create(['categoria_id' => $alimentos->id]);

    $this->limpieza = app(GuardarGrupoComision::class)->ejecutar(null, [
        'nombre'    => 'Limpieza',
        'escalones' => [['desde' => 0, 'porcentaje' => 0.5], ['desde' => 800, 'porcentaje' => 1], ['desde' => 1000, 'porcentaje' => 2]],
    ]);

    foreach ([$this->copan, $this->ocote] as $bodega) {
        GuardarProductosDelGrupo::agregarLibres($this->limpieza, $bodega->id, [$this->jabon->id]);
    }
});

function vendedorDeComision(string $nombre, string $codigo, Bodega $bodega): User
{
    $vendedor = User::factory()->create(['name' => $nombre, 'codigo' => $codigo, 'bodega_id' => $bodega->id]);
    $vendedor->assignRole(Rol::Vendedor->value);

    return $vendedor;
}

/**
 * Pedido del vendedor, despachado e impreso (con su factura): [[producto, unidades], …].
 * $salen: lo que bodega mandó de una línea, si no es lo pedido [índice de la línea => unidades].
 *
 * @param list<array{0: Producto, 1: int}> $lineas
 * @param array<int, int> $salen
 */
function facturaDeComision(object $t, User $vendedor, array $lineas, ?Cliente $cliente = null, array $salen = []): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $vendedor->bodega_id,
        'cliente_id'  => ($cliente ?? Cliente::factory()->create(['bodega_id' => $vendedor->bodega_id]))->id,
        'vendedor_id' => $vendedor->id,
        'fecha'       => now(),
    ]);

    $despachado = [];

    foreach ($lineas as $i => [$producto, $cantidad]) {
        $linea = $pedido->items()->create(['producto_id' => $producto->id, 'presentacion_id' => presentacion($producto)->id, 'cantidad' => $cantidad]);

        if (isset($salen[$i])) {
            $despachado[$linea->id] = $salen[$i];
        }
    }

    app(RecalcularPedido::class)->ejecutar($pedido);
    $pedido = app(ValidarDespacho::class)->ejecutar($pedido, $despachado, $t->admin);
    imprimir($pedido, $t->admin, ModoImpresion::Originales);

    return $pedido->fresh() ?? $pedido;
}

function comisionDe(PeriodoComision $periodo, User $vendedor): ResumenVendedor
{
    foreach ((new ComisionesDelPeriodo($periodo))->vendedores() as $resumen) {
        if ($resumen->id === $vendedor->id) {
            return $resumen;
        }
    }

    throw new RuntimeException("{$vendedor->name} no está en las comisiones del {$periodo->texto()}.");
}

function quincena(string $fecha): PeriodoComision
{
    return PeriodoComision::para(CarbonImmutable::parse($fecha), FrecuenciaComision::Quincenal, 14);
}

test('la escala: el % del escalón alcanzado sobre toda la venta, la meta y lo que falta', function (): void {
    $escala = Escala::de([['desde' => '100,000', 'porcentaje' => 2], ['desde' => 0, 'porcentaje' => 0.5], ['desde' => 80000, 'porcentaje' => 1]]);

    expect($escala->comision(105000))->toBe(2100.0)
        ->and($escala->porcentaje(99999.99))->toBe(1.0)
        ->and($escala->comision(70000))->toBe(350.0)
        ->and($escala->meta())->toBe(100000.0)
        ->and($escala->siguiente(85000))->toBe(['desde' => 100000.0, 'porcentaje' => 2.0])
        ->and($escala->texto())->toBe('0.5% · 1% desde L. 80,000 · 2% desde L. 100,000')
        ->and(Escala::error([['desde' => 0, 'porcentaje' => 1], ['desde' => '0', 'porcentaje' => 2]]))->toBe('Hay dos escalones desde L. 0.')
        ->and(Escala::error([]))->toBe('Agregue al menos un escalón.');
});

test('se cuenta la venta sin ISV y el % del escalón alcanzado se paga sobre toda la venta del grupo', function (): void {
    // ANA: 10 jabones (1,000 + 150 de ISV) y 4 arroces (200, sin grupo). BETO: 7 jabones (700).
    facturaDeComision($this, $this->ana, [[$this->jabon, 10], [$this->arroz, 4]]);
    facturaDeComision($this, $this->beto, [[$this->jabon, 7]]);

    $periodo = PeriodoComision::actual();
    $ana = comisionDe($periodo, $this->ana);
    $beto = comisionDe($periodo, $this->beto);

    expect($ana->ventaTotal)->toBe(1200.0)
        ->and($ana->filas)->toHaveCount(1)
        ->and($ana->filas[0]->base)->toBe(1000.0)
        ->and($ana->filas[0]->porcentaje)->toBe(2.0)
        ->and($ana->filas[0]->comision)->toBe(20.0)
        ->and($ana->filas[0]->llegoALaMeta())->toBeTrue()
        ->and($beto->filas[0]->porcentaje)->toBe(0.5)
        ->and($beto->filas[0]->comision)->toBe(3.5)
        ->and($beto->filas[0]->faltante())->toBe(100.0)
        ->and((new ComisionesDelPeriodo($periodo))->totales())->toBe(['venta' => 1900.0, 'base' => 1700.0, 'comision' => 23.5, 'facturas' => 2, 'vendedores' => 2])
        // CARLA no vendió: aparece en cero (ve sus metas).
        ->and(comisionDe($periodo, $this->carla)->comision())->toBe(0.0)
        // Solo Copán.
        ->and(array_map(fn (ResumenVendedor $v): string => (string) $v->codigo, (new ComisionesDelPeriodo($periodo, $this->copan->id))->vendedores()))->toBe(['V01', 'V02']);
});

test('lo que bodega manda de más no cuenta para la comisión y lo que manda de menos baja la venta', function (): void {
    // ANA pidió 10 jabones y 4 arroces; bodega mandó 12 jabones (2 de más) y 3 arroces (1 de menos).
    $pedido = facturaDeComision($this, $this->ana, [[$this->jabon, 10], [$this->arroz, 4]], salen: [0 => 12, 1 => 3]);
    $ana = comisionDe(PeriodoComision::actual(), $this->ana);

    // Al cliente se le cobra lo que salió (12 × 100 + 3 × 50); al vendedor le cuentan 10 jabones y 3 arroces.
    expect($pedido->subtotal)->toBe(1350.0)
        ->and($ana->ventaTotal)->toBe(1150.0)
        ->and($ana->filas[0]->base)->toBe(1000.0)
        ->and($ana->filas[0]->porcentaje)->toBe(2.0)
        ->and($ana->filas[0]->comision)->toBe(20.0);
});

test('un vendedor puede tener su propia escala; el encargado solo se la pone a los de su bodega', function (): void {
    app(GuardarMetaComision::class)->ejecutar(null, $this->limpieza->id, $this->beto->id, [['desde' => 0, 'porcentaje' => 1], ['desde' => 500, 'porcentaje' => 3]], $this->encargado);

    expect(fn () => app(GuardarMetaComision::class)->ejecutar(null, $this->limpieza->id, $this->carla->id, [['desde' => 0, 'porcentaje' => 1]], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'su bodega')
        ->and(fn () => app(GuardarMetaComision::class)->ejecutar(null, $this->limpieza->id, $this->beto->id, [['desde' => 0, 'porcentaje' => 2]], $this->admin))
        ->toThrow(ReglaNegocioException::class, 'ya tiene su meta');

    facturaDeComision($this, $this->beto, [[$this->jabon, 7]]);
    $beto = comisionDe(PeriodoComision::actual(), $this->beto);

    expect($beto->filas[0]->propia)->toBeTrue()
        ->and($beto->filas[0]->porcentaje)->toBe(3.0)
        ->and($beto->filas[0]->comision)->toBe(21.0);
});

test('cada bodega pone sus montos del grupo (si no, usa los del grupo); el encargado solo los de su bodega; la meta propia manda', function (): void {
    // Copán: 1% desde 0 y 3% desde 500 (allí se vende menos). Ocotepeque usa la del grupo.
    $this->actingAs($this->encargado);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(ManageComisionGrupos::class)
        ->callTableAction('bodega', $this->limpieza, data: [
            'propia'    => true,
            'escalones' => [['desde' => '0', 'porcentaje' => 1], ['desde' => '500', 'porcentaje' => 3]],
        ])
        ->assertHasNoTableActionErrors();

    $undoRepeaterFake();

    expect(ComisionEscalaBodega::query()->sole()->bodega_id)->toBe($this->copan->id)
        ->and(fn () => app(GuardarEscalaBodega::class)->ejecutar($this->limpieza->id, $this->ocote->id, [['desde' => 0, 'porcentaje' => 9]], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'su bodega');

    // ANA (Copán), CARLA (Ocotepeque) y BETO (Copán, con meta propia) venden 700 cada uno.
    app(GuardarMetaComision::class)->ejecutar(null, $this->limpieza->id, $this->beto->id, [['desde' => 0, 'porcentaje' => 2]], $this->admin);
    facturaDeComision($this, $this->ana, [[$this->jabon, 7]]);
    facturaDeComision($this, $this->carla, [[$this->jabon, 7]]);
    facturaDeComision($this, $this->beto, [[$this->jabon, 7]]);

    $periodo = PeriodoComision::actual();
    $ana = comisionDe($periodo, $this->ana)->filas[0];
    $carla = comisionDe($periodo, $this->carla)->filas[0];
    $beto = comisionDe($periodo, $this->beto)->filas[0];

    expect([$ana->porcentaje, $ana->comision, $ana->deBodega, $ana->meta])->toBe([3.0, 21.0, true, 500.0])
        ->and([$carla->porcentaje, $carla->deBodega])->toBe([0.5, false])
        ->and([$beto->porcentaje, $beto->propia, $beto->deBodega])->toBe([2.0, true, false]);

    // Administración la quita: Copán vuelve a la del grupo.
    app(GuardarEscalaBodega::class)->ejecutar($this->limpieza->id, $this->copan->id, null, $this->admin);

    expect(ComisionEscalaBodega::query()->count())->toBe(0)
        ->and(comisionDe($periodo, $this->ana)->filas[0]->porcentaje)->toBe(0.5);
});

test('quincenas del 1 al 14 y del 15 a fin de mes (por la fecha de la factura); o mensual', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-14 23:30:00'));
    facturaDeComision($this, $this->ana, [[$this->jabon, 10]]);
    $this->travelTo(CarbonImmutable::parse('2026-11-15 08:00:00'));
    facturaDeComision($this, $this->ana, [[$this->jabon, 5]]);

    expect(comisionDe(quincena('2026-11-01'), $this->ana)->filas[0]->base)->toBe(1000.0)
        ->and(comisionDe(quincena('2026-11-20'), $this->ana)->filas[0]->base)->toBe(500.0)
        ->and(PeriodoComision::actual()->texto())->toBe('15 al 30 de noviembre de 2026');

    Configuracion::actual()->update(['comision_frecuencia' => FrecuenciaComision::Mensual]);

    expect(PeriodoComision::actual()->clave())->toBe('2026-11-01_2026-11-30')
        ->and(comisionDe(PeriodoComision::actual(), $this->ana)->comision())->toBe(30.0);
});

test('al cerrar queda lo pagado; lo que se anula después se descuenta en el siguiente y la factura que la sustituye entra en el siguiente', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-14 09:00:00'));
    $pedido = facturaDeComision($this, $this->ana, [[$this->jabon, 10]]);
    $q1 = quincena('2026-11-01');

    $this->travelTo(CarbonImmutable::parse('2026-11-14 17:00:00'));
    $cierre = app(CerrarPeriodoComision::class)->ejecutar($q1, $this->admin, 'pagado');

    expect($cierre->comision)->toBe(20.0)
        ->and(ComisionLiquidacion::query()->where('comision_periodo_id', $cierre->id)->sole()->porcentaje)->toBe(2.0);

    // Cambiar la escala no toca lo pagado.
    $this->limpieza->update(['escalones' => [['desde' => 0, 'porcentaje' => 10]]]);
    expect(comisionDe($q1, $this->ana)->comision())->toBe(20.0);
    $this->limpieza->update(['escalones' => [['desde' => 0, 'porcentaje' => 0.5], ['desde' => 800, 'porcentaje' => 1], ['desde' => 1000, 'porcentaje' => 2]]]);

    // Esa misma tarde (ya cerrado) regresan 2 jabones que no se entregaron: se
    // corrige el pedido, se anula la factura (1,000, ya pagada) y sale otra por 800.
    $this->travelTo(CarbonImmutable::parse('2026-11-14 18:00:00'));
    app(CorregirPedido::class)->ejecutar($pedido, [$pedido->items()->sole()->id => 8], $this->admin, 'no se entregaron 2');
    imprimir($pedido->fresh() ?? $pedido, $this->admin, ModoImpresion::Originales);
    // Y el 20 vende 15 más (1,500).
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00'));
    facturaDeComision($this, $this->ana, [[$this->jabon, 15]]);

    $q2 = PeriodoComision::actual();
    $ana = comisionDe($q2, $this->ana);

    // 800 (rezagada: con fecha del 14, se emitió después de cerrar) + 1,500 − 1,000 = 1,300 → 2%.
    expect($ana->filas[0]->venta)->toBe(2300.0)
        ->and($ana->filas[0]->anulado)->toBe(1000.0)
        ->and($ana->filas[0]->base)->toBe(1300.0)
        ->and($ana->filas[0]->comision)->toBe(26.0)
        ->and((new ComisionesDelPeriodo($q2))->anuladas())->toBe(1);

    $this->travelTo(CarbonImmutable::parse('2026-11-30 17:00:00'));
    app(CerrarPeriodoComision::class)->ejecutar($q2, $this->admin);

    // Ya descontada: no se vuelve a descontar.
    expect((new ComisionesDelPeriodo(quincena('2026-12-01')))->anuladas())->toBe(0);
});

test('las devoluciones con crédito bajan la venta: las del mes si se registran antes de cerrar (del 1 al 5) y las de después en el siguiente cierre; un cambio no', function (): void {
    Configuracion::actual()->update(['notas_credito' => false, 'comision_frecuencia' => FrecuenciaComision::Mensual]);
    $noviembre = PeriodoComision::para(CarbonImmutable::parse('2026-11-01'), FrecuenciaComision::Mensual, 14);
    $pedido = facturaDeComision($this, $this->ana, [[$this->jabon, 12]]);
    $linea = $pedido->items()->sole();

    // El 2 de diciembre, antes de cerrar noviembre, regresan 3 dañados con crédito y 1 por cambio.
    $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00:00'));
    app(RegistrarDevolucion::class)->ejecutar($pedido, TipoDevolucion::Credito, [$linea->id => ['danadas' => 3]], $this->admin);
    app(RegistrarDevolucion::class)->ejecutar($pedido, TipoDevolucion::Cambio, [$linea->id => ['danadas' => 1]], $this->admin);

    // 1,200 − 300 = 900 → 1 %.
    $ana = comisionDe($noviembre, $this->ana);
    expect($ana->filas[0]->venta)->toBe(1200.0)
        ->and($ana->filas[0]->devuelto)->toBe(300.0)
        ->and($ana->filas[0]->base)->toBe(900.0)
        ->and($ana->filas[0]->comision)->toBe(9.0)
        ->and($ana->ventaTotal)->toBe(900.0)
        ->and((new ComisionesDelPeriodo($noviembre))->devoluciones())->toBe(1);

    $this->travelTo(CarbonImmutable::parse('2026-12-03 09:00:00'));
    $cierre = app(CerrarPeriodoComision::class)->ejecutar($noviembre, $this->admin);
    $ana = comisionDe($noviembre, $this->ana);

    expect($cierre->comision)->toBe(9.0)
        ->and(ComisionLiquidacion::query()->where('comision_periodo_id', $cierre->id)->sole()->devuelto)->toBe(300.0)
        ->and($ana->filas[0]->devuelto)->toBe(300.0)
        ->and($ana->ventaTotal)->toBe(900.0)
        ->and((new ComisionesDelPeriodo($noviembre))->devoluciones())->toBe(1);

    // Ya cerrado, el 10 regresan 2 más con crédito y vende 5 (500): esos 200 se descuentan en diciembre.
    $this->travelTo(CarbonImmutable::parse('2026-12-10 09:00:00'));
    app(RegistrarDevolucion::class)->ejecutar($pedido, TipoDevolucion::Credito, [$linea->id => ['danadas' => 2]], $this->admin);
    facturaDeComision($this, $this->ana, [[$this->jabon, 5]]);

    $diciembre = PeriodoComision::actual();
    $ana = comisionDe($diciembre, $this->ana);

    expect($diciembre->clave())->toBe('2026-12-01_2026-12-31')
        ->and($ana->filas[0]->venta)->toBe(500.0)
        ->and($ana->filas[0]->devuelto)->toBe(200.0)
        ->and($ana->filas[0]->base)->toBe(300.0)
        ->and($ana->filas[0]->comision)->toBe(1.5)
        ->and((new ComisionesDelPeriodo($diciembre))->devoluciones())->toBe(1);

    $this->travelTo(CarbonImmutable::parse('2027-01-02 09:00:00'));
    app(CerrarPeriodoComision::class)->ejecutar($diciembre, $this->admin);

    // Ya descontadas: no se vuelven a descontar.
    expect((new ComisionesDelPeriodo(PeriodoComision::actual()))->devoluciones())->toBe(0);
});

test('si se anula una factura pagada que ya tenía una devolución descontada, solo se descuenta lo que quedaba', function (): void {
    Configuracion::actual()->update(['notas_credito' => false]);
    $pedido = facturaDeComision($this, $this->ana, [[$this->jabon, 12]]);
    app(RegistrarDevolucion::class)->ejecutar($pedido, TipoDevolucion::Credito, [$pedido->items()->sole()->id => ['danadas' => 3]], $this->admin);

    $this->travelTo(CarbonImmutable::parse('2026-11-14 17:00:00'));
    app(CerrarPeriodoComision::class)->ejecutar(quincena('2026-11-01'), $this->admin);

    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00'));
    app(AnularFactura::class)->ejecutar($pedido->factura ?? throw new RuntimeException('Sin factura.'), $this->admin, 'prueba');
    facturaDeComision($this, $this->ana, [[$this->jabon, 15]]);

    // 1,500 − (1,200 − 300) = 600; el mes: 900 + 600 = 1,500 → 2 % = 30, menos los 9 adelantados.
    $ana = comisionDe(quincena('2026-11-20'), $this->ana);
    expect($ana->filas[0]->anulado)->toBe(900.0)
        ->and($ana->filas[0]->devuelto)->toBe(0.0)
        ->and($ana->filas[0]->base)->toBe(600.0)
        ->and($ana->filas[0]->comision)->toBe(21.0);
});

test('la meta es del mes: la primera quincena se paga como adelanto y a fin de mes se completa con el escalón del mes', function (): void {
    // Ya se venían cerrando comisiones (octubre cerrado): la primera quincena se tiene que cerrar antes.
    app(CerrarPeriodoComision::class)->ejecutar(quincena('2026-10-20'), $this->admin);

    // Del 1 al 14 vende 300 (0.5%); del 15 al 30, 800: el mes va en 1,100 → 2%.
    facturaDeComision($this, $this->ana, [[$this->jabon, 3]]);
    $this->travelTo(CarbonImmutable::parse('2026-11-20 10:00:00'));
    facturaDeComision($this, $this->ana, [[$this->jabon, 8]]);

    $q1 = quincena('2026-11-01');
    $q2 = quincena('2026-11-15');
    $delMes = comisionDe($q2, $this->ana)->filas[0];

    expect(comisionDe($q1, $this->ana)->filas[0]->comision)->toBe(1.5)
        // La primera todavía no se cierra: se suma así como va.
        ->and((new ComisionesDelPeriodo($q2))->anteriorDelMes()['estado'] ?? null)->toBe(ComisionesDelPeriodo::ANTERIOR_POR_CERRAR)
        ->and([$delMes->base, $delMes->baseMes(), $delMes->porcentaje, $delMes->comisionMes(), $delMes->comision])->toBe([800.0, 1100.0, 2.0, 22.0, 20.5])
        ->and($delMes->llegoALaMeta())->toBeTrue();

    $this->travelTo(CarbonImmutable::parse('2026-11-30 17:00:00'));

    expect(fn () => app(CerrarPeriodoComision::class)->ejecutar($q2, $this->admin))
        ->toThrow(ReglaNegocioException::class, 'Primero cierre la quincena del 1 al 14 de noviembre de 2026');

    $primera = app(CerrarPeriodoComision::class)->ejecutar($q1, $this->admin);
    $segunda = app(CerrarPeriodoComision::class)->ejecutar($q2, $this->admin);
    $liquidacion = ComisionLiquidacion::query()->where('comision_periodo_id', $segunda->id)->sole();

    expect($primera->comision)->toBe(1.5)
        ->and($segunda->comision)->toBe(20.5)
        ->and([$liquidacion->base, $liquidacion->base_antes, $liquidacion->pagado_antes, $liquidacion->porcentaje])->toBe([800.0, 300.0, 1.5, 2.0])
        // En el mes se le pagó el 2% de 1,100.
        ->and($primera->comision + $segunda->comision)->toBe(22.0);

    $this->actingAs($this->ana);
    Livewire::test(MisMetas::class)
        ->fillForm(['periodo' => $q2->clave()])
        ->assertSee('L. 1,100.00')
        ->assertSee('ya se le adelantaron');
});

test('lo que se factura después de cerrar con fecha de ese periodo pasa al siguiente', function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-11-14 10:00:00'));
    facturaDeComision($this, $this->ana, [[$this->jabon, 10]]);
    app(CerrarPeriodoComision::class)->ejecutar(quincena('2026-11-01'), $this->admin);

    $this->travelTo(CarbonImmutable::parse('2026-11-14 16:00:00'));
    facturaDeComision($this, $this->ana, [[$this->jabon, 3]]);

    $q2 = new ComisionesDelPeriodo(quincena('2026-11-15'));

    expect($q2->rezagadas())->toBe(1)
        ->and(comisionDe(quincena('2026-11-15'), $this->ana)->filas[0]->base)->toBe(300.0)
        ->and(comisionDe(quincena('2026-11-01'), $this->ana)->filas[0]->base)->toBe(1000.0);
});

test('no se cierra antes del último día, dos veces ni uno anterior a otro cerrado; se reabre solo el último', function (): void {
    $q1 = quincena('2026-11-01');

    expect(fn () => app(CerrarPeriodoComision::class)->ejecutar($q1, $this->admin))
        ->toThrow(ReglaNegocioException::class, 'se cierra desde el 14/11/2026');

    $this->travelTo(CarbonImmutable::parse('2026-12-01 09:00:00'));
    $cierre1 = app(CerrarPeriodoComision::class)->ejecutar($q1, $this->admin);
    $cierre2 = app(CerrarPeriodoComision::class)->ejecutar(quincena('2026-11-15'), $this->admin);

    expect(fn () => app(CerrarPeriodoComision::class)->ejecutar($q1, $this->admin))->toThrow(ReglaNegocioException::class, 'ya está cerrado')
        ->and(fn () => app(CerrarPeriodoComision::class)->ejecutar(quincena('2026-10-20'), $this->admin))->toThrow(ReglaNegocioException::class, 'periodo posterior')
        ->and(fn () => app(ReabrirPeriodoComision::class)->ejecutar($cierre1))->toThrow(ReglaNegocioException::class, 'último');

    app(ReabrirPeriodoComision::class)->ejecutar($cierre2);

    expect(ComisionPeriodo::query()->count())->toBe(1);
});

test('KPIs: venta sin ISV, ranking de vendedores con su cobertura, grupos y zonas', function (): void {
    $municipio = Municipio::factory()->create();
    Ruta::factory()->cubre($municipio)->create(['bodega_id' => $this->copan->id])->vendedores()->attach($this->ana->id);
    $clientes = Cliente::factory()->count(4)->create(['bodega_id' => $this->copan->id, 'municipio_id' => $municipio->id]);

    facturaDeComision($this, $this->ana, [[$this->jabon, 10]], $clientes[0]);
    facturaDeComision($this, $this->ana, [[$this->arroz, 4]], $clientes[1]);
    facturaDeComision($this, $this->carla, [[$this->jabon, 3]]);

    $kpis = new KpisVentas(Periodo::de('mes'), null);
    $vendedores = $kpis->vendedores();

    expect($kpis->resumen()['venta'])->toBe(1500.0)
        ->and($kpis->resumen()['facturas'])->toBe(3)
        ->and($kpis->resumen()['ticket'])->toBe(500.0)
        ->and(array_column($vendedores, 'nombre'))->toBe(['ANA', 'CARLA'])
        ->and($vendedores[0]['cartera'])->toBe(4)
        ->and($vendedores[0]['cobertura'])->toBe(0.5)
        ->and(array_map(fn (array $g): array => [$g['nombre'], $g['venta']], $kpis->grupos()))->toBe([['LIMPIEZA', 1300.0], ['SIN GRUPO', 200.0]])
        ->and($kpis->zonas()[0]['venta'])->toBe(1200.0)
        ->and((new KpisVentas(Periodo::de('mes'), $this->ocote))->resumen()['venta'])->toBe(300.0);
});

test('pantallas: administración cierra y descarga el Excel; el encargado ve a sus vendedores; el vendedor solo sus metas', function (): void {
    facturaDeComision($this, $this->ana, [[$this->jabon, 10]]);
    facturaDeComision($this, $this->carla, [[$this->jabon, 3]]);
    $this->travelTo(CarbonImmutable::parse('2026-11-15 09:00:00'));
    $q1 = quincena('2026-11-01');
    Excel::fake();

    $this->actingAs($this->encargado);
    Livewire::test(Comisiones::class)
        ->fillForm(['periodo' => $q1->clave()])
        ->assertOk()
        ->assertSee('V01 · ANA')
        ->assertDontSee('V03 · CARLA')
        ->assertActionHidden('cerrar');

    $this->actingAs($this->admin);
    Livewire::test(Comisiones::class)
        ->fillForm(['periodo' => $q1->clave()])
        ->assertSee('V03 · CARLA')
        ->assertSee('L. 20.00')
        ->callAction('excel')
        ->callAction('cerrar', data: ['nota' => 'pagado el 15'])
        ->assertActionHidden('cerrar')
        ->assertActionVisible('reabrir');

    Excel::assertDownloaded('comisiones-2026-11-01_2026-11-14.xlsx', fn (ComisionesExcel $excel): bool => count($excel->sheets()) === 2);
    expect(ComisionPeriodo::query()->sole()->nota)->toBe('pagado el 15');

    $this->actingAs($this->ana);
    $this->get(Comisiones::getUrl())->assertForbidden();
    $this->get(PaginaKpis::getUrl())->assertForbidden();
    $this->get(MisMetas::getUrl())->assertOk();
    Livewire::test(MisMetas::class)
        ->fillForm(['periodo' => $q1->clave()])
        ->assertSee('LIMPIEZA')
        ->assertSee('L. 20.00')
        ->assertDontSee('CARLA');
    // En el escritorio: la quincena en curso (todavía sin venta).
    Livewire::test(MisMetasWidget::class)
        ->assertSee('Mis metas · 15 al 30 de noviembre de 2026')
        ->assertSee('LIMPIEZA');
});

test('Mis metas no enseña los grupos sin productos en la bodega del vendedor: salían en L. 0.00 y parecía que no subían', function (): void {
    app(GuardarGrupoComision::class)->ejecutar(null, [
        'nombre'    => 'Sin productos',
        'escalones' => [['desde' => 0, 'porcentaje' => 0.25]],
    ]);
    $soloOcote = app(GuardarGrupoComision::class)->ejecutar(null, [
        'nombre'    => 'Solo Ocote',
        'escalones' => [['desde' => 0, 'porcentaje' => 0.25]],
    ]);
    GuardarProductosDelGrupo::agregarLibres($soloOcote, $this->ocote->id, [$this->arroz->id]);

    // ANA es de Copán: SOLO OCOTE no tiene productos ahí.
    $this->actingAs($this->ana);

    Livewire::test(MisMetas::class)
        ->assertSee('LIMPIEZA')
        ->assertDontSee(['SIN PRODUCTOS', 'SOLO OCOTE']);
    Livewire::test(MisMetasWidget::class)
        ->assertSee('LIMPIEZA')
        ->assertDontSee(['SIN PRODUCTOS', 'SOLO OCOTE']);

    // CARLA es de Ocotepeque: ella sí.
    $this->actingAs($this->carla);

    Livewire::test(MisMetas::class)
        ->assertSee(['LIMPIEZA', 'SOLO OCOTE'])
        ->assertDontSee('SIN PRODUCTOS');

    // En Comisiones (una fila por vendedor, una columna por grupo) tampoco sale esa columna.
    $this->actingAs($this->admin);
    Livewire::test(Comisiones::class)
        ->assertSee(['LIMPIEZA', '0.5% · 1% 800 · 2% 1k'])
        ->assertDontSee('SIN PRODUCTOS');

    expect(array_column(Comisiones::columnas((new ComisionesDelPeriodo(PeriodoComision::actual()))->vendedores()), 'nombre'))->toBe(['LIMPIEZA', 'SOLO OCOTE']);
});

test('grupos: se crean con su escala y cada bodega escoge sus productos; un producto va en un solo grupo de la bodega', function (): void {
    $this->actingAs($this->admin);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(ManageComisionGrupos::class)
        ->callAction('create', data: [
            'nombre' => 'Hogar',
            'activo' => true,
            // El monto llega con el separador de miles del campo.
            'escalones' => [['desde' => '0', 'porcentaje' => 1], ['desde' => '5,000', 'porcentaje' => 1.5]],
        ])
        ->assertHasNoActionErrors();

    Livewire::test(ManageComisionGrupos::class)
        ->callAction('create', data: [
            'nombre'    => 'Repetido',
            'activo'    => true,
            'escalones' => [['desde' => 0, 'porcentaje' => 1], ['desde' => 0, 'porcentaje' => 2]],
        ])
        ->assertHasActionErrors(['escalones']);

    $undoRepeaterFake();

    $hogar = ComisionGrupo::query()->where('nombre', 'HOGAR')->sole();
    $guardar = app(GuardarProductosDelGrupo::class);
    $enHogar = fn (Bodega $bodega): array => ComisionGrupoProducto::query()->where('comision_grupo_id', $hogar->id)->where('bodega_id', $bodega->id)->pluck('producto_id')->all();

    expect($hogar->escala()->texto())->toBe('1% · 1.5% desde L. 5,000')
        ->and($hogar->productos()->count())->toBe(0)
        // El jabón ya está en LIMPIEZA en Ocotepeque: no entra en HOGAR ahí (y no se guarda nada).
        ->and(fn () => $guardar->ejecutar($hogar, $this->ocote, [$this->arroz->id, $this->jabon->id], $this->admin))
        ->toThrow(ReglaNegocioException::class, 'ya está en otro grupo de BODEGA OCOTEPEQUE: quítelo de ese grupo primero')
        ->and($enHogar($this->ocote))->toBe([]);

    // Administración escoge la bodega arriba y marca el arroz.
    Livewire::test(ManageComisionGrupos::class)
        ->filterTable('bodega', $this->ocote->id)
        ->callAction(TestAction::make('productos')->table($hogar), data: ['productos' => [$this->arroz->id]])
        ->assertHasNoActionErrors()
        ->assertNotified('HOGAR: 1 producto en BODEGA OCOTEPEQUE');

    // Se quita de LIMPIEZA en Ocotepeque y ya entra en HOGAR; en Copán sigue en LIMPIEZA.
    expect($guardar->ejecutar($this->limpieza, $this->ocote, [], $this->admin))->toBe(['agregados' => 0, 'quitados' => 1, 'total' => 0])
        ->and($guardar->ejecutar($hogar, $this->ocote, [$this->arroz->id, $this->jabon->id], $this->admin))->toBe(['agregados' => 1, 'quitados' => 0, 'total' => 2])
        ->and($enHogar($this->ocote))->toEqualCanonicalizing([$this->arroz->id, $this->jabon->id])
        ->and($this->limpieza->productos()->pluck('bodega_id')->all())->toBe([$this->copan->id]);

    // El encargado (Copán) arma solo su bodega: no ve el filtro y no puede tocar Ocotepeque.
    $this->actingAs($this->encargado);

    Livewire::test(ManageComisionGrupos::class)
        ->callAction(TestAction::make('productos')->table($hogar), data: ['productos' => [$this->arroz->id]])
        ->assertHasNoActionErrors();

    expect($enHogar($this->copan))->toBe([$this->arroz->id])
        ->and(fn () => $guardar->ejecutar($hogar, $this->ocote, [], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'su bodega')
        ->and($enHogar($this->ocote))->toHaveCount(2)
        // El encargado solo ve en Metas a los vendedores de su bodega.
        ->and(array_values(ComisionMetaResource::vendedores()))->toBe(['V01 · ANA', 'V02 · BETO']);
});

test('cada producto paga en el grupo que tiene en la bodega de la factura', function (): void {
    $alimentos = app(GuardarGrupoComision::class)->ejecutar(null, [
        'nombre'    => 'Alimentos',
        'escalones' => [['desde' => 0, 'porcentaje' => 1]],
    ]);
    // En Ocotepeque el arroz paga en ALIMENTOS; en Copán no está en ningún grupo.
    GuardarProductosDelGrupo::agregarLibres($alimentos, $this->ocote->id, [$this->arroz->id]);

    facturaDeComision($this, $this->ana, [[$this->arroz, 10]]);
    facturaDeComision($this, $this->carla, [[$this->arroz, 10]]);

    $periodo = PeriodoComision::actual();
    $fila = fn (User $vendedor): array => array_values(array_map(
        fn (FilaComision $f): array => [$f->venta, $f->comision],
        array_filter(comisionDe($periodo, $vendedor)->filas, fn (FilaComision $f): bool => $f->grupo === 'ALIMENTOS'),
    ));

    expect($fila($this->carla))->toBe([[500.0, 5.0]])
        ->and($fila($this->ana))->toBe([[0.0, 0.0]])
        ->and(array_map(fn (array $g): array => [$g['nombre'], $g['venta']], (new KpisVentas(Periodo::de('mes'), null))->grupos()))
        ->toBe([['ALIMENTOS', 500.0], ['SIN GRUPO', 500.0]]);
});

test('mensual: se cierra desde el 1 del mes siguiente para pagar del 1 al 5, ya con las devoluciones; la quincena, su último día', function (): void {
    $noviembre = PeriodoComision::para(CarbonImmutable::parse('2026-11-01'), FrecuenciaComision::Mensual, 14);

    expect($noviembre->sePuedeCerrar(CarbonImmutable::parse('2026-11-30')))->toBeFalse()
        ->and($noviembre->sePuedeCerrar(CarbonImmutable::parse('2026-12-01')))->toBeTrue()
        ->and($noviembre->cuandoSePaga())->toBe('del 1 al 5 de diciembre de 2026')
        ->and(quincena('2026-11-01')->sePuedeCerrar(CarbonImmutable::parse('2026-11-14')))->toBeTrue()
        ->and(quincena('2026-11-01')->cuandoSePaga())->toBe('el 15/11/2026')
        ->and(quincena('2026-11-20')->cuandoSePaga())->toBe('del 1 al 5 de diciembre de 2026');

    // Pagando mensual, el periodo solo ofrece meses: no los cierres por quincena de antes.
    app(CerrarPeriodoComision::class)->ejecutar(quincena('2026-10-01'), $this->admin);
    Configuracion::actual()->update(['comision_frecuencia' => FrecuenciaComision::Mensual]);

    expect(array_slice(Comisiones::periodos(), 0, 2))->toBe(['2026-11-01_2026-11-30' => 'Noviembre de 2026 · en curso', '2026-10-01_2026-10-31' => 'Octubre de 2026 · con quincenas cerradas'])
        ->and(Comisiones::periodos())->not->toHaveKey('2026-10-01_2026-10-14');

    $this->travelTo(CarbonImmutable::parse('2026-11-30 17:00:00'));

    expect(fn () => app(CerrarPeriodoComision::class)->ejecutar($noviembre, $this->admin))
        ->toThrow(ReglaNegocioException::class, 'se cierra desde el 01/12/2026');
});

test('PDF: una hoja por vendedor para pagarle (facturas, devoluciones y firmas); el encargado solo los de su bodega y el vendedor no entra', function (): void {
    Configuracion::actual()->update(['notas_credito' => false, 'comision_frecuencia' => FrecuenciaComision::Mensual]);
    $noviembre = PeriodoComision::para(CarbonImmutable::parse('2026-11-01'), FrecuenciaComision::Mensual, 14);
    $pedido = facturaDeComision($this, $this->ana, [[$this->jabon, 12], [$this->arroz, 2]]);
    facturaDeComision($this, $this->carla, [[$this->jabon, 3]]);
    $factura = $pedido->factura()->sole();
    $linea = $pedido->items()->where('producto_id', $this->jabon->id)->sole();

    // El 2 de diciembre, antes de cerrar noviembre, regresan 3 jabones con crédito.
    $this->travelTo(CarbonImmutable::parse('2026-12-02 09:00:00'));
    app(RegistrarDevolucion::class)->ejecutar($pedido, TipoDevolucion::Credito, [$linea->id => ['danadas' => 3]], $this->admin);
    $hoja = ['periodo' => $noviembre->clave(), 'embebido' => 1];

    // Facturado 1,300 (el arroz no tiene grupo) − 300 devueltos: cuentan 900 de LIMPIEZA → 1 % = 9.
    $this->actingAs($this->admin);
    $this->get(route('reportes.comisiones.imprimir', [...$hoja, 'vendedor' => $this->ana->id]))
        ->assertOk()
        ->assertSee(['Comisión de V01 · ANA', $factura->numero, 'L. 1,300.00', 'L. 300.00', 'L. 900.00', 'L. 9.00'])
        ->assertSee(['Se paga del 1 al 5 de diciembre de 2026', 'Todavía no se cierra', 'Recibí conforme'])
        ->assertDontSee('CARLA')
        ->assertDontSee('window.print');

    $this->get(route('reportes.comisiones.imprimir', $hoja))
        ->assertOk()
        ->assertSee(['Comisiones por vendedor', 'V01 · ANA', 'V03 · CARLA'])
        ->assertDontSee('V02 · BETO');

    Livewire::test(Comisiones::class)
        ->fillForm(['periodo' => $noviembre->clave()])
        ->assertSee('V01 · ANA')
        ->mountAction('pdf')
        ->assertMountedActionModalSeeHtml(['reportes/comisiones/imprimir', 'periodo=2026-11-01_2026-11-30', 'embebido=1']);

    Livewire::test(Comisiones::class)
        ->fillForm(['periodo' => $noviembre->clave()])
        ->mountAction('pdfVendedor', ['vendedor' => $this->ana->id])
        ->assertMountedActionModalSeeHtml(['reportes/comisiones/imprimir', 'vendedor='.$this->ana->id]);

    // El filtro de vendedor deja solo el suyo: en pantalla, en el Excel y en el PDF de arriba.
    $soloAna = Livewire::test(Comisiones::class)
        ->fillForm(['periodo' => $noviembre->clave(), 'vendedor_id' => $this->ana->id])
        ->assertSee('V01 · ANA')
        ->mountAction('pdf')
        ->assertMountedActionModalSeeHtml(['reportes/comisiones/imprimir', 'vendedor='.$this->ana->id]);

    expect(array_map(fn (ResumenVendedor $v): string => $v->nombre, $soloAna->instance()->datos()['vendedores']))->toBe(['ANA'])
        ->and($soloAna->instance()->nombreAlcance())->toBe('Todas las bodegas · V01 · ANA');

    $this->actingAs($this->encargado);
    $this->get(route('reportes.comisiones.imprimir', [...$hoja, 'bodega' => $this->ocote->id]))
        ->assertOk()
        ->assertSee('V01 · ANA')
        ->assertDontSee('CARLA');
    $this->get(route('reportes.comisiones.imprimir', [...$hoja, 'vendedor' => $this->carla->id]))->assertNotFound();
    // Un vendedor de otra bodega en el filtro no cuenta: salen los suyos.
    /** @var Comisiones $pagina */
    $pagina = Livewire::test(Comisiones::class)
        ->fillForm(['periodo' => $noviembre->clave(), 'vendedor_id' => $this->carla->id])
        ->instance();
    $vendedorId = $pagina->vendedorId();
    $opciones = $pagina->opcionesVendedor();

    expect($vendedorId)->toBeNull()
        ->and($opciones)->toBe([$this->ana->id => 'V01 · ANA', $this->beto->id => 'V02 · BETO']);

    $this->actingAs($this->ana);
    $this->get(route('reportes.comisiones.imprimir', $hoja))->assertForbidden();

    // Cerrado: lo que se pagó.
    $this->travelTo(CarbonImmutable::parse('2026-12-03 09:00:00'));
    app(CerrarPeriodoComision::class)->ejecutar($noviembre, $this->admin);

    $this->actingAs($this->admin);
    $this->get(route('reportes.comisiones.imprimir', [...$hoja, 'vendedor' => $this->ana->id]))
        ->assertOk()
        ->assertSee(['Cerrado el 03/12/2026', $factura->numero, 'L. 1,300.00', 'L. 300.00', 'L. 9.00'])
        ->assertDontSee('Todavía no se cierra');
});

test('con 4 grupos o más, una fila por vendedor que se abre para ver cada grupo; con menos, una columna por grupo', function (): void {
    facturaDeComision($this, $this->ana, [[$this->jabon, 10]]);
    $this->actingAs($this->admin);

    Livewire::test(Comisiones::class)
        ->assertSee(['LIMPIEZA', 'L. 20.00'])
        ->assertDontSee('Abrir todos');

    foreach (['Hogar', 'Bebidas', 'Dulces'] as $nombre) {
        $grupo = app(GuardarGrupoComision::class)->ejecutar(null, [
            'nombre'    => $nombre,
            'escalones' => [['desde' => 0, 'porcentaje' => 1]],
        ]);
        GuardarProductosDelGrupo::agregarLibres($grupo, $this->copan->id, [Producto::factory()->create()->id]);
    }

    // ANA vendió 1,000 de LIMPIEZA: llegó a la meta (2 % desde 1,000).
    Livewire::test(Comisiones::class)
        ->assertSee(['Abrir todos', 'V01 · ANA', '1 de 4 con venta', 'LIMPIEZA: meta cumplida', 'Sin venta en el periodo: BEBIDAS, DULCES, HOGAR', 'L. 20.00']);
});

test('Grupos de comisión dice de un vistazo, en la bodega que se ve, cuáles pagan y cuáles no, y qué productos no están en ningún grupo', function (): void {
    $this->actingAs($this->admin);
    $guardar = app(GuardarGrupoComision::class);
    $escala = [['desde' => 0, 'porcentaje' => 1]];
    $apagado = $guardar->ejecutar(null, ['nombre' => 'Apagado', 'activo' => false, 'escalones' => $escala]);
    $bebidas = $guardar->ejecutar(null, ['nombre' => 'Bebidas', 'escalones' => $escala]);
    // En Ocotepeque BEBIDAS lleva el arroz; en Copán no tiene nada.
    GuardarProductosDelGrupo::agregarLibres($bebidas, $this->ocote->id, [$this->arroz->id]);

    // Copán: LIMPIEZA paga (el jabón); BEBIDAS no tiene productos; APAGADO está apagado; el arroz no está en ningún grupo.
    expect(ComisionGrupoResource::resumen($this->copan->id))->toBe('BODEGA COPÁN: 1 paga comisión · 1 sin productos (no paga) · 1 apagado · 1 producto en ningún grupo (no paga)')
        ->and(ComisionGrupoResource::productosSinGrupo($this->copan->id)->pluck('id')->all())->toBe([$this->arroz->id])
        ->and(ComisionGrupoResource::resumen($this->ocote->id))->toBe('BODEGA OCOTEPEQUE: 2 pagan comisión · 1 apagado');

    // Arriba sale la primera bodega (Copán): primero los que pagan, luego los sin productos y al final los apagados (no por nombre).
    Livewire::test(ManageComisionGrupos::class)
        ->assertSeeInOrder(['LIMPIEZA', 'Paga comisión', '1 producto en BODEGA COPÁN', 'BEBIDAS', 'No paga: sin productos', 'APAGADO', 'Apagado: no paga'])
        ->assertActionVisible('sinGrupo')
        // En Ocotepeque BEBIDAS sí paga (va primero, por nombre) y no queda nada sin grupo.
        // (Después de un cambio la respuesta viene en JSON, con los acentos escapados: se revisa el orden por registros.)
        ->filterTable('bodega', $this->ocote->id)
        ->assertCanSeeTableRecords([$bebidas, $this->limpieza, $apagado], inOrder: true)
        ->assertActionHidden('sinGrupo');

    expect(ComisionGrupoResource::tarjeta($bebidas, $this->ocote->id)['estado'])->toBe('paga')
        ->and(ComisionGrupoResource::tarjeta($bebidas, $this->copan->id)['estado'])->toBe('sin-productos')
        ->and(ComisionGrupoResource::tarjeta($apagado, $this->ocote->id)['estado'])->toBe('apagado');
});
