<?php

declare(strict_types=1);

use App\Enums\Rol;
use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * El encargado de bodega agrega el proveedor que no está desde la compra
     * (Compras → Registrar compra, el «+» del proveedor; 2026-12-08). En una
     * base nueva lo da RolesSistemaSeeder.
     */
    private const PERMISO = 'Create:Proveedor';

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Role::query()->where('name', Rol::Bodega->value)->where('guard_name', 'web')->first()
            ?->givePermissionTo(Permission::findOrCreate(self::PERMISO, 'web'));

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permiso = Permission::query()->where('name', self::PERMISO)->where('guard_name', 'web')->first();

        if ($permiso !== null) {
            Role::query()->where('name', Rol::Bodega->value)->where('guard_name', 'web')->first()?->revokePermissionTo($permiso);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
