<?php

declare(strict_types=1);

use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Ruta;
use App\Models\User;
use Database\Seeders\BodegaSeeder;
use Database\Seeders\DivisionPoliticaSeeder;
use Database\Seeders\RutasYClientesHosanaSeeder;
use Illuminate\Support\Facades\File;

test('las rutas de Jaremar entran a Hosana como rutas nuevas numeradas seguidas, con su vendedor y sus clientes, y correrlo otra vez no repite nada', function (): void {
    $this->seed([DivisionPoliticaSeeder::class, BodegaSeeder::class]);
    $sb = Bodega::query()->where('codigo', 'SB')->value('id');
    $mario = User::factory()->create(['codigo' => 'HO40', 'name' => 'Mario Antonio Garcia Sanchez', 'bodega_id' => $sb]);
    $mario->assignRole(Rol::Vendedor->value);

    $this->seed(RutasYClientesHosanaSeeder::class);
    $this->seed(RutasYClientesHosanaSeeder::class);

    /** @var list<array<string, mixed>> $clientes */
    $clientes = json_decode(File::get(database_path('seeders/data/hosana/clientes.json')), true, flags: JSON_THROW_ON_ERROR);
    $rutas = Ruta::query()->with(['bodega', 'municipios', 'vendedores'])->orderBy('bodega_id')->orderBy('numero')->get();
    $norman = User::query()->where('codigo', 'HO47')->sole();

    expect($rutas->map(fn (Ruta $r): string => $r->codigo().' '.$r->nombre)->all())
        ->toBe(['CO1 RUTA 001', 'CO2 RUTA 002', 'OC3 RUTA 003', 'OC4 RUTA 004', 'SB5 RUTA 005', 'SB6 RUTA 006'])
        ->and($rutas->map(fn (Ruta $r): int => $r->municipios->count())->all())->toBe([20, 15, 18, 22, 8, 15])
        // Mario ya estaba; los otros cinco entran con el siguiente código libre.
        ->and($rutas->map(fn (Ruta $r): string => $r->vendedores->pluck('codigo')->implode(','))->all())->toBe(['HO47', 'HO48', 'HO49', 'HO50', 'HO40', 'HO51'])
        ->and(User::query()->count())->toBe(6)
        ->and($norman->name)->toBe('NORMAN OMAR VARGAS HERNANDEZ')
        ->and($norman->bodega?->codigo)->toBe('COP')
        ->and($norman->hasRole(Rol::Vendedor->value))->toBeTrue()
        ->and(Cliente::query()->count())->toBe(count($clientes))
        ->and(Cliente::query()->whereNull('municipio_id')->orWhereNull('bodega_id')->count())->toBe(0)
        // La Ñ que Jaremar manda como #.
        ->and(Cliente::query()->where('nombre', 'PULPERIA DOÑA MARI')->exists())->toBeTrue()
        // Mario ve los clientes de los municipios de su ruta.
        ->and(Cliente::query()->visiblePara($mario)->count())->toBeGreaterThan(380);
});
