<?php

declare(strict_types=1);

namespace App\Domain\Usuarios;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\User;
use App\Support\Texto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use JsonException;

/**
 * Deja los usuarios de una bodega como dice la lista del cliente
 * (2026-12-16: las listas de Santa Rosa de Copán de alianza y de hosana,
 * pasadas a database/seeders/data/usuarios/*.json):
 *
 *  - cada persona de la lista queda activa, con su cargo, su teléfono y su
 *    bodega; la que ya existe se reconoce por su código o, si no, por su
 *    nombre (y conserva su código y su contraseña; con --contrasena, queda
 *    con la contraseña inicial, como los nuevos);
 *  - la que no existe se crea con el código de la lista y la contraseña inicial;
 *    si ese código ya es de otra persona (HO52 era de BODEGA SANTA BÁRBARA),
 *    con el siguiente libre, y se avisa. Si el código tiene otro nombre pero
 *    el mismo teléfono, es la misma persona: queda con el nombre de la lista;
 *  - los usuarios de esa bodega que no vienen en la lista se borran (quedan
 *    en el historial: sus pedidos siguen con su nombre) y salen de sus rutas.
 *    Administración y el super admin no son de una bodega: no se tocan.
 *    Con "parcial": true en el archivo (2026-12-17: los vendedores de Santa
 *    Bárbara llegaron antes que los de bodega), no se borra a nadie: solo se
 *    crean o se ponen al día los de la lista.
 *
 * Cargos: administracion (todas las bodegas, sin bodega), bodega (encargado o
 * facturador), vendedor y promociones (solo pone las promociones de todas
 * las bodegas, sin bodega). Con "promociones": true, el de bodega también
 * pone las promociones (Sophia en alianza).
 *
 * Lo corre `usuarios:de-bodega`.
 *
 * @phpstan-type PersonaDeLista array{nombre: string, codigo: string, cargo: string, telefono: string|null, promociones: bool}
 * @phpstan-type PlanUsuarios array{bodega: Bodega, crear: list<PersonaDeLista>, actualizar: list<array{usuario: User, persona: PersonaDeLista}>, borrar: list<User>, avisos: list<string>}
 */
final class UsuariosDeBodega
{
    /** Los cargos de la lista. */
    public const CARGOS = ['administracion', 'bodega', 'vendedor', 'promociones'];

    /**
     * Qué se haría con esa lista, sin cambiar nada.
     *
     * @return PlanUsuarios
     *
     * @throws ReglaNegocioException
     */
    public static function revisar(string $ruta): array
    {
        [$bodega, $personas, $parcial] = self::leer($ruta);

        $crear = [];
        $actualizar = [];
        $usados = [];
        $errores = [];
        $avisos = [];
        $ocupados = self::codigosOcupados(array_column($personas, 'codigo'));

        foreach ($personas as $persona) {
            $usuario = User::withTrashed()->where('codigo', $persona['codigo'])->first();
            $mismoTelefono = $usuario !== null && self::mismoTelefono($usuario->phone, $persona['telefono']);
            $deOtro = $usuario !== null && ! self::mismaPersona($usuario->name, $persona['nombre']) && ! $mismoTelefono ? $usuario : null;

            // Mismo código y mismo teléfono con otro nombre (2026-12-17: en hosana le
            // cambiaron a HO62 JOSE por CESAR): es la misma persona; queda con el de la lista.
            if ($usuario !== null && $deOtro === null && $mismoTelefono && ! self::mismaPersona($usuario->name, $persona['nombre'])) {
                $avisos[] = "{$usuario->codigo} se llamaba {$usuario->name} (mismo teléfono): queda como ".Texto::mayusculas($persona['nombre']).'.';
            }

            if ($deOtro !== null) {
                $usuario = null;
            }

            $usuario ??= User::query()->get()->first(fn (User $u): bool => Texto::clave($u->name) === Texto::clave($persona['nombre']));

            if ($usuario === null) {
                if ($deOtro !== null) {
                    $libre = self::codigoLibre($persona['codigo'], $ocupados);
                    $ocupados[$libre] = true;
                    $avisos[] = "El código {$persona['codigo']} ya es de {$deOtro->name}: ".Texto::mayusculas($persona['nombre'])." queda con {$libre}.";
                    $persona['codigo'] = $libre;
                }

                $crear[] = $persona;

                continue;
            }

            if (isset($usados[$usuario->id])) {
                $errores[] = "{$usuario->name} viene dos veces en la lista.";

                continue;
            }

            $usados[$usuario->id] = true;
            $actualizar[] = ['usuario' => $usuario, 'persona' => $persona];
        }

        if ($errores !== []) {
            throw new ReglaNegocioException(implode(' ', $errores));
        }

        if ($parcial) {
            $avisos[] = "Lista parcial: no se borra a nadie de {$bodega->codigo}, solo se crean o se ponen al día los de la lista.";
        }

        $borrar = $parcial ? [] : User::query()
            ->where('bodega_id', $bodega->id)
            ->whereNotIn('id', array_keys($usados))
            ->orderBy('codigo')
            ->get()
            ->reject(fn (User $u): bool => $u->veTodasLasBodegas())
            ->values()
            ->all();

        return ['bodega' => $bodega, 'crear' => $crear, 'actualizar' => $actualizar, 'borrar' => array_values($borrar), 'avisos' => $avisos];
    }

    /**
     * Hace lo revisado, todo o nada. Los nuevos entran con $clave (vacía: una
     * al azar, y se la ponen en Usuarios). Con $aTodos, los que ya existen
     * también quedan con $clave (2026-12-16: "la contraseña de todos por
     * defecto"), y se les cierra el «Recordarme».
     *
     * @param PlanUsuarios $plan
     *
     * @return array{creados: list<string>, actualizados: int, borrados: int}
     */
    public static function aplicar(array $plan, string $clave, bool $aTodos = false): array
    {
        return DB::transaction(function () use ($plan, $clave, $aTodos): array {
            $bodega = $plan['bodega'];
            $creados = [];

            foreach ($plan['crear'] as $persona) {
                $usuario = new User;
                $usuario->forceFill([
                    'name'              => $persona['nombre'],
                    'codigo'            => $persona['codigo'],
                    'email'             => mb_strtolower($persona['codigo']).'@'.User::DOMINIO_INTERNO,
                    'password'          => Hash::make($clave !== '' ? $clave : Str::password(24)),
                    'email_verified_at' => now(),
                    'phone'             => $persona['telefono'],
                    'bodega_id'         => self::bodegaDe($persona, $bodega),
                    'is_active'         => true,
                ])->save();
                $usuario->syncRoles(self::roles($persona));
                $creados[] = "{$persona['codigo']} {$usuario->name}";
            }

            foreach ($plan['actualizar'] as ['usuario' => $usuario, 'persona' => $persona]) {
                if ($usuario->trashed()) {
                    $usuario->restore();
                }

                $usuario->forceFill([
                    'name'      => $persona['nombre'],
                    'phone'     => $persona['telefono'] ?? $usuario->phone,
                    'bodega_id' => self::bodegaDe($persona, $bodega),
                    'is_active' => true,
                ]);

                if ($aTodos && $clave !== '') {
                    $usuario->forceFill(['password' => Hash::make($clave)]);
                    $usuario->setRememberToken(Str::random(60));
                }

                $usuario->save();
                // Facturas a Jaremar no viene en la lista (la da el super admin): si la tiene, se le queda.
                $usuario->syncRoles([...self::roles($persona), ...($usuario->hasRole(Rol::FacturasJaremar->value) ? [Rol::FacturasJaremar->value] : [])]);
            }

            foreach ($plan['borrar'] as $usuario) {
                $usuario->rutas()->detach();
                $usuario->delete();
            }

            return ['creados' => $creados, 'actualizados' => count($plan['actualizar']), 'borrados' => count($plan['borrar'])];
        });
    }

    /**
     * "Vendedor", "Bodega y promociones"…: para enseñar el plan.
     *
     * @param PersonaDeLista $persona
     */
    public static function cargo(array $persona): string
    {
        return match ($persona['cargo']) {
            'administracion' => 'Administración (todas las bodegas)',
            'bodega'         => $persona['promociones'] ? 'Bodega y promociones (todas las bodegas)' : 'Bodega',
            'vendedor'       => 'Vendedor',
            default          => 'Promociones (todas las bodegas)',
        };
    }

    /**
     * La bodega y las personas del archivo, revisadas, y si la lista es
     * parcial (no se borra a los que no vienen).
     *
     * @return array{0: Bodega, 1: list<PersonaDeLista>, 2: bool}
     *
     * @throws ReglaNegocioException
     */
    private static function leer(string $ruta): array
    {
        $texto = is_file($ruta) ? file_get_contents($ruta) : false;

        if ($texto === false) {
            throw new ReglaNegocioException("No existe el archivo {$ruta}.");
        }

        try {
            $datos = json_decode($texto, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ReglaNegocioException('El archivo no es un JSON válido.');
        }

        $codigoBodega = self::campo($datos, 'bodega');
        $bodega = Bodega::query()->where('codigo', mb_strtoupper($codigoBodega))->first();

        if ($bodega === null) {
            throw new ReglaNegocioException("No existe la bodega «{$codigoBodega}» del archivo.");
        }

        $lista = is_array($datos) && is_array($datos['usuarios'] ?? null) ? $datos['usuarios'] : [];
        $personas = [];
        $errores = [];
        $codigos = [];

        foreach (array_values($lista) as $i => $fila) {
            $n = $i + 1;
            $nombre = self::campo($fila, 'nombre');
            $codigo = mb_strtoupper(self::campo($fila, 'codigo'));
            $cargo = self::campo($fila, 'cargo');
            $telefono = (string) preg_replace('/\D/', '', self::campo($fila, 'telefono'));

            if ($nombre === '' || $codigo === '') {
                $errores[] = "Usuario {$n}: falta el nombre o el código.";

                continue;
            }

            if (! in_array($cargo, self::CARGOS, true)) {
                $errores[] = "{$nombre}: el cargo «{$cargo}» no es ".implode(', ', self::CARGOS).'.';

                continue;
            }

            if ($telefono !== '' && strlen($telefono) !== 8) {
                $errores[] = "{$nombre}: el teléfono tiene que ser de 8 dígitos.";

                continue;
            }

            if (isset($codigos[$codigo])) {
                $errores[] = "El código {$codigo} viene dos veces.";

                continue;
            }

            $codigos[$codigo] = true;
            $personas[] = [
                'nombre'      => $nombre,
                'codigo'      => $codigo,
                'cargo'       => $cargo,
                'telefono'    => $telefono === '' ? null : $telefono,
                'promociones' => is_array($fila) && ($fila['promociones'] ?? false) === true,
            ];
        }

        if ($errores !== []) {
            throw new ReglaNegocioException(implode(' ', $errores));
        }

        if ($personas === []) {
            throw new ReglaNegocioException('La lista no trae usuarios.');
        }

        return [$bodega, $personas, is_array($datos) && ($datos['parcial'] ?? false) === true];
    }

    /**
     * Los códigos que ya tienen dueño (también los borrados y los correos
     * hoNN@…) y los de la lista: [código => true].
     *
     * @param list<string> $deLaLista
     *
     * @return array<string, true>
     */
    private static function codigosOcupados(array $deLaLista): array
    {
        $ocupados = [];

        foreach (User::withTrashed()->get(['codigo', 'email']) as $usuario) {
            if (is_string($usuario->codigo) && $usuario->codigo !== '') {
                $ocupados[mb_strtoupper($usuario->codigo)] = true;
            }

            $ocupados[mb_strtoupper(Str::before($usuario->email, '@'))] = true;
        }

        foreach ($deLaLista as $codigo) {
            $ocupados[$codigo] = true;
        }

        return $ocupados;
    }

    /**
     * El siguiente código libre después de $codigo (HO52 → HO58 si de HO52 a
     * HO57 ya tienen dueño o vienen en la lista).
     *
     * @param array<string, true> $ocupados
     */
    private static function codigoLibre(string $codigo, array $ocupados): string
    {
        $prefijo = preg_match('/^([A-Z]+)(\d+)$/', $codigo, $partes) === 1 ? $partes[1] : 'HO';
        $n = isset($partes[2]) ? (int) $partes[2] : 1;

        do {
            $n++;
            $libre = $prefijo.str_pad((string) $n, 2, '0', STR_PAD_LEFT);
        } while (isset($ocupados[$libre]));

        return $libre;
    }

    /**
     * Un texto del JSON (vacío si no viene o no es texto).
     */
    private static function campo(mixed $datos, string $clave): string
    {
        $valor = is_array($datos) ? ($datos[$clave] ?? null) : null;

        return is_string($valor) ? trim($valor) : '';
    }

    /**
     * Los roles de su cargo.
     *
     * @param PersonaDeLista $persona
     *
     * @return list<string>
     */
    private static function roles(array $persona): array
    {
        return match ($persona['cargo']) {
            'administracion' => [Rol::Administrador->value],
            'bodega'         => $persona['promociones'] ? [Rol::Bodega->value, Rol::Promociones->value] : [Rol::Bodega->value],
            'vendedor'       => [Rol::Vendedor->value],
            default          => [Rol::Promociones->value],
        };
    }

    /**
     * Administración y el de promociones no son de una bodega.
     *
     * @param PersonaDeLista $persona
     */
    private static function bodegaDe(array $persona, Bodega $bodega): ?int
    {
        return in_array($persona['cargo'], ['administracion', 'promociones'], true) ? null : $bodega->id;
    }

    /**
     * Si dos nombres son de la misma persona: las palabras de uno están todas
     * en el otro ("JUAN ANTONIO TORRES" y "Juan Antonio Torres Mateu").
     */
    /**
     * Los dos teléfonos son el mismo número (los últimos 8 dígitos; sin
     * teléfono, nunca).
     */
    private static function mismoTelefono(?string $uno, ?string $otro): bool
    {
        $a = substr((string) preg_replace('/\D/', '', (string) $uno), -8);
        $b = substr((string) preg_replace('/\D/', '', (string) $otro), -8);

        return strlen($a) === 8 && $a === $b;
    }

    private static function mismaPersona(string $uno, string $otro): bool
    {
        $a = array_filter(explode(' ', Texto::clave($uno)));
        $b = array_filter(explode(' ', Texto::clave($otro)));

        return $a !== [] && $b !== [] && (array_diff($a, $b) === [] || array_diff($b, $a) === []);
    }
}
