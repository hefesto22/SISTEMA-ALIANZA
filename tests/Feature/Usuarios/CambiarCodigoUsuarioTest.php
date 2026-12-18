<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * usuarios:cambiar-codigo (2026-12-17): el mismo código en alianza y en
 * hosana. El correo interno sigue al código y la contraseña no cambia.
 */
function usuarioConCodigo(string $codigo, string $nombre): User
{
    return User::factory()->create([
        'codigo'   => $codigo,
        'name'     => $nombre,
        'email'    => mb_strtolower($codigo).'@'.User::DOMINIO_INTERNO,
        'password' => Hash::make('12345678'),
    ]);
}

test('le cambia el código y el correo interno; conserva la contraseña', function (): void {
    $facturador = usuarioConCodigo('HO55', 'Facturador Copan');
    $mayra = usuarioConCodigo('HO56', 'Mayra Liseth Torres Mateu');

    $this->artisan('usuarios:cambiar-codigo', ['de' => 'HO55', 'a' => 'HO66', '--force' => true])
        ->expectsOutputToContain('Listo: FACTURADOR COPAN entra con HO66.')
        ->assertSuccessful();

    $this->artisan('usuarios:cambiar-codigo', ['de' => 'ho56', 'a' => 'HO55'])
        ->expectsOutputToContain('HO56 MAYRA LISETH TORRES MATEU pasa a HO55 (correo ho55@'.User::DOMINIO_INTERNO.')')
        ->expectsConfirmation('¿Cambiarle el código a HO55?', 'yes')
        ->assertSuccessful();

    $facturador = $facturador->fresh();
    $mayra = $mayra->fresh();

    expect($facturador?->codigo)->toBe('HO66')
        ->and($facturador?->email)->toBe('ho66@'.User::DOMINIO_INTERNO)
        ->and($mayra?->codigo)->toBe('HO55')
        ->and($mayra?->email)->toBe('ho55@'.User::DOMINIO_INTERNO)
        ->and(Hash::check('12345678', (string) $mayra?->password))->toBeTrue();
});

test('no deja usar un código que ya tiene otro, aunque esté borrado', function (): void {
    usuarioConCodigo('HO55', 'Facturador Copan');
    usuarioConCodigo('HO57', 'Briyeth Larissa Morales Pacheco')->delete();

    $this->artisan('usuarios:cambiar-codigo', ['de' => 'HO55', 'a' => 'HO57', '--force' => true])
        ->expectsOutputToContain('El código HO57 ya es de BRIYETH LARISSA MORALES PACHECO (borrado): escoja otro.')
        ->assertFailed();

    $this->artisan('usuarios:cambiar-codigo', ['de' => 'HO99', 'a' => 'HO70', '--force' => true])
        ->expectsOutputToContain('No hay ningún usuario con el código HO99.')
        ->assertFailed();

    expect(User::query()->where('codigo', 'HO55')->exists())->toBeTrue();
});
