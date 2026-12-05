<?php

declare(strict_types=1);

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\AjustarExistencia;
use App\Domain\Inventario\EntradaOBaja;
use App\Enums\Rol;
use App\Enums\TipoMovimiento;
use App\Filament\Pages\Existencias;
use App\Models\Bodega;
use App\Models\Existencia;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * Inventario → Productos y existencias: lo que hay de cada producto en la
 * bodega y, en cada renglón, "Entrada" (lo que no se había registrado),
 * "Baja" (dañado, vencido…) y "Contar". Todo queda en el kárdex.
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
        ->assertSee('3 CJ12')
        // Lo de Ocotepeque no es de su bodega.
        ->assertDontSee('7 UN')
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
        ->assertSee('3 CJ12')
        ->assertSee('7 UN')
        ->filterTable('bodega', $this->otra->id)
        ->assertSee('7 UN')
        ->assertDontSee('3 CJ12')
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
