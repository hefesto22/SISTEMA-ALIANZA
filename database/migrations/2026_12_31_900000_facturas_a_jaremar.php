<?php

declare(strict_types=1);

use App\Enums\Rol;
use App\Models\User;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Las facturas de servicios a Jaremar (2026-12-30, pedido del cliente:
 * «solo lo puede hacer Sophia en un módulo solo para eso»;
 * App\Domain\Jaremar\FacturarServicio) y el rol que las hace, Facturas a
 * Jaremar. En alianza se le da de una vez a Sophia.
 */
return new class extends Migration
{
    private const PERMISOS = ['ViewAny:FacturaServicio', 'View:FacturaServicio', 'Create:FacturaServicio', 'Update:FacturaServicio'];

    private const RTN_ALIANZA = '04019015773411';

    public function up(): void
    {
        Schema::create('facturas_servicio', function (Blueprint $table): void {
            $table->id();
            $table->date('mes');
            $table->foreignId('bodega_id')->constrained('bodegas')->restrictOnDelete();
            $table->foreignId('cai_id')->constrained('cais')->restrictOnDelete();
            $table->string('numero', 19)->unique();
            $table->unsignedInteger('correlativo');
            $table->string('cai', 37);
            $table->string('rango_desde', 19);
            $table->string('rango_hasta', 19);
            $table->date('fecha_limite');
            $table->timestamp('fecha_emision');
            $table->string('cliente_nombre', 150);
            $table->string('cliente_rtn', 14);
            $table->string('cliente_telefono', 40)->nullable();
            $table->string('cliente_direccion', 255)->nullable();
            $table->string('vendedor', 150);
            $table->decimal('importe_gravado', 14, 2);
            $table->decimal('isv', 14, 2);
            $table->decimal('total', 14, 2);
            $table->unsignedSmallInteger('impresiones')->default(0);
            $table->string('estado', 10)->default('vigente');
            $table->foreignId('reemplaza_a_id')->nullable()->constrained('facturas_servicio')->nullOnDelete();
            $table->foreignId('emitida_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('anulada_at')->nullable();
            $table->foreignId('anulada_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_anulacion', 255)->nullable();
            $table->timestamps();

            $table->unique(['cai_id', 'correlativo']);
        });

        // Una vigente por mes (las anuladas quedan).
        DB::statement("CREATE UNIQUE INDEX facturas_servicio_mes_vigente ON facturas_servicio (mes) WHERE estado = 'vigente'");

        Schema::create('factura_servicio_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('factura_servicio_id')->constrained('facturas_servicio')->cascadeOnDelete();
            $table->string('codigo', 20);
            $table->string('sede', 60);
            $table->string('descripcion', 150);
            $table->decimal('venta', 14, 2);
            $table->decimal('tarifa', 5, 2);
            $table->decimal('subtotal', 14, 2);
            $table->decimal('isv', 14, 2);
            $table->decimal('total', 14, 2);
            $table->timestamps();

            $table->unique(['factura_servicio_id', 'codigo']);
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permisos = array_map(fn (string $permiso) => Permission::findOrCreate($permiso, 'web'), self::PERMISOS);
        $rol = Role::findOrCreate(Rol::FacturasJaremar->value, 'web')->givePermissionTo($permisos);
        Role::query()->where('name', Utils::getSuperAdminName())->where('guard_name', 'web')->first()?->givePermissionTo($permisos);

        // Solo en alianza (por su RTN); en las demás se da en Usuarios.
        if (DB::table('datos_fiscales')->where('rtn', self::RTN_ALIANZA)->exists()) {
            User::query()->where('codigo', 'HO53')->where('name', 'ilike', 'SOPHIA%')->first()?->assignRole($rol);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Role::query()->where('name', Rol::FacturasJaremar->value)->where('guard_name', 'web')->delete();
        Permission::query()->whereIn('name', self::PERMISOS)->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Schema::dropIfExists('factura_servicio_items');
        Schema::dropIfExists('facturas_servicio');
    }
};
