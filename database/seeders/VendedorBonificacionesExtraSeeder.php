<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Rol;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Lenin Aquino, el vendedor de Pedidos → «Bonificación extra» (2026-12-19,
 * pedido del cliente): vendedor sin bodega (sale en todas), marcado como
 * vendedor de bonificaciones extra y activo. Si ya existe (por su nombre) se
 * pone al día y conserva su código; si estaba borrado, se restaura.
 *
 * No entra al sistema: el nuevo queda con una contraseña al azar (si algún
 * día hace falta, se le pone en Usuarios). Corrido otra vez no lo repite.
 *
 *   sudo -u app_x php artisan db:seed --class=VendedorBonificacionesExtraSeeder --force
 */
class VendedorBonificacionesExtraSeeder extends Seeder
{
    public const NOMBRE = 'LENIN AQUINO';

    public const CODIGO = 'BONIF';

    public function run(): void
    {
        $usuario = User::withTrashed()->where('name', self::NOMBRE)->first() ?? new User;

        if ($usuario->trashed()) {
            $usuario->restore();
        }

        if (! $usuario->exists) {
            $correo = mb_strtolower(self::CODIGO).'@'.User::DOMINIO_INTERNO;

            if (User::withTrashed()->where('codigo', self::CODIGO)->orWhere('email', $correo)->exists()) {
                throw new RuntimeException('El código '.self::CODIGO.' ya es de otro usuario: cree a '.self::NOMBRE.' en Usuarios con otro código.');
            }

            $usuario->forceFill([
                'codigo'            => self::CODIGO,
                'email'             => $correo,
                'password'          => Hash::make(Str::password(32)),
                'email_verified_at' => now(),
            ]);
        }

        $usuario->forceFill([
            'name'                 => self::NOMBRE,
            'bodega_id'            => null,
            'is_active'            => true,
            'bonificaciones_extra' => true,
        ])->save();

        $usuario->syncRoles([Rol::Vendedor->value]);

        $this->command?->info("✓ {$usuario->name} ({$usuario->codigo}): vendedor de bonificaciones extra, sin bodega.");
    }
}
