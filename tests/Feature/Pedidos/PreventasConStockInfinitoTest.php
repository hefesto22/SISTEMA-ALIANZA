<?php

declare(strict_types=1);

use App\Domain\Pedidos\PreciosNuevosEnPedidos;
use App\Domain\Pedidos\PreventasConStockInfinito;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Domain\Precios\ActualizarPrecioProducto;
use App\Domain\Promociones\GuardarPlanPromocion;
use App\Enums\AccionBitacora;
use App\Enums\EstadoPedido;
use App\Enums\MotivoCambioPrecio;
use App\Enums\Rol;
use App\Models\Bitacora;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use Filament\Facades\Filament;

/**
 * Las preventas se ponen al día solas para cuadrar: el precio nuevo de un
 * producto lo toman las pendientes y las validadas sin imprimir
 * (PreciosNuevosEnPedidos, 2026-12-22) y la bonificación de un plan que se
 * carga después, las pendientes con stock infinito (PreventasConStockInfinito).
 *
 * La toalla va con stock infinito (en todas las bodegas); el jabón no.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->bodega = Bodega::factory()->create(['codigo' => 'SB']);
    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);
    $this->vendedor = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->vendedor->assignRole(Rol::Vendedor->value);
    $this->proveedor = Proveedor::factory()->create(['nombre' => 'SURTIDORA']);

    $this->toalla = Producto::factory()->precio(14.0, 20.0)->conCaja(24)->create(['descripcion' => 'TOALLA SABA BUENAS NOCHES S/ALAS', 'proveedor_id' => $this->proveedor->id]);
    $this->toalla->forceFill(['stock_infinito' => true])->save();
    $this->jabon = Producto::factory()->precio(8.0, 10.0)->create(['descripcion' => 'JABON DE PRUEBA', 'proveedor_id' => $this->proveedor->id]);
});

/**
 * Preventa pendiente con esas líneas [presentación, cuántas], recalculada como al guardarla.
 *
 * @param list<array{0: Presentacion, 1: int}> $lineas
 */
function preventaConStockInfinito(object $prueba, array $lineas): Pedido
{
    $pedido = Pedido::query()->create([
        'bodega_id'   => $prueba->bodega->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $prueba->bodega->id])->id,
        'vendedor_id' => $prueba->vendedor->id,
        'fecha'       => now(),
    ]);

    foreach ($lineas as [$presentacion, $cantidad]) {
        $pedido->items()->create(['producto_id' => $presentacion->producto_id, 'presentacion_id' => $presentacion->id, 'cantidad' => $cantidad]);
    }

    return app(RecalcularPedido::class)->ejecutar($pedido);
}

function numeroDePreventa(Pedido $pedido): string
{
    return $pedido->numero ?? '#'.$pedido->id;
}

function bonificadasDe(Pedido $pedido): int
{
    return (int) $pedido->items()->where('bonificacion', true)->sum('cantidad');
}

test('al cambiar el precio, las preventas pendientes y los validados sin imprimir toman el precio nuevo (con stock infinito o sin él) y queda en la bitácora', function (): void {
    $unToalla = presentacion($this->toalla);
    $unJabon = presentacion($this->jabon);
    $conToalla = preventaConStockInfinito($this, [[$unToalla, 2], [$unJabon, 1]]);
    $validado = app(ValidarDespacho::class)->ejecutar(preventaConStockInfinito($this, [[$unJabon, 3]]), [], $this->admin);

    // Los precios de SB: la UN de la toalla pasa de 20 a 36.10 sin ISV y la del jabón, a 12.
    app(ActualizarPrecioProducto::class)->ejecutar($this->toalla, MotivoCambioPrecio::Manual, $this->admin, [$unToalla->id => ['precio' => 36.10, 'fijo' => true]], bodegaId: $this->bodega->id);
    app(ActualizarPrecioProducto::class)->ejecutar($this->jabon, MotivoCambioPrecio::Manual, $this->admin, [$unJabon->id => ['precio' => 12.0, 'fijo' => true]], bodegaId: $this->bodega->id);

    $servicio = app(PreciosNuevosEnPedidos::class);
    $cambiaron = $servicio->aplicar([$this->toalla->id, $this->jabon->id], $this->bodega->id, $this->admin, 'Precio nuevo');

    expect($cambiaron)->toBe([numeroDePreventa($conToalla), numeroDePreventa($validado)])
        ->and($conToalla->items()->where('producto_id', $this->toalla->id)->sole()->precio)->toBe(36.1)
        // El jabón no va con stock infinito y también toma el precio nuevo.
        ->and($conToalla->items()->where('producto_id', $this->jabon->id)->sole()->precio)->toBe(12.0)
        ->and($conToalla->fresh()?->total)->toBe(round(2 * 36.10 * 1.15 + 12.0 * 1.15, 2))
        // El validado sigue por imprimir, con el precio nuevo.
        ->and($validado->fresh()?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($validado->items()->sole()->precio)->toBe(12.0)
        ->and(Bitacora::query()->where('pedido_id', $conToalla->id)->where('accion', AccionBitacora::Cambio)->where('detalle', 'like', '%Precio nuevo%')->count())->toBe(1)
        // Ya está al día: otra vez no cambia nada.
        ->and($servicio->aplicar([$this->toalla->id, $this->jabon->id], $this->bodega->id, $this->admin, 'Precio nuevo'))->toBe([]);
});

test('al cargar un plan, las preventas pendientes con stock infinito que lo cumplen llevan la bonificación hasta el tope', function (): void {
    $unToalla = presentacion($this->toalla);
    $primera = preventaConStockInfinito($this, [[$unToalla, 24]]);
    $segunda = preventaConStockInfinito($this, [[$unToalla, 48]]);
    $sinStockInfinito = preventaConStockInfinito($this, [[presentacion($this->jabon), 24]]);

    // 24+1 de toalla o jabón (cada uno aparte, regala del mismo), con 2 de tope.
    $plan = app(GuardarPlanPromocion::class)->ejecutar(null, [
        'proveedor_id'  => $this->proveedor->id,
        'nombre'        => 'Plan SABA diciembre',
        'vigente_desde' => today()->startOfMonth()->toDateString(),
        'vigente_hasta' => today()->endOfMonth()->toDateString(),
        'lineas'        => [
            ['id' => null, 'productos' => [$this->toalla->id, $this->jabon->id], 'compra' => 24, 'regala' => 1, 'tope' => 2],
        ],
    ], $this->admin);

    $cambiaron = app(PreventasConStockInfinito::class)->delPlan($plan, $this->admin);

    // Del más viejo al más nuevo: la primera lleva 1 y a la segunda (le tocaban 2) solo le queda 1.
    expect($cambiaron)->toBe([numeroDePreventa($primera), numeroDePreventa($segunda)])
        ->and(bonificadasDe($primera))->toBe(1)
        ->and(bonificadasDe($segunda))->toBe(1)
        // El jabón no va con stock infinito: esa preventa no se toca.
        ->and(bonificadasDe($sinStockInfinito))->toBe(0)
        ->and(Bitacora::query()->where('pedido_id', $primera->id)->where('detalle', 'like', '%Bonificación del plan PLAN SABA DICIEMBRE%')->count())->toBe(1);
});
