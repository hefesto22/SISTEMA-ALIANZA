<?php

declare(strict_types=1);

use App\Domain\Pedidos\RecalcularPedido;
use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\PlanPromocion;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Proveedor;
use App\Models\User;
use Database\Seeders\PromocionesOcotepequeAlianzaSeeder;
use Database\Seeders\PromocionesSantaRosaAlianzaSeeder;
use Illuminate\Support\Carbon;

/**
 * Las promociones de EDT que tenía Ocotepeque en el sistema anterior
 * (PromocionesOcotepequeAlianzaSeeder): planes de EDT solo para OCO, con el
 * bono disponible como tope, y la bonificación en las preventas que cumplen.
 */
test('las promociones de Ocotepeque quedan como plan de EDT solo para OCO y la preventa que cumple lleva la bonificación', function (): void {
    $this->travelTo(Carbon::parse('2026-12-18 10:00'));

    $oco = Bodega::factory()->create(['codigo' => 'OCO', 'nombre' => 'OCOTEPEQUE']);
    $cop = Bodega::factory()->create(['codigo' => 'COP']);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $vendedor = User::factory()->create(['bodega_id' => $oco->id]);
    $vendedor->assignRole(Rol::Vendedor->value);
    $edt = Proveedor::factory()->create(['codigo' => '500016', 'nombre' => 'EDT HONDURAS']);

    // Del catálogo solo hay estos tres: las demás líneas no se cargan.
    $tampico = Producto::factory()->precio(8.0, 10.0)->conCaja(24)->create(['codigo' => '28001438', 'proveedor_id' => $edt->id]);
    $raptor600 = Producto::factory()->precio(20.0, 25.0)->conCaja(12)->create(['codigo' => '28000640', 'proveedor_id' => $edt->id]);
    $raptor300 = Producto::factory()->precio(10.0, 12.0)->conCaja(24)->create(['codigo' => '28000583', 'proveedor_id' => $edt->id]);

    foreach ([$tampico, $raptor600, $raptor300] as $producto) {
        $producto->forceFill(['stock_infinito' => true])->save();
    }

    // Una preventa de Ocotepeque con 2 cajas de Tampico (48 UN).
    $preventa = Pedido::query()->create([
        'bodega_id'   => $oco->id,
        'cliente_id'  => Cliente::factory()->create(['bodega_id' => $oco->id])->id,
        'vendedor_id' => $vendedor->id,
        'fecha'       => now(),
    ]);
    $preventa->items()->create(['producto_id' => $tampico->id, 'presentacion_id' => presentacion($tampico, 24)->id, 'cantidad' => 2]);
    app(RecalcularPedido::class)->ejecutar($preventa);

    $this->seed(PromocionesOcotepequeAlianzaSeeder::class);

    $plan = PlanPromocion::query()->where('proveedor_id', $edt->id)->sole();
    $lineas = $plan->promociones()->with('topes')->get();
    $deTampico = $lineas->first(fn (Promocion $linea): bool => $linea->producto_beneficio_id === $tampico->id);
    $deRaptor600 = $lineas->first(fn (Promocion $linea): bool => $linea->compra_unidades === 12);

    expect($plan->nombre)->toBe('EDT OCOTEPEQUE DICIEMBRE 2026')
        // 261201-20 (Tampico), 261201-11 (Raptor 600 → Raptor 300) y 261201-10 (Raptor 300).
        ->and($lineas)->toHaveCount(3)
        ->and([$deTampico?->compra_unidades, $deTampico?->cantidad_beneficio, $deTampico?->tope_unidades])->toBe([24, 1, 250])
        ->and($deTampico?->topes->pluck('unidades', 'bodega_id')->all())->toMatchArray([$oco->id => 250, $cop->id => 0])
        ->and($deRaptor600?->producto_beneficio_id)->toBe($raptor300->id)
        // 48 UN de Tampico = 2 veces 24 + 1.
        ->and((int) $preventa->items()->where('bonificacion', true)->sum('cantidad'))->toBe(2);

    // Otra vez: el plan no se repite.
    $this->seed(PromocionesOcotepequeAlianzaSeeder::class);

    expect(PlanPromocion::query()->where('proveedor_id', $edt->id)->count())->toBe(1);
});

test('las de Santa Rosa son las mismas con el bono disponible de COP: un plan aparte, solo para COP', function (): void {
    $this->travelTo(Carbon::parse('2026-12-18 10:00'));

    $oco = Bodega::factory()->create(['codigo' => 'OCO', 'nombre' => 'OCOTEPEQUE']);
    $cop = Bodega::factory()->create(['codigo' => 'COP', 'nombre' => 'SANTA ROSA DE COPÁN']);
    $admin = User::factory()->create();
    $admin->assignRole(Rol::Administrador->value);
    $edt = Proveedor::factory()->create(['codigo' => '500016', 'nombre' => 'EDT HONDURAS']);

    $tampico = Producto::factory()->precio(8.0, 10.0)->conCaja(24)->create(['codigo' => '28001438', 'proveedor_id' => $edt->id]);
    $citrus = Producto::factory()->precio(8.0, 10.0)->conCaja(24)->create(['codigo' => '28000148', 'proveedor_id' => $edt->id]);
    Producto::factory()->precio(8.0, 10.0)->conCaja(24)->create(['codigo' => '28001161', 'proveedor_id' => $edt->id]);

    $this->seed(PromocionesOcotepequeAlianzaSeeder::class);
    $this->seed(PromocionesSantaRosaAlianzaSeeder::class);

    $plan = PlanPromocion::query()->where('nombre', 'EDT SANTA ROSA DICIEMBRE 2026')->sole();
    $lineas = $plan->promociones()->with('topes')->get();
    $deTampico = $lineas->first(fn (Promocion $linea): bool => $linea->producto_beneficio_id === $tampico->id);
    $deCitrus = $lineas->first(fn (Promocion $linea): bool => $linea->producto_beneficio_id === $citrus->id);

    expect(PlanPromocion::query()->where('proveedor_id', $edt->id)->count())->toBe(2)
        // 261201-20 (Tampico) y 261201-19 (Citrus, le quedan 3); 261201-15 (Super Cola) ya no tiene disponible.
        ->and($lineas)->toHaveCount(2)
        ->and($deTampico?->topes->pluck('unidades', 'bodega_id')->all())->toMatchArray([$cop->id => 250, $oco->id => 0])
        ->and($deCitrus?->tope_unidades)->toBe(3);
});
