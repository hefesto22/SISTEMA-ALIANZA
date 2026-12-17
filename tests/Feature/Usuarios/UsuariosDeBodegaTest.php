<?php

declare(strict_types=1);

use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\Municipio;
use App\Models\Ruta;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * usuarios:de-bodega (2026-12-16, las listas de Santa Rosa de Copán): deja
 * los usuarios de la bodega como dice la lista. Crea a los nuevos, pone al
 * día a los que ya están (por código o por nombre) y borra a los de esa
 * bodega que no vienen.
 */
beforeEach(function (): void {
    $this->cop = Bodega::factory()->create(['codigo' => 'COP']);
    $this->oco = Bodega::factory()->create(['codigo' => 'OCO']);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(Rol::Administrador->value);

    $this->jesus = usuarioDeLista('HO04', 'Jesus Humberto Martinez', $this->cop, Rol::Vendedor);
    $this->juan = usuarioDeLista('HO06', 'Juan Antonio Torres', $this->cop, Rol::Vendedor);
    $this->mostrador = usuarioDeLista('HO08', 'Mostrador Santa Rosa', $this->cop, Rol::Vendedor);
    $this->ronald = usuarioDeLista('HO97', 'Ronald Gonzalez', $this->cop, Rol::Bodega);
    $this->josue = usuarioDeLista('HO05', 'Josue Maria Cordova Ramirez', $this->oco, Rol::Vendedor);

    $this->ruta = Ruta::factory()->cubre(Municipio::factory()->create())->create(['bodega_id' => $this->cop->id]);
    $this->ruta->vendedores()->attach($this->mostrador->id);
});

function usuarioDeLista(string $codigo, string $nombre, Bodega $bodega, Rol $rol): User
{
    $usuario = User::factory()->create([
        'codigo'    => $codigo,
        'name'      => $nombre,
        'email'     => mb_strtolower($codigo).'@'.User::DOMINIO_INTERNO,
        'bodega_id' => $bodega->id,
    ]);
    $usuario->assignRole($rol->value);

    return $usuario;
}

/**
 * La lista en un JSON aparte, como las de database/seeders/data/usuarios.
 *
 * @param list<array<string, mixed>> $usuarios
 */
function listaDeUsuarios(array $usuarios, string $bodega = 'COP'): string
{
    $ruta = tempnam(sys_get_temp_dir(), 'usuarios').'.json';
    file_put_contents($ruta, json_encode(['bodega' => $bodega, 'usuarios' => $usuarios], JSON_THROW_ON_ERROR));

    return $ruta;
}

test('la lista de la bodega: crea a los nuevos, pone al día a los que ya están y borra a los que no vienen', function (): void {
    $ruta = listaDeUsuarios([
        ['codigo' => 'HO52', 'nombre' => 'Mayra Liseth Torres Mateu', 'cargo' => 'administracion', 'telefono' => '9895-5334'],
        ['codigo' => 'HO53', 'nombre' => 'Sophia Denisse Cardona Velasquez', 'cargo' => 'bodega', 'promociones' => true, 'telefono' => '3314-5426'],
        ['codigo' => 'HO04', 'nombre' => 'Jesus Humberto Martinez', 'cargo' => 'vendedor', 'telefono' => '9779-7186'],
        ['codigo' => 'HO06', 'nombre' => 'Juan Antonio Torres Mateu', 'cargo' => 'vendedor'],
        ['codigo' => 'HO54', 'nombre' => 'Carlos Josue Erazo Santos', 'cargo' => 'vendedor', 'telefono' => '9690-6692'],
    ]);
    putenv('PERSONAL_PASSWORD=clave-inicial-123');

    $this->artisan('usuarios:de-bodega', ['archivo' => $ruta])
        ->expectsOutputToContain('HO52 MAYRA LISETH TORRES MATEU — Administración (todas las bodegas)')
        ->expectsOutputToContain('HO53 SOPHIA DENISSE CARDONA VELASQUEZ — Bodega y promociones (todas las bodegas)')
        ->expectsOutputToContain('HO06 JUAN ANTONIO TORRES MATEU — Vendedor')
        ->expectsOutputToContain('HO08 MOSTRADOR SANTA ROSA')
        ->expectsOutputToContain('HO97 RONALD GONZALEZ')
        ->expectsConfirmation('¿Dejar así los usuarios de COP?', 'yes')
        ->expectsOutputToContain('Listo: 3 creados, 2 al día y 2 borrados.')
        ->assertSuccessful();

    putenv('PERSONAL_PASSWORD');

    $mayra = User::query()->where('codigo', 'HO52')->sole();
    $sophia = User::query()->where('codigo', 'HO53')->sole();
    $carlos = User::query()->where('codigo', 'HO54')->sole();

    expect($mayra->veTodasLasBodegas())->toBeTrue()
        ->and($mayra->bodega_id)->toBeNull()
        ->and($mayra->email)->toBe('ho52@'.User::DOMINIO_INTERNO)
        ->and($mayra->phone)->toBe('98955334')
        ->and(Hash::check('clave-inicial-123', $mayra->password))->toBeTrue()
        ->and($sophia->bodega_id)->toBe($this->cop->id)
        ->and($sophia->poneLasPromociones())->toBeTrue()
        ->and($sophia->veTodasLasBodegas())->toBeFalse()
        ->and($carlos->esVendedor())->toBeTrue()
        ->and($carlos->bodega_id)->toBe($this->cop->id)
        // Los que ya estaban conservan su código; el nombre y el teléfono quedan como en la lista.
        ->and($this->juan->fresh()?->name)->toBe('JUAN ANTONIO TORRES MATEU')
        ->and($this->jesus->fresh()?->phone)->toBe('97797186')
        // Los de Copán que no vienen se borran y salen de sus rutas; los de otra bodega y administración no se tocan.
        ->and($this->mostrador->fresh()?->trashed())->toBeTrue()
        ->and($this->ronald->fresh()?->trashed())->toBeTrue()
        ->and($this->ruta->vendedores()->count())->toBe(0)
        ->and($this->josue->fresh()?->trashed())->toBeFalse()
        ->and($this->admin->fresh()?->trashed())->toBeFalse();
});

test('si el código de la lista ya es de otra persona, el nuevo queda con el siguiente libre; si dice que no, no cambia nada', function (): void {
    $ruta = listaDeUsuarios([
        ['codigo' => 'HO04', 'nombre' => 'Jesus Humberto Martinez', 'cargo' => 'vendedor'],
        ['codigo' => 'HO05', 'nombre' => 'Pedro Nuevo', 'cargo' => 'vendedor'],
        ['codigo' => 'HO06', 'nombre' => 'Juan Antonio Torres', 'cargo' => 'vendedor'],
    ]);

    // HO05 es de Josué (Ocotepeque); HO06 ya está y HO07 está libre.
    $this->artisan('usuarios:de-bodega', ['archivo' => $ruta])
        ->expectsOutputToContain('El código HO05 ya es de JOSUE MARIA CORDOVA RAMIREZ: PEDRO NUEVO queda con HO07.')
        ->expectsOutputToContain('HO07 PEDRO NUEVO — Vendedor')
        ->expectsConfirmation('¿Dejar así los usuarios de COP?', 'no')
        ->expectsOutputToContain('No se cambió nada.')
        ->assertSuccessful();

    $ruta = listaDeUsuarios([
        ['codigo' => 'HO04', 'nombre' => 'Jesus Humberto Martinez', 'cargo' => 'vendedor'],
    ]);

    $this->artisan('usuarios:de-bodega', ['archivo' => $ruta])
        ->expectsConfirmation('¿Dejar así los usuarios de COP?', 'no')
        ->expectsOutputToContain('No se cambió nada.')
        ->assertSuccessful();

    expect(User::query()->count())->toBe(6)
        ->and($this->mostrador->fresh()?->trashed())->toBeFalse();
});

test('con --contrasena, los que ya existen también quedan con la contraseña de PERSONAL_PASSWORD', function (): void {
    $ruta = listaDeUsuarios([
        ['codigo' => 'HO05', 'nombre' => 'Josue Maria Cordova', 'cargo' => 'vendedor', 'telefono' => '98782337'],
        ['codigo' => 'HO58', 'nombre' => 'Jenifer Abigail Portillo Reyes', 'cargo' => 'bodega', 'telefono' => '97548383'],
    ], 'OCO');

    // Sin la contraseña no hace nada.
    $this->artisan('usuarios:de-bodega', ['archivo' => $ruta, '--contrasena' => true])
        ->expectsOutputToContain('Con --contrasena hay que dar la contraseña en PERSONAL_PASSWORD.')
        ->assertFailed();

    putenv('PERSONAL_PASSWORD=12345678');

    // Josué ya está con HO05 (en el sistema con su nombre completo).
    $this->artisan('usuarios:de-bodega', ['archivo' => $ruta, '--contrasena' => true])
        ->expectsOutputToContain('quedan con la contraseña de PERSONAL_PASSWORD')
        ->expectsOutputToContain('HO05 JOSUE MARIA CORDOVA — Vendedor')
        ->expectsOutputToContain('HO58 JENIFER ABIGAIL PORTILLO REYES — Bodega')
        ->expectsConfirmation('¿Dejar así los usuarios de OCO?', 'yes')
        ->expectsOutputToContain('Listo: 1 creados, 1 al día (con la contraseña nueva) y 0 borrados.')
        ->assertSuccessful();

    putenv('PERSONAL_PASSWORD');

    $jenifer = User::query()->where('codigo', 'HO58')->sole();

    expect(Hash::check('12345678', (string) $this->josue->fresh()?->password))->toBeTrue()
        ->and(Hash::check('12345678', $jenifer->password))->toBeTrue()
        ->and($jenifer->bodega_id)->toBe($this->oco->id)
        // Los de otra bodega conservan la suya.
        ->and(Hash::check('12345678', (string) $this->jesus->fresh()?->password))->toBeFalse();
});

test('con "parcial": true no se borra a nadie de la bodega: solo se crean o se ponen al día los de la lista', function (): void {
    $ruta = tempnam(sys_get_temp_dir(), 'usuarios').'.json';
    file_put_contents($ruta, json_encode(['bodega' => 'COP', 'parcial' => true, 'usuarios' => [
        ['codigo' => 'HO61', 'nombre' => 'Jose Angel Hernandez Pineda', 'cargo' => 'vendedor', 'telefono' => '9945-1915'],
    ]], JSON_THROW_ON_ERROR));
    putenv('PERSONAL_PASSWORD=12345678');

    $this->artisan('usuarios:de-bodega', ['archivo' => $ruta, '--force' => true])
        ->expectsOutputToContain('Lista parcial: no se borra a nadie de COP')
        ->expectsOutputToContain('HO61 JOSE ANGEL HERNANDEZ PINEDA — Vendedor')
        ->expectsOutputToContain('Listo: 1 creados, 0 al día y 0 borrados.')
        ->assertSuccessful();

    putenv('PERSONAL_PASSWORD');

    $jose = User::query()->where('codigo', 'HO61')->sole();

    expect($jose->bodega_id)->toBe($this->cop->id)
        ->and($jose->esVendedor())->toBeTrue()
        ->and($jose->phone)->toBe('99451915')
        ->and(Hash::check('12345678', $jose->password))->toBeTrue()
        // Los demás de Copán siguen.
        ->and($this->mostrador->fresh()?->trashed())->toBeFalse()
        ->and($this->ronald->fresh()?->trashed())->toBeFalse()
        ->and($this->ruta->vendedores()->count())->toBe(1);
});

test('si el código de la lista tiene otro nombre pero el mismo teléfono, es la misma persona: queda con el nombre de la lista', function (): void {
    $this->jesus->forceFill(['phone' => '98544956'])->save();
    $ruta = listaDeUsuarios([
        ['codigo' => 'HO04', 'nombre' => 'Cesar Humberto Martinez', 'cargo' => 'vendedor', 'telefono' => '9854-4956'],
        ['codigo' => 'HO06', 'nombre' => 'Juan Antonio Torres', 'cargo' => 'vendedor'],
        ['codigo' => 'HO08', 'nombre' => 'Mostrador Santa Rosa', 'cargo' => 'vendedor'],
        ['codigo' => 'HO97', 'nombre' => 'Ronald Gonzalez', 'cargo' => 'bodega'],
    ]);

    $this->artisan('usuarios:de-bodega', ['archivo' => $ruta, '--force' => true])
        ->expectsOutputToContain('HO04 se llamaba JESUS HUMBERTO MARTINEZ (mismo teléfono): queda como CESAR HUMBERTO MARTINEZ.')
        ->expectsOutputToContain('Listo: 0 creados, 4 al día y 0 borrados.')
        ->assertSuccessful();

    expect($this->jesus->fresh()?->name)->toBe('CESAR HUMBERTO MARTINEZ')
        ->and($this->jesus->fresh()?->trashed())->toBeFalse()
        ->and(User::query()->where('name', 'CESAR HUMBERTO MARTINEZ')->count())->toBe(1);
});
