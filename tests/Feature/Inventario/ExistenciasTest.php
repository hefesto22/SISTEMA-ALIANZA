<?php

declare(strict_types=1);

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\AjustarExistencia;
use App\Domain\Inventario\EntradaOBaja;
use App\Domain\Inventario\ModoInventario;
use App\Domain\Inventario\StockInfinitoEnBodega;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\Rol;
use App\Enums\TipoMovimiento;
use App\Exports\HojaReporte;
use App\Filament\Pages\Existencias;
use App\Filament\Pages\Kardex;
use App\Models\Bodega;
use App\Models\Existencia;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\ProductoBodega;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Maatwebsite\Excel\Facades\Excel;

/*
 * Inventario → Productos y existencias: lo que hay de cada producto en la
 * bodega (arriba las tarjetas, que también filtran) y, en cada renglón,
 * "Entrada" (lo que no se había registrado), "Baja" (dañado, vencido…),
 * "Contar", "Conteo interno" y el interruptor del stock infinito en esa
 * bodega. Todo queda en el kárdex.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->bodega = Bodega::factory()->create(['codigo' => 'COP', 'nombre' => 'BODEGA COPÁN']);
    $this->otra = Bodega::factory()->create(['codigo' => 'OCO', 'nombre' => 'BODEGA OCOTEPEQUE']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);

    $this->encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->encargado->assignRole(Rol::Bodega->value);

    $this->vendedor = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);

    // UN a 8 y CJ12 a 96 (sin ISV).
    $this->jabon = Producto::factory()->precio(8.0, 10.0)->create(['margen' => 0.20, 'codigo' => 'J1', 'descripcion' => 'JABON BEST']);
    $this->un = presentacion($this->jabon);
    $this->cj12 = presentacion($this->jabon, 12);
    $this->cafe = Producto::factory()->precio(20.0, 25.0)->create(['margen' => 0.20, 'codigo' => 'C1', 'descripcion' => 'CAFE MOLIDO']);

    app(AjustarExistencia::class)->ejecutar($this->bodega->id, $this->cj12, 3, $this->admin, 'conteo inicial');
    app(AjustarExistencia::class)->ejecutar($this->otra->id, $this->un, 7, $this->admin, 'conteo inicial');
});

test('el encargado ve lo que hay en su bodega; el vendedor no entra', function (): void {
    $this->actingAs($this->encargado);

    Livewire::test(Existencias::class)
        ->assertOk()
        ->assertCanSeeTableRecords([$this->jabon, $this->cafe])
        ->assertSeeText('3 CJ12')
        // Lo de Ocotepeque no es de su bodega.
        ->assertDontSeeText('7 UN')
        ->filterTable('existencia', 'con')
        ->assertCanSeeTableRecords([$this->jabon])
        ->assertCanNotSeeTableRecords([$this->cafe])
        ->filterTable('existencia', 'sin')
        ->assertCanSeeTableRecords([$this->cafe])
        ->assertCanNotSeeTableRecords([$this->jabon]);

    $this->actingAs($this->vendedor);

    Livewire::test(Existencias::class)->assertForbidden();
});

test('entrada: lo que no se había registrado suma a la bodega y queda en el kárdex con el motivo', function (): void {
    $this->actingAs($this->encargado);

    Livewire::test(Existencias::class)
        ->callTableAction('entrada', $this->jabon, data: [
            'motivo'     => 'NO REGISTRADO',
            'cantidades' => [$this->cj12->id => 2, $this->un->id => 5],
            'detalle'    => 'estaba en el fondo',
        ])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Entrada registrada');

    $entradas = MovimientoInventario::query()->where('tipo', TipoMovimiento::Entrada)->orderBy('presentacion_id')->get();

    expect([Existencia::de($this->bodega->id, $this->cj12->id), Existencia::de($this->bodega->id, $this->un->id)])->toBe([5, 5])
        ->and(Existencia::de($this->otra->id, $this->un->id))->toBe(7)
        ->and($entradas->count())->toBe(2)
        ->and($entradas->pluck('nota')->unique()->all())->toBe([mb_strtoupper('No se había registrado · estaba en el fondo')])
        ->and($entradas->pluck('user_id')->unique()->all())->toBe([$this->encargado->id])
        ->and($entradas->pluck('bodega_id')->unique()->all())->toBe([$this->bodega->id])
        // Con el costo de la presentación: el costo no cambia.
        ->and($entradas->firstWhere('presentacion_id', $this->cj12->id)?->costo_unidad)->toBe(96.0);
});

test('baja: lo dañado sale de la bodega; no se da de baja más de lo que hay ni sin motivo', function (): void {
    $this->actingAs($this->encargado);

    Livewire::test(Existencias::class)
        ->callTableAction('baja', $this->jabon, data: ['motivo' => 'DAÑADO', 'cantidades' => [$this->cj12->id => 1], 'detalle' => 'se mojaron'])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Baja registrada');

    $baja = MovimientoInventario::query()->where('tipo', TipoMovimiento::Baja)->sole();

    expect(Existencia::de($this->bodega->id, $this->cj12->id))->toBe(2)
        ->and([$baja->cantidad, $baja->existencia, $baja->nota])->toBe([-1, 2, mb_strtoupper('Dañado · se mojaron')]);

    // Hay 2 y se quieren dar de baja 5: no se mueve nada.
    Livewire::test(Existencias::class)
        ->callTableAction('baja', $this->jabon, data: ['motivo' => 'VENCIDO', 'cantidades' => [$this->cj12->id => 5]])
        ->assertNotified('De JABON BEST hay 2 CJ12 en la bodega y se quieren dar de baja 5. Si hay más, primero regístrelo con «Entrada» o «Contar».');

    expect(Existencia::de($this->bodega->id, $this->cj12->id))->toBe(2)
        ->and(MovimientoInventario::query()->where('tipo', TipoMovimiento::Baja)->count())->toBe(1);

    // Sin cantidades o con «Otro» sin detalle, tampoco.
    $bajas = app(EntradaOBaja::class);

    expect(fn () => $bajas->baja($this->bodega->id, $this->jabon, [], 'DAÑADO', null, $this->encargado))->toThrow(ReglaNegocioException::class, 'Escriba cuántas se dan de baja.')
        ->and(fn () => $bajas->baja($this->bodega->id, $this->jabon, [$this->cj12->id => 1], 'OTRO', '  ', $this->encargado))->toThrow(ReglaNegocioException::class, 'Con «Otro», escriba el detalle del motivo.')
        ->and(fn () => $bajas->baja($this->bodega->id, $this->jabon, [$this->cj12->id => 1], 'INVENTADO', null, $this->encargado))->toThrow(ReglaNegocioException::class, 'Escoja el motivo.')
        ->and(fn () => $bajas->entrada($this->bodega->id, $this->jabon, [presentacion($this->cafe)->id => 1], 'SOBRANTE', null, $this->encargado))->toThrow(ReglaNegocioException::class, 'Esa presentación no es de JABON BEST.');
});

test('administración escoge la bodega de la lista y la del movimiento', function (): void {
    $this->actingAs($this->admin);

    Livewire::test(Existencias::class)
        ->assertSeeText('3 CJ12')
        ->assertSeeText('7 UN')
        ->filterTable('bodega', $this->otra->id)
        ->assertSeeText('7 UN')
        ->assertDontSeeText('3 CJ12')
        ->callTableAction('baja', $this->jabon, data: ['bodega_id' => $this->otra->id, 'motivo' => 'CONSUMO', 'cantidades' => [$this->un->id => 2]])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Baja registrada');

    expect(Existencia::de($this->otra->id, $this->un->id))->toBe(5)
        ->and(Existencia::de($this->bodega->id, $this->cj12->id))->toBe(3);
});

test('conteo interno: cada presentación sale con lo que hay y se deja en lo que hay ahora; se mueve la diferencia', function (): void {
    $this->actingAs($this->encargado);

    // Hay 3 CJ12 y 0 UN: sale lleno con eso.
    Livewire::test(Existencias::class)
        ->mountTableAction('conteoInterno', $this->jabon)
        ->assertSchemaStateSet(['quedan.'.$this->un->id => 0, 'quedan.'.$this->cj12->id => 3]);

    // 3 → 5 CJ12 (sube 2) y 0 → 4 UN (sube 4); después 5 → 1 CJ12 (baja 4) y las UN se quedan.
    Livewire::test(Existencias::class)
        ->callTableAction('conteoInterno', $this->jabon, data: ['quedan' => [$this->cj12->id => 5, $this->un->id => 4], 'detalle' => 'pasillo 3'])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Conteo interno guardado')
        ->callTableAction('conteoInterno', $this->jabon, data: ['quedan' => [$this->cj12->id => 1, $this->un->id => 4]])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Conteo interno guardado');

    $movimientos = MovimientoInventario::query()->where('tipo', TipoMovimiento::ConteoInterno)->orderBy('id')->get();

    expect([Existencia::de($this->bodega->id, $this->cj12->id), Existencia::de($this->bodega->id, $this->un->id)])->toBe([1, 4])
        ->and($movimientos->map(fn (MovimientoInventario $m): array => [$m->presentacion_id, $m->cantidad, $m->existencia])->all())->toBe([
            [$this->un->id, 4, 4],
            [$this->cj12->id, 2, 5],
            [$this->cj12->id, -4, 1],
        ])
        ->and($movimientos->pluck('nota')->all())->toBe([
            mb_strtoupper('Conteo interno · pasillo 3'),
            mb_strtoupper('Conteo interno · pasillo 3'),
            mb_strtoupper('Conteo interno'),
        ]);

    // Lo mismo que ya hay: no se mueve nada.
    Livewire::test(Existencias::class)
        ->callTableAction('conteoInterno', $this->jabon, data: ['quedan' => [$this->cj12->id => 1, $this->un->id => 4]])
        ->assertNotified('No cambió: ya había eso');

    expect(MovimientoInventario::query()->where('tipo', TipoMovimiento::ConteoInterno)->count())->toBe(3)
        ->and(fn () => app(EntradaOBaja::class)->conteoInterno($this->bodega->id, $this->jabon, [$this->cj12->id => -1], null, $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'debe ser de 0 a 99,999.')
        ->and(fn () => app(EntradaOBaja::class)->conteoInterno($this->bodega->id, $this->jabon, [], null, $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'Escriba cuánto hay de alguna presentación.');
});

test('contar: deja cada presentación en lo contado; el motivo es obligatorio y queda como nota', function (): void {
    $this->actingAs($this->encargado);

    Livewire::test(Existencias::class)
        ->callTableAction('ajustarExistencia', $this->jabon, data: ['conteo' => [$this->cj12->id => 2, $this->un->id => 5], 'nota' => 'Conteo de fin de mes'])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Existencia ajustada');

    $ajustes = MovimientoInventario::query()->where('nota', 'CONTEO DE FIN DE MES')->get();

    expect([Existencia::de($this->bodega->id, $this->cj12->id), Existencia::de($this->bodega->id, $this->un->id)])->toBe([2, 5])
        ->and($ajustes)->toHaveCount(2)
        ->and($ajustes->pluck('tipo')->unique()->all())->toBe([TipoMovimiento::Ajuste])
        ->and($ajustes->pluck('user_id')->unique()->all())->toBe([$this->encargado->id]);

    // Sin motivo no se guarda.
    Livewire::test(Existencias::class)
        ->callTableAction('ajustarExistencia', $this->jabon, data: ['conteo' => [$this->cj12->id => 1, $this->un->id => 5], 'nota' => ''])
        ->assertHasTableActionErrors(['nota' => 'required']);

    expect(Existencia::de($this->bodega->id, $this->cj12->id))->toBe(2);
});

test('las tarjetas de arriba cuentan y, al tocarlas, dejan ver solo esos', function (): void {
    app(StockInfinitoEnBodega::class)->poner($this->bodega->id, [$this->cafe->id], null, $this->admin);
    $this->actingAs($this->encargado);

    $pagina = Livewire::test(Existencias::class);
    /** @var Existencias $existencias */
    $existencias = $pagina->instance();

    expect($existencias->resumen())->toBe(['productos' => 2, 'con' => 1, 'sin' => 1, 'negativa' => 0, 'infinito' => 1]);

    $pagina->call('verSolo', 'infinito')
        ->assertCanSeeTableRecords([$this->cafe])
        ->assertCanNotSeeTableRecords([$this->jabon])
        ->call('verSolo', 'con')
        ->assertCanSeeTableRecords([$this->jabon])
        ->assertCanNotSeeTableRecords([$this->cafe])
        ->call('verSolo', '')
        ->assertCanSeeTableRecords([$this->jabon, $this->cafe])
        ->assertActionHasUrl('subirConteo', Kardex::getUrl(['action' => 'subirConteo']));

    // En la otra bodega el café no tiene stock infinito.
    $this->actingAs($this->admin);

    /** @var Existencias $deLaOtra */
    $deLaOtra = Livewire::test(Existencias::class)->filterTable('bodega', $this->otra->id)->instance();

    expect($deLaOtra->resumen()['infinito'])->toBe(0);
});

test('stock infinito en la bodega: al ponerlo dice qué pasa y queda quién y por qué; solo en esa bodega', function (): void {
    $this->actingAs($this->encargado);

    Livewire::test(Existencias::class)
        ->assertTableColumnVisible('stock_infinito_aqui')
        ->mountTableAction('stockInfinito', $this->jabon)
        ->assertMountedActionModalSee(['Poner stock infinito', 'Solo en BODEGA COPÁN', 'sin límite', 'no le suben ni le bajan', 'sí lo mueven', '3 CJ12', 'se queda igual'])
        ->fillForm(['motivo' => 'todavía no se ha contado'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Stock infinito puesto');

    $renglon = ProductoBodega::query()->where('producto_id', $this->jabon->id)->sole();

    expect([$renglon->bodega_id, $renglon->stock_infinito, $renglon->se_vende, $renglon->stock_infinito_por, $renglon->stock_infinito_motivo])
        ->toBe([$this->bodega->id, true, true, $this->encargado->id, 'TODAVÍA NO SE HA CONTADO'])
        ->and($renglon->stock_infinito_desde)->not->toBeNull()
        // Lo que hay se queda igual.
        ->and(Existencia::de($this->bodega->id, $this->cj12->id))->toBe(3)
        ->and(ModoInventario::sinLimite([$this->jabon], $this->bodega->id))->toBe([$this->jabon->id])
        ->and(ModoInventario::sinLimite([$this->jabon], $this->otra->id))->toBe([])
        ->and($this->jabon->sinLimite())->toBeFalse()
        ->and(Producto::query()->sinLimiteEn($this->bodega->id)->pluck('id')->all())->toBe([$this->jabon->id])
        ->and(Producto::query()->sinLimiteEn($this->otra->id)->count())->toBe(0);

    Livewire::test(Existencias::class)
        ->assertSeeText('Sin límite')
        ->assertSeeText('hay 3 CJ12');
});

test('al quitar el stock infinito se deja lo que hay de verdad, como conteo interno', function (): void {
    app(StockInfinitoEnBodega::class)->poner($this->bodega->id, [$this->jabon->id], 'sin contar', $this->admin);
    $this->actingAs($this->encargado);

    // Sale lleno con lo que hay: 3 CJ12 y 0 UN.
    Livewire::test(Existencias::class)
        ->mountTableAction('stockInfinito', $this->jabon)
        ->assertMountedActionModalSee(['Quitar stock infinito', 'desde el '.now()->format('d/m/Y'), 'SIN CONTAR', 'Quitar y guardar lo que hay'])
        ->assertSchemaStateSet(['quedan.'.$this->un->id => 0, 'quedan.'.$this->cj12->id => 3])
        ->fillForm(['quedan' => [$this->cj12->id => 2, $this->un->id => 4]])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Stock infinito quitado');

    $movimientos = MovimientoInventario::query()->where('tipo', TipoMovimiento::ConteoInterno)->orderBy('presentacion_id')->get();

    expect([Existencia::de($this->bodega->id, $this->cj12->id), Existencia::de($this->bodega->id, $this->un->id)])->toBe([2, 4])
        ->and($movimientos->pluck('nota')->unique()->all())->toBe([mb_strtoupper('Conteo interno · '.StockInfinitoEnBodega::AL_QUITAR)])
        ->and(ProductoBodega::query()->where('producto_id', $this->jabon->id)->sole()->stock_infinito)->toBeFalse()
        ->and(ModoInventario::sinLimite([$this->jabon], $this->bodega->id))->toBe([]);

    // Ya sin stock infinito no hay qué quitar.
    expect(fn () => app(StockInfinitoEnBodega::class)->quitarYContar($this->bodega->id, $this->jabon, [], $this->encargado))
        ->toThrow(ReglaNegocioException::class, 'JABON BEST no tiene stock infinito en esta bodega.');
});

test('el de todas las bodegas solo se explica; con el de la bodega entera el encargado se lo quita a un producto y los demás se quedan con el suyo', function (): void {
    $this->jabon->update(['stock_infinito' => true]);
    $this->actingAs($this->encargado);

    Livewire::test(Existencias::class)
        ->mountTableAction('stockInfinito', $this->jabon)
        ->assertMountedActionModalSee(['lo quita administración en Productos y precios'])
        ->callMountedAction();

    expect(ProductoBodega::query()->count())->toBe(0);

    // La bodega entera con stock infinito: el encargado ya no tiene que pedirlo a administración.
    $this->jabon->update(['stock_infinito' => false]);
    $this->bodega->update(['stock_infinito' => true]);
    $cafe = presentacion($this->cafe);

    Livewire::test(Existencias::class)
        ->assertSeeText('Toda la bodega está con stock infinito.')
        ->mountTableAction('stockInfinito', $this->cafe)
        ->assertMountedActionModalSee(['Toda la bodega está con stock infinito', 'Quitar y guardar lo que hay'])
        ->fillForm(['quedan' => [$cafe->id => 5]])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('Stock infinito quitado');

    // El café quedó con 5 y descuenta; el jabón sigue sin límite, ahora con el suyo.
    expect($this->bodega->fresh()?->stock_infinito)->toBeFalse()
        ->and(StockInfinitoEnBodega::de($this->bodega->id, [$this->jabon->id, $this->cafe->id]))->toBe([$this->jabon->id])
        ->and(StockInfinitoEnBodega::renglon($this->bodega->id, $this->jabon->id)?->stock_infinito_motivo)->toBe(mb_strtoupper(StockInfinitoEnBodega::ERA_DE_LA_BODEGA))
        ->and(Existencia::de($this->bodega->id, $cafe->id))->toBe(5)
        ->and(Existencia::de($this->bodega->id, $this->cj12->id))->toBe(3);

    // Marcando varios también: el jabón vuelve a descontar. (refresh: en memoria seguía en true y no se guardaba.)
    $this->bodega->refresh()->update(['stock_infinito' => true]);

    Livewire::test(Existencias::class)
        ->callTableBulkAction('quitarStockInfinito', [$this->jabon])
        ->assertNotified('1 producto vuelve a descontar');

    expect($this->bodega->fresh()?->stock_infinito)->toBeFalse()
        ->and(StockInfinitoEnBodega::de($this->bodega->id, [$this->jabon->id, $this->cafe->id]))->toBe([$this->cafe->id]);
});

test('marcando varios se les pone o se les quita el stock infinito en la bodega; administración escoge cuál', function (): void {
    $this->actingAs($this->admin);

    // Sin bodega escogida, la pide.
    Livewire::test(Existencias::class)
        ->assertTableColumnHidden('stock_infinito_aqui')
        ->callTableBulkAction('ponerStockInfinito', [$this->jabon, $this->cafe], data: ['bodega_id' => $this->otra->id, 'motivo' => 'apertura'])
        ->assertNotified('2 productos con stock infinito');

    expect(StockInfinitoEnBodega::de($this->otra->id, [$this->jabon->id, $this->cafe->id]))->toEqualCanonicalizing([$this->jabon->id, $this->cafe->id])
        ->and(StockInfinitoEnBodega::de($this->bodega->id, [$this->jabon->id, $this->cafe->id]))->toBe([]);

    Livewire::test(Existencias::class)
        ->filterTable('bodega', $this->otra->id)
        ->callTableBulkAction('quitarStockInfinito', [$this->jabon])
        ->assertNotified('1 producto vuelve a descontar')
        ->callTableBulkAction('quitarStockInfinito', [$this->jabon])
        ->assertNotified('Ya estaban así');

    expect(StockInfinitoEnBodega::de($this->otra->id, [$this->jabon->id, $this->cafe->id]))->toBe([$this->cafe->id])
        // Lo que había se queda igual.
        ->and(Existencia::de($this->otra->id, $this->un->id))->toBe(7);
});

test('el Excel trae lo que se ve, con el nombre del sistema y de la bodega', function (): void {
    Excel::fake();
    config(['app.url' => 'https://alianza.hozana.cloud']);
    app(StockInfinitoEnBodega::class)->poner($this->bodega->id, [$this->cafe->id], null, $this->admin);
    $this->actingAs($this->encargado);

    Livewire::test(Existencias::class)
        ->callAction('excel')
        ->assertHasNoActionErrors();

    Excel::assertDownloaded('alianza-existencias-cop-'.now()->format('Y-m-d').'.xlsx', function (HojaReporte $hoja): bool {
        $filas = $hoja->array();

        // Arriba dos líneas, una en blanco y los títulos.
        return str_starts_with((string) $filas[0][0], 'Productos y existencias · BODEGA COPÁN')
            && $filas[3][0] === 'Código'
            && $filas[4] === ['C1', 'CAFE MOLIDO', $this->cafe->proveedor->nombre, '0', 0, 'SÍ desde el '.now()->format('d/m/Y').' · '.$this->admin->name, 'NUNCA']
            && $filas[5][3] === '3 CJ12'
            && $filas[5][4] === 36;
    });
});

test('en una bodega solo salen los productos que se venden ahí (y los que no se venden pero todavía tienen existencia)', function (): void {
    // Santa Bárbara: 200 en el catálogo pero solo se venden los de su lista; salían todos.
    $sal = Producto::factory()->precio(5.0, 6.0)->create(['codigo' => 'S1', 'descripcion' => 'SAL FINA']);
    PreciosDeBodega::marcar($this->bodega->id, [$this->jabon->id, $sal->id], false);
    $this->actingAs($this->encargado);

    $pagina = Livewire::test(Existencias::class);
    /** @var Existencias $existencias */
    $existencias = $pagina->instance();

    // El jabón ya no se vende en Copán, pero tiene 3 CJ12: sigue saliendo. La sal no.
    expect($existencias->resumen())->toBe(['productos' => 2, 'con' => 1, 'sin' => 1, 'negativa' => 0, 'infinito' => 0]);

    $pagina->assertCanSeeTableRecords([$this->jabon, $this->cafe])
        ->assertCanNotSeeTableRecords([$sal]);

    // Administración, sin escoger bodega: todos.
    $this->actingAs($this->admin);

    Livewire::test(Existencias::class)->assertCanSeeTableRecords([$this->jabon, $this->cafe, $sal]);
});
