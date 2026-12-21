<?php

declare(strict_types=1);

use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Pedidos\ValidarDespacho;
use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\PlanPromocion;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Proveedor;
use App\Models\User;
use Database\Seeders\PromocionesSabaHosanaSeeder;
use Illuminate\Support\Carbon;

/**
 * Las toallas Saba de Surtidora en las bodegas de hosana (2026-12-21, pedido
 * del cliente): Clásica 3+1, Nocturna 6+1 y Diarios 6+1, cada una aparte.
 */
test('las toallas Saba quedan como plan de Surtidora en todas las bodegas, cada una aparte, y lo validado y lo pendiente llevan el regalo', function (): void {
    $this->travelTo(Carbon::parse('2026-12-21 10:00'));

    $oco = Bodega::factory()->create(['codigo' => 'OCO']);
    Bodega::factory()->create(['codigo' => 'COP']);
    Bodega::factory()->create(['codigo' => 'SB']);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $encargado = User::factory()->create(['bodega_id' => $oco->id]);
    $encargado->assignRole(Rol::Bodega->value);
    $vendedor = User::factory()->create(['bodega_id' => $oco->id]);
    $vendedor->assignRole(Rol::Vendedor->value);
    $surtidora = Proveedor::factory()->create(['codigo' => '500004']);

    /** @var array<string, Producto> $saba */
    $saba = [];

    foreach (['E1030301', 'E1030302', 'E1030202', 'E1030201', 'E1030703'] as $codigo) {
        $saba[$codigo] = Producto::factory()->precio(13.0, 18.0)->conCaja(24)->create(['codigo' => $codigo, 'proveedor_id' => $surtidora->id]);
    }

    facturacionLista();

    $nuevo = function (Producto $producto, int $unidades) use ($oco, $vendedor): Pedido {
        $pedido = Pedido::query()->create([
            'bodega_id'   => $oco->id,
            'cliente_id'  => Cliente::factory()->create(['bodega_id' => $oco->id])->id,
            'vendedor_id' => $vendedor->id,
            'fecha'       => now(),
        ]);
        $pedido->items()->create(['producto_id' => $producto->id, 'presentacion_id' => presentacion($producto)->id, 'cantidad' => $unidades]);
        app(RecalcularPedido::class)->ejecutar($pedido);

        return $pedido;
    };

    $regalado = fn (Pedido $pedido, Producto $producto): int => (int) $pedido->items()->where('bonificacion', true)->where('producto_id', $producto->id)->get()->sum(fn (PedidoItem $item): int => $item->cantidadFacturable());

    // Antes del plan: 6 Nocturna con alas validada y 3 Clásica sin alas pendiente, sin regalo.
    $validado = $nuevo($saba['E1030202'], 6);
    app(ValidarDespacho::class)->ejecutar($validado, [], $encargado);
    $pendiente = $nuevo($saba['E1030302'], 3);

    expect($regalado($validado, $saba['E1030202']))->toBe(0)
        ->and($regalado($pendiente, $saba['E1030302']))->toBe(0);

    $this->seed(PromocionesSabaHosanaSeeder::class);

    $plan = PlanPromocion::query()->where('nombre', PromocionesSabaHosanaSeeder::PLAN)->sole();
    $lineas = $plan->promociones()->orderBy('id')->get();

    expect($lineas->map(fn (Promocion $linea): array => [$linea->compra_unidades, $linea->cantidad_beneficio, $linea->se_mezclan, $linea->regala_el_mismo, $linea->tope_unidades, $linea->condiciones()->count()])->all())->toBe([
        [3, 1, false, true, PromocionesSabaHosanaSeeder::TOPE, 2],
        [6, 1, false, true, PromocionesSabaHosanaSeeder::TOPE, 2],
        [6, 1, false, true, PromocionesSabaHosanaSeeder::TOPE, 1],
    ])
        ->and($plan->vigente_desde->toDateString())->toBe('2026-12-01')
        ->and($plan->vigente_hasta->toDateString())->toBe('2026-12-31')
        ->and($validado->fresh()?->estado)->toBe(EstadoPedido::PorImprimir)
        ->and($regalado($validado, $saba['E1030202']))->toBe(1)
        ->and($regalado($pendiente, $saba['E1030302']))->toBe(1);

    // Otra vez: no se repite el plan ni el regalo.
    $this->seed(PromocionesSabaHosanaSeeder::class);

    expect(PlanPromocion::query()->count())->toBe(1)
        ->and($regalado($validado, $saba['E1030202']))->toBe(1)
        ->and($regalado($pendiente, $saba['E1030302']))->toBe(1);
});
