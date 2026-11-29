<?php

declare(strict_types=1);

use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Domain\Reportes\Sublista;
use App\Enums\EstadoPedido;
use App\Enums\ModoImpresion;
use App\Enums\Rol;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Factura;
use App\Models\Pedido;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Ruta;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Sublistas de un día de facturas ("Hojas del día" de Impreso y Cargado):
 * la de productos (cajas y unidades en su columna, los regalos aparte) y la
 * de facturas (por ruta, con subtotales), de todo el día, de una ruta o de
 * un vendedor. Y la hoja de alisto con el mismo filtro.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->bodega = Bodega::factory()->create(['codigo' => 'COP']);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);
    $this->encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->encargado->assignRole(Rol::Bodega->value);
    $this->ana = User::factory()->create(['bodega_id' => $this->bodega->id, 'name' => 'ANA PEREZ', 'codigo' => 'HO32']);
    $this->ana->assignRole(Rol::Vendedor->value);
    $this->marlon = User::factory()->create(['bodega_id' => $this->bodega->id, 'name' => 'MARLON HENRIQUEZ', 'codigo' => 'HO46']);
    $this->marlon->assignRole(Rol::Vendedor->value);

    // Jabón: UN y CJ12; 6+1 del mismo. Suavizante: solo UN.
    $this->jabon = Producto::factory()->precio(8.0, 10.0)->conCaja(12)->create(['descripcion' => 'JABON DE PRUEBA']);
    $this->suave = Producto::factory()->precio(5.0, 7.0)->create(['descripcion' => 'SUAVIZANTE DE PRUEBA']);
    Promocion::factory()->para($this->jabon, $this->jabon)->state(['compra_unidades' => 6])->create();

    $this->centro = Cliente::factory()->create(['bodega_id' => $this->bodega->id, 'nombre' => 'PULPERIA DEL CENTRO']);
    $this->norte = Cliente::factory()->create(['bodega_id' => $this->bodega->id, 'nombre' => 'PULPERIA DEL NORTE']);
    $this->r22 = Ruta::factory()->cubre($this->centro->municipio)->para($this->ana)->create(['bodega_id' => $this->bodega->id, 'numero' => 22, 'nombre' => 'Centro']);
    $this->r30 = Ruta::factory()->cubre($this->norte->municipio)->para($this->marlon)->create(['bodega_id' => $this->bodega->id, 'numero' => 30, 'nombre' => 'Norte']);

    facturacionLista();
});

/**
 * @param list<array{0: int, 1: int}> $lineas [presentación, cantidad]
 */
function pedidoDeSublista(object $prueba, Cliente $cliente, User $vendedor, array $lineas): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $prueba->bodega->id,
        'cliente_id'  => $cliente->id,
        'vendedor_id' => $vendedor->id,
        'fecha'       => now(),
    ]);

    foreach ($lineas as [$presentacion, $cantidad]) {
        $pedido->items()->create(['producto_id' => Presentacion::query()->findOrFail($presentacion)->producto_id, 'presentacion_id' => $presentacion, 'cantidad' => $cantidad]);
    }

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

/**
 * Tres facturas de hoy: la de ANA (ruta 22) lleva 1 CJ12 de jabón (12 UN: 2 de regalo) y 2 de suavizante;
 * las de MARLON (ruta 30), 3 UN de jabón y 4 de suavizante, y 2 de suavizante.
 *
 * @return array{0: Factura, 1: Factura, 2: Factura}
 */
function facturasDeSublista(object $prueba): array
{
    $pedidos = [
        pedidoDeSublista($prueba, $prueba->centro, $prueba->ana, [[caja($prueba->jabon)->id, 1], [presentacion($prueba->suave)->id, 2]]),
        pedidoDeSublista($prueba, $prueba->norte, $prueba->marlon, [[presentacion($prueba->jabon)->id, 3], [presentacion($prueba->suave)->id, 4]]),
        pedidoDeSublista($prueba, $prueba->norte, $prueba->marlon, [[presentacion($prueba->suave)->id, 2]]),
    ];

    foreach ($pedidos as $i => $pedido) {
        $pedidos[$i] = app(ValidarDespacho::class)->ejecutar($pedido, [], $prueba->encargado);
    }

    imprimir($pedidos, $prueba->encargado, ModoImpresion::Originales);

    return array_map(fn (Pedido $pedido): Factura => Factura::query()->where('pedido_id', $pedido->id)->sole(), $pedidos);
}

test('la sublista de productos lleva cajas y unidades en su columna y los regalos aparte; la de facturas va por ruta con subtotales', function (): void {
    [$ana, $marlon, $otra] = facturasDeSublista($this);

    $d = Sublista::delDia($this->admin, today()->toDateString(), $this->bodega->id, null);
    $productos = collect($d['productos'])->keyBy('descripcion');

    expect([$d['facturas'], $d['clientes'], $d['vendedores'], $d['conRegalo']])->toBe([3, 2, 2, 1])
        ->and($productos->keys()->all())->toBe(['JABON DE PRUEBA', 'SUAVIZANTE DE PRUEBA'])
        // Jabón: 1 CJ12 de ANA y 3 UN de MARLON; sin el regalo.
        ->and([$productos['JABON DE PRUEBA']['udc'], $productos['JABON DE PRUEBA']['cajas'], $productos['JABON DE PRUEBA']['unidades']])->toBe(['CJ12/UN', [['sigla' => 'CJ12', 'cantidad' => 1]], 3])
        ->and([$productos['SUAVIZANTE DE PRUEBA']['udc'], $productos['SUAVIZANTE DE PRUEBA']['cajas'], $productos['SUAVIZANTE DE PRUEBA']['unidades']])->toBe(['UN', [], 8])
        ->and([$d['cajas'], $d['unidades']])->toBe([1, 11])
        // El regalo: 2 UN de jabón, en una factura.
        ->and(array_map(fn (array $r): array => [$r['descripcion'], $r['unidades'], $r['facturas']], $d['regalos']))->toBe([['JABON DE PRUEBA', 2, 1]])
        // Lo de los productos suma lo mismo que las facturas.
        ->and(round(array_sum(array_column($d['productos'], 'total')), 2))->toBe($d['total'])
        ->and($d['total'])->toBe(round($ana->total + $marlon->total + $otra->total, 2))
        // Por ruta, con su subtotal.
        ->and(array_map(fn (array $r): array => [$r['ruta'], array_column($r['facturas'], 'numero'), $r['total']], $d['rutas']))->toBe([
            ['Ruta CO22 · CENTRO', [$ana->numero], round($ana->total, 2)],
            ['Ruta CO30 · NORTE', [$marlon->numero, $otra->numero], round($marlon->total + $otra->total, 2)],
        ])
        ->and($d['opciones'])->toBe([
            'rutas'      => ["ruta:{$this->r22->id}" => 'Ruta CO22 · CENTRO', "ruta:{$this->r30->id}" => 'Ruta CO30 · NORTE'],
            'vendedores' => ["vendedor:{$this->ana->id}" => 'HO32 · ANA PEREZ', "vendedor:{$this->marlon->id}" => 'HO46 · MARLON HENRIQUEZ'],
        ]);

    // De una ruta: solo las de MARLON, sin regalos.
    $norte = Sublista::delDia($this->admin, today()->toDateString(), $this->bodega->id, "ruta:{$this->r30->id}");

    expect([$norte['facturas'], $norte['filtroNombre'], $norte['regalos'], $norte['total']])->toBe([2, 'Ruta CO30 · NORTE', [], round($marlon->total + $otra->total, 2)]);

    // De un vendedor: solo la de ANA. Un filtro que no es de ese día: todo.
    expect(Sublista::delDia($this->admin, today()->toDateString(), $this->bodega->id, "vendedor:{$this->ana->id}")['facturas'])->toBe(1)
        ->and(Sublista::delDia($this->admin, today()->toDateString(), $this->bodega->id, 'ruta:999')['facturas'])->toBe(3);
});

test('las hojas salen con totales, tablas y verificación; se filtran por ruta y el vendedor no las ve', function (): void {
    [$ana, $marlon] = facturasDeSublista($this);
    $dia = ['dia' => today()->toDateString(), 'bodega' => $this->bodega->id];

    $this->actingAs($this->encargado);

    $this->get(route('facturas.sublista', [...$dia, 'hoja' => 'productos']))
        ->assertOk()
        ->assertSeeInOrder(['Sublista de productos', 'Total cajas', 'Total unidades', 'JABON DE PRUEBA', 'CJ12/UN', 'SUAVIZANTE DE PRUEBA', 'Total general', 'Bonificaciones', 'Verificación', 'Entregado por']);

    $this->get(route('facturas.sublista', [...$dia, 'hoja' => 'facturas']))
        ->assertOk()
        ->assertSeeInOrder(['Sublista de facturas', 'Ruta CO22 · CENTRO', $ana->numero, 'BONIF.', 'Ruta CO30 · NORTE', $marlon->numero, 'Total general'])
        ->assertSee('Todas las rutas');

    $this->get(route('facturas.sublista', [...$dia, 'hoja' => 'facturas', 'filtro' => "ruta:{$this->r30->id}"]))
        ->assertOk()
        ->assertSee($marlon->numero)
        ->assertDontSee($ana->numero);

    $this->get(route('facturas.sublista', [...$dia, 'hoja' => 'otra']))->assertNotFound();

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->mountAction('hojasDia', $dia)
        ->assertMountedActionModalSee(['Sublista de productos', 'Sublista de facturas', 'Resumen del día', 'Ruta CO30 · NORTE', 'HO32 · ANA PEREZ']);

    $this->actingAs($this->ana)
        ->get(route('facturas.sublista', [...$dia, 'hoja' => 'productos']))
        ->assertForbidden();
});

test('la hoja de alisto se puede sacar de una ruta (la que va a llevar al facturar) o de un vendedor', function (): void {
    $deAna = pedidoDeSublista($this, $this->centro, $this->ana, [[presentacion($this->suave)->id, 2]]);
    $deMarlon = pedidoDeSublista($this, $this->norte, $this->marlon, [[presentacion($this->jabon)->id, 3]]);
    $ids = $deAna->id.','.$deMarlon->id;

    $this->actingAs($this->encargado);

    $this->get(route('pedidos.alisto', ['ids' => $ids]))
        ->assertOk()
        ->assertSeeInOrder(['Hoja de alisto', 'Pedidos', 'Cajas', 'Unidades', 'Lo que se saca de la bodega'])
        ->assertSee((string) $deAna->numero)
        ->assertSee((string) $deMarlon->numero);

    $this->get(route('pedidos.alisto', ['ids' => $ids, 'filtro' => "ruta:{$this->r30->id}"]))
        ->assertOk()
        ->assertSee('Ruta CO30 · NORTE')
        ->assertSee((string) $deMarlon->numero)
        ->assertDontSee((string) $deAna->numero);

    $this->get(route('pedidos.alisto', ['ids' => $ids, 'filtro' => "vendedor:{$this->ana->id}"]))
        ->assertOk()
        ->assertSee((string) $deAna->numero)
        ->assertDontSee((string) $deMarlon->numero);
});
