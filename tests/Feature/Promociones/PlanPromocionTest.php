<?php

declare(strict_types=1);

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\AjustarExistencia;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Promociones\AvancePlan;
use App\Domain\Promociones\GuardarPlanPromocion;
use App\Domain\Promociones\UsoDePromociones;
use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Filament\Resources\Pedidos\Pages\CreatePedido;
use App\Filament\Resources\Pedidos\Pages\ViewPedido;
use App\Filament\Resources\Pedidos\Schemas\PedidoForm;
use App\Filament\Resources\PlanesPromocion\Pages\CreatePlanPromocion;
use App\Filament\Resources\PlanesPromocion\Pages\ListPlanesPromocion;
use App\Filament\Resources\PlanesPromocion\Pages\ViewPlanPromocion;
use App\Filament\Resources\PlanesPromocion\PlanPromocionResource;
use App\Filament\Resources\PlanesPromocion\Schemas\PlanPromocionForm;
use App\Filament\Resources\Promociones\Pages\ManagePromociones;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\PlanPromocion;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Proveedor;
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

    $this->proveedor = Proveedor::factory()->create(['nombre' => 'DEL MONTE']);

    // Dos sabores de la misma línea: UN a L 9.50 (costo 7.90) y CJ de 24.
    $this->manzana = Producto::factory()->precio(7.9, 9.5)->conCaja(24)->create(['descripcion' => 'NECTAR MANZANA TETRA 200', 'proveedor_id' => $this->proveedor->id]);
    $this->pera = Producto::factory()->precio(7.9, 9.5)->conCaja(24)->create(['descripcion' => 'NECTAR PERA TETRA 200', 'proveedor_id' => $this->proveedor->id]);
});

/**
 * Plan con una línea "24+1" de manzana y pera (cada sabor aparte, regala del mismo) y el tope dado.
 */
function planNectar(object $prueba, int $tope, ?User $usuario = null): PlanPromocion
{
    return app(GuardarPlanPromocion::class)->ejecutar(null, [
        'proveedor_id'  => $prueba->proveedor->id,
        'nombre'        => 'Plan OPL noviembre 2026',
        'vigente_desde' => today()->startOfMonth()->toDateString(),
        'vigente_hasta' => today()->endOfMonth()->toDateString(),
        'lineas'        => [
            ['id' => null, 'productos' => [$prueba->manzana->id, $prueba->pera->id], 'compra' => 24, 'regala' => 1, 'tope' => $tope],
        ],
    ], $usuario ?? $prueba->admin);
}

/**
 * Preventa con esas líneas [presentación, cuántas], recalculada como al guardarla.
 *
 * @param list<array{0: Presentacion, 1: int}> $lineas
 */
function preventaNectar(object $prueba, array $lineas, ?Bodega $bodega = null): Pedido
{
    $bodega ??= $prueba->bodega;
    $pedido = Pedido::query()->create([
        'bodega_id'   => $bodega->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $bodega->id])->id,
        'vendedor_id' => $prueba->vendedor->id,
        'fecha'       => now(),
    ]);

    foreach ($lineas as [$presentacion, $cantidad]) {
        $pedido->items()->create(['producto_id' => $presentacion->producto_id, 'presentacion_id' => $presentacion->id, 'cantidad' => $cantidad]);
    }

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

/**
 * Unidades de regalo del pedido.
 */
function regaloDe(Pedido $pedido): int
{
    return (int) $pedido->items()->where('bonificacion', true)->sum('cantidad');
}

test('cada línea del plan queda como promoción gratis que cuenta unidades, con su tope', function (): void {
    $plan = planNectar($this, 1000);
    $linea = $plan->promociones()->with(Promocion::PARA_CALCULAR)->sole();

    expect($plan->nombre)->toBe('PLAN OPL NOVIEMBRE 2026')
        ->and($linea->plan_id)->toBe($plan->id)
        ->and($linea->mecanica())->toBe('24+1')
        ->and($linea->tope_unidades)->toBe(1000)
        ->and($linea->esBonificacion())->toBeTrue()
        ->and($linea->nombre)->toBe('24+1 NECTAR MANZANA TETRA 200 Y 1 MÁS')
        ->and($linea->condiciones->pluck('producto_id')->all())->toBe([$this->manzana->id, $this->pera->id])
        ->and($linea->condiciones->pluck('presentacion_id')->all())->toBe([presentacion($this->manzana)->id, presentacion($this->pera)->id])
        ->and($linea->resumen())->toBe('Por cada 24 unidades de un mismo producto (NECTAR MANZANA TETRA 200 o NECTAR PERA TETRA 200) lleva 1 unidad de ese mismo producto gratis; no se mezclan')
        ->and($linea->enPartes())->toBe([
            'mecanica'  => '24+1',
            'titulo'    => '',
            'compra'    => 'Por cada 24 unidades de un mismo producto (no se mezclan)',
            'productos' => ['NECTAR MANZANA TETRA 200', 'NECTAR PERA TETRA 200'],
            'lleva'     => 'Lleva 1 unidad de ese mismo producto gratis',
        ])
        ->and(GuardarPlanPromocion::porcentaje(24, 1, presentacion($this->manzana), presentacion($this->manzana)))->toBe(4.17);
});

test('24+1 cuenta cada sabor aparte (sueltas o en caja) y regala del mismo sabor: no se mezclan', function (): void {
    planNectar($this, 1000);

    // 12 UN de manzana + 12 de pera no completan nada.
    expect(regaloDe(preventaNectar($this, [[presentacion($this->manzana), 12], [presentacion($this->pera), 12]])))->toBe(0)
        // 2 CJ24 de manzana = 48 → 2.
        ->and(regaloDe(preventaNectar($this, [[caja($this->manzana), 2]])))->toBe(2)
        // 23 no alcanzan.
        ->and(regaloDe(preventaNectar($this, [[presentacion($this->pera), 23]])))->toBe(0);

    // 12 de manzana + 1 CJ24 de pera: el regalo es 1 UN de pera.
    $pedido = preventaNectar($this, [[presentacion($this->manzana), 12], [caja($this->pera), 1]]);
    $regalos = $pedido->items()->where('bonificacion', true)->get();

    expect($regalos)->toHaveCount(1)
        ->and($regalos->sole()->producto_id)->toBe($this->pera->id)
        ->and($regalos->sole()->presentacion_id)->toBe(presentacion($this->pera)->id)
        ->and($regalos->sole()->cantidad)->toBe(1);

    // 24 de cada uno: 1 de manzana y 1 de pera.
    $ambos = preventaNectar($this, [[caja($this->manzana), 1], [caja($this->pera), 1]]);

    expect($ambos->items()->where('bonificacion', true)->orderBy('producto_id')->pluck('cantidad', 'producto_id')->all())
        ->toBe([$this->manzana->id => 1, $this->pera->id => 1]);
});

test('el regalo es el que dice la hoja: cada producto cuenta aparte y lo del mismo regalo se junta', function (): void {
    $grande = Producto::factory()->precio(14.0, 17.0)->conCaja(12)->create(['descripcion' => 'NECTAR MANZANA TETRA 330', 'proveedor_id' => $this->proveedor->id]);

    $plan = app(GuardarPlanPromocion::class)->ejecutar(null, [
        'proveedor_id'  => $this->proveedor->id,
        'nombre'        => 'Plan OPL noviembre 2026',
        'vigente_desde' => today()->startOfMonth()->toDateString(),
        'vigente_hasta' => today()->endOfMonth()->toDateString(),
        'lineas'        => [
            // Los sabores de 200 regalan manzana 200; la de 330 también (otra presentación).
            ['id' => null, 'productos' => [$this->manzana->id, $this->pera->id], 'compra' => 24, 'regala' => 1, 'regalo_id' => $this->manzana->id, 'tope' => 5],
            ['id' => null, 'productos' => [$grande->id], 'compra' => 12, 'regala' => 1, 'regalo_id' => $this->manzana->id, 'tope' => 5],
        ],
    ], $this->admin);
    [$sabores, $otra] = $plan->promociones()->with(Promocion::PARA_CALCULAR)->orderBy('id')->get()->all();
    $regalos = fn (Pedido $pedido): array => $pedido->items()->where('bonificacion', true)->orderBy('promocion_id')->get()
        ->map(fn (PedidoItem $item): array => [$item->promocion_id, $item->producto_id, $item->cantidad])->all();

    expect($sabores->regala_el_mismo)->toBeFalse()
        ->and($sabores->resumen())->toBe('Por cada 24 unidades de un mismo producto (NECTAR MANZANA TETRA 200 o NECTAR PERA TETRA 200) lleva 1 unidad de NECTAR MANZANA TETRA 200 gratis; no se mezclan')
        ->and($otra->resumen())->toBe('Por cada 12 unidades de NECTAR MANZANA TETRA 330 lleva 1 unidad de NECTAR MANZANA TETRA 200 gratis')
        ->and($sabores->enPartes()['lleva'])->toBe('Lleva 1 unidad de NECTAR MANZANA TETRA 200 gratis');

    // 24 de pera → 1 de manzana.
    expect($regalos(preventaNectar($this, [[caja($this->pera), 1]])))->toBe([[$sabores->id, $this->manzana->id, 1]])
        // 24 de pera + 24 de manzana → 2 de manzana, en una sola línea.
        ->and($regalos(preventaNectar($this, [[caja($this->pera), 1], [caja($this->manzana), 1]])))->toBe([[$sabores->id, $this->manzana->id, 2]])
        // 12 + 12 no se juntan.
        ->and($regalos(preventaNectar($this, [[presentacion($this->manzana), 12], [presentacion($this->pera), 12]])))->toBe([])
        // 12 de la de 330 → 1 de manzana 200.
        ->and($regalos(preventaNectar($this, [[caja($grande), 1]])))->toBe([[$otra->id, $this->manzana->id, 1]]);

    // El avance la valora al costo del regalo de la hoja.
    expect(AvancePlan::de($plan)['lineas'][1]['regalo'])->toBe('NECTAR MANZANA TETRA 200')
        ->and(AvancePlan::de($plan)['lineas'][1]['costo'])->toBe(7.9);
});

test('una línea que deja mezclar junta las unidades de sus productos y regala el de la hoja', function (): void {
    $plan = app(GuardarPlanPromocion::class)->ejecutar(null, [
        'proveedor_id'  => $this->proveedor->id,
        'nombre'        => 'Plan OPL noviembre 2026',
        'vigente_desde' => today()->startOfMonth()->toDateString(),
        'vigente_hasta' => today()->endOfMonth()->toDateString(),
        'lineas'        => [
            ['id' => null, 'productos' => [$this->manzana->id, $this->pera->id], 'compra' => 24, 'regala' => 1, 'mezclar' => true, 'regalo_id' => $this->pera->id, 'tope' => 10],
        ],
    ], $this->admin);
    $linea = $plan->promociones()->with(Promocion::PARA_CALCULAR)->sole();

    expect($linea->se_mezclan)->toBeTrue()
        ->and($linea->regala_el_mismo)->toBeFalse()
        ->and($linea->resumen())->toBe('Por cada 24 unidades de NECTAR MANZANA TETRA 200 o NECTAR PERA TETRA 200 (se pueden mezclar) lleva 1 unidad de NECTAR PERA TETRA 200 gratis')
        ->and($linea->enPartes()['compra'])->toBe('Por cada 24 unidades, juntando cualquiera de estos (se pueden mezclar)');

    // 12 de manzana + 12 de pera = 24 → 1 de pera; 36 + 12 = 48 → 2.
    $mezcla = preventaNectar($this, [[presentacion($this->manzana), 12], [presentacion($this->pera), 12]]);
    $mas = preventaNectar($this, [[presentacion($this->manzana), 36], [presentacion($this->pera), 12]]);

    expect($mezcla->items()->where('bonificacion', true)->pluck('cantidad', 'producto_id')->all())->toBe([$this->pera->id => 1])
        ->and(regaloDe($mas))->toBe(2)
        ->and(AvancePlan::de($plan)['lineas'][0]['mezclan'])->toBeTrue();
});

test('una línea con 0 autorizadas no se ofrece en la preventa ni da regalo', function (): void {
    planNectar($this, 0);
    $this->actingAs($this->vendedor);

    /** @var array{promos: list<array<string, mixed>>, productos: array<int, array<string, mixed>>} $hoy */
    $hoy = Livewire::test(CreatePedido::class)
        ->instance()
        ->callSchemaComponentMethod('form.items', 'promocionesDeHoy', []);
    $resumen = PedidoForm::resumenDe([['id' => null, 'producto_id' => $this->manzana->id, 'presentacion_id' => caja($this->manzana)->id, 'cantidad' => 1]], $this->bodega->id);

    expect($hoy['promos'])->toBe([])
        ->and($resumen['promociones'])->not->toContain('agotada')
        ->and(regaloDe(preventaNectar($this, [[caja($this->manzana), 1]])))->toBe(0);
});

test('el pedido con regalo cuadra: el regalo sale gratis y aparte, y el resumen dice cuánto lleva y cuánto queda', function (): void {
    $linea = planNectar($this, 5)->promociones()->sole();
    $pedido = preventaNectar($this, [[caja($this->manzana), 1]]);
    $cobrado = round((float) $pedido->items()->where('bonificacion', false)->sum('subtotal'), 2);

    $this->actingAs($this->admin);

    Livewire::test(ViewPedido::class, ['record' => $pedido->getRouteKey()])
        ->assertSee('Productos (sin ISV)')
        ->assertSee(lempiras($cobrado))
        ->assertSee('Total a cobrar')
        ->assertSee('Gratis')
        ->assertSee('Regalo de la promoción 24+1: no se cobra')
        ->assertSee('Regalos de promoción')
        ->assertSee('1 producto + 1 regalo')
        ->assertDontSee('Descuento por promociones');

    // Con 2 cajas este pedido lleva 2 de regalo; al tope le quedan 4 sin contar este pedido.
    $resumen = PedidoForm::resumenDe([['id' => null, 'producto_id' => $this->manzana->id, 'presentacion_id' => caja($this->manzana)->id, 'cantidad' => 2]], $this->bodega->id);

    expect($resumen['regalos'])->toBe([$linea->id => 2])
        ->and($resumen['quedan'])->toBe([$linea->id => 4]);
});

test('no se regala más de lo autorizado: se aparta desde la preventa y al anular regresa', function (): void {
    $linea = planNectar($this, 3)->promociones()->sole();

    $a = preventaNectar($this, [[presentacion($this->manzana), 24]]);
    $b = preventaNectar($this, [[caja($this->manzana), 2]]);

    expect(regaloDe($a))->toBe(1)
        ->and(regaloDe($b))->toBe(2)
        ->and(UsoDePromociones::disponibles([$linea->fresh() ?? $linea]))->toBe([$linea->id => 0]);

    // Agotada: le tocaba 1 y ya no queda.
    $c = preventaNectar($this, [[presentacion($this->pera), 24]]);
    expect(regaloDe($c))->toBe(0);

    // Recalcular B no le quita lo suyo.
    expect(regaloDe(app(RecalcularPedido::class)->ejecutar($b->fresh() ?? $b)))->toBe(2);

    // Al anular A, su regalo regresa y C lo toma.
    $a->forceFill(['estado' => EstadoPedido::Anulado])->save();

    expect(regaloDe(app(RecalcularPedido::class)->ejecutar($c->fresh() ?? $c)))->toBe(1);
});

test('si quedan menos de las que le tocan, se le da lo que queda y se avisa', function (): void {
    planNectar($this, 2);

    // El tope es de toda la línea: se toma en el orden de la línea (manzana, luego pera).
    $dos = PedidoForm::resumenDe([
        ['id' => null, 'producto_id' => $this->pera->id, 'presentacion_id' => caja($this->pera)->id, 'cantidad' => 2],
        ['id' => null, 'producto_id' => $this->manzana->id, 'presentacion_id' => caja($this->manzana)->id, 'cantidad' => 1],
    ], $this->bodega->id);

    expect($dos['promociones'])->toContain('Regalo: 1 unidad de NECTAR MANZANA TETRA 200')
        ->and($dos['promociones'])->toContain('Regalo: 1 unidad de NECTAR PERA TETRA 200')
        ->and($dos['promociones'])->toContain('le tocaban 2, solo quedaban 1 de las autorizadas');

    $resumen = PedidoForm::resumenDe([['id' => null, 'producto_id' => $this->manzana->id, 'presentacion_id' => caja($this->manzana)->id, 'cantidad' => 3]], $this->bodega->id);

    expect($resumen['promociones'])->toContain('le tocaban 3, solo quedaban 2 de las autorizadas')
        ->and(regaloDe(preventaNectar($this, [[caja($this->manzana), 3]])))->toBe(2);

    $agotada = PedidoForm::resumenDe([['id' => null, 'producto_id' => $this->pera->id, 'presentacion_id' => caja($this->pera)->id, 'cantidad' => 1]], $this->bodega->id);

    expect($agotada['promociones'])->toContain('agotada: le tocaban 1 unidad de NECTAR PERA TETRA 200');
});

test('el avance separa lo entregado (impreso) de lo comprometido y lo valora al costo', function (): void {
    $plan = planNectar($this, 10);

    $impreso = preventaNectar($this, [[caja($this->manzana), 2]]);
    $impreso->forceFill(['estado' => EstadoPedido::Impreso])->save();
    preventaNectar($this, [[caja($this->pera), 1]]);

    $avance = AvancePlan::de($plan);

    expect($avance['totales']['tope'])->toBe(10)
        ->and($avance['totales']['entregadas'])->toBe(2)
        ->and($avance['totales']['comprometidas'])->toBe(1)
        ->and($avance['totales']['quedan'])->toBe(7)
        ->and($avance['totales']['usado'])->toBe(30.0)
        ->and($avance['totales']['autorizado'])->toBe(79.0)
        ->and($avance['totales']['invertido'])->toBe(15.8)
        ->and($avance['lineas'][0]['porcentaje'])->toBe(4.17)
        ->and($avance['lineas'][0]['bodegas'])->toBe([]);
});

test('al cambiar el plan, la línea usada sigue con lo ya regalado y no se puede quitar', function (): void {
    $plan = planNectar($this, 3);
    $linea = $plan->promociones()->sole();
    preventaNectar($this, [[caja($this->manzana), 1]]);

    $datos = [
        'proveedor_id'  => $this->proveedor->id,
        'nombre'        => 'Plan OPL noviembre 2026',
        'vigente_desde' => today()->startOfMonth()->toDateString(),
        'vigente_hasta' => today()->endOfMonth()->toDateString(),
        'lineas'        => [['id' => $linea->id, 'productos' => [$this->manzana->id], 'compra' => 24, 'regala' => 1, 'tope' => 5]],
    ];

    $plan = app(GuardarPlanPromocion::class)->ejecutar($plan, $datos, $this->admin);

    expect($plan->promociones()->pluck('id')->all())->toBe([$linea->id])
        ->and(UsoDePromociones::disponibles([$linea->fresh() ?? $linea]))->toBe([$linea->id => 4])
        ->and($plan->seUso())->toBeTrue();

    $otro = Producto::factory()->create(['proveedor_id' => $this->proveedor->id]);
    $datos['lineas'] = [['id' => null, 'productos' => [$otro->id], 'compra' => 12, 'regala' => 1, 'tope' => 5]];

    expect(fn () => app(GuardarPlanPromocion::class)->ejecutar($plan, $datos, $this->admin))
        ->toThrow(ReglaNegocioException::class, 'ya se dio en pedidos');
});

test('solo administración y el rol Promociones arman y cambian los planes; el encargado los ve y el vendedor no', function (): void {
    $encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $encargado->assignRole(Rol::Bodega->value);
    $promociones = User::factory()->create();
    $promociones->assignRole(Rol::Promociones->value);
    $plan = planNectar($this, 5);

    expect(planNectar($this, 3, $promociones)->exists)->toBeTrue()
        ->and($promociones->can('update', $plan))->toBeTrue()
        ->and($promociones->can('viewAny', PlanPromocion::class))->toBeTrue()
        ->and(fn () => planNectar($this, 5, $encargado))->toThrow(ReglaNegocioException::class, 'los arman administración y quien pone las promociones')
        ->and($encargado->can('create', PlanPromocion::class))->toBeFalse()
        ->and($encargado->can('update', $plan))->toBeFalse()
        ->and($encargado->can('delete', $plan))->toBeFalse()
        ->and($encargado->can('view', $plan))->toBeTrue()
        ->and($this->admin->can('create', PlanPromocion::class))->toBeTrue()
        ->and($this->admin->can('update', $plan))->toBeTrue()
        ->and($this->vendedor->can('viewAny', PlanPromocion::class))->toBeFalse()
        ->and($this->admin->can('viewAny', PlanPromocion::class))->toBeTrue();
});

test('el tope se reparte por bodega: tiene que sumar las unidades y cada bodega regala hasta lo suyo', function (): void {
    $oco = Bodega::factory()->create(['codigo' => 'OCO']);
    $datos = [
        'proveedor_id'  => $this->proveedor->id,
        'nombre'        => 'Plan OPL noviembre 2026',
        'vigente_desde' => today()->startOfMonth()->toDateString(),
        'vigente_hasta' => today()->endOfMonth()->toDateString(),
        'lineas'        => [['id' => null, 'productos' => [$this->manzana->id, $this->pera->id], 'compra' => 24, 'regala' => 1, 'tope' => 3, 'topes' => [$this->bodega->id => 2, $oco->id => 0]]],
    ];

    expect(fn () => app(GuardarPlanPromocion::class)->ejecutar(null, $datos, $this->admin))
        ->toThrow(ReglaNegocioException::class, 'Línea 1: repartió 2 de 3 unidades entre las bodegas');

    $datos['lineas'][0]['topes'] = [$this->bodega->id => 2, $oco->id => 1];
    $plan = app(GuardarPlanPromocion::class)->ejecutar(null, $datos, $this->admin);
    $linea = $plan->promociones()->with('topes')->sole();

    expect($linea->topes->pluck('unidades', 'bodega_id')->all())->toBe([$this->bodega->id => 2, $oco->id => 1])
        ->and([$linea->topeEn($this->bodega->id), $linea->topeEn($oco->id), $linea->topeEn(null)])->toBe([2, 1, 3]);

    // Copán gana 3 regalos pero solo tiene 2; Ocotepeque, su 1.
    $copan = preventaNectar($this, [[caja($this->manzana), 3]]);
    $deOco = preventaNectar($this, [[caja($this->pera), 2]], $oco);

    expect([regaloDe($copan), regaloDe($deOco)])->toBe([2, 1])
        ->and(UsoDePromociones::disponibles([$linea], bodegaId: $this->bodega->id))->toBe([$linea->id => 0])
        ->and(UsoDePromociones::disponibles([$linea], bodegaId: $oco->id))->toBe([$linea->id => 0])
        ->and(UsoDePromociones::disponibles([$linea]))->toBe([$linea->id => 0]);

    // Al anular el de Ocotepeque, le regresa su 1 (a Copán no).
    $deOco->forceFill(['estado' => EstadoPedido::Anulado])->save();

    expect(UsoDePromociones::disponibles([$linea], bodegaId: $oco->id))->toBe([$linea->id => 1])
        ->and(UsoDePromociones::disponibles([$linea], bodegaId: $this->bodega->id))->toBe([$linea->id => 0]);

    // Administración ve el total y cada bodega; el encargado de Ocotepeque, lo suyo.
    $avance = AvancePlan::de($plan);

    expect($avance['totales']['tope'])->toBe(3)
        ->and(array_map(fn (array $b): array => [$b['codigo'], $b['tope'], $b['comprometidas'], $b['quedan']], $avance['lineas'][0]['bodegas']))->toBe([['COP', 2, 2, 0], ['OCO', 1, 0, 1]])
        ->and(AvancePlan::de($plan, $oco->id)['totales']['tope'])->toBe(1)
        ->and(AvancePlan::de($plan, $oco->id)['lineas'][0]['quedan'])->toBe(1);

    // Al cambiar el plan, el formulario trae la mecánica (24 + 1), el regalo
    // (ninguno: regala del mismo) y lo de cada bodega.
    expect(PlanPromocionForm::llenar($plan, [])['lineas'][0])->toMatchArray([
        'compra'    => 24,
        'regala'    => 1,
        'regalo_id' => [],
        'tope'      => 3,
        'topes'     => ['b'.$this->bodega->id => 2, 'b'.$oco->id => 1],
    ]);
});

test('lo que se deja vacío en "Por bodega" se reparte lo que falta en partes iguales', function (): void {
    $oco = Bodega::factory()->create(['codigo' => 'OCO']);
    $luc = Bodega::factory()->create(['codigo' => 'LUC']);
    $guardar = fn (array $topes): array => app(GuardarPlanPromocion::class)->ejecutar(null, [
        'proveedor_id'  => $this->proveedor->id,
        'nombre'        => 'Plan OPL noviembre 2026',
        'vigente_desde' => today()->startOfMonth()->toDateString(),
        'vigente_hasta' => today()->endOfMonth()->toDateString(),
        'lineas'        => [['id' => null, 'productos' => [$this->manzana->id], 'compra' => 24, 'regala' => 1, 'tope' => 500, 'topes' => $topes]],
    ], $this->admin)->promociones()->sole()->topes()->pluck('unidades', 'bodega_id')->all();

    // Todas vacías: 500 entre 3 = 167, 167 y 166. Copán con 200: las otras dos, 150 cada una.
    expect($guardar([]))->toBe([$this->bodega->id => 167, $oco->id => 167, $luc->id => 166])
        ->and($guardar([$this->bodega->id => 200]))->toBe([$this->bodega->id => 200, $oco->id => 150, $luc->id => 150])
        ->and($guardar([$this->bodega->id => 500]))->toBe([$this->bodega->id => 500, $oco->id => 0, $luc->id => 0])
        ->and(GuardarPlanPromocion::parejo(10, [7, 8, 9]))->toBe([7 => 4, 8 => 3, 9 => 3]);

    // Lo puesto no puede pasar de las unidades.
    expect(fn () => $guardar([$this->bodega->id => 600]))
        ->toThrow(ReglaNegocioException::class, 'Línea 1: repartió 600 de 500 unidades entre las bodegas');
});

test('el plan vale en todas las bodegas y la que queda en 0 no tiene la promoción', function (): void {
    $oco = Bodega::factory()->create(['codigo' => 'OCO']);
    $plan = app(GuardarPlanPromocion::class)->ejecutar(null, [
        'proveedor_id'  => $this->proveedor->id,
        'nombre'        => 'Plan OPL noviembre 2026',
        'vigente_desde' => today()->startOfMonth()->toDateString(),
        'vigente_hasta' => today()->endOfMonth()->toDateString(),
        'lineas'        => [['id' => null, 'productos' => [$this->manzana->id, $this->pera->id], 'compra' => 24, 'regala' => 1, 'tope' => 5, 'topes' => [$this->bodega->id => 5, $oco->id => 0]]],
    ], $this->admin);
    $linea = $plan->promociones()->sole();

    expect($linea->bodegas()->exists())->toBeFalse()
        ->and(Promocion::query()->paraBodega($this->bodega->id)->whereKey($linea->id)->exists())->toBeTrue()
        ->and(Promocion::query()->paraBodega($oco->id)->whereKey($linea->id)->exists())->toBeFalse()
        // En Ocotepeque no hay regalo (ni aviso de "agotada"); en Copán sí.
        ->and(regaloDe(preventaNectar($this, [[caja($this->manzana), 1]], $oco)))->toBe(0)
        ->and(regaloDe(preventaNectar($this, [[caja($this->manzana), 1]])))->toBe(1);
});

test('el formulario es como la hoja: mecánica 24 + 1, producto a bonificar, unidades y lo de cada bodega', function (): void {
    $oco = Bodega::factory()->create(['codigo' => 'OCO']);
    $this->actingAs($this->admin);
    $undoRepeaterFake = Repeater::fake();
    $plan = [
        'proveedor_id'  => $this->proveedor->id,
        'nombre'        => 'Plan OPL diciembre',
        'vigente_desde' => today()->startOfMonth()->toDateString(),
        'vigente_hasta' => today()->endOfMonth()->toDateString(),
    ];
    $linea = ['productos' => [$this->manzana->id, $this->pera->id], 'compra' => 0, 'regala' => 1, 'tope' => 10, 'topes' => ['b'.$this->bodega->id => 6, 'b'.$oco->id => 3]];

    Livewire::test(CreatePlanPromocion::class)
        ->assertSee(['Mecánica', 'Producto a bonificar', 'Unidades para ejecución', 'Por bodega'])
        ->assertDontSee(['% de la hoja', 'Bodegas donde vale'])
        ->fillForm([...$plan, 'lineas' => [$linea]])
        ->call('create')
        ->assertHasFormErrors(['lineas.0.compra' => 'min']);

    // Bien escrita pero repartida de menos: lo dice y no se guarda.
    Livewire::test(CreatePlanPromocion::class)
        ->fillForm([...$plan, 'lineas' => [[...$linea, 'compra' => 24]]])
        ->call('create')
        ->assertNotified('Línea 1: repartió 9 de 10 unidades entre las bodegas; tienen que sumar 10.');

    expect(PlanPromocion::query()->count())->toBe(0);

    Livewire::test(CreatePlanPromocion::class)
        ->fillForm([...$plan, 'lineas' => [[...$linea, 'compra' => 24, 'regalo_id' => [$this->pera->id], 'topes' => ['b'.$this->bodega->id => 6, 'b'.$oco->id => null]]]])
        ->call('create')
        ->assertHasNoFormErrors();

    $guardada = Promocion::query()->with('topes')->sole();

    // El producto a bonificar se escoge como los productos (una etiqueta);
    // Ocotepeque se dejó vacía: lleva lo que falta (4).
    expect([$guardada->compra_unidades, $guardada->cantidad_beneficio, $guardada->tope_unidades])->toBe([24, 1, 10])
        ->and([$guardada->producto_beneficio_id, $guardada->regala_el_mismo])->toBe([$this->pera->id, false])
        ->and($guardada->topes->pluck('unidades', 'bodega_id')->all())->toBe([$this->bodega->id => 6, $oco->id => 4])
        ->and(PlanPromocionForm::llenar($guardada->plan()->firstOrFail(), [])['lineas'][0]['regalo_id'])->toBe([$this->pera->id]);

    $undoRepeaterFake();
});

test('administración ve la lista, el formulario y el avance del plan', function (): void {
    $plan = planNectar($this, 1000);
    $this->actingAs($this->admin);

    Livewire::test(ListPlanesPromocion::class)
        ->assertOk()
        ->assertSee('PLAN OPL NOVIEMBRE 2026')
        ->assertSee('DEL MONTE');

    Livewire::test(CreatePlanPromocion::class)
        ->assertOk()
        ->assertSee('Líneas autorizadas')
        ->assertSee('Unidades para ejecución');

    Livewire::test(ViewPlanPromocion::class, ['record' => $plan->getRouteKey()])
        ->assertOk()
        ->assertSee('Regalo autorizado')
        ->assertSee('24+1')
        ->assertSee('NECTAR PERA TETRA 200');

    $this->get(PlanPromocionResource::getUrl('index'))->assertOk();
});

test('las promociones del plan no se cambian sueltas: muestran su plan y lo que queda', function (): void {
    $linea = planNectar($this, 5)->promociones()->sole();
    preventaNectar($this, [[caja($this->manzana), 1]]);
    $this->actingAs($this->admin);

    Livewire::test(ManagePromociones::class)
        ->assertOk()
        ->assertSee('PLAN OPL NOVIEMBRE 2026')
        ->assertSee('quedan 4 de 5 UN de regalo')
        ->assertTableActionHidden('edit', $linea)
        ->assertTableActionHidden('delete', $linea);

    expect(PedidoItem::query()->where('promocion_id', $linea->id)->where('bonificacion', true)->sum('cantidad'))->toBe(1);
});

test('en la preventa la línea del plan dice cuánto regalo queda y agrega la caja que completa', function (): void {
    planNectar($this, 3);
    preventaNectar($this, [[caja($this->manzana), 1]]);
    app(AjustarExistencia::class)->ejecutar($this->bodega->id, presentacion($this->manzana), 100, $this->admin);
    $this->actingAs($this->vendedor);

    /** @var array{promos: list<array<string, mixed>>, productos: array<int, array<string, mixed>>} $hoy */
    $hoy = Livewire::test(CreatePedido::class)
        ->instance()
        ->callSchemaComponentMethod('form.items', 'promocionesDeHoy', []);

    expect($hoy['promos'][0]['tope'])->toBe(3)
        ->and($hoy['promos'][0]['quedan'])->toBe(2)
        ->and($hoy['promos'][0]['sigla'])->toBe('UN')
        ->and($hoy['promos'][0]['compra'])->toBe([$this->manzana->id, $this->pera->id])
        ->and($hoy['promos'][0]['lineas'])->toBe([['producto_id' => $this->manzana->id, 'presentacion_id' => caja($this->manzana)->id, 'cantidad' => 1]])
        ->and($hoy['promos'][0]['partes']['mecanica'])->toBe('24+1')
        // Para la ventana de cuántas: cada 24, regala 1, no se mezclan.
        ->and([$hoy['promos'][0]['cada'], $hoy['promos'][0]['regala'], $hoy['promos'][0]['mezcla']])->toBe([24, 1, false])
        // No se mezclan: cada sabor con su botón, que agrega su caja.
        ->and($hoy['promos'][0]['opciones'])->toBe([
            ['producto_id' => $this->manzana->id, 'nombre' => 'NECTAR MANZANA TETRA 200', 'agrega' => '1 '.caja($this->manzana)->sigla(), 'lineas' => [['producto_id' => $this->manzana->id, 'presentacion_id' => caja($this->manzana)->id, 'cantidad' => 1]]],
            ['producto_id' => $this->pera->id, 'nombre' => 'NECTAR PERA TETRA 200', 'agrega' => '1 '.caja($this->pera)->sigla(), 'lineas' => [['producto_id' => $this->pera->id, 'presentacion_id' => caja($this->pera)->id, 'cantidad' => 1]]],
        ]);
});
