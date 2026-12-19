<?php

declare(strict_types=1);

use App\Domain\Inventario\RegistrarCompra;
use App\Domain\Pedidos\HojaDeAlisto;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarVarios;
use App\Domain\Reportes\Sublista;
use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Filament\Resources\Pedidos\Actions\ValidarVariosAction;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\Existencia;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

/**
 * Validar de un solo muchos pendientes (ValidarVarios): "Validar los N" de
 * un cuadro del día, "Validar todos" de la pestaña Pendiente y "Validar
 * seleccionados". Es como darle Validar a cada uno sin cambiar nada, del
 * más viejo al más nuevo. Lo que no se encontró en la bodega se anota al
 * validar (lo que se saca lo calcula HojaDeAlisto; la hoja impresa se
 * quitó el 2026-11-30).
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

    $this->jabon = Producto::factory()->precio(8.0, 10.0)->create(['margen' => 0.20]);
    $this->un = presentacion($this->jabon);
    $this->cj12 = presentacion($this->jabon, 12);
    app(RegistrarCompra::class)->ejecutar($this->bodega, $this->jabon->proveedor, [
        ['producto_id' => $this->jabon->id, 'presentacion_id' => $this->un->id, 'cantidad' => 12, 'costo' => 9.2],
        ['producto_id' => $this->jabon->id, 'presentacion_id' => $this->cj12->id, 'cantidad' => 3, 'costo' => 110.4],
    ], $this->admin);

    $this->cliente = Cliente::factory()->create(['bodega_id' => $this->bodega->id]);
});

/**
 * Un pendiente del vendedor, del día $fecha.
 *
 * @param list<array{0: int, 1: int}> $lineas [presentacion_id, cantidad]
 */
function pendienteParaValidar(object $prueba, array $lineas, string $fecha): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $prueba->bodega->id,
        'cliente_id'  => $prueba->cliente->id,
        'vendedor_id' => $prueba->vendedor->id,
        'fecha'       => $fecha,
    ]);

    foreach ($lineas as [$presentacion, $cantidad]) {
        $pedido->items()->create(['producto_id' => $prueba->jabon->id, 'presentacion_id' => $presentacion, 'cantidad' => $cantidad]);
    }

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

/**
 * Lo que salió de cada línea, en orden.
 *
 * @return list<int|null>
 */
function despachadoDe(Pedido $pedido): array
{
    return array_values($pedido->items()->orderBy('id')->get()->map(fn (PedidoItem $item): ?int => $item->cantidad_despachada)->all());
}

test('los pendientes se ven por manifiesto y "Validar los N" valida todos los de ese manifiesto de un solo', function (): void {
    $ayer = pendienteParaValidar($this, [[$this->un->id, 1]], today()->subDay()->toDateString());
    $uno = pendienteParaValidar($this, [[$this->un->id, 2]], today()->toDateString());
    $dos = pendienteParaValidar($this, [[$this->cj12->id, 1], [$this->un->id, 3]], today()->toDateString());

    $this->actingAs($this->encargado);

    Livewire::test(ListPedidos::class)
        ->assertSee('Los pedidos por validar, por manifiesto')
        ->assertSee([(string) $uno->manifiesto?->codigo, (string) $ayer->manifiesto?->codigo])
        ->assertSee('por validar')
        ->assertSee('Validar los 2')
        ->assertActionVisible('validarTodos')
        ->mountAction('validarManifiesto', ['manifiesto' => $uno->manifiesto_id])
        ->assertMountedActionModalSee(['Validar pedidos · '.$uno->manifiesto?->codigo, 'Si de algo no hay todo', '2 de 2', '2 pedidos · 2 productos'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('2 pedidos validados: quedan por imprimir');

    expect([$ayer->fresh()?->estado, $uno->fresh()?->estado, $dos->fresh()?->estado])
        ->toBe([EstadoPedido::Pendiente, EstadoPedido::PorImprimir, EstadoPedido::PorImprimir])
        ->and($uno->fresh()?->validado_por)->toBe($this->encargado->id)
        ->and([Existencia::de($this->bodega->id, $this->un->id), Existencia::de($this->bodega->id, $this->cj12->id)])->toBe([7, 2]);

    // El vendedor no valida.
    $this->actingAs($this->vendedor);

    Livewire::test(ListPedidos::class)->assertActionHidden('validarTodos');
});

test('con controlar existencias avisa qué no alcanza: al que no le alcanza le sale lo que hay, y sin nada queda pendiente', function (): void {
    Configuracion::actual()->update(['controlar_existencias' => true]);

    // Hay 3 CJ12: al primero le salen 2, al segundo 1 de 2 y al tercero nada.
    $primero = pendienteParaValidar($this, [[$this->cj12->id, 2]], today()->subDay()->toDateString());
    $segundo = pendienteParaValidar($this, [[$this->cj12->id, 2], [$this->un->id, 4]], today()->toDateString());
    $tercero = pendienteParaValidar($this, [[$this->cj12->id, 1]], today()->toDateString());
    $ids = [$tercero->id, $segundo->id, $primero->id];

    expect(ValidarVarios::queNoAlcanza($ids))->toHaveCount(1)
        ->and(ValidarVarios::queNoAlcanza($ids)[0])->toContain($this->jabon->descripcion)->toContain('faltan 2')
        ->and(ValidarVarios::queNoAlcanza([$primero->id]))->toBe([]);

    $resultado = app(ValidarVarios::class)->ejecutar($ids, $this->encargado);

    expect($resultado->ids())->toBe([$primero->id, $segundo->id])
        ->and($resultado->incompletos)->toBe([$segundo->numero])
        ->and($resultado->pendientes)->toBe([(string) $tercero->numero => 'No hay nada de lo que pidió.'])
        ->and(despachadoDe($segundo))->toBe([1, 4])
        ->and($resultado->total())->toBe(round((float) $primero->fresh()?->total + (float) $segundo->fresh()?->total, 2))
        ->and($tercero->fresh()?->estado)->toBe(EstadoPedido::Pendiente)
        ->and(Existencia::de($this->bodega->id, $this->cj12->id))->toBe(0);
});

test('"Validar todos" con "Dejarlo pendiente": al que no le alcanza no se le toca', function (): void {
    Configuracion::actual()->update(['controlar_existencias' => true]);

    $primero = pendienteParaValidar($this, [[$this->cj12->id, 2]], today()->subDay()->toDateString());
    $segundo = pendienteParaValidar($this, [[$this->cj12->id, 2]], today()->toDateString());

    $this->actingAs($this->encargado);

    Livewire::test(ListPedidos::class)
        ->mountAction('validarTodos')
        ->assertMountedActionModalSee(['Validar los 2 pendientes', 'No alcanza para todos', 'Si a un pedido no le alcanza algo'])
        ->setActionData([ValidarVariosAction::SI_NO_ALCANZA => ValidarVariosAction::DEJARLO])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('1 pedido validado: queda por imprimir');

    expect([$primero->fresh()?->estado, $segundo->fresh()?->estado])->toBe([EstadoPedido::PorImprimir, EstadoPedido::Pendiente])
        ->and(despachadoDe($segundo))->toBe([null])
        ->and(Existencia::de($this->bodega->id, $this->cj12->id))->toBe(1);
});

test('en "Uno por uno" se marcan los pendientes y se validan los seleccionados', function (): void {
    $uno = pendienteParaValidar($this, [[$this->un->id, 1]], today()->toDateString());
    $dos = pendienteParaValidar($this, [[$this->un->id, 2]], today()->toDateString());
    $otro = pendienteParaValidar($this, [[$this->un->id, 3]], today()->toDateString());

    $this->actingAs($this->encargado);

    Livewire::test(ListPedidos::class)
        ->set('vista', 'lista')
        ->assertCanSeeTableRecords([$uno, $dos, $otro])
        // En la barra de la lista: el cambio de vista y cuántos se ven y cuánto suman; los cuadros no se dibujan.
        ->assertSee(['Por manifiesto', 'Uno por uno'])
        ->assertSeeText('3 pedidos · '.lempiras((float) $uno->total + (float) $dos->total + (float) $otro->total))
        ->assertDontSee('Validar los 3')
        ->callTableBulkAction('validarSeleccionados', [$uno, $dos])
        ->assertHasNoTableBulkActionErrors()
        ->assertNotified('2 pedidos validados: quedan por imprimir');

    expect([$uno->fresh()?->estado, $dos->fresh()?->estado, $otro->fresh()?->estado])
        ->toBe([EstadoPedido::PorImprimir, EstadoPedido::PorImprimir, EstadoPedido::Pendiente])
        ->and(Existencia::de($this->bodega->id, $this->un->id))->toBe(9);
});

test('lo que se saca de la bodega (HojaDeAlisto) dice cada producto y a qué pedido va; la hoja impresa ya no está', function (): void {
    $uno = pendienteParaValidar($this, [[$this->cj12->id, 1], [$this->un->id, 3]], today()->toDateString());
    $dos = pendienteParaValidar($this, [[$this->cj12->id, 2]], today()->toDateString());
    $ids = [$dos->id, $uno->id];

    $hoja = HojaDeAlisto::datos($ids);
    $jabon = $hoja[0]['productos'][0];

    expect($hoja)->toHaveCount(1)
        ->and(array_column($hoja[0]['pedidos'], 'numero'))->toBe([$uno->numero, $dos->numero])
        ->and(array_map(fn (array $sale): array => [$sale['sigla'], $sale['cantidad']], $jabon['sale']))->toBe([['CJ12', 3], ['UN', 3]])
        ->and($hoja[0]['regalos'])->toBe([])
        ->and($hoja[0]['faltan'])->toBe([])
        ->and($jabon['para'])->toHaveCount(2)
        ->and($jabon['para'][0])->toStartWith($uno->numero.' ')->toEndWith(': 1 CJ12 + 3 UN')
        ->and(HojaDeAlisto::paraAnotar($hoja))->toBe([
            "{$this->bodega->id}:{$this->cj12->id}" => "{$this->jabon->descripcion} · CJ12 (salen 3)",
            "{$this->bodega->id}:{$this->un->id}"   => "{$this->jabon->descripcion} · UN (salen 3)",
        ]);

    // Solo calcula: nada se movió. La hoja impresa ya no existe (2026-11-30).
    expect([$uno->fresh()?->estado, Existencia::de($this->bodega->id, $this->cj12->id)])->toBe([EstadoPedido::Pendiente, 3])
        ->and(Route::has('pedidos.alisto'))->toBeFalse();

    $this->actingAs($this->encargado);

    Livewire::test(ListPedidos::class)
        ->assertDontSee('Hoja de alisto')
        ->set('vista', 'lista')
        ->assertTableBulkActionDoesNotExist('alistoSeleccionados');
});

test('en lo que se saca de la bodega los regalos de las promociones van aparte: a quién va cada uno y de qué promoción', function (): void {
    // 12+1: por cada 12 unidades de jabón, 1 de suavizante gratis.
    $suave = Producto::factory()->precio(5.0, 7.0)->create(['descripcion' => 'SUAVIZANTE DE PRUEBA']);
    Promocion::factory()->para($this->jabon, $suave)->state(['compra_unidades' => 12])->create();
    $uno = pendienteParaValidar($this, [[$this->cj12->id, 1], [$this->un->id, 2]], today()->toDateString());
    $dos = pendienteParaValidar($this, [[$this->un->id, 3]], today()->toDateString());

    $hoja = HojaDeAlisto::datos([$uno->id, $dos->id]);
    $jabon = $hoja[0]['productos'][0];
    $regalo = $hoja[0]['regalos'][0];

    expect($hoja[0]['productos'])->toHaveCount(1)
        ->and(array_map(fn (array $sale): array => [$sale['sigla'], $sale['cantidad']], $jabon['sale']))->toBe([['CJ12', 1], ['UN', 5]])
        ->and($jabon['para'][0])->toEndWith(': 1 CJ12 + 2 UN')
        ->and($hoja[0]['regalos'])->toHaveCount(1)
        ->and($regalo['descripcion'])->toBe('SUAVIZANTE DE PRUEBA')
        ->and(array_map(fn (array $sale): array => [$sale['sigla'], $sale['cantidad']], $regalo['sale']))->toBe([['UN', 1]])
        ->and($regalo['para'])->toHaveCount(1)
        ->and($regalo['para'][0])->toStartWith($uno->numero.' ')->toEndWith(': 1 UN (12+1)')
        // Lo que faltó se anota de lo que se cobra; el suavizante no hay, y el aviso lo cuenta.
        ->and(array_keys(HojaDeAlisto::paraAnotar($hoja)))->toBe(["{$this->bodega->id}:{$this->cj12->id}", "{$this->bodega->id}:{$this->un->id}"])
        ->and($hoja[0]['faltan'])->toHaveCount(1)
        ->and($hoja[0]['faltan'][0])->toStartWith('SUAVIZANTE DE PRUEBA (falta');
});

test('lo que faltó de un producto se reparte: a los primeros les sale completo y a los últimos menos', function (): void {
    // Piden 1 + 2 + 1 = 4 CJ12; al alistar faltaron 2 (se encontraron 2).
    $primero = pendienteParaValidar($this, [[$this->cj12->id, 1], [$this->un->id, 2]], today()->subDay()->toDateString());
    $segundo = pendienteParaValidar($this, [[$this->cj12->id, 2]], today()->toDateString());
    $tercero = pendienteParaValidar($this, [[$this->cj12->id, 1]], today()->toDateString());

    $resultado = app(ValidarVarios::class)->ejecutar(
        [$primero->id, $segundo->id, $tercero->id],
        $this->encargado,
        faltaron: [$this->bodega->id => [$this->cj12->id => 2]],
    );

    expect($resultado->ids())->toBe([$primero->id, $segundo->id])
        ->and([$primero->fresh()?->estado, $segundo->fresh()?->estado, $tercero->fresh()?->estado])
        ->toBe([EstadoPedido::PorImprimir, EstadoPedido::PorImprimir, EstadoPedido::Pendiente])
        ->and(despachadoDe($primero))->toBe([1, 2])
        ->and(despachadoDe($segundo))->toBe([1])
        ->and(despachadoDe($tercero))->toBe([null])
        ->and(Existencia::de($this->bodega->id, $this->cj12->id))->toBe(1);
});

test('en el detalle de un pedido se cambia lo que sale: con menos va en los que no van completos y con más, en los que llevan más', function (): void {
    $uno = pendienteParaValidar($this, [[$this->un->id, 2]], today()->toDateString());
    $dos = pendienteParaValidar($this, [[$this->cj12->id, 1], [$this->un->id, 3]], today()->toDateString());
    $lineaUn = $dos->items()->where('presentacion_id', $this->un->id)->sole();

    $this->actingAs($this->encargado);

    // De la línea de UN del segundo sale 1 de 3; la de CJ12, completa.
    Livewire::test(ListPedidos::class)
        ->mountAction('validarManifiesto', ['manifiesto' => $uno->manifiesto_id])
        ->assertMountedActionModalSee(['Toque uno', 'Buscar el producto por nombre o código'])
        ->setActionData([ValidarVariosAction::CAMBIOS => [$dos->id => [$lineaUn->id => 1]]])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('2 pedidos validados: quedan por imprimir');

    expect([$uno->fresh()?->estado, $dos->fresh()?->estado])->toBe([EstadoPedido::PorImprimir, EstadoPedido::PorImprimir])
        ->and(despachadoDe($uno))->toBe([2])
        ->and(despachadoDe($dos))->toBe([1, 1])
        ->and([Existencia::de($this->bodega->id, $this->un->id), Existencia::de($this->bodega->id, $this->cj12->id)])->toBe([9, 2]);

    // Todo en 0: queda pendiente. Lo que no es de ese pedido no cuenta; más de lo pedido sí sale.
    $tres = pendienteParaValidar($this, [[$this->un->id, 2]], today()->toDateString());
    $cuatro = pendienteParaValidar($this, [[$this->un->id, 1]], today()->toDateString());
    $deTres = $tres->items()->sole();
    $deCuatro = $cuatro->items()->sole();

    $resultado = app(ValidarVarios::class)->ejecutar([$tres->id, $cuatro->id], $this->encargado, cambios: [
        $tres->id   => [$deTres->id => 0],
        $cuatro->id => [$deTres->id => 0, $deCuatro->id => 5],
    ]);

    expect($resultado->ids())->toBe([$cuatro->id])
        ->and($resultado->pendientes)->toBe([(string) $tres->numero => 'No se encontró nada de lo que pidió.'])
        ->and($resultado->incompletos)->toBe([])
        ->and($resultado->conMas)->toBe([(string) $cuatro->numero])
        ->and(despachadoDe($cuatro))->toBe([5])
        ->and($deCuatro->fresh()?->cantidad)->toBe(1);

    // Lo que llega del modal: lo que no se entiende se salta.
    expect(ValidarVariosAction::cambios([ValidarVariosAction::CAMBIOS => ['x' => [1 => 1], 7 => 'no', 8 => [9 => '2', 'y' => 1, 10 => -1]]]))
        ->toBe([8 => [9 => 2]]);
});

test('lo que se baja en Productos (cuánto hay) llega como cambios: completo a los primeros, lo que queda al siguiente y nada al último', function (): void {
    // Piden 1 + 2 + 1 = 4 CJ12 y solo hay 2: el primero completo, el segundo 1 de 2 y el tercero nada.
    $primero = pendienteParaValidar($this, [[$this->cj12->id, 1], [$this->un->id, 2]], today()->toDateString());
    $segundo = pendienteParaValidar($this, [[$this->cj12->id, 2]], today()->toDateString());
    $tercero = pendienteParaValidar($this, [[$this->cj12->id, 1]], today()->toDateString());
    $deSegundo = $segundo->items()->sole();
    $deTercero = $tercero->items()->sole();

    $this->actingAs($this->encargado);

    // Lo que escribe la vista Productos del modal al bajar a 2 lo que hay (el primero no cambia: no va).
    Livewire::test(ListPedidos::class)
        ->mountAction('validarManifiesto', ['manifiesto' => $primero->manifiesto_id])
        ->assertMountedActionModalSee(['Si de algo no hay todo', 'baje el número en Hay'])
        ->setActionData([ValidarVariosAction::CAMBIOS => [$segundo->id => [$deSegundo->id => 1], $tercero->id => [$deTercero->id => 0]]])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect([$primero->fresh()?->estado, $segundo->fresh()?->estado, $tercero->fresh()?->estado])
        ->toBe([EstadoPedido::PorImprimir, EstadoPedido::PorImprimir, EstadoPedido::Pendiente])
        ->and(despachadoDe($primero))->toBe([1, 2])
        ->and(despachadoDe($segundo))->toBe([1])
        ->and(despachadoDe($tercero))->toBe([null])
        ->and(Existencia::de($this->bodega->id, $this->cj12->id))->toBe(1);
});

test('en el detalle de un pedido se agrega un producto que no traía: entra como línea nueva con "pidió 0" y el pedido va con más', function (): void {
    $sal = Producto::factory()->precio(4.0, 5.0)->create(['descripcion' => 'SAL DE PRUEBA 1KG']);
    $unSal = presentacion($sal);
    $uno = pendienteParaValidar($this, [[$this->un->id, 2]], today()->toDateString());

    // El buscador no trae lo que el pedido ya lleva (el jabón); la sal sí, con el precio de la bodega con ISV.
    $sales = ValidarVariosAction::paraAgregar($uno, 'SAL DE PRUEBA');
    $suelta = collect($sales[0]['medidas'] ?? [])->firstWhere('presentacion_id', $unSal->id);

    expect(ValidarVariosAction::paraAgregar($uno, (string) $this->jabon->codigo))->toBe([])
        ->and($sales)->toHaveCount(1)
        ->and($sales[0]['id'])->toBe($sal->id)
        ->and($sales[0]['bloqueado'])->toBeNull()
        ->and($suelta['unitario'] ?? null)->toBe(5.75);

    // Con controlar existencias y nada en la bodega no se puede agregar.
    Configuracion::actual()->update(['controlar_existencias' => true]);
    expect(ValidarVariosAction::paraAgregar($uno, 'SAL DE PRUEBA')[0]['bloqueado'])->toBe('No hay en la bodega');
    Configuracion::actual()->update(['controlar_existencias' => false]);

    $this->actingAs($this->encargado);

    // Lo que manda la tabla del modal: 3 UN de sal en el primero.
    Livewire::test(ListPedidos::class)
        ->mountAction('validarManifiesto', ['manifiesto' => $uno->manifiesto_id])
        ->assertMountedActionModalSee('Agregar producto')
        ->setActionData([ValidarVariosAction::AGREGADOS => [$uno->id => [['id' => $sal->id, 'medidas' => [['presentacion_id' => $unSal->id, 'sale' => 3]]]]]])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $linea = $uno->items()->where('producto_id', $sal->id)->sole();

    expect($uno->fresh()?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and([$linea->cantidad, $linea->cantidad_despachada])->toBe([0, 3])
        // Lo que quedó en 0 o es de un pedido que no va, no se agrega.
        ->and(ValidarVariosAction::agregados([ValidarVariosAction::AGREGADOS => [
            $uno->id => [['medidas' => [['presentacion_id' => $unSal->id, 'sale' => 0]]]],
            999      => [['medidas' => [['presentacion_id' => $unSal->id, 'sale' => 2]]]],
        ]], [$uno->id]))->toBe([]);
});

test('el modal trae la tabla de los pedidos, todos marcados: el que se desmarca se queda pendiente', function (): void {
    $uno = pendienteParaValidar($this, [[$this->un->id, 1]], today()->toDateString());
    $dos = pendienteParaValidar($this, [[$this->un->id, 2]], today()->toDateString());
    $tres = pendienteParaValidar($this, [[$this->cj12->id, 1], [$this->un->id, 3]], today()->toDateString());

    $this->actingAs($this->encargado);

    // De entrada van los 3; se quita el segundo.
    Livewire::test(ListPedidos::class)
        ->mountAction('validarManifiesto', ['manifiesto' => $uno->manifiesto_id])
        ->assertMountedActionModalSee([(string) $uno->numero, (string) $dos->numero, (string) $tres->numero, '3 de 3', '3 pedidos · 3 productos', 'Marcar todos', 'Quitar todos'])
        ->setActionData([ValidarVariosAction::PEDIDOS => [$uno->id, $tres->id]])
        // El jabón en caja y en sueltas es un solo producto.
        ->assertMountedActionModalSee(['2 de 3', '2 pedidos · 2 productos'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('2 pedidos validados: quedan por imprimir');

    expect([$uno->fresh()?->estado, $dos->fresh()?->estado, $tres->fresh()?->estado])
        ->toBe([EstadoPedido::PorImprimir, EstadoPedido::Pendiente, EstadoPedido::PorImprimir])
        ->and(despachadoDe($dos))->toBe([null]);

    // Sin ninguno marcado no se valida nada.
    Livewire::test(ListPedidos::class)
        ->mountAction('validarManifiesto', ['manifiesto' => $dos->manifiesto_id])
        ->setActionData([ValidarVariosAction::PEDIDOS => []])
        ->callMountedAction()
        ->assertHasActionErrors([ValidarVariosAction::PEDIDOS => 'required']);

    expect($dos->fresh()?->estado)->toBe(EstadoPedido::Pendiente)
        // Lo que llega del modal: solo los de la lista; sin lista, van todos.
        ->and(ValidarVariosAction::marcados([ValidarVariosAction::PEDIDOS => [(string) $dos->id, 'x', 999999]], [$uno->id, $dos->id]))->toBe([$dos->id])
        ->and(ValidarVariosAction::marcados([], [$uno->id, $dos->id]))->toBe([$uno->id, $dos->id]);
});

test('la vista Productos va en el orden de la sublista de productos: por tipo, descripción y código; lo que no tiene tipo, al final', function (): void {
    expect(ValidarVariosAction::ordenDeProductos([
        5 => ['JABONES DE TOCADOR', 'JABON X', '2002'],
        9 => ['ABARROTES', 'AL DEL_MONTE COCTEL', '2900'],
        7 => ['JABONES DE TOCADOR', 'JABON X', '1001'],
        3 => ['ABARROTES', 'AL DELICIA', '1000'],
        4 => [Sublista::SIN_TIPO, 'AA SIN TIPO', '3000'],
        8 => ['TOALLAS HÚMEDAS', 'TOALLA', '4000'],
    ]))->toBe([3 => 0, 9 => 1, 7 => 2, 5 => 3, 8 => 4, 4 => 5]);
});

test('en la tabla del modal no hay comillas dobles dentro de x-data: cierran el atributo y el modal sale como texto', function (): void {
    $vista = (string) file_get_contents(resource_path('views/filament/pedidos/validar-varios-lista.blade.php'));
    $desde = (int) strpos($vista, 'x-data="{') + strlen('x-data="');
    $hasta = (int) strpos($vista, 'x-init=', $desde);

    // Solo la que lo cierra.
    expect(substr_count(substr($vista, $desde, $hasta - $desde), '"'))->toBe(1);
});

test('el detalle va un renglón por producto: la caja y las sueltas juntas, de la más grande a la más chica, con lo que hay de cada una', function (): void {
    $pedido = pendienteParaValidar($this, [[$this->un->id, 3], [$this->cj12->id, 1]], today()->toDateString());
    $pedido->load(['items.producto', 'items.presentacion.unidadMedida']);

    $detalle = ValidarVariosAction::detalle($pedido, [$this->un->id => 12, $this->cj12->id => 3]);
    $jabon = $detalle['lineas'][0];

    expect($detalle['lineas'])->toHaveCount(1)
        ->and($detalle['regalos'])->toBe([])
        ->and($jabon['producto'])->toBe($this->jabon->descripcion)
        ->and($jabon['hay'])->toBe('3 CJ12 · 12 UN')
        ->and($jabon['infinito'])->toBeFalse()
        ->and(array_map(fn (array $medida): array => [$medida['sigla'], $medida['codigo'], $medida['pide']], $jabon['medidas']))
        ->toBe([['CJ12', 'CJ', 1], ['UN', 'UN', 3]])
        // Para la vista Productos del modal: cómo se dice cada medida y cuántas hay de ella.
        ->and($jabon['codigo'])->toBe($this->jabon->codigo)
        ->and(array_map(fn (array $medida): array => [$medida['contenido'], $medida['hay']], $jabon['medidas']))
        ->toBe([[12, 3], [1, 12]]);

    // Bodega de stock infinito: no dice cuánto hay. Producto sin límite en la bodega: tampoco, y dice que es de stock infinito.
    expect(ValidarVariosAction::detalle($pedido, null)['lineas'][0]['hay'])->toBeNull()
        ->and(ValidarVariosAction::detalle($pedido, null)['lineas'][0]['medidas'][0]['hay'])->toBeNull()
        ->and(ValidarVariosAction::detalle($pedido, [], [$this->jabon->id])['lineas'][0])->toMatchArray(['hay' => null, 'infinito' => true]);
});
