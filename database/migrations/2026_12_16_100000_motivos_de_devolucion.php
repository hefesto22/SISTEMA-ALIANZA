<?php

declare(strict_types=1);

use App\Enums\Rol;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Contracts\Permission as PermissionContract;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    /**
     * Motivos de devolución con su código (2026-12-07, pedido del cliente):
     * la devolución ya no pregunta "qué pasó" ni "qué se le da" (siempre se
     * le devuelve el dinero en el acto, con nota de crédito); se escoge el
     * motivo de esta lista, que administración amplía en Ventas → Motivos de
     * devolución. Los códigos van por grupos: MD-1xx producto (se le reclama
     * al proveedor), MD-2xx ruta o camión, MD-3xx cliente.
     *
     * Las devoluciones de antes quedan sin motivo de la lista (su motivo
     * escrito se conserva).
     */
    private const MOTIVOS = [
        ['MD-101', 'VENÍA DAÑADO'],
        ['MD-102', 'VENCIDO'],
        ['MD-201', 'SE DAÑÓ EN EL CAMIÓN'],
        ['MD-202', 'NO SE LE ENTREGÓ'],
        ['MD-203', 'SE LE DIO A OTRO CLIENTE'],
        ['MD-301', 'NO LO QUISO'],
    ];

    /** La lista la maneja administración (en una base nueva los da RolesSistemaSeeder). */
    private const PERMISOS = [
        'ViewAny:MotivoDevolucion',
        'View:MotivoDevolucion',
        'Create:MotivoDevolucion',
        'Update:MotivoDevolucion',
    ];

    public function up(): void
    {
        Schema::create('motivos_devolucion', function (Blueprint $table): void {
            $table->id();
            $table->string('codigo', 10)->unique();
            $table->string('nombre', 80);
            $table->boolean('activo')->default(true);
            $table->timestamps();
        });

        $ahora = now();

        DB::table('motivos_devolucion')->insert(array_map(fn (array $motivo): array => [
            'codigo'     => $motivo[0],
            'nombre'     => $motivo[1],
            'activo'     => true,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ], self::MOTIVOS));

        Schema::table('devoluciones', function (Blueprint $table): void {
            $table->foreignId('motivo_devolucion_id')->nullable()->constrained('motivos_devolucion')->restrictOnDelete();
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ([Utils::getSuperAdminName(), Rol::Administrador->value] as $nombre) {
            $this->rol($nombre)?->givePermissionTo($this->permisos());
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        Schema::table('devoluciones', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('motivo_devolucion_id');
        });

        Schema::dropIfExists('motivos_devolucion');

        Permission::query()->whereIn('name', self::PERMISOS)->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function rol(string $nombre): ?Role
    {
        return Role::query()->where('name', $nombre)->where('guard_name', 'web')->first();
    }

    /**
     * Los permisos (se crean si no existen).
     *
     * @return list<PermissionContract>
     */
    private function permisos(): array
    {
        return array_map(fn (string $nombre): PermissionContract => Permission::findOrCreate($nombre, 'web'), self::PERMISOS);
    }
};
