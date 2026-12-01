<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Municipio;
use App\Models\Ruta;
use App\Models\User;
use App\Support\Texto;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Las rutas y los clientes de Jaremar (2026-12-01), los mismos en Hosana y
 * en Alianza, de la hoja "rutas y clientes jaremar" ya normalizada en
 * database/seeders/data/jaremar/ (rutas.json y clientes.json). Sin las
 * rutas de OAI.
 *
 *  - Bodegas: OAC → COP, OAO → OCO, OAS → SB.
 *  - Rutas nuevas, numeradas seguidas en toda la empresa (pedido del
 *    cliente): CO1 · RUTA 001 y CO2 · RUTA 002 (las 184 y 185 de Jaremar),
 *    OC3 · RUTA 003 y OC4 · RUTA 004 (186 y 189), SB5 · RUTA 005 y
 *    SB6 · RUTA 006 (181 y 182). Cada una con sus municipios y su vendedor.
 *  - Vendedores: el que ya existe (mismo nombre) o uno nuevo de la bodega,
 *    con el siguiente código libre desde HO47 y la contraseña de
 *    PERSONAL_PASSWORD (si no se da, una al azar: se pone en Usuarios).
 *  - Clientes: en su municipio y su bodega; los vendedores los ven por los
 *    municipios de sus rutas.
 *
 * Se puede correr otra vez: no repite rutas (bodega y nombre) ni clientes
 * (mismo RTN o DNI) ni vendedores.
 *
 * Uso: php artisan db:seed --class=RutasYClientesJaremarSeeder --force
 */
class RutasYClientesJaremarSeeder extends Seeder
{
    private const PRIMER_CODIGO = 47;

    public function run(): void
    {
        /** @var list<array{bodega: string, numero: int, nombre: string, jaremar: int, vendedor: string, municipios: list<array{string, string}>}> $rutas */
        $rutas = json_decode(File::get(database_path('seeders/data/jaremar/rutas.json')), true, flags: JSON_THROW_ON_ERROR);
        /** @var list<array{bodega: string, departamento: string, municipio: string, nombre: string, rtn: string|null, identidad: string|null, telefono: string|null, direccion: string|null}> $clientes */
        $clientes = json_decode(File::get(database_path('seeders/data/jaremar/clientes.json')), true, flags: JSON_THROW_ON_ERROR);

        $bodegas = Bodega::query()->pluck('id', 'codigo');

        foreach (array_unique(array_column($rutas, 'bodega')) as $codigo) {
            if (! $bodegas->has($codigo)) {
                throw new RuntimeException("No existe la bodega {$codigo}.");
            }
        }

        $municipios = self::municipios();
        $password = (string) env('PERSONAL_PASSWORD', '');

        DB::transaction(function () use ($rutas, $clientes, $bodegas, $municipios, $password): void {
            foreach ($rutas as $r) {
                $bodega = (int) $bodegas->get($r['bodega']);
                $vendedor = $this->vendedor($r['vendedor'], $bodega, $password);
                $ruta = Ruta::query()->where('bodega_id', $bodega)->where('nombre', Texto::mayusculas($r['nombre']))->first();

                if ($ruta === null) {
                    $ocupado = Ruta::query()->where('bodega_id', $bodega)->where('numero', $r['numero'])->exists();
                    $ruta = Ruta::query()->create([
                        'bodega_id' => $bodega,
                        'nombre'    => $r['nombre'],
                        'numero'    => $ocupado ? null : $r['numero'],
                    ]);
                }

                $ruta->municipios()->syncWithoutDetaching(array_map(fn (array $m): int => self::municipio($municipios, $m[0], $m[1]), $r['municipios']));
                $ruta->vendedores()->syncWithoutDetaching([$vendedor->id]);

                $this->command?->info("  {$ruta->codigo()} {$ruta->nombre}: ".count($r['municipios'])." municipios, {$vendedor->codigo} {$vendedor->name}");
            }

            $rtns = Cliente::query()->whereNotNull('rtn')->pluck('rtn')->flip();
            $dnis = Cliente::query()->whereNotNull('identidad')->pluck('identidad')->flip();
            $nuevos = 0;

            foreach ($clientes as $c) {
                if (($c['rtn'] !== null && $rtns->has($c['rtn'])) || ($c['identidad'] !== null && $dnis->has($c['identidad']))) {
                    continue;
                }

                Cliente::query()->create([
                    'nombre'       => $c['nombre'],
                    'rtn'          => $c['rtn'],
                    'identidad'    => $c['identidad'],
                    'telefono'     => $c['telefono'],
                    'direccion'    => $c['direccion'],
                    'municipio_id' => self::municipio($municipios, $c['departamento'], $c['municipio']),
                    'bodega_id'    => (int) $bodegas->get($c['bodega']),
                    'activo'       => true,
                ]);
                $nuevos++;
            }

            $this->command?->info('✓ Clientes: '.$nuevos.' nuevos ('.(count($clientes) - $nuevos).' ya estaban).');
        });
    }

    /**
     * El vendedor de la ruta: el que ya se llama así o uno nuevo de la bodega.
     */
    private function vendedor(string $nombre, int $bodega, string $password): User
    {
        $clave = Texto::clave($nombre);
        $usuario = User::query()->get()->first(fn (User $u): bool => Texto::clave($u->name) === $clave);

        if ($usuario === null) {
            $codigo = self::codigoLibre();
            $usuario = new User;
            $usuario->forceFill([
                'name'              => $nombre,
                'codigo'            => $codigo,
                'email'             => mb_strtolower($codigo).'@'.User::DOMINIO_INTERNO,
                'password'          => Hash::make($password !== '' ? $password : Str::password(24)),
                'email_verified_at' => now(),
                'bodega_id'         => $bodega,
                'is_active'         => true,
            ])->save();

            $this->command?->warn("  Vendedor nuevo {$codigo} {$usuario->name}".($password !== '' ? '' : ': póngale contraseña en Usuarios'));
        }

        if (! $usuario->hasRole(Rol::Vendedor->value)) {
            $usuario->assignRole(Rol::Vendedor->value);
        }

        return $usuario;
    }

    /**
     * El siguiente código de usuario libre (HO47, HO48…), contando los borrados.
     */
    private static function codigoLibre(): string
    {
        $n = self::PRIMER_CODIGO;

        while (true) {
            $codigo = 'HO'.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
            $correo = mb_strtolower($codigo).'@'.User::DOMINIO_INTERNO;

            if (! User::withTrashed()->where('codigo', $codigo)->orWhere('email', $correo)->exists()) {
                return $codigo;
            }

            $n++;
        }
    }

    /**
     * Los municipios por código de departamento y nombre sin tildes.
     *
     * @return array<string, int>
     */
    private static function municipios(): array
    {
        $ids = [];

        foreach (Municipio::query()->with('departamento')->get() as $m) {
            $ids[$m->departamento->codigo.'|'.Texto::clave($m->nombre)] = $m->id;
        }

        return $ids;
    }

    /**
     * @param array<string, int> $municipios
     */
    private static function municipio(array $municipios, string $departamento, string $nombre): int
    {
        return $municipios[$departamento.'|'.Texto::clave($nombre)]
            ?? throw new RuntimeException("No existe el municipio {$nombre} ({$departamento}): corra DivisionPoliticaSeeder.");
    }
}
