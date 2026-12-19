<?php

declare(strict_types=1);

use App\Enums\Rol;
use App\Filament\Resources\Productos\Pages\ListProductos;
use App\Models\Bodega;
use App\Models\Producto;
use App\Models\TipoProducto;
use App\Models\User;
use Database\Seeders\TiposDeProductoAlianzaSeeder;
use Database\Seeders\TiposDeProductoHosanaSeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * Tipo de producto (GALLETAS, MASCOTAS…), sin importar el proveedor: la
 * sublista de productos va por tipo (2026-12-19, pedido del cliente). Se
 * pone en Productos y precios, a uno (al editarlo) o a varios a la vez
 * («Poner tipo»); el seeder de alianza pone el de entrada.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->bodega = Bodega::factory()->create(['codigo' => 'COP']);
    $this->encargado = User::factory()->create(['bodega_id' => $this->bodega->id]);
    $this->encargado->assignRole(Rol::Bodega->value);
});

test('el tipo se guarda en mayúsculas y no se repite: con el mismo nombre se usa el que ya está', function (): void {
    $galletas = TipoProducto::llamado(' galletas ');

    expect($galletas->nombre)->toBe('GALLETAS')
        ->and(TipoProducto::llamado('Galletas')->id)->toBe($galletas->id)
        ->and(TipoProducto::query()->count())->toBe(1);
});

test('en Productos y precios se pone el tipo a varios a la vez, se quita y se filtran los que no tienen', function (): void {
    $galletas = TipoProducto::llamado('GALLETAS');
    $maria = Producto::factory()->create(['descripcion' => 'GALLETA MARIA']);
    $soda = Producto::factory()->create(['descripcion' => 'GALLETA SODA']);
    $jabon = Producto::factory()->create(['descripcion' => 'JABON DE PRUEBA']);
    $this->actingAs($this->encargado);

    Livewire::test(ListProductos::class)
        ->callTableBulkAction('ponerTipo', [$maria, $soda], data: ['tipo' => $galletas->id])
        ->assertNotified('GALLETAS: 2 productos');

    expect([$maria->fresh()?->tipo_producto_id, $soda->fresh()?->tipo_producto_id, $jabon->fresh()?->tipo_producto_id])
        ->toBe([$galletas->id, $galletas->id, null]);

    Livewire::test(ListProductos::class)
        ->filterTable('tipo', 'sin')
        ->assertCanSeeTableRecords([$jabon])
        ->assertCanNotSeeTableRecords([$maria, $soda])
        ->filterTable('tipo', (string) $galletas->id)
        ->assertCanSeeTableRecords([$maria, $soda])
        ->assertCanNotSeeTableRecords([$jabon]);

    Livewire::test(ListProductos::class)
        ->callTableBulkAction('ponerTipo', [$soda], data: ['tipo' => null])
        ->assertNotified('Sin tipo: 1 producto');

    expect($soda->fresh()?->tipo_producto_id)->toBeNull();
});

test('el seeder de alianza pone el tipo por código y descripción, sin tocar el que ya tiene tipo ni otro producto con el mismo código', function (): void {
    // Sin tilde también es la misma descripción (GALLETA MARÍA).
    $maria = Producto::factory()->create(['codigo' => 'SB-0009', 'descripcion' => 'GALLETA MARIA']);
    $raptor = Producto::factory()->create(['codigo' => '28000640', 'descripcion' => 'EN RAPTOR EX PET 600ML TR']);
    // Mismo código que un producto de alianza, pero es otro (como los SB-… de hosana).
    $otro = Producto::factory()->create(['codigo' => 'SB-0001', 'descripcion' => 'PAÑAL QUERUBIN P']);
    // Ya tiene el suyo, puesto a mano.
    $propio = TipoProducto::llamado('MASCOTAS PREMIUM');
    $cachorro = Producto::factory()->create(['codigo' => 'SB-0002', 'descripcion' => 'CACHORRO 44 LBS', 'tipo_producto_id' => $propio->id]);

    $this->seed(TiposDeProductoAlianzaSeeder::class);
    $this->seed(TiposDeProductoAlianzaSeeder::class);

    expect($maria->fresh()?->tipo?->nombre)->toBe('GALLETAS')
        ->and($raptor->fresh()?->tipo?->nombre)->toBe('ENERGIZANTES E HIDRATANTES')
        ->and($otro->fresh()?->tipo_producto_id)->toBeNull()
        ->and($cachorro->fresh()?->tipo_producto_id)->toBe($propio->id)
        // Los 14 del archivo y el que se puso a mano.
        ->and(TipoProducto::query()->count())->toBe(15);
});

test('el seeder de hosana pone los suyos: sus desodorantes, pañales y detergentes, también los de nombre corto', function (): void {
    $dove = Producto::factory()->create(['codigo' => '64922492', 'descripcion' => 'DOVE MEN AER AP COMFORT PROT12X89G/150ML']);
    $panal = Producto::factory()->create(['codigo' => 'SB-0010', 'descripcion' => 'PAÑAL QUERUBÍN G']);
    $intensa = Producto::factory()->create(['codigo' => '7401001681442', 'descripcion' => 'INTENSA 400']);
    // En hosana el SB-0009 son las servilletas; esta galleta (la de alianza) es otro producto.
    $otro = Producto::factory()->create(['codigo' => 'SB-0009', 'descripcion' => 'GALLETA MARIA']);

    $this->seed(TiposDeProductoHosanaSeeder::class);

    expect($dove->fresh()?->tipo?->nombre)->toBe('DESODORANTES')
        ->and($panal->fresh()?->tipo?->nombre)->toBe('PAÑALES')
        ->and($intensa->fresh()?->tipo?->nombre)->toBe('DETERGENTES')
        ->and($otro->fresh()?->tipo_producto_id)->toBeNull()
        ->and(TipoProducto::query()->count())->toBe(22);
});
