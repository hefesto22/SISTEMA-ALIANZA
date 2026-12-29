<?php

declare(strict_types=1);

use App\Enums\Rol;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * El encargado de bodega crea el producto que no está (Productos y
     * precios → Nuevo producto; 2026-12-29): queda a la venta solo en su
     * bodega (App\Domain\Productos\SoloEnSuBodega) y se guarda quién lo
     * creó, que es quien responde si lo repite. En una base nueva el permiso
     * lo da RolesSistemaSeeder.
     */
    private const PERMISO = 'Create:Producto';

    public function up(): void
    {
        Schema::table('productos', function (Blueprint $table): void {
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
        });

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

        Schema::table('productos', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('created_by');
        });
    }
};
