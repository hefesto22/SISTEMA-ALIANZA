<?php

declare(strict_types=1);

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Inventario\RegistrarCompra;
use App\Domain\Pedidos\CorregirPedido;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\RegresarAPendiente;
use App\Domain\Pedidos\ValidarDespacho;
use App\Domain\Pedidos\ValidarVarios;
use App\Enums\AccionBitacora;
use App\Enums\EstadoPedido;
use App\Enums\ModoImpresion;
use App\Enums\Rol;
use App\Filament\Resources\Pedidos\Actions\RegresarAPendienteAction;
use App\Filament\Resources\Pedidos\Pages\ListPedidos;
use App\Filament\Resources\Pedidos\Pages\ViewPedido;
use App\Models\Bitacora;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Existencia;
use App\Models\MovimientoInventario;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * «Regresar a pendiente» (2026-12-28, pedido del cliente): un validado que
 * nunca se imprimió regresa a Pendiente tal cual se validó, para corregirlo
 * ahí y volverlo a validar. Reemplaza a Corregir en los validados.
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
 * Un pendiente del vendedor, de jabón, de hoy (o de $fecha).
 *
 * @param list<array{0: int, 1: int}> $lineas [presentacion_id, cantidad]
 */
function pedidoParaRegresar(object $prueba, array $lineas, ?string $fecha = null): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $prueba->bodega->id,
        'cliente_id'  => $prueba->cliente->id,
        'vendedor_id' => $prueba->vendedor->id,
        'fecha'       => $fecha ?? today()->toDateString(),
    ]);

    foreach ($lineas as [$presentacion, $cantidad]) {
        $pedido->items()->create(['producto_id' => $prueba->jabon->id, 'presentacion_id' => $presentacion, 'cantidad' => $cantidad]);
    }

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

/**
 * Un pendiente con promoción: 2 UN de un gravado (L 100) y 1 CJ10 de un
 * exento (L 500); por cada caja del exento, 1 UN del gravado a mitad de
 * precio. Con la promoción, L 672.50; sin ella, L 730.
 */
function pedidoConPromoParaRegresar(object $prueba): Pedido
{
    $prueba->gravado ??= Producto::factory()->precio(80.0, 100.0)->create();
    $prueba->exento ??= Producto::factory()->exento()->precio(40.0, 50.0)->conCaja(10)->create();

    if (! Promocion::query()->exists()) {
        Promocion::factory()->para($prueba->exento, $prueba->gravado, porcentaje: 50, enCaja: true)->create();
    }

    $pedido = Pedido::query()->create([
        'bodega_id'   => $prueba->bodega->id,
        'cliente_id'  => $prueba->cliente->id,
        'vendedor_id' => $prueba->vendedor->id,
        'fecha'       => today()->toDateString(),
    ]);
    $pedido->items()->create(['producto_id' => $prueba->gravado->id, 'presentacion_id' => presentacion($prueba->gravado)->id, 'cantidad' => 2]);
    $pedido->items()->create(['producto_id' => $prueba->exento->id, 'presentacion_id' => caja($prueba->exento)->id, 'cantidad' => 1]);

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

test('regresa tal cual se validó, en su manifiesto y con su fecha: lo que salió pasa a ser lo pedido, vuelve a la bodega y se valida otra vez', function (): void {
    // Uno de ayer: no se mueve al manifiesto de hoy.
    $ayer = today()->subDay()->toDateString();
    $pedido = pedidoParaRegresar($this, [[$this->un->id, 4], [$this->cj12->id, 2]], $ayer);
    $manifiesto = $pedido->manifiesto_id;
    [$un, $cj] = $pedido->items()->orderBy('id')->get()->all();

    // Bodega validó 3 UN y ninguna caja.
    $validado = app(ValidarDespacho::class)->ejecutar($pedido, [$un->id => 3, $cj->id => 0], $this->encargado);

    expect([Existencia::de($this->bodega->id, $this->un->id), Existencia::de($this->bodega->id, $this->cj12->id)])->toBe([9, 3]);

    $regresado = app(RegresarAPendiente::class)->ejecutar($validado, $this->encargado);

    expect($regresado->estado)->toBe(EstadoPedido::Pendiente)
        ->and([$regresado->validado_por, $regresado->validado_at])->toBe([null, null])
        ->and([$regresado->manifiesto_id, $regresado->fecha->toDateString()])->toBe([$manifiesto, $ayer])
        ->and($regresado->total)->toBe($validado->total)
        // La caja que no salió se quita; las 3 UN que salieron son lo pedido.
        ->and($regresado->items()->get()->map(fn (PedidoItem $item): array => [$item->presentacion_id, $item->cantidad, $item->cantidad_despachada])->all())->toBe([[$this->un->id, 3, null]])
        ->and([Existencia::de($this->bodega->id, $this->un->id), Existencia::de($this->bodega->id, $this->cj12->id)])->toBe([12, 3])
        ->and(MovimientoInventario::query()->where('pedido_id', $pedido->id)->exists())->toBeFalse()
        ->and(Bitacora::query()->where('pedido_id', $pedido->id)->where('accion', AccionBitacora::RegresoAPendiente->value)->exists())->toBeTrue()
        // Lo que se anotó al validar se queda.
        ->and(Bitacora::query()->where('pedido_id', $pedido->id)->where('accion', AccionBitacora::Valido->value)->exists())->toBeTrue();

    // Se corrige en Pendiente y se vuelve a validar.
    $otraVez = app(ValidarDespacho::class)->ejecutar($regresado, [], $this->encargado);

    expect($otraVez->estado)->toBe(EstadoPedido::PorImprimir)
        ->and([$otraVez->manifiesto_id, $otraVez->fecha->toDateString()])->toBe([$manifiesto, $ayer])
        ->and($otraVez->total)->toBe($validado->total)
        ->and(Existencia::de($this->bodega->id, $this->un->id))->toBe(9);
});

test('la promoción aparte se queda al regresar; al volver a validar sin ella, sale con la promoción', function (): void {
    $validado = app(ValidarDespacho::class)->ejecutar(pedidoConPromoParaRegresar($this), [], $this->encargado, promocionAparte: true);

    expect($validado->total)->toBe(730.0);

    $regresado = app(RegresarAPendiente::class)->ejecutar($validado, $this->encargado);

    expect($regresado->estado)->toBe(EstadoPedido::Pendiente)
        ->and($regresado->promocion_aparte)->toBeTrue()
        ->and($regresado->total)->toBe(730.0)
        ->and($regresado->items()->whereNotNull('promocion_id')->exists())->toBeFalse();

    $otraVez = app(ValidarDespacho::class)->ejecutar($regresado, [], $this->encargado, promocionAparte: false);

    expect($otraVez->promocion_aparte)->toBeFalse()
        ->and($otraVez->total)->toBe(672.5);
});

test('en «Validar los N», el que regresó con la promoción aparte viene marcado; desmarcado sale con ella', function (): void {
    $uno = app(RegresarAPendiente::class)->ejecutar(app(ValidarDespacho::class)->ejecutar(pedidoConPromoParaRegresar($this), [], $this->encargado, promocionAparte: true), $this->encargado);
    $dos = app(RegresarAPendiente::class)->ejecutar(app(ValidarDespacho::class)->ejecutar(pedidoConPromoParaRegresar($this), [], $this->encargado, promocionAparte: true), $this->encargado);

    $this->actingAs($this->encargado);

    // Sin tocar nada, salen como estaban: con la promoción aparte.
    Livewire::test(ListPedidos::class)
        ->mountAction('validarManifiesto', ['manifiesto' => $uno->manifiesto_id])
        ->assertMountedActionModalSee('ya la llevaba aparte')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect([$uno->fresh()?->estado, $uno->fresh()?->promocion_aparte, $uno->fresh()?->total])->toBe([EstadoPedido::PorImprimir, true, 730.0])
        ->and([$dos->fresh()?->estado, $dos->fresh()?->promocion_aparte, $dos->fresh()?->total])->toBe([EstadoPedido::PorImprimir, true, 730.0]);

    // Otra vez a pendiente; el que no se marca sale con su promoción.
    app(RegresarAPendiente::class)->ejecutar($uno->fresh() ?? $uno, $this->encargado);
    app(RegresarAPendiente::class)->ejecutar($dos->fresh() ?? $dos, $this->encargado);
    app(ValidarVarios::class)->ejecutar([$uno->id, $dos->id], $this->encargado, promocionAparte: [$uno->id]);

    expect([$uno->fresh()?->promocion_aparte, $uno->fresh()?->total])->toBe([true, 730.0])
        ->and([$dos->fresh()?->promocion_aparte, $dos->fresh()?->total])->toBe([false, 672.5]);
});

test('solo regresa lo validado que nunca se imprimió: lo pendiente, lo impreso y lo corregido para reimprimir no', function (): void {
    facturacionLista();

    $pendiente = pedidoParaRegresar($this, [[$this->un->id, 1]]);
    $impreso = app(ValidarDespacho::class)->ejecutar(pedidoParaRegresar($this, [[$this->un->id, 2]]), [], $this->encargado);
    imprimir($impreso, $this->encargado, ModoImpresion::Originales);
    $corregido = app(ValidarDespacho::class)->ejecutar(pedidoParaRegresar($this, [[$this->un->id, 3]]), [], $this->encargado);
    imprimir($corregido, $this->encargado, ModoImpresion::Originales);
    app(CorregirPedido::class)->ejecutar($corregido->fresh() ?? $corregido, [$corregido->items()->sole()->id => 2], $this->encargado, 'salieron 2');

    foreach ([$pendiente, $impreso->fresh() ?? $impreso, $corregido->fresh() ?? $corregido] as $pedido) {
        expect($this->encargado->can('regresarAPendiente', $pedido))->toBeFalse()
            ->and(fn () => app(RegresarAPendiente::class)->ejecutar($pedido, $this->encargado))->toThrow(ReglaNegocioException::class);
    }

    // El corregido sigue Por imprimir y ese sí se corrige; el validado ya no se corrige: se regresa.
    $validado = app(ValidarDespacho::class)->ejecutar(pedidoParaRegresar($this, [[$this->un->id, 1]]), [], $this->encargado);

    expect($corregido->fresh()?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($this->encargado->can('corregir', $corregido->fresh()))->toBeTrue()
        ->and($this->encargado->can('corregir', $validado))->toBeFalse()
        ->and($this->encargado->can('regresarAPendiente', $validado))->toBeTrue()
        ->and($this->vendedor->can('regresarAPendiente', $validado))->toBeFalse();
});

test('en Validado, «Regresar a pendiente» del manifiesto deja escoger cuáles; en el pedido sale en vez de Corregir', function (): void {
    $uno = app(ValidarDespacho::class)->ejecutar(pedidoParaRegresar($this, [[$this->un->id, 2]]), [], $this->encargado);
    $dos = app(ValidarDespacho::class)->ejecutar(pedidoParaRegresar($this, [[$this->un->id, 1]]), [], $this->encargado);

    $this->actingAs($this->encargado);

    Livewire::test(ListPedidos::class)
        ->set('activeTab', EstadoPedido::PorImprimir->value)
        ->assertSee('Regresar a pendiente')
        ->mountAction('regresarManifiesto', ['manifiesto' => $uno->manifiesto_id])
        ->assertMountedActionModalSee([(string) $uno->numero, (string) $dos->numero, '¿Cuáles regresan a pendiente?'])
        ->setActionData([RegresarAPendienteAction::PEDIDOS => [(string) $uno->id]])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified('El pedido '.$uno->numero.' regresó a pendiente');

    expect([$uno->fresh()?->estado, $dos->fresh()?->estado])->toBe([EstadoPedido::Pendiente, EstadoPedido::PorImprimir]);

    Livewire::test(ViewPedido::class, ['record' => $dos->getRouteKey()])
        ->assertActionHidden('corregir')
        ->assertActionVisible('regresarAPendiente')
        ->callAction('regresarAPendiente')
        ->assertHasNoActionErrors();

    expect($dos->fresh()?->estado)->toBe(EstadoPedido::Pendiente)
        ->and(Existencia::de($this->bodega->id, $this->un->id))->toBe(12);
});
