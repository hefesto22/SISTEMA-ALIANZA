<?php

declare(strict_types=1);

use App\Enums\Rol;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Contracts\Permission as PermissionContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Quién ve qué (2026-12-03, pedido del cliente), en las bases que ya
     * tienen sus roles (en una nueva los pone RolesSistemaSeeder):
     *  - Registros de actividad: solo administración (super admin y
     *    administrador). Lo veían todos porque su política no estaba
     *    registrada (AppServiceProvider ya la registra).
     *  - CAI y datos fiscales: el encargado de bodega ya no.
     *  - Productos y precios: el vendedor ya no (los precios los ve al
     *    tomar la preventa).
     */
    private const DAR = [
        'ViewAny:Activity',
        'View:Activity',
    ];

    private const QUITAR = [
        'bodega'   => ['ViewAny:Cai', 'View:Cai'],
        'vendedor' => ['ViewAny:Producto', 'View:Producto'],
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([Utils::getSuperAdminName(), Rol::Administrador->value] as $nombre) {
            $this->rol($nombre)?->givePermissionTo($this->permisos(self::DAR));
        }

        foreach (self::QUITAR as $nombre => $permisos) {
            $rol = $this->rol($nombre);

            foreach ($this->permisos($permisos) as $permiso) {
                $rol?->revokePermissionTo($permiso);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::QUITAR as $nombre => $permisos) {
            $this->rol($nombre)?->givePermissionTo($this->permisos($permisos));
        }

        $this->rol(Rol::Administrador->value)?->revokePermissionTo($this->permisos(self::DAR));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function rol(string $nombre): ?Role
    {
        return Role::query()->where('name', $nombre)->where('guard_name', 'web')->first();
    }

    /**
     * Los permisos (se crean si no existen, para poder darlos o quitarlos).
     *
     * @param list<string> $nombres
     *
     * @return list<PermissionContract>
     */
    private function permisos(array $nombres): array
    {
        return array_map(fn (string $nombre): PermissionContract => Permission::findOrCreate($nombre, 'web'), $nombres);
    }
};
