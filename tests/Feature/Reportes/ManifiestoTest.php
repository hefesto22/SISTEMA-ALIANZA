<?php

declare(strict_types=1);

use App\Domain\Cargas\HojaDeCarga;
use App\Domain\Cargas\LiquidacionDelManifiesto;
use App\Domain\Cargas\LiquidarCarga;
use App\Domain\Devoluciones\RegistrarDevolucion;
use App\Domain\Facturacion\DiasDeFacturacion;
use App\Domain\Facturacion\FiltroDeCuadros;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Domain\Reportes\DetalleDePedidos;
use App\Domain\Reportes\Sublista;
use App\Enums\AccionBitacora;
use App\Enums\EstadoPedido;
use App\Enums\ModoImpresion;
use App\Enums\Rol;
use App\Enums\TipoDevolucion;
use App\Filament\Resources\Cargas\Pages\ViewCarga;
use App\Filament\Resources\Facturas\Pages\ListFacturas;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Models\Bitacora;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\Factura;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Ruta;
use App\Models\TipoProducto;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * Manifiestos: cada bodega abre uno por día, solo, con la primera preventa
 * del día (MAN-COP-00001, MAN-COP-00002…); la factura va en el de su
 * pedido. Sus hojas: la sublista de
 * productos (cajas y unidades en su columna, los regalos aparte), la de
 * facturas (por ruta, con subtotales), de todo, de una ruta o de un
 * vendedor, el resumen para cuadrar y la bitácora (lo que se hizo y quién;
 * solo administración).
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
    // Del mismo proveedor y categoría que el jabón: en la sublista van en el mismo grupo, por descripción.
    $this->suave = Producto::factory()->precio(5.0, 7.0)->create(['descripcion' => 'SUAVIZANTE DE PRUEBA', 'categoria_id' => $this->jabon->categoria_id]);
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
function pedidoDeManifiesto(object $prueba, Cliente $cliente, User $vendedor, array $lineas): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $cliente->bodega_id,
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
 * Valida e imprime los pedidos y devuelve sus facturas.
 *
 * @param list<Pedido> $pedidos
 *
 * @return list<Factura>
 */
function imprimirParaManifiesto(object $prueba, array $pedidos): array
{
    foreach ($pedidos as $i => $pedido) {
        $pedidos[$i] = app(ValidarDespacho::class)->ejecutar($pedido, [], $prueba->encargado);
    }

    imprimir($pedidos, $prueba->encargado, ModoImpresion::Originales);

    return array_map(fn (Pedido $pedido): Factura => Factura::query()->where('pedido_id', $pedido->id)->sole(), $pedidos);
}

/**
 * Tres facturas de hoy: la de ANA (ruta 22) lleva 1 CJ12 de jabón (12 UN: 2 de regalo) y 2 de suavizante;
 * las de MARLON (ruta 30), 3 UN de jabón y 4 de suavizante, y 2 de suavizante.
 *
 * @return array{0: Factura, 1: Factura, 2: Factura}
 */
function facturasDeManifiesto(object $prueba): array
{
    [$ana, $marlon, $otra] = imprimirParaManifiesto($prueba, [
        pedidoDeManifiesto($prueba, $prueba->centro, $prueba->ana, [[caja($prueba->jabon)->id, 1], [presentacion($prueba->suave)->id, 2]]),
        pedidoDeManifiesto($prueba, $prueba->norte, $prueba->marlon, [[presentacion($prueba->jabon)->id, 3], [presentacion($prueba->suave)->id, 4]]),
        pedidoDeManifiesto($prueba, $prueba->norte, $prueba->marlon, [[presentacion($prueba->suave)->id, 2]]),
    ]);

    return [$ana, $marlon, $otra];
}

test('en la sublista de productos las sueltas que completan una caja salen como caja; lo que sobra queda en Unid.', function (): void {
    // Como la GALLETA MARÍA: UN y CJ20.
    $galleta = Producto::factory()->precio(5.0, 7.0)->conCaja(20)->create(['descripcion' => 'GALLETA DE PRUEBA', 'categoria_id' => $this->jabon->categoria_id]);

    imprimirParaManifiesto($this, [
        pedidoDeManifiesto($this, $this->centro, $this->ana, [[presentacion($galleta)->id, 12]]),
        pedidoDeManifiesto($this, $this->norte, $this->marlon, [[caja($galleta)->id, 1], [presentacion($galleta)->id, 13]]),
    ]);

    $d = Sublista::delManifiesto($this->admin, Manifiesto::query()->sole(), null);
    $fila = collect($d['productos'])->keyBy('descripcion')->get('GALLETA DE PRUEBA');

    // 1 CJ20 y 25 UN sueltas (12 + 13) = 2 CJ20 y 5 UN.
    expect([$fila['udc'] ?? null, $fila['cajas'] ?? null, $fila['unidades'] ?? null])->toBe(['CJ20', [['sigla' => 'CJ20', 'cantidad' => 2]], 5])
        ->and([$d['cajas'], $d['unidades']])->toBe([2, 5]);
});

test('cada bodega abre un manifiesto por día con su primera preventa, solo, con su número seguido', function (): void {
    $otraBodega = Bodega::factory()->create(['codigo' => 'OCO']);
    $deOco = Cliente::factory()->create(['bodega_id' => $otraBodega->id]);
    $vendedorOco = User::factory()->create(['bodega_id' => $otraBodega->id]);
    $vendedorOco->assignRole(Rol::Vendedor->value);
    $suave = fn (): array => [[presentacion($this->suave)->id, 1]];

    // Anteayer y ayer en COP; hoy en COP (dos veces) y en OCO.
    $this->travelTo(now()->subDays(2));
    [$anteayer] = imprimirParaManifiesto($this, [pedidoDeManifiesto($this, $this->centro, $this->ana, $suave())]);
    $this->travelBack();
    $this->travelTo(now()->subDay());
    [$ayer] = imprimirParaManifiesto($this, [pedidoDeManifiesto($this, $this->centro, $this->ana, $suave())]);
    $this->travelBack();
    [$hoyUno] = imprimirParaManifiesto($this, [pedidoDeManifiesto($this, $this->centro, $this->ana, $suave())]);
    [$hoyDos] = imprimirParaManifiesto($this, [pedidoDeManifiesto($this, $this->norte, $this->marlon, $suave())]);
    $this->encargado->update(['bodega_id' => $otraBodega->id]);
    [$oco] = imprimirParaManifiesto($this, [pedidoDeManifiesto($this, $deOco, $vendedorOco, $suave())]);

    $codigo = fn (Factura $factura): ?string => $factura->fresh()?->manifiesto?->codigo;

    expect([$codigo($anteayer), $codigo($ayer), $codigo($hoyUno), $codigo($hoyDos), $codigo($oco)])
        ->toBe(['MAN-COP-00001', 'MAN-COP-00002', 'MAN-COP-00003', 'MAN-COP-00003', 'MAN-OCO-00001'])
        ->and(Manifiesto::query()->where('bodega_id', $this->bodega->id)->orderBy('numero')->get()->map(fn (Manifiesto $m): array => [$m->numero, $m->fecha->toDateString()])->all())
        ->toBe([[1, today()->subDays(2)->toDateString()], [2, today()->subDay()->toDateString()], [3, today()->toDateString()]])
        ->and(Manifiesto::delDia($this->bodega->id)->codigo)->toBe('MAN-COP-00003')
        // Una preventa de hoy, todavía sin validar, ya va en el de hoy.
        ->and(pedidoDeManifiesto($this, $this->centro, $this->ana, $suave())->manifiesto?->codigo)->toBe('MAN-COP-00003');
});

test('la sublista de productos lleva cajas y unidades en su columna y los regalos aparte; la de facturas va por ruta con subtotales', function (): void {
    [$ana, $marlon, $otra] = facturasDeManifiesto($this);
    $manifiesto = Manifiesto::query()->sole();
    $this->centro->municipio->update(['nombre' => 'LA ENTRADA']);
    $this->norte->municipio->update(['nombre' => 'LA MONTAÑITA']);

    $d = Sublista::delManifiesto($this->admin, $manifiesto, null);
    $productos = collect($d['productos'])->keyBy('descripcion');

    expect([$d['manifiesto'], $d['facturas'], $d['clientes'], $d['vendedores'], $d['conRegalo'], $d['enBodega']])->toBe(['MAN-COP-00001', 3, 2, 2, 1, 0])
        ->and($productos->keys()->all())->toBe(['JABON DE PRUEBA', 'SUAVIZANTE DE PRUEBA'])
        // Jabón: 1 CJ12 de ANA y 3 UN de MARLON, más las 2 UN del regalo (van sumadas, en L 0.00; 2026-12-23). La UDC dice solo la caja: las sueltas van en Unid.
        ->and([$productos['JABON DE PRUEBA']['udc'], $productos['JABON DE PRUEBA']['cajas'], $productos['JABON DE PRUEBA']['unidades']])->toBe(['CJ12', [['sigla' => 'CJ12', 'cantidad' => 1]], 5])
        ->and([$productos['SUAVIZANTE DE PRUEBA']['udc'], $productos['SUAVIZANTE DE PRUEBA']['cajas'], $productos['SUAVIZANTE DE PRUEBA']['unidades']])->toBe(['UN', [], 8])
        ->and([$d['cajas'], $d['unidades']])->toBe([1, 13])
        // El regalo: 2 UN de jabón, en una factura.
        ->and(array_map(fn (array $r): array => [$r['descripcion'], $r['unidades'], $r['facturas']], $d['regalos']))->toBe([['JABON DE PRUEBA', 2, 1]])
        // Lo de los productos suma lo mismo que las facturas.
        ->and(round(array_sum(array_column($d['productos'], 'total')), 2))->toBe($d['total'])
        ->and($d['total'])->toBe(round($ana->total + $marlon->total + $otra->total, 2))
        // Por ruta, con su subtotal.
        ->and(array_map(fn (array $r): array => [$r['ruta'], array_column($r['facturas'], 'numero'), $r['total']], $d['rutas']))->toBe([
            ['Ruta CO22', [$ana->numero], round($ana->total, 2)],
            ['Ruta CO30', [$marlon->numero, $otra->numero], round($marlon->total + $otra->total, 2)],
        ])
        ->and($d['opciones'])->toBe([
            'rutas'      => ["ruta:{$this->r22->id}" => 'Ruta CO22', "ruta:{$this->r30->id}" => 'Ruta CO30'],
            'vendedores' => ["vendedor:{$this->ana->id}" => 'HO32 · ANA PEREZ', "vendedor:{$this->marlon->id}" => 'HO46 · MARLON HENRIQUEZ'],
            // Zonas: el municipio del cliente (2026-12-23).
            'zonas' => ["zona:{$this->centro->municipio_id}" => 'LA ENTRADA', "zona:{$this->norte->municipio_id}" => 'LA MONTAÑITA'],
        ])
        ->and($d['cambios'])->toBe([]);

    // De una ruta: solo las de MARLON, sin regalos.
    $norte = Sublista::delManifiesto($this->admin, $manifiesto, "ruta:{$this->r30->id}");

    expect([$norte['facturas'], $norte['filtroNombre'], $norte['regalos'], $norte['total']])->toBe([2, 'Ruta CO30', [], round($marlon->total + $otra->total, 2)]);

    // De un vendedor: solo la de ANA. Un filtro que no es de ese manifiesto: todo.
    expect(Sublista::delManifiesto($this->admin, $manifiesto, "vendedor:{$this->ana->id}")['facturas'])->toBe(1)
        ->and(Sublista::delManifiesto($this->admin, $manifiesto, 'ruta:999')['facturas'])->toBe(3);
});

test('la venta en bodega que el cliente se llevó no va en las sublistas del camión, pero sí en el resumen', function (): void {
    [$ana] = facturasDeManifiesto($this);
    $ana->pedido->forceFill(['se_lo_lleva' => true])->saveQuietly();
    $manifiesto = Manifiesto::query()->sole();

    $d = Sublista::delManifiesto($this->admin, $manifiesto, null);

    expect([$d['facturas'], $d['enBodega'], $d['regalos']])->toBe([2, 1, []]);

    $this->actingAs($this->encargado)
        ->get(route('manifiestos.hoja', [$manifiesto, 'productos']))
        ->assertOk()
        ->assertSee('Fuera de esta hoja: 1 venta en bodega (el cliente se la llevó).');

    $this->get(route('manifiestos.hoja', [$manifiesto, 'resumen']))
        ->assertOk()
        ->assertSee($ana->numero)
        ->assertSee('Total de las 3 vigentes');
});

test('las hojas salen con el manifiesto, totales, tablas y verificación; se filtran por ruta y solo las ve su bodega', function (): void {
    [$ana, $marlon] = facturasDeManifiesto($this);
    $manifiesto = Manifiesto::query()->sole();

    $this->actingAs($this->encargado);

    $this->get(route('manifiestos.hoja', [$manifiesto, 'productos']))
        ->assertOk()
        ->assertSeeInOrder(['Sublista de productos', 'MAN-COP-00001', 'Total cajas', 'Total unidades', 'JABON DE PRUEBA', 'CJ12', 'SUAVIZANTE DE PRUEBA', 'Total general', 'Bonificaciones', 'Verificación', 'Observaciones', 'Entregado por']);

    $this->get(route('manifiestos.hoja', [$manifiesto, 'facturas']))
        ->assertOk()
        ->assertSeeInOrder(['Sublista de facturas', 'MAN-COP-00001', 'Ruta CO22', $ana->numero, 'BONIF.', 'Ruta CO30', $marlon->numero, 'Total general'])
        ->assertSee('Todas las rutas');

    $this->get(route('manifiestos.hoja', [$manifiesto, 'facturas', 'filtro' => "ruta:{$this->r30->id}"]))
        ->assertOk()
        ->assertSee($marlon->numero)
        ->assertDontSee($ana->numero);

    $this->get(route('manifiestos.hoja', [$manifiesto, 'resumen']))
        ->assertOk()
        ->assertSeeInOrder(['Resumen del manifiesto', 'MAN-COP-00001', $ana->numero, $marlon->numero, 'Total de las 3 vigentes', 'Cuadre', 'Total facturado']);

    $this->get("/manifiestos/{$manifiesto->id}/otra")->assertNotFound();

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->assertSee('MAN-COP-00001')
        ->mountAction('hojasManifiesto', ['manifiesto' => $manifiesto->id])
        ->assertMountedActionModalSee(['Manifiesto MAN-COP-00001', 'Sublista de productos', 'Sublista de facturas', 'Resumen del manifiesto', 'Ruta CO30', 'HO32 · ANA PEREZ']);

    // El vendedor no las ve; el encargado de otra bodega, tampoco.
    $this->actingAs($this->ana)
        ->get(route('manifiestos.hoja', [$manifiesto, 'productos']))
        ->assertForbidden();

    $otro = User::factory()->create(['bodega_id' => Bodega::factory()->create()->id]);
    $otro->assignRole(Rol::Bodega->value);

    $this->actingAs($otro)
        ->get(route('manifiestos.hoja', [$manifiesto, 'productos']))
        ->assertNotFound();
});

test('"Ver" de un manifiesto deja sus pedidos y en Facturas se busca y se filtra por manifiesto', function (): void {
    [$ana, $marlon, $otra] = facturasDeManifiesto($this);
    $manifiesto = Manifiesto::query()->sole();

    $this->actingAs($this->encargado);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->call('verManifiesto', $manifiesto->id)
        ->assertSet('vista', 'lista')
        ->assertCanSeeTableRecords([$ana->pedido, $marlon->pedido, $otra->pedido]);

    Livewire::test(ListFacturas::class)
        ->searchTable('MAN-COP-00001')
        ->assertCanSeeTableRecords([$ana, $marlon, $otra])
        ->filterTable('manifiesto_id', $manifiesto->id)
        ->assertCanSeeTableRecords([$ana, $marlon, $otra]);
});

test('arriba de los cuadros se filtra por bodega, ruta o vendedor; las hojas abren con eso y Liquidar es de todo el manifiesto', function (): void {
    [, $marlon, $otra] = facturasDeManifiesto($this);
    $manifiesto = Manifiesto::query()->sole();

    // Los cuadros de la ruta 30: solo las 2 de MARLON.
    $norte = DiasDeFacturacion::impresas($this->encargado, 12, false, new FiltroDeCuadros(ruta: $this->r30->id))['dias'];

    expect([count($norte), $norte[0]->cuantas, $norte[0]->total, $norte[0]->manifiesto])->toBe([1, 2, round($marlon->total + $otra->total, 2), 'MAN-COP-00001']);

    $this->actingAs($this->encargado);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Impreso->value)
        ->set('rutaDeCuadros', (string) $this->r30->id)
        ->assertSee('Se ve solo lo de Ruta CO30. «Liquidar» es de todo el manifiesto.')
        ->mountAction('hojasManifiesto', ['manifiesto' => $manifiesto->id])
        ->assertMountedActionModalSee(['Manifiesto MAN-COP-00001', 'Rutas', 'Ruta CO30'])
        ->assertMountedActionModalDontSee('Un conductor');

    // Administración, por bodega: otra bodega sin facturas no trae nada.
    $otraBodega = Bodega::factory()->create();

    expect(DiasDeFacturacion::impresas($this->admin, 12, false, new FiltroDeCuadros(bodega: $otraBodega->id))['dias'])->toBe([])
        ->and(DiasDeFacturacion::impresas($this->admin, 12, false, new FiltroDeCuadros(bodega: $this->bodega->id))['dias'])->toHaveCount(1);

    // Pendiente, por vendedor: validar o alistar el cuadro lleva solo los de ese vendedor.
    $deAna = pedidoDeManifiesto($this, $this->centro, $this->ana, [[presentacion($this->suave)->id, 1]]);
    pedidoDeManifiesto($this, $this->norte, $this->marlon, [[presentacion($this->suave)->id, 1]]);

    expect(DiasDeFacturacion::idsPendientes($this->encargado, (int) $deAna->manifiesto_id, new FiltroDeCuadros(vendedor: $this->ana->id)))->toBe([$deAna->id])
        ->and(DiasDeFacturacion::pendientes($this->encargado, 12, new FiltroDeCuadros(vendedor: $this->ana->id))['dias'][0]->cuantas)->toBe(1);
});

test('Pendiente y Validado también se filtran por ruta: la que cada pedido va a llevar al facturar', function (): void {
    $deAna = pedidoDeManifiesto($this, $this->centro, $this->ana, [[presentacion($this->suave)->id, 1]]);
    $deMarlon = pedidoDeManifiesto($this, $this->norte, $this->marlon, [[presentacion($this->suave)->id, 1]]);
    // Fuera de ruta: ANA le vende a uno del norte; va en la ruta de ella (la 22), no en la 30.
    $fuera = pedidoDeManifiesto($this, $this->norte, $this->ana, [[presentacion($this->suave)->id, 1]]);
    $manifiesto = (int) $deAna->manifiesto_id;

    expect(DiasDeFacturacion::idsPendientes($this->encargado, $manifiesto, new FiltroDeCuadros(ruta: $this->r22->id)))->toBe([$deAna->id, $fuera->id])
        ->and(DiasDeFacturacion::idsPendientes($this->encargado, $manifiesto, new FiltroDeCuadros(ruta: $this->r30->id)))->toBe([$deMarlon->id])
        ->and(DiasDeFacturacion::pendientes($this->encargado, 12, new FiltroDeCuadros(ruta: $this->r22->id))['dias'][0]->cuantas)->toBe(2);

    $this->actingAs($this->encargado);

    // En la pantalla: la ruta 22 en Pendiente; "Ver" deja solo los de esa ruta.
    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Pendiente->value)
        ->set('rutaDeCuadros', (string) $this->r22->id)
        ->assertSee('Se ve solo lo de Ruta CO22.')
        ->call('verManifiesto', $manifiesto)
        ->assertCanSeeTableRecords([$deAna, $fuera])
        ->assertCanNotSeeTableRecords([$deMarlon]);

    // Validado: lo mismo; al imprimir queda esa ruta.
    $deMarlon = app(ValidarDespacho::class)->ejecutar($deMarlon, [], $this->encargado);

    expect(DiasDeFacturacion::idsPorImprimir($this->encargado, $manifiesto, new FiltroDeCuadros(ruta: $this->r30->id)))->toBe([$deMarlon->id])
        ->and(DiasDeFacturacion::idsPorImprimir($this->encargado, $manifiesto, new FiltroDeCuadros(ruta: $this->r22->id)))->toBe([]);

    imprimir([$deMarlon], $this->encargado, ModoImpresion::Originales);

    expect($deMarlon->fresh()?->ruta_id)->toBe($this->r30->id);
});

test('arriba de los cuadros se escogen varias rutas o varios vendedores; Ver deja los de todas', function (): void {
    $deAna = pedidoDeManifiesto($this, $this->centro, $this->ana, [[presentacion($this->suave)->id, 1]]);
    $deMarlon = pedidoDeManifiesto($this, $this->norte, $this->marlon, [[presentacion($this->suave)->id, 1]]);
    $manifiesto = (int) $deAna->manifiesto_id;

    expect(DiasDeFacturacion::idsPendientes($this->encargado, $manifiesto, new FiltroDeCuadros(ruta: [$this->r22->id, $this->r30->id])))->toBe([$deAna->id, $deMarlon->id])
        ->and(DiasDeFacturacion::idsPendientes($this->encargado, $manifiesto, new FiltroDeCuadros(vendedor: [$this->ana->id, $this->marlon->id])))->toBe([$deAna->id, $deMarlon->id])
        ->and(DiasDeFacturacion::pendientes($this->encargado, 12, new FiltroDeCuadros(ruta: [$this->r22->id, $this->r30->id]))['dias'][0]->cuantas)->toBe(2);

    $this->actingAs($this->encargado);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Pendiente->value)
        ->call('alternarFiltroDeCuadros', 'ruta', $this->r22->id)
        ->assertSee('Se ve solo lo de Ruta CO22.')
        ->call('alternarFiltroDeCuadros', 'ruta', $this->r30->id)
        ->assertSee(['2 rutas', 'Se ve solo lo de Ruta CO22, Ruta CO30.'])
        // Otra vez la misma: se quita.
        ->call('alternarFiltroDeCuadros', 'ruta', $this->r22->id)
        ->assertSee('Se ve solo lo de Ruta CO30.')
        ->call('alternarFiltroDeCuadros', 'ruta', $this->r22->id)
        ->call('verManifiesto', $manifiesto)
        ->assertCanSeeTableRecords([$deAna, $deMarlon]);

    // "Todas las rutas" quita el filtro.
    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Pendiente->value)
        ->call('alternarFiltroDeCuadros', 'vendedor', $this->ana->id)
        ->call('quitarUnFiltroDeCuadros', 'vendedor')
        ->assertSet('vendedorDeCuadros', [])
        ->assertDontSee('Se ve solo lo de');
});

test('en Pendiente y Validado las hojas salen de los pedidos (todavía sin factura), con la ruta que van a llevar', function (): void {
    $deAna = pedidoDeManifiesto($this, $this->centro, $this->ana, [[caja($this->jabon)->id, 1], [presentacion($this->suave)->id, 2]]);
    $deMarlon = pedidoDeManifiesto($this, $this->norte, $this->marlon, [[presentacion($this->suave)->id, 4]]);
    $manifiesto = Manifiesto::query()->sole();

    $d = Sublista::dePedidos($this->encargado, $manifiesto, EstadoPedido::Pendiente, null);

    expect([$d['facturas'], $d['dePedidos'], $d['numeros'], array_column($d['rutas'], 'ruta'), $d['total']])->toBe([2, true, null, ['Ruta CO22', 'Ruta CO30'], round($deAna->total + $deMarlon->total, 2)])
        ->and(array_column($d['productos'], 'descripcion'))->toBe(['JABON DE PRUEBA', 'SUAVIZANTE DE PRUEBA'])
        ->and(Sublista::dePedidos($this->encargado, $manifiesto, EstadoPedido::Pendiente, "ruta:{$this->r30->id}")['facturas'])->toBe(1)
        ->and(Sublista::dePedidos($this->encargado, $manifiesto, EstadoPedido::PorImprimir, null)['facturas'])->toBe(0);

    $this->actingAs($this->encargado);

    $this->get(route('manifiestos.hoja', [$manifiesto, 'productos', 'de' => 'pendiente']))
        ->assertOk()
        ->assertSeeInOrder(['Sublista de productos · Pedidos por validar', 'MAN-COP-00001', '2 por validar', 'JABON DE PRUEBA', 'SUAVIZANTE DE PRUEBA', 'Total general']);

    $this->get(route('manifiestos.hoja', [$manifiesto, 'facturas', 'de' => 'pendiente']))
        ->assertOk()
        ->assertSeeInOrder(['Pedido', 'Ruta CO22', (string) $deAna->numero, 'Ruta CO30', (string) $deMarlon->numero, 'Total general · 2 pedidos']);

    $this->get(route('manifiestos.hoja', [$manifiesto, 'resumen', 'de' => 'pendiente']))
        ->assertOk()
        ->assertSeeInOrder(['Resumen del manifiesto · Pedidos por validar', (string) $deAna->numero, (string) $deMarlon->numero, 'Lo que se va a facturar', 'Total por facturar'])
        ->assertSee(number_format(round($deAna->total + $deMarlon->total, 2), 2));

    // Validado: solo los validados.
    app(ValidarDespacho::class)->ejecutar($deMarlon, [], $this->encargado);

    $this->get(route('manifiestos.hoja', [$manifiesto, 'facturas', 'de' => 'por_imprimir']))
        ->assertOk()
        ->assertSee('Pedidos validados')
        ->assertSee((string) $deMarlon->numero)
        ->assertDontSee((string) $deAna->numero);

    // En los cuadros: Hojas en Pendiente y en Validado (bodega no ve la bitácora; la hoja de alisto ya no está).
    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Pendiente->value)
        ->mountAction('hojasManifiesto', ['manifiesto' => $manifiesto->id])
        ->assertMountedActionModalSee(['Manifiesto MAN-COP-00001 · pedidos por validar', 'Sublista de productos', 'Sublista de facturas', 'Resumen del manifiesto', 'Ruta CO22'])
        ->assertMountedActionModalDontSee(['Hoja de alisto', 'Bitácora']);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::PorImprimir->value)
        ->assertSee('Hojas')
        ->mountAction('hojasManifiesto', ['manifiesto' => $manifiesto->id])
        ->assertMountedActionModalSee(['Manifiesto MAN-COP-00001 · pedidos validados', 'Sublista de productos', 'Ruta CO30'])
        ->assertMountedActionModalDontSee('Hoja de alisto');
});

test('la bitácora anota lo que se hace en el manifiesto y quién lo hizo; solo la ven administración y super admin', function (): void {
    // ANA levanta la preventa (abre el manifiesto); bodega valida, imprime, saca una copia y liquida.
    $this->actingAs($this->ana);
    $deAna = pedidoDeManifiesto($this, $this->centro, $this->ana, [[presentacion($this->suave)->id, 2]]);
    $manifiesto = Manifiesto::query()->sole();

    $this->actingAs($this->encargado);
    [$factura] = imprimirParaManifiesto($this, [$deAna]);
    imprimir($deAna, $this->encargado, ModoImpresion::Copia);
    $carga = app(LiquidacionDelManifiesto::class)->preparar($manifiesto, $this->encargado);
    app(LiquidarCarga::class)->ejecutar($carga, ['entregas' => [], 'efectivo' => $factura->total, 'cheques' => [], 'transferencias' => []], $this->encargado);

    $anotado = Bitacora::query()->where('manifiesto_id', $manifiesto->id)->orderBy('id')->get();

    expect($anotado->map(fn (Bitacora $b): array => [$b->accion, $b->user_id])->all())->toBe([
        [AccionBitacora::Abrio, $this->ana->id],
        [AccionBitacora::Preventa, $this->ana->id],
        [AccionBitacora::Valido, $this->encargado->id],
        [AccionBitacora::Imprimio, $this->encargado->id],
        [AccionBitacora::Copia, $this->encargado->id],
        [AccionBitacora::AbrioLiquidacion, $this->encargado->id],
        [AccionBitacora::Liquido, $this->encargado->id],
    ])
        ->and($anotado[1]->detalle)->toBe($deAna->numero.' · PULPERIA DEL CENTRO')
        ->and($anotado[3]->detalle)->toStartWith($factura->numero.' · '.$deAna->numero)
        ->and($anotado[6]->detalle)->toContain('Entregadas 1 de 1')->toContain('Cuadra');

    // La hoja: solo administración y super admin.
    $this->get(route('manifiestos.hoja', [$manifiesto, 'bitacora']))->assertForbidden();

    $this->actingAs($this->admin);

    $this->get(route('manifiestos.hoja', [$manifiesto, 'bitacora']))
        ->assertOk()
        ->assertSeeInOrder(['Bitácora', 'MAN-COP-00001', 'Liquidado el', 'Abrió el manifiesto', 'HO32 · ANA PEREZ', 'Levantó la preventa', $deAna->numero, 'Validó', 'Imprimió la factura', $factura->numero, 'Imprimió una copia', 'Abrió la liquidación', 'Liquidó el manifiesto', 'Cuadra', 'Por persona', 'HO32 · ANA PEREZ']);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', ListPedidos::LIQUIDADO)
        ->mountAction('hojasManifiesto', ['manifiesto' => $manifiesto->id])
        ->assertMountedActionModalSee(['Sublista de productos', 'Resumen del manifiesto', 'Bitácora']);
});

test('cada pedido a detalle: lo que pidió, lo que salió, lo que se entregó y quién lo cambió; en Ver liquidación y en la bitácora', function (): void {
    $suave = presentacion($this->suave);

    // ANA levanta 5 de suavizante y lo cambia a 3 (la edición anota el cambio por producto).
    $this->actingAs($this->ana);
    $pedido = pedidoDeManifiesto($this, $this->centro, $this->ana, [[$suave->id, 3], [caja($this->jabon)->id, 1]]);
    $manifiesto = Manifiesto::query()->sole();
    Bitacora::anotar($manifiesto->id, AccionBitacora::Cambio, Bitacora::delPedido($pedido), $this->ana, $pedido->id, [
        ['presentacion_id' => $suave->id, 'producto' => 'SUAVIZANTE DE PRUEBA', 'sigla' => 'UN', 'antes' => 5, 'despues' => 3, 'unitario' => 8.05],
    ]);

    // Bodega solo encontró 2: al validar se anota de cuánto a cuánto.
    $this->actingAs($this->encargado);
    $linea = $pedido->items()->where('presentacion_id', $suave->id)->sole();
    $pedido = app(ValidarDespacho::class)->ejecutar($pedido, [$linea->id => 2], $this->encargado);
    $valido = Bitacora::query()->where('accion', AccionBitacora::Valido)->sole();

    expect($valido->cambios)->toHaveCount(1)
        ->and($valido->cambios[0] ?? [])->toMatchArray(['presentacion_id' => $suave->id, 'producto' => 'SUAVIZANTE DE PRUEBA', 'sigla' => 'UN', 'antes' => 3, 'despues' => 2]);

    imprimir($pedido, $this->encargado, ModoImpresion::Originales);
    $factura = Factura::query()->where('pedido_id', $pedido->id)->sole();

    // De la caja de jabón devolvió 2 sueltas dañadas (crédito): van en la fila de la caja y lo entregado, en unidades.
    Configuracion::actual()->update(['notas_credito' => false]);
    $caja = $pedido->items()->where('presentacion_id', caja($this->jabon)->id)->where('bonificacion', false)->sole();
    $devolucion = app(RegistrarDevolucion::class)->ejecutar($pedido, TipoDevolucion::Credito, [$caja->id => ['danadas_un' => 2]], $this->encargado);

    $carga = app(LiquidacionDelManifiesto::class)->preparar($manifiesto, $this->encargado);
    app(LiquidarCarga::class)->ejecutar($carga, ['entregas' => [], 'efectivo' => round($factura->total - $devolucion->total, 2), 'cheques' => [], 'transferencias' => []], $this->encargado);

    $detalle = DetalleDePedidos::de([$pedido->id])[$pedido->id];
    $delSuave = collect($detalle['lineas'])->firstWhere('producto', 'SUAVIZANTE DE PRUEBA');
    $delJabon = collect($detalle['lineas'])->firstWhere('producto', 'JABON DE PRUEBA');

    expect($detalle['estado'])->toBe('entregada')
        ->and($detalle['factura'])->toBe(HojaDeCarga::corto($factura->numero))
        ->and($detalle['cambiados'])->toBe(1)
        ->and($detalle['salio'])->toBe(round($factura->total, 2))
        ->and($detalle['devolvio'])->toBe(round($devolucion->total, 2))
        ->and($detalle['entrego'])->toBe(round($factura->total - $devolucion->total, 2))
        ->and($detalle['devoluciones'])->toHaveCount(1)
        ->and(array_column($detalle['pasos'], 'que'))->toBe(['Levantó la preventa', 'Cambió la preventa', 'Validó con cambios', 'Imprimió la factura '.HojaDeCarga::corto($factura->numero), 'Devolución '.$devolucion->numero, 'Entregada'])
        ->and(array_column($detalle['pasos'], 'quien'))->toBe(['ANA PEREZ', 'ANA PEREZ', $this->encargado->name, $this->encargado->name, $this->encargado->name, $this->encargado->name])
        ->and($delSuave)->toMatchArray(['sigla' => 'UN', 'codigo' => 'un', 'pidio' => 5, 'salio' => 2, 'devolvio' => 0, 'entrego' => 2])
        ->and(array_column($delSuave['cambios'] ?? [], 'texto'))->toBe(['Preventa: 5 → 3', 'Al validar: 3 → 2'])
        ->and(array_column($delSuave['cambios'] ?? [], 'tipo'))->toBe(['baja', 'baja'])
        ->and($delJabon)->toMatchArray(['sigla' => 'CJ12', 'codigo' => 'cj', 'pidio' => 1, 'salio' => 1, 'devolvio' => 0, 'devolvioOtra' => ['2 UN'], 'entrego' => null, 'entregoTexto' => '10 UN'])
        ->and($delJabon['cambios'] ?? [])->toHaveCount(1)
        ->and($delJabon['cambios'][0]['texto'] ?? '')->toStartWith('Devolvió 2 UN · '.$devolucion->numero.' · Crédito')
        ->and(collect($detalle['lineas'])->pluck('producto')->all())->toBe(['SUAVIZANTE DE PRUEBA', 'JABON DE PRUEBA']);

    // Ver liquidación: «Pidió · salió» y «Ver detalle» en cada factura; Imprimir bitácora, solo administración.
    Livewire::test(ViewCarga::class, ['record' => $carga->getRouteKey()])
        ->assertSee(['Pidió · salió', 'Ver detalle', '1 cambio', '1 devolución', 'Preventa: 5 → 3', 'Al validar: 3 → 2', 'Devolvió 2 UN', '10 UN', 'Se entregó'])
        ->assertActionHidden('imprimirBitacora');

    $this->actingAs($this->admin);

    Livewire::test(ViewCarga::class, ['record' => $carga->getRouteKey()])
        ->assertActionVisible('imprimirBitacora');

    $this->get(route('manifiestos.hoja', [$manifiesto, 'bitacora']))
        ->assertOk()
        ->assertSeeInOrder(['Bitácora del manifiesto', 'Productos cambiados', '1 · Cada pedido', (string) $pedido->numero, 'PULPERIA DEL CENTRO', 'SUAVIZANTE DE PRUEBA', 'Preventa: 5 → 3', 'Al validar: 3 → 2', 'Total del manifiesto', '2 · Lo que se hizo, hora por hora', 'Cambió la preventa', 'SUAVIZANTE DE PRUEBA UN: 5 → 3', 'Validó', 'SUAVIZANTE DE PRUEBA UN: 3 → 2', '3 · Por persona', 'Revisó']);

    // Lo de antes del 2026-12-08 no traía qué cambió: lo que pidió es lo de la preventa y "Al validar" sale de lo que salió.
    Bitacora::query()->whereNotNull('cambios')->update(['cambios' => null]);
    $antes = DetalleDePedidos::de([$pedido->id])[$pedido->id];
    $delSuave = collect($antes['lineas'])->firstWhere('producto', 'SUAVIZANTE DE PRUEBA');

    expect($delSuave)->toMatchArray(['pidio' => 3, 'salio' => 2])
        ->and($delSuave['cambios'] ?? [])->toHaveCount(1)
        ->and($delSuave['cambios'][0] ?? [])->toMatchArray(['texto' => 'Al validar: 3 → 2', 'quien' => $this->encargado->name])
        ->and(array_column($antes['pasos'], 'que')[2] ?? null)->toBe('Validó');
});

test('la sublista de productos va por tipo y dentro de cada tipo por descripción: los detergentes, seguidos; sin el proveedor', function (): void {
    $detergentes = TipoProducto::llamado('DETERGENTES');
    $jabones = TipoProducto::llamado('JABONES');
    // Cada uno de su proveedor (la fábrica les da uno distinto).
    $fuerza = Producto::factory()->precio(50.0, 60.0)->create(['descripcion' => '9KG FUERZA EXTREMA', 'tipo_producto_id' => $detergentes->id]);
    $xedex = Producto::factory()->precio(20.0, 25.0)->create(['descripcion' => 'XEDEX 1KG', 'tipo_producto_id' => $detergentes->id]);
    $this->jabon->forceFill(['tipo_producto_id' => $jabones->id])->save();
    $fuerza->proveedor->forceFill(['nombre' => 'PROVEEDOR QUE NO SALE'])->save();
    pedidoDeManifiesto($this, $this->centro, $this->ana, [[presentacion($xedex)->id, 1], [presentacion($this->jabon)->id, 1], [presentacion($fuerza)->id, 1]]);

    $d = Sublista::dePedidos($this->encargado, Manifiesto::query()->sole(), EstadoPedido::Pendiente, null);

    expect($fuerza->proveedor_id)->not->toBe($xedex->proveedor_id)
        ->and(array_column($d['productos'], 'descripcion'))->toBe(['9KG FUERZA EXTREMA', 'XEDEX 1KG', 'JABON DE PRUEBA'])
        ->and(array_column($d['productos'], 'grupo'))->toBe(['DETERGENTES', 'DETERGENTES', 'JABONES']);

    $this->actingAs($this->encargado);

    $this->get(route('manifiestos.hoja', [Manifiesto::query()->sole(), 'productos', 'de' => 'pendiente']))
        ->assertOk()
        ->assertSeeInOrder(['DETERGENTES', '9KG FUERZA EXTREMA', 'XEDEX 1KG', 'JABONES', 'JABON DE PRUEBA'])
        ->assertDontSee('PROVEEDOR QUE NO SALE');
});

test('el producto que todavía no tiene tipo sale al final, en SIN TIPO, aunque su nombre vaya antes', function (): void {
    $toallas = TipoProducto::llamado('TOALLAS');
    $humeda = Producto::factory()->precio(10.0, 12.0)->create(['descripcion' => 'TOALLA HUMEDA', 'tipo_producto_id' => $toallas->id]);
    pedidoDeManifiesto($this, $this->centro, $this->ana, [[presentacion($humeda)->id, 1], [presentacion($this->jabon)->id, 1], [presentacion($this->suave)->id, 1]]);

    $d = Sublista::dePedidos($this->encargado, Manifiesto::query()->sole(), EstadoPedido::Pendiente, null);

    // Por nombre, SIN TIPO iría antes que TOALLAS.
    expect(array_column($d['productos'], 'grupo'))->toBe(['TOALLAS', Sublista::SIN_TIPO, Sublista::SIN_TIPO])
        ->and(array_column($d['productos'], 'descripcion'))->toBe(['TOALLA HUMEDA', 'JABON DE PRUEBA', 'SUAVIZANTE DE PRUEBA'])
        ->and(Sublista::grupoDe($this->jabon))->toBe(Sublista::SIN_TIPO);
});

test('en las hojas se escogen varias rutas o varios vendedores; con rutas y vendedores, salen los de esos vendedores en esas rutas', function (): void {
    pedidoDeManifiesto($this, $this->centro, $this->ana, [[presentacion($this->suave)->id, 1]]);
    pedidoDeManifiesto($this, $this->norte, $this->marlon, [[presentacion($this->suave)->id, 2]]);
    $manifiesto = Manifiesto::query()->sole();
    $de = fn (string $filtro): array => Sublista::dePedidos($this->encargado, $manifiesto, EstadoPedido::Pendiente, $filtro);
    $dosRutas = $de("ruta:{$this->r22->id},ruta:{$this->r30->id}");

    expect([$dosRutas['facturas'], $dosRutas['filtroNombre']])->toBe([2, 'Ruta CO22, Ruta CO30'])
        ->and($de("vendedor:{$this->ana->id},vendedor:{$this->marlon->id}")['facturas'])->toBe(2)
        ->and($de("ruta:{$this->r22->id},vendedor:{$this->ana->id}")['facturas'])->toBe(1)
        ->and($de("ruta:{$this->r22->id},vendedor:{$this->marlon->id}")['facturas'])->toBe(0)
        // Lo que no es de este manifiesto no cuenta: sale todo.
        ->and($de('ruta:999999')['filtro'])->toBeNull()
        // Lo escogido arriba de los cuadros abre las hojas con todo eso.
        ->and((new FiltroDeCuadros(ruta: [$this->r22->id, $this->r30->id], vendedor: $this->ana->id))->deHojas())->toBe("ruta:{$this->r22->id},ruta:{$this->r30->id},vendedor:{$this->ana->id}");
});

test('se filtra por zona (el municipio del cliente): arriba de los cuadros, en Ver y en las hojas, sola o con el vendedor', function (): void {
    $this->centro->municipio->update(['nombre' => 'LA ENTRADA']);
    $this->norte->municipio->update(['nombre' => 'LA MONTAÑITA']);
    $deAna = pedidoDeManifiesto($this, $this->centro, $this->ana, [[presentacion($this->suave)->id, 1]]);
    $deMarlon = pedidoDeManifiesto($this, $this->norte, $this->marlon, [[presentacion($this->suave)->id, 2]]);
    $manifiesto = Manifiesto::query()->sole();
    $entrada = (int) $this->centro->municipio_id;
    $montanita = (int) $this->norte->municipio_id;

    expect(DiasDeFacturacion::idsPendientes($this->encargado, $manifiesto->id, new FiltroDeCuadros(zona: $entrada)))->toBe([$deAna->id])
        ->and(DiasDeFacturacion::idsPendientes($this->encargado, $manifiesto->id, new FiltroDeCuadros(vendedor: $this->ana->id, zona: $montanita)))->toBe([])
        ->and((new FiltroDeCuadros(vendedor: $this->ana->id, zona: $entrada))->deHojas())->toBe("vendedor:{$this->ana->id},zona:{$entrada}");

    // Las hojas (tabulado y sublista de facturas): de una zona, o de un vendedor en una zona.
    $de = fn (string $filtro): array => Sublista::dePedidos($this->encargado, $manifiesto, EstadoPedido::Pendiente, $filtro);
    $soloEntrada = $de("zona:{$entrada}");

    expect([$soloEntrada['facturas'], $soloEntrada['filtroNombre']])->toBe([1, 'LA ENTRADA'])
        ->and($soloEntrada['opciones']['zonas'])->toBe(["zona:{$entrada}" => 'LA ENTRADA', "zona:{$montanita}" => 'LA MONTAÑITA'])
        ->and($de("vendedor:{$this->ana->id},zona:{$montanita}")['facturas'])->toBe(0)
        ->and($de("vendedor:{$this->marlon->id},zona:{$montanita}")['facturas'])->toBe(1);

    $this->actingAs($this->encargado);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Pendiente->value)
        ->assertSee('Todas las zonas')
        ->call('alternarFiltroDeCuadros', 'zona', $entrada)
        ->assertSee('Se ve solo lo de LA ENTRADA.')
        ->call('verManifiesto', $manifiesto->id)
        ->assertCanSeeTableRecords([$deAna])
        ->assertCanNotSeeTableRecords([$deMarlon]);

    // Con un vendedor escogido, Zona trae solo las suyas: la que no es de él se quita, la suya se queda.
    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::Pendiente->value)
        ->call('alternarFiltroDeCuadros', 'zona', $montanita)
        ->call('alternarFiltroDeCuadros', 'vendedor', $this->ana->id)
        ->assertSet('zonaDeCuadros', [])
        ->call('alternarFiltroDeCuadros', 'zona', $entrada)
        ->call('alternarFiltroDeCuadros', 'vendedor', $this->marlon->id)
        ->assertSet('zonaDeCuadros', [(string) $entrada]);
});
