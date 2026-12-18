<?php

declare(strict_types=1);

use App\Enums\Rol;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Models\Bodega;
use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

/**
 * Usuarios: el correo sale del código, los roles se marcan (con lo que hace
 * cada uno), el teléfono queda en sus 8 dígitos y el tope de descuento se
 * escribe en la lista.
 */
beforeEach(function (): void {
    Filament::setCurrentPanel('admin');

    $this->super = User::factory()->create();
    $this->super->assignRole(Utils::getSuperAdminName());
    $this->actingAs($this->super);
});

test('al escribir el código se llena el correo y se crea el vendedor', function (): void {
    $bodega = Bodega::factory()->create();
    $vendedor = Role::findByName(Rol::Vendedor->value, 'web');

    Livewire::test(CreateUser::class)
        ->assertSee('Levanta la preventa en sus rutas')
        ->fillForm([
            'name'   => 'Pedro Ramos',
            'codigo' => 'ho47',
        ])
        ->assertFormSet(['email' => 'ho47@'.User::DOMINIO_INTERNO])
        ->fillForm([
            'password'  => 'Secreta-123',
            'roles'     => [$vendedor->id],
            'bodega_id' => $bodega->id,
            'phone'     => '99887766',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $usuario = User::query()->where('codigo', 'HO47')->first();

    expect($usuario)->not->toBeNull()
        ->and($usuario?->email)->toBe('ho47@'.User::DOMINIO_INTERNO)
        ->and($usuario?->hasRole(Rol::Vendedor->value))->toBeTrue()
        ->and($usuario?->bodega_id)->toBe($bodega->id)
        ->and($usuario?->phone)->toBe('99887766');
});

test('el correo sigue al código, pero no se cambia uno escrito a mano', function (): void {
    Livewire::test(CreateUser::class)
        ->fillForm(['codigo' => 'HO47'])
        ->assertFormSet(['email' => 'ho47@'.User::DOMINIO_INTERNO])
        ->fillForm(['codigo' => 'HO48'])
        ->assertFormSet(['email' => 'ho48@'.User::DOMINIO_INTERNO])
        ->fillForm(['email' => 'pedro@hosana.hn'])
        ->fillForm(['codigo' => 'HO49'])
        ->assertFormSet(['email' => 'pedro@hosana.hn']);
});

test('el teléfono guardado con +504 se ve en sus 8 dígitos', function (): void {
    $usuario = User::factory()->create(['phone' => '+504 9988-7766', 'created_by' => $this->super->id]);

    Livewire::test(EditUser::class, ['record' => $usuario->getRouteKey()])
        ->assertFormSet(['phone' => '99887766'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($usuario->fresh()?->phone)->toBe('99887766');
});

test('el descuento se pone desde la lista: del 0 al 100, a los de bodega y a los vendedores', function (): void {
    $bodega = Bodega::factory()->create();
    $encargado = User::factory()->create(['bodega_id' => $bodega->id, 'created_by' => $this->super->id]);
    $encargado->assignRole(Rol::Bodega->value);
    $vendedor = User::factory()->create(['bodega_id' => $bodega->id, 'created_by' => $this->super->id]);
    $vendedor->assignRole(Rol::Vendedor->value);
    $promociones = User::factory()->create(['created_by' => $this->super->id]);
    $promociones->assignRole(Rol::Promociones->value);

    Livewire::test(ListUsers::class)
        ->assertTableColumnVisible('descuento_maximo')
        ->call('updateTableColumnState', 'descuento_maximo', (string) $encargado->getKey(), '12.5')
        ->assertNotified('Descuento máximo de '.$encargado->name.': 12.5 %');

    expect($encargado->fresh()?->descuento_maximo)->toBe(12.5);

    // Más de 100 no. Al vendedor de ruta sí (se lo da a los mayoristas); a los demás no.
    Livewire::test(ListUsers::class)
        ->call('updateTableColumnState', 'descuento_maximo', (string) $encargado->getKey(), '150')
        ->call('updateTableColumnState', 'descuento_maximo', (string) $vendedor->getKey(), '3')
        ->call('updateTableColumnState', 'descuento_maximo', (string) $promociones->getKey(), '10');

    expect($encargado->fresh()?->descuento_maximo)->toBe(12.5)
        ->and($vendedor->fresh()?->descuento_maximo)->toBe(3.0)
        ->and($promociones->fresh()?->descuento_maximo)->toBe(0.0);
});

test('los roles se ven con su nombre', function (): void {
    expect(UserResource::etiquetaDeRol(Rol::Bodega->value))->toBe('Bodega')
        ->and(UserResource::etiquetaDeRol(Utils::getSuperAdminName()))->toBe('Super admin')
        ->and(UserResource::etiquetaDeRol('jefe_de_ruta'))->toBe('Jefe De Ruta')
        ->and(UserResource::descripcionDeRol('jefe_de_ruta'))->toBeNull();
});
