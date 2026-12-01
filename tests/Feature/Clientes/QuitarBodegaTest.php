<?php

declare(strict_types=1);

use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Pedido;
use App\Models\Ruta;
use App\Models\User;

test('quitar una bodega sin operación borra sus rutas y pasa sus usuarios y clientes a otra (o desactiva los usuarios); con operación no se quita', function (): void {
    $oco = Bodega::factory()->create(['codigo' => 'OCO']);
    $luc = Bodega::factory()->create(['codigo' => 'LUC']);
    $mirna = User::factory()->create(['codigo' => 'HO30', 'bodega_id' => $luc->id]);
    $mirna->assignRole(Rol::Bodega->value);
    $cliente = Cliente::factory()->create(['bodega_id' => $luc->id]);
    $ruta = Ruta::factory()->create(['bodega_id' => $luc->id]);

    // Sin decir qué pasa con sus usuarios y clientes, no.
    $this->artisan('bodegas:quitar', ['codigo' => 'luc', '--force' => true])
        ->expectsOutputToContain('diga a qué bodega pasan')
        ->assertFailed();

    $this->artisan('bodegas:quitar', ['codigo' => 'LUC', '--pasar-a' => 'oco'])
        ->expectsConfirmation('¿Quitar la bodega LUC? No se puede deshacer.', 'yes')
        ->expectsOutputToContain('Bodega LUC quitada')
        ->assertSuccessful();

    expect(Bodega::query()->whereKey($luc->id)->exists())->toBeFalse()
        ->and(Ruta::query()->whereKey($ruta->id)->exists())->toBeFalse()
        ->and($mirna->fresh()?->bodega_id)->toBe($oco->id)
        ->and($cliente->fresh()?->bodega_id)->toBe($oco->id);

    // Con --desactivar-usuarios quedan sin bodega y desactivados.
    $sb = Bodega::factory()->create(['codigo' => 'SBX']);
    $otro = User::factory()->create(['bodega_id' => $sb->id]);

    $this->artisan('bodegas:quitar', ['codigo' => 'SBX', '--desactivar-usuarios' => true, '--force' => true])->assertSuccessful();

    expect([$otro->fresh()?->bodega_id, $otro->fresh()?->is_active])->toBe([null, false]);

    // Con operación no se quita.
    Pedido::query()->create(['bodega_id' => $oco->id, 'cliente_id' => $cliente->id, 'vendedor_id' => $mirna->id, 'fecha' => now()]);

    $this->artisan('bodegas:quitar', ['codigo' => 'OCO', '--pasar-a' => 'COP', '--force' => true])
        ->expectsOutputToContain('tiene operación')
        ->assertFailed();

    expect(Bodega::query()->whereKey($oco->id)->exists())->toBeTrue();
});
