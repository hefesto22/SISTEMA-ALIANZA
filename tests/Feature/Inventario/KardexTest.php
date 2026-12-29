<?php

declare(strict_types=1);

use App\Domain\Devoluciones\RegistrarDevolucion;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\AjustarExistencia;
use App\Domain\Inventario\ConteoDeInventario;
use App\Domain\Inventario\ModoInventario;
use App\Domain\Inventario\RegistrarCompra;
use App\Domain\Inventario\StockInfinitoEnBodega;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Domain\Pedidos\ValidarVarios;
use App\Domain\Precios\ActualizarPrecioProducto;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\EstadoPedido;
use App\Enums\MotivoCambioPrecio;
use App\Enums\Rol;
use App\Enums\TipoDevolucion;
use App\Enums\TipoMovimiento;
use App\Exports\PlantillaConteo;
use App\Filament\Pages\Kardex;
use App\Filament\Resources\Bodegas\Pages\ManageBodegas;
use App\Filament\Resources\Pedidos\Actions\LineasPedido;
use App\Filament\Resources\Productos\Pages\ListProductos;
use App\Models\Bodega;
use App\Models\CambioPrecio;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\Existencia;
use App\Models\MovimientoInventario;
use App\Models\Pedido;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * Inventario → Kárdex: los movimientos de cada bodega y el conteo subido de
 * un solo en Excel (la primera carga y los conteos para cuadrar). Y el stock
 * infinito, de una bodega entera o de un producto: para facturar sin haber
 * cargado el inventario, se vende sin límite y lo vendido no mueve la
 * existencia (las compras y los conteos sí).
 *
 * El jabón (J1) viene en UN y CJ12.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->bodega = Bodega::factory()->create(['codigo' => 'COP']);
    $this->otra = Bodega::factory()->create(['codigo' => 'OCO']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);

    $this->encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->encargado->assignRole(Rol::Bodega->value);

    $this->vendedor = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);

    $this->jabon = Producto::factory()->precio(8.0, 10.0)->create(['margen' => 0.20, 'codigo' => 'J1']);
    $this->un = presentacion($this->jabon);
    $this->cj12 = presentacion($this->jabon, 12);
});

/**
 * Pedido pendiente de la bodega con [[presentación, cantidad], …] del jabón.
 *
 * @param list<array{0: Presentacion, 1: int}> $lineas
 */
function pedidoDelKardex(Bodega $bodega, User $vendedor, array $lineas): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $bodega->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $bodega->id])->id,
        'vendedor_id' => $vendedor->id,
        'fecha'       => now(),
    ]);

    foreach ($lineas as [$presentacion, $cantidad]) {
        $pedido->items()->create(['producto_id' => $presentacion->producto_id, 'presentacion_id' => $presentacion->id, 'cantidad' => $cantidad]);
    }

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

/**
 * La plantilla de la bodega como se descarga (un renglón por caja de cada
 * producto), llenada: [ID de la presentación => lo contado] va en
 * «Unidades» del primer renglón del producto si es la base, o en «Cajas»
 * del renglón de su caja. Devuelve dónde quedó.
 *
 * @param array<int, int|float|string> $contado
 */
function plantillaContada(Bodega $bodega, User $usuario, array $contado): string
{
    $ruta = tempnam(sys_get_temp_dir(), 'conteo').'.xlsx';
    file_put_contents($ruta, Excel::raw(Kardex::hojaDePlantilla($bodega, $usuario), 'Xlsx'));

    $libro = IOFactory::load($ruta);
    $hoja = $libro->getActiveSheet();
    $celdas = $hoja->toArray(null, true, false, true);
    // Título => letra de la columna (los títulos van en la fila 6).
    $columna = array_flip(array_map(fn (mixed $titulo): string => (string) $titulo, $celdas[6]));

    foreach ($contado as $id => $valor) {
        $presentacion = Presentacion::query()->findOrFail($id);

        foreach ($celdas as $fila => $celda) {
            if ($fila <= 6 || (int) $celda['A'] !== $presentacion->producto_id) {
                continue;
            }

            if ($presentacion->es_base) {
                $hoja->setCellValue($columna['Unidades'].$fila, $valor);

                break;
            }

            if ($celda[$columna['Caja']] === $presentacion->sigla()) {
                $hoja->setCellValue($columna['Cajas'].$fila, $valor);

                break;
            }
        }
    }

    IOFactory::createWriter($libro, 'Xlsx')->save($ruta);

    return $ruta;
}

/**
 * Un Excel hecho aparte: los títulos y las filas que se den, desde A1.
 *
 * @param list<list<string|int|float|null>> $filas
 */
function excelAparte(array $filas): string
{
    $libro = new Spreadsheet;
    $libro->getActiveSheet()->fromArray($filas, null, 'A1', true);
    $ruta = tempnam(sys_get_temp_dir(), 'aparte').'.xlsx';
    IOFactory::createWriter($libro, 'Xlsx')->save($ruta);

    return $ruta;
}

test('administración enciende el stock infinito de cada bodega', function (): void {
    $this->actingAs($this->admin);

    Livewire::test(ManageBodegas::class)
        ->callTableAction('edit', $this->bodega, data: ['stock_infinito' => true])
        ->assertHasNoTableActionErrors();

    expect($this->bodega->fresh()?->stock_infinito)->toBeTrue()
        ->and($this->otra->fresh()?->stock_infinito)->toBeFalse()
        ->and(ModoInventario::bodegas())->toBe([$this->bodega->id]);
});

test('con stock infinito se valida, se imprime y se devuelve sin inventario, aunque se controle la existencia, y no se mueve nada', function (): void {
    facturacionLista();
    Configuracion::actual()->update(['controlar_existencias' => true, 'notas_credito' => false]);
    $this->bodega->update(['stock_infinito' => true]);

    expect(ModoInventario::controla($this->bodega->id))->toBeFalse()
        ->and(ModoInventario::controla($this->otra->id))->toBeTrue();

    $pedido = pedidoDelKardex($this->bodega, $this->vendedor, [[$this->cj12, 2], [$this->un, 5]]);
    $filas = LineasPedido::datos($pedido, segunExistencia: true)['items'];

    // El modal de validar trae todo lo pedido y no dice lo que hay ni lo que falta.
    expect(array_column($filas, 'sale'))->toBe([2, 5])
        ->and(array_values(array_unique(array_column($filas, 'mueve'))))->toBe([false]);

    app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);
    imprimir($pedido, $this->encargado);

    $pedido = $pedido->fresh() ?? $pedido;
    app(RegistrarDevolucion::class)->ejecutar($pedido, TipoDevolucion::Credito, [
        $pedido->items()->where('presentacion_id', $this->un->id)->sole()->id => ['buenas' => 2],
    ], $this->encargado);

    expect($pedido->estado)->toBe(EstadoPedido::Impreso)
        ->and(MovimientoInventario::query()->count())->toBe(0)
        ->and(Existencia::en($this->bodega->id, $this->jabon->id))->toBe(0);
});

test('un producto con stock infinito se vende sin límite en cualquier bodega y no mueve su existencia; los demás del pedido sí', function (): void {
    facturacionLista();
    Configuracion::actual()->update(['controlar_existencias' => true, 'notas_credito' => false]);
    $this->jabon->update(['stock_infinito' => true]);

    $suave = Producto::factory()->precio(5.0, 7.0)->create(['codigo' => 'S1']);
    $suaveUn = presentacion($suave);
    app(AjustarExistencia::class)->ejecutar($this->bodega->id, $suaveUn, 10, $this->admin, 'conteo');

    $pedido = pedidoDelKardex($this->bodega, $this->vendedor, [[$this->cj12, 2], [$this->un, 5], [$suaveUn, 3]]);
    $filas = LineasPedido::datos($pedido, segunExistencia: true)['items'];

    // Del jabón sale todo lo pedido y no se dice lo que hay; el suavizante sí mueve la bodega.
    expect(array_column($filas, 'sale'))->toBe([2, 5, 3, 0])
        ->and(array_column($filas, 'mueve'))->toBe([false, false, true, true]);

    // Para "Validar los N": del jabón nunca falta; del suavizante sí, si no alcanza.
    $otro = pedidoDelKardex($this->bodega, $this->vendedor, [[$this->cj12, 40], [$suaveUn, 50]]);
    $faltan = ValidarVarios::queNoAlcanza([$otro->id]);

    expect($faltan)->toHaveCount(1)
        ->and(str_starts_with($faltan[0], $suave->descripcion))->toBeTrue();

    app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);
    imprimir($pedido, $this->encargado);

    $pedido = $pedido->fresh() ?? $pedido;
    app(RegistrarDevolucion::class)->ejecutar($pedido, TipoDevolucion::Credito, [
        $pedido->items()->where('presentacion_id', $this->un->id)->sole()->id => ['buenas' => 2],
        $pedido->items()->where('presentacion_id', $suaveUn->id)->sole()->id  => ['buenas' => 1],
    ], $this->encargado);

    expect(MovimientoInventario::query()->where('pedido_id', $pedido->id)->orderBy('id')->get()->map(fn (MovimientoInventario $m): array => [$m->presentacion_id, $m->cantidad])->all())->toBe([[$suaveUn->id, -3], [$suaveUn->id, 1]])
        ->and(Existencia::en($this->bodega->id, $this->jabon->id))->toBe(0)
        ->and(Existencia::de($this->bodega->id, $suaveUn->id))->toBe(8);

    // En otra bodega, igual: sin inventario se valida.
    $deOtra = pedidoDelKardex($this->otra, User::factory()->create(['bodega_id' => $this->otra->id]), [[$this->cj12, 7]]);
    app(ValidarDespacho::class)->ejecutar($deOtra, [], $this->admin);

    expect($deOtra->fresh()?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and(Existencia::en($this->otra->id, $this->jabon->id))->toBe(0);
});

test('un producto con stock infinito solo en una bodega se vende sin límite ahí y no mueve su existencia; en las demás se controla', function (): void {
    facturacionLista();
    Configuracion::actual()->update(['controlar_existencias' => true, 'notas_credito' => false]);
    app(StockInfinitoEnBodega::class)->poner($this->bodega->id, [$this->jabon->id], 'todavía no se cuenta', $this->encargado);

    $pedido = pedidoDelKardex($this->bodega, $this->vendedor, [[$this->cj12, 2], [$this->un, 5]]);
    $filas = LineasPedido::datos($pedido, segunExistencia: true)['items'];

    // Sale todo lo pedido y no mueve la bodega; para "Validar los N" nunca falta.
    expect(array_column($filas, 'sale'))->toBe([2, 5])
        ->and(array_values(array_unique(array_column($filas, 'mueve'))))->toBe([false])
        ->and(ValidarVarios::queNoAlcanza([pedidoDelKardex($this->bodega, $this->vendedor, [[$this->cj12, 40]])->id]))->toBe([]);

    app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado);
    imprimir($pedido, $this->encargado);

    $pedido = $pedido->fresh() ?? $pedido;
    app(RegistrarDevolucion::class)->ejecutar($pedido, TipoDevolucion::Credito, [
        $pedido->items()->where('presentacion_id', $this->un->id)->sole()->id => ['buenas' => 2],
    ], $this->encargado);

    expect($pedido->estado)->toBe(EstadoPedido::Impreso)
        ->and(MovimientoInventario::query()->count())->toBe(0)
        ->and(Existencia::en($this->bodega->id, $this->jabon->id))->toBe(0);

    // En la otra bodega se controla: sin inventario no alcanza.
    $deOtra = pedidoDelKardex($this->otra, User::factory()->create(['bodega_id' => $this->otra->id]), [[$this->cj12, 7]]);

    expect(fn () => app(ValidarDespacho::class)->ejecutar($deOtra, [], $this->admin))->toThrow(ReglaNegocioException::class, 'No alcanza');
});

test('en Productos y precios administración enciende el stock infinito de todas las bodegas, de uno o de varios a la vez; el encargado y el vendedor no', function (): void {
    $suave = Producto::factory()->precio(5.0, 7.0)->create();
    $this->actingAs($this->admin);

    Livewire::test(ListProductos::class)
        ->assertTableColumnVisible('stock_infinito')
        ->call('updateTableColumnState', 'stock_infinito', (string) $this->jabon->getKey(), true)
        ->assertNotified('Stock infinito: '.$this->jabon->descripcion);

    expect([$this->jabon->fresh()?->stock_infinito, $suave->fresh()?->stock_infinito])->toBe([true, false]);

    Livewire::test(ListProductos::class)
        ->callTableBulkAction('ponerStockInfinito', [$this->jabon, $suave])
        ->assertNotified('1 producto con stock infinito');

    expect($suave->fresh()?->stock_infinito)->toBeTrue();

    Livewire::test(ListProductos::class)
        ->callTableBulkAction('quitarStockInfinito', [$this->jabon, $suave])
        ->assertNotified('2 productos vuelven a descontar');

    expect([$this->jabon->fresh()?->stock_infinito, $suave->fresh()?->stock_infinito])->toBe([false, false]);

    // El encargado no toca el de las otras bodegas (2026-12-29): pone el de la suya en Productos y existencias.
    $this->actingAs($this->encargado);

    Livewire::test(ListProductos::class)
        ->assertTableColumnHidden('stock_infinito')
        ->assertTableBulkActionHidden('ponerStockInfinito')
        ->call('updateTableColumnState', 'stock_infinito', (string) $this->jabon->getKey(), true);

    expect($this->jabon->fresh()?->stock_infinito)->toBeFalse();

    // El vendedor no entra a Productos y precios (2026-12-03).
    $this->actingAs($this->vendedor);

    Livewire::test(ListProductos::class)->assertForbidden();
});

test('con stock infinito la compra y el conteo sí mueven la existencia; al apagarlo vuelve a controlar y a descontar', function (): void {
    Configuracion::actual()->update(['controlar_existencias' => true]);
    $this->bodega->update(['stock_infinito' => true]);

    app(RegistrarCompra::class)->ejecutar($this->bodega, $this->jabon->proveedor, [
        ['producto_id' => $this->jabon->id, 'presentacion_id' => $this->cj12->id, 'cantidad' => 2, 'costo' => 110.4],
    ], $this->admin);
    app(ConteoDeInventario::class)->aplicar($this->bodega, [['presentacionId' => $this->un->id, 'contado' => 4, 'fila' => 7]], $this->admin, 'INVENTARIO INICIAL');

    expect([Existencia::de($this->bodega->id, $this->cj12->id), Existencia::de($this->bodega->id, $this->un->id)])->toBe([2, 4]);

    $this->bodega->update(['stock_infinito' => false]);
    $pedido = pedidoDelKardex($this->bodega, $this->vendedor, [[$this->cj12, 3]]);

    expect(fn () => app(ValidarDespacho::class)->ejecutar($pedido, [], $this->encargado))->toThrow(ReglaNegocioException::class, 'No alcanza');

    app(ValidarDespacho::class)->ejecutar($pedido->fresh() ?? $pedido, [$pedido->items()->sole()->id => 2], $this->encargado);

    expect(Existencia::de($this->bodega->id, $this->cj12->id))->toBe(0)
        ->and(MovimientoInventario::query()->where('pedido_id', $pedido->id)->pluck('cantidad')->all())->toBe([-2]);
});

test('la plantilla trae un renglón por caja de cada producto con lo del sistema; llena, solo cambia lo contado y queda en el kárdex', function (): void {
    app(AjustarExistencia::class)->ejecutar($this->bodega->id, $this->un, 3, $this->admin, 'antes');

    expect(ConteoDeInventario::titulos())->toBe(['ID', 'Código', 'Producto', 'Proveedor', 'Caja', 'Sistema (cajas)', 'Cajas', 'Sistema (UN)', 'Unidades', 'Costo caja', 'Nuevo costo caja', 'Precio caja', 'Nuevo precio caja', 'Costo UN', 'Nuevo costo UN', 'Precio UN', 'Nuevo precio UN'])
        // Costo y precio con ISV de la caja (96 y 120 sin ISV) y de la unidad (8 y 10).
        ->and(ConteoDeInventario::plantilla($this->bodega))->toBe([
            [$this->jabon->id, 'J1', $this->jabon->descripcion, $this->jabon->proveedor->nombre, 'CJ12', 0, null, 3, null, 110.4, null, 138.0, null, 9.2, null, 11.5, null],
        ]);

    // En el Excel los ceros salen como 0 (no en blanco).
    $hoja = IOFactory::load(plantillaContada($this->bodega, $this->admin, []))->getActiveSheet();

    expect([(string) $hoja->getCell('F7')->getValue(), (string) $hoja->getCell('H7')->getValue()])->toBe(['0', '3']);

    // Solo se contaron las cajas: las UN no se tocan.
    $leido = ConteoDeInventario::leer(plantillaContada($this->bodega, $this->admin, [$this->cj12->id => 5]), $this->bodega);
    $revision = ConteoDeInventario::revisar($this->bodega, $leido);

    expect($leido)->toBe([['presentacionId' => $this->cj12->id, 'contado' => 5, 'fila' => 7]])
        ->and([count($revision['cambios']), $revision['entran'], $revision['salen'], $revision['iguales']])->toBe([1, 1, 0, 0])
        ->and($revision['cambios'][0])->toMatchArray(['codigo' => 'J1', 'sigla' => 'CJ12', 'sistema' => 0, 'contado' => 5, 'diferencia' => 5]);

    expect(app(ConteoDeInventario::class)->aplicar($this->bodega, $leido, $this->encargado, 'INVENTARIO INICIAL'))->toBe(1)
        ->and(app(ConteoDeInventario::class)->aplicar($this->bodega, $leido, $this->encargado, 'CONTEO'))->toBe(0);

    $ajuste = MovimientoInventario::query()->latest('id')->firstOrFail();

    expect([Existencia::de($this->bodega->id, $this->cj12->id), Existencia::de($this->bodega->id, $this->un->id)])->toBe([5, 3])
        ->and([$ajuste->tipo, $ajuste->cantidad, $ajuste->existencia, $ajuste->nota, $ajuste->user_id])->toBe([TipoMovimiento::Ajuste, 5, 5, 'INVENTARIO INICIAL', $this->encargado->id]);
});

test('la plantilla trae el costo y el precio de la caja y de la unidad con ISV; uno nuevo se guarda con su historial', function (): void {
    $ruta = plantillaContada($this->bodega, $this->admin, []);
    $libro = IOFactory::load($ruta);
    $hoja = $libro->getActiveSheet();
    $guardar = function () use ($libro, $ruta): void {
        IOFactory::createWriter($libro, 'Xlsx')->save($ruta);
    };

    // J Costo caja, L Precio caja, N Costo UN, P Precio UN (con ISV).
    expect(array_map(fn (string $celda): float => (float) $hoja->getCell($celda)->getValue(), ['J7', 'L7', 'N7', 'P7']))->toBe([110.4, 138.0, 9.2, 11.5]);

    // Precio nuevo de la caja (150) y de la unidad (13.80); no se contó nada.
    $hoja->setCellValue('M7', 150)->setCellValue('Q7', 13.8);
    $guardar();

    $leido = ConteoDeInventario::leerTodo($ruta, $this->bodega);
    $revision = ConteoDeInventario::revisar($this->bodega, $leido['filas'], $leido['precios']);

    expect($leido['filas'])->toBe([])
        ->and(array_map(fn (array $p): array => [$p['presentacionId'], $p['costo'], $p['precio']], $leido['precios']))->toBe([[$this->cj12->id, null, 150.0], [$this->un->id, null, 13.8]])
        ->and(array_map(fn (array $p): array => [$p['sigla'], $p['precio'], $p['precioNuevo'], $p['costoNuevo']], $revision['precios']))->toBe([['CJ12', 138.0, 150.0, null], ['UN', 11.5, 13.8, null]]);

    // Quien no puede editar productos no cambia precios.
    expect(fn () => app(ConteoDeInventario::class)->aplicarPrecios($this->bodega, $leido['precios'], $this->vendedor, 'CONTEO'))
        ->toThrow(ReglaNegocioException::class, 'No tiene permiso para cambiar costos ni precios');

    expect(app(ConteoDeInventario::class)->aplicarPrecios($this->bodega, $leido['precios'], $this->encargado, 'CONTEO'))->toBe(1)
        ->and([enBodega($this->cj12, $this->bodega)->precio, enBodega($this->un, $this->bodega)->precio])->toBe([130.4348, 12.0])
        ->and(enBodega($this->un, $this->bodega)->precio_fijo)->toBeTrue()
        // Son los de esa bodega: los de base y los de la otra no cambian.
        ->and([(float) $this->cj12->fresh()?->precio, enBodega($this->cj12, $this->otra)->precio])->toBe([120.0, 120.0])
        ->and(CambioPrecio::query()->where('producto_id', $this->jabon->id)->where('motivo', MotivoCambioPrecio::Manual->value)->count())->toBe(2)
        // Otra vez lo mismo: ya está así.
        ->and(app(ConteoDeInventario::class)->aplicarPrecios($this->bodega, $leido['precios'], $this->encargado, 'CONTEO'))->toBe(0);

    // Costo nuevo de la caja «L 138.00» (120 sin ISV): la unidad a 10; los precios fijos se quedan.
    $hoja->setCellValue('M7', null)->setCellValue('Q7', null)->setCellValue('K7', 'L 138.00');
    $guardar();

    expect(app(ConteoDeInventario::class)->aplicarPrecios($this->bodega, ConteoDeInventario::leerTodo($ruta, $this->bodega)['precios'], $this->encargado, 'CONTEO'))->toBe(1)
        ->and([enBodega($this->cj12, $this->bodega)->costo, enBodega($this->un, $this->bodega)->costo])->toBe([120.0, 10.0])
        ->and(enBodega($this->un, $this->bodega)->precio)->toBe(12.0);

    // El costo es uno por unidad: el de la caja y el de la unidad tienen que cuadrar.
    $hoja->setCellValue('O7', 12);
    $guardar();

    expect(fn () => ConteoDeInventario::leerTodo($ruta, $this->bodega))->toThrow(ReglaNegocioException::class, 'Fila 7 (Nuevo costo UN): no cuadra con el costo de la fila 7');

    // Un monto que no se entiende: no se sube nada.
    $hoja->setCellValue('O7', null)->setCellValue('K7', 'caro');
    $guardar();

    expect(fn () => ConteoDeInventario::leerTodo($ruta, $this->bodega))->toThrow(ReglaNegocioException::class, 'Fila 7 (Nuevo costo caja): «caro» no es un monto');
});

test('el que viene en dos cajas sale en un renglón por caja (la más grande primero) y las sueltas van en el primero', function (): void {
    $jugo = Producto::factory()->precio(5.0, 7.0)->conCaja(32)->conPresentacion('CJ', 24)->create(['codigo' => 'JN']);
    [$cj32, $cj24, $sueltas] = [presentacion($jugo, 32), presentacion($jugo, 24), presentacion($jugo)];
    app(AjustarExistencia::class)->ejecutar($this->bodega->id, $cj32, 2, $this->admin, 'antes');
    app(AjustarExistencia::class)->ejecutar($this->bodega->id, $sueltas, 5, $this->admin, 'antes');

    $renglones = array_values(array_filter(ConteoDeInventario::plantilla($this->bodega), fn (array $fila): bool => $fila[0] === $jugo->id));

    // [Caja, Sistema (cajas), Sistema (UN)]: en el segundo las unidades no aplican.
    expect(array_map(fn (array $fila): array => [$fila[4], $fila[5], $fila[7]], $renglones))->toBe([['CJ32', 2, 5], ['CJ24', 0, null]]);

    // 3 CJ32, 1 CJ24 y 9 sueltas.
    $leido = ConteoDeInventario::leer(plantillaContada($this->bodega, $this->admin, [$cj32->id => 3, $cj24->id => 1, $sueltas->id => 9]), $this->bodega);

    expect(array_map(fn (array $fila): array => [$fila['presentacionId'], $fila['contado']], $leido))->toBe([[$cj32->id, 3], [$sueltas->id, 9], [$cj24->id, 1]]);

    // Las sueltas escritas en los dos renglones: avisa.
    expect(fn () => ConteoDeInventario::leer(excelAparte([['ID', 'Caja', 'Cajas', 'Unidades'], [$jugo->id, 'CJ32', 3, 4], [$jugo->id, 'CJ24', 1, 5]]), $this->bodega))
        ->toThrow(ReglaNegocioException::class, 'Fila 3: UN de ese producto ya viene en la fila 2');
});

test('un Excel hecho aparte se reconoce por código, con cajas y unidades o una fila por presentación, sin importar tildes ni mayúsculas', function (): void {
    // Sin «Caja», «Cajas» es la caja más grande.
    expect(ConteoDeInventario::leer(excelAparte([['Codigo', 'Producto', 'Cajas', 'Unidades'], ['j1', 'JABON', 4, '9']]), $this->bodega))->toBe([
        ['presentacionId' => $this->cj12->id, 'contado' => 4, 'fila' => 2],
        ['presentacionId' => $this->un->id, 'contado' => 9, 'fila' => 2],
    ]);

    $ruta = excelAparte([
        ['Codigo', 'Descripcion', 'Presentacion', 'Contado'],
        ['j1', 'JABON', 'cj12', 8],
        ['J1', 'JABON', 'UN', '20'],
        ['J1', 'JABON', 'UN', null],
    ]);

    expect(ConteoDeInventario::leer($ruta, $this->bodega))->toBe([
        ['presentacionId' => $this->cj12->id, 'contado' => 8, 'fila' => 2],
        ['presentacionId' => $this->un->id, 'contado' => 20, 'fila' => 3],
    ]);
});

test('si algo del archivo no se entiende no se sube nada y dice qué fila', function (): void {
    $leer = fn (string $ruta, ?Bodega $bodega = null): Closure => fn () => ConteoDeInventario::leer($ruta, $bodega ?? $this->bodega);

    expect($leer(plantillaContada($this->bodega, $this->admin, [$this->cj12->id => 1]), $this->otra))->toThrow(ReglaNegocioException::class, 'es del conteo de la bodega COP')
        ->and($leer(plantillaContada($this->bodega, $this->admin, [$this->cj12->id => -2, $this->un->id => 'doce'])))->toThrow(ReglaNegocioException::class, 'Fila 7 (Cajas): «-2» no es una cantidad')
        ->and($leer(plantillaContada($this->bodega, $this->admin, [$this->un->id => 1.5])))->toThrow(ReglaNegocioException::class, 'Fila 7 (Unidades): «1.5» no es una cantidad')
        ->and($leer(plantillaContada($this->bodega, $this->admin, [])))->toThrow(ReglaNegocioException::class, 'no trae nada contado')
        ->and($leer(excelAparte([['ID', 'Caja', 'Cajas'], [$this->jabon->id, 'CJ24', 1]])))->toThrow(ReglaNegocioException::class, 'Fila 2 (Cajas): ese producto no viene en «CJ24»')
        ->and($leer(excelAparte([['ID', 'Cajas 2'], [$this->jabon->id, 1]])))->toThrow(ReglaNegocioException::class, 'Fila 2 (Cajas 2): ese producto no trae 2 cajas distintas')
        ->and($leer(excelAparte([['Producto', 'Cantidad'], ['JABON', 3]])))->toThrow(ReglaNegocioException::class, 'use la plantilla')
        ->and($leer(excelAparte([['ID', 'Contado'], [999999, 3]])))->toThrow(ReglaNegocioException::class, 'Fila 2: no se encontró el producto')
        ->and($leer(excelAparte([['ID', 'Contado'], [$this->un->id, 3], [$this->un->id, 4]])))->toThrow(ReglaNegocioException::class, 'Fila 3: esa presentación ya viene en la fila 2');

    expect(MovimientoInventario::query()->count())->toBe(0);
});

test('el encargado revisa y guarda el conteo de su bodega desde el kárdex', function (): void {
    Storage::fake('local');
    Storage::disk('local')->put('conteos/conteo.xlsx', (string) file_get_contents(plantillaContada($this->bodega, $this->encargado, [$this->cj12->id => 2, $this->un->id => 7])));

    $this->actingAs($this->encargado);

    Livewire::test(Kardex::class)
        ->mountAction('confirmarConteo', ['archivo' => 'conteos/conteo.xlsx', 'bodega' => $this->bodega->id, 'nota' => 'INVENTARIO INICIAL'])
        ->assertMountedActionModalSee(['Cambian', $this->jabon->descripcion])
        ->callMountedAction()
        ->assertNotified('Conteo guardado: cambiaron 2');

    expect([Existencia::de($this->bodega->id, $this->cj12->id), Existencia::de($this->bodega->id, $this->un->id)])->toBe([2, 7])
        ->and(Storage::disk('local')->exists('conteos/conteo.xlsx'))->toBeFalse();

    // El de otra bodega no lo guarda.
    Storage::disk('local')->put('conteos/otra.xlsx', (string) file_get_contents(plantillaContada($this->otra, $this->admin, [$this->cj12->id => 9])));

    Livewire::test(Kardex::class)
        ->callAction('confirmarConteo', arguments: ['archivo' => 'conteos/otra.xlsx', 'bodega' => $this->otra->id, 'nota' => 'CONTEO'])
        ->assertNotified('No puede subir el conteo de esa bodega');

    expect(Existencia::en($this->otra->id, $this->jabon->id))->toBe(0);
});

test('en el kárdex ya no se ajusta un producto: eso está en Productos y existencias («Contar»)', function (): void {
    $this->actingAs($this->encargado);

    Livewire::test(Kardex::class)
        ->assertActionExists('subirConteo')
        ->assertActionDoesNotExist('ajustarProducto');

    $this->actingAs($this->vendedor);
    $this->get(Kardex::getUrl())->assertForbidden();
});

test('la plantilla se descarga por bodega, con el nombre del sistema (lo primero de su dominio)', function (): void {
    Excel::fake();
    config(['app.url' => 'https://alianza.hozana.cloud']);
    $this->actingAs($this->admin);

    Livewire::test(Kardex::class)
        ->callAction('plantilla', data: ['bodega_id' => $this->otra->id])
        ->assertHasNoActionErrors();

    Excel::assertDownloaded('alianza-conteo-oco-'.now()->format('Y-m-d').'.xlsx', fn (PlantillaConteo $hoja): bool => str_starts_with((string) ($hoja->array()[1][0] ?? ''), 'Bodega: OCO'));
});

test('el kárdex lo ven administración (todas las bodegas) y el encargado (la suya); el vendedor no', function (): void {
    app(AjustarExistencia::class)->ejecutar($this->bodega->id, $this->un, 3, $this->admin, 'conteo');
    app(AjustarExistencia::class)->ejecutar($this->otra->id, $this->un, 4, $this->admin, 'conteo');
    [$mio, $otro] = MovimientoInventario::query()->orderBy('id')->get()->all();

    $this->actingAs($this->encargado);
    Livewire::test(Kardex::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$mio])
        ->assertCanNotSeeTableRecords([$otro]);

    $this->actingAs($this->admin);
    Livewire::test(Kardex::class)->assertCanSeeTableRecords([$mio, $otro]);

    $this->actingAs($this->vendedor);
    $this->get(Kardex::getUrl())->assertForbidden();
});

test('inventario completo de la bodega: lo que trae se vende en ella con sus propios costos y precios; lo que no trae ya no se vende ahí', function (): void {
    $cafe = Producto::factory()->precio(20.0, 25.0)->create(['margen' => 0.20, 'codigo' => 'C1', 'descripcion' => 'CAFE MOLIDO']);
    // El jabón estaba apagado en la bodega: vuelve a venderse.
    PreciosDeBodega::marcar($this->bodega->id, [$this->jabon->id], false);

    Storage::fake('local');
    Storage::disk('local')->put('conteos/completo.xlsx', (string) file_get_contents(plantillaContada($this->bodega, $this->encargado, [$this->cj12->id => 2, $this->un->id => 7])));

    $this->actingAs($this->encargado);

    Livewire::test(Kardex::class)
        ->mountAction('confirmarConteo', ['archivo' => 'conteos/completo.xlsx', 'bodega' => $this->bodega->id, 'nota' => Kardex::COMPLETO, 'completo' => true])
        ->assertMountedActionModalSee(['Ya no se venderán aquí', 'CAFE MOLIDO', 'Vuelven a venderse'])
        ->callMountedAction()
        ->assertNotified('Conteo guardado: cambiaron 2');

    expect([Existencia::de($this->bodega->id, $this->cj12->id), Existencia::de($this->bodega->id, $this->un->id)])->toBe([2, 7])
        ->and(PreciosDeBodega::noSeVendenEn($this->bodega->id))->toBe([$cafe->id])
        ->and(PreciosDeBodega::noSeVendenEn($this->otra->id))->toBe([])
        // El jabón queda con los suyos en la bodega (los de la plantilla); el café y la otra bodega, con los de base.
        ->and(PreciosDeBodega::tienePropios($this->bodega->id, $this->jabon->id))->toBeTrue()
        ->and(PreciosDeBodega::tienePropios($this->bodega->id, $cafe->id))->toBeFalse()
        ->and(PreciosDeBodega::tienePropios($this->otra->id, $this->jabon->id))->toBeFalse()
        ->and([enBodega($this->un, $this->bodega)->precio, enBodega($this->cj12, $this->bodega)->costo, enBodega($this->un, $this->bodega)->margen])->toBe([10.0, 96.0, 0.2]);

    // Un cambio de los de base ya no la mueve: tiene los suyos.
    app(ActualizarPrecioProducto::class)->ejecutar($this->jabon->fresh() ?? $this->jabon, MotivoCambioPrecio::Manual, costos: [$this->un->id => 9.0]);

    expect(enBodega($this->un, $this->bodega)->costo)->toBe(8.0)
        ->and(enBodega($this->un, $this->otra)->costo)->toBe(9.0);

    // Un conteo para cuadrar no cambia lo que se vende.
    Storage::disk('local')->put('conteos/cuadrar.xlsx', (string) file_get_contents(plantillaContada($this->bodega, $this->encargado, [$this->un->id => 9])));

    Livewire::test(Kardex::class)
        ->callAction('confirmarConteo', arguments: ['archivo' => 'conteos/cuadrar.xlsx', 'bodega' => $this->bodega->id, 'nota' => 'CONTEO'])
        ->assertNotified('Conteo guardado: cambiaron 1');

    expect(PreciosDeBodega::noSeVendenEn($this->bodega->id))->toBe([$cafe->id])
        ->and(Existencia::de($this->bodega->id, $this->un->id))->toBe(9);
});
