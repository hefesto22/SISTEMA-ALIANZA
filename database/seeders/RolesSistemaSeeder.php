<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\Rol;
use BezhanSalleh\FilamentShield\Support\Utils;
use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Roles de trabajo con sus permisos (formato Shield "Accion:Modelo").
 *
 *  administrador → todo el catálogo, precios, márgenes, promociones, rutas, pedidos, facturación (CAI), compras e inventario de todas las bodegas, reportes y KPIs de todas, comisiones (grupos, metas, cierre y periodo de pago), usuarios y los registros de actividad.
 *  bodega        → crea productos (para su bodega), actualiza precios, ve historial, arma las rutas y las promociones de su bodega, valida e imprime (factura), registra compras, ajusta la existencia, saca los reportes y KPIs de su bodega, ve las comisiones de sus vendedores y les pone metas. No ve CAI y datos fiscales ni los registros de actividad (2026-12-03).
 *  vendedor      → ve las promociones vigentes, maneja los clientes de sus rutas, su preventa (ahí ve los precios) y sus metas. No ve Productos y precios ni los registros de actividad (2026-12-03).
 *
 * Ojo: al correrlo de nuevo, los permisos de estos tres roles vuelven a
 * estos valores. Los cambios finos se hacen después desde Roles en el panel.
 */
class RolesSistemaSeeder extends Seeder
{
    private const TODO = ['viewAny', 'view', 'create', 'update', 'delete', 'restore', 'forceDelete', 'forceDeleteAny', 'restoreAny', 'replicate', 'reorder'];

    /** Páginas de reportes (Shield: "View:Pagina"). Cada quien ve lo de su alcance. */
    private const REPORTES = ['View:ReporteVentas', 'View:ReporteCompras', 'View:ReporteInventario', 'View:KpisVentas'];

    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $roles = [
            Rol::Administrador->value => [
                ...$this->permisos('Bodega', self::TODO),
                ...$this->permisos('Ruta', ['viewAny', 'view', 'create', 'update', 'delete']),
                ...$this->permisos('Proveedor', self::TODO),
                ...$this->permisos('Categoria', ['viewAny', 'view', 'create', 'update', 'delete']),
                ...$this->permisos('UnidadMedida', ['viewAny', 'view', 'create', 'update']),
                ...$this->permisos('Producto', [...self::TODO, 'ajustarExistencia']),
                ...$this->permisos('CambioPrecio', ['viewAny', 'view']),
                ...$this->permisos('Compra', ['viewAny', 'view', 'create']),
                ...$this->permisos('Cliente', self::TODO),
                ...$this->permisos('Pedido', ['viewAny', 'view', 'create', 'update', 'delete', 'validar']),
                ...$this->permisos('Promocion', ['viewAny', 'view', 'create', 'update', 'delete']),
                ...$this->permisos('User', ['viewAny', 'view', 'create', 'update']),
                ...$this->permisos('Cai', ['viewAny', 'view', 'create', 'update', 'delete']),
                ...$this->permisos('Factura', ['viewAny', 'view']),
                ...$this->permisos('Devolucion', ['viewAny', 'view', 'create']),
                // La lista de motivos de devolución (bodega solo los escoge al registrar).
                ...$this->permisos('MotivoDevolucion', ['viewAny', 'view', 'create', 'update']),
                ...self::REPORTES,
                ...$this->permisos('ComisionGrupo', ['viewAny', 'view', 'create', 'update', 'delete', 'escalaBodega']),
                ...$this->permisos('ComisionMeta', ['viewAny', 'view', 'create', 'update', 'delete']),
                'View:Comisiones',
                'Cerrar:Comisiones',
                'Configurar:Comisiones',
                // Registros de actividad: solo administración.
                ...$this->permisos('Activity', ['viewAny', 'view']),
            ],
            Rol::Bodega->value => [
                // Crea el producto que no está: queda a la venta solo en su bodega (2026-12-29).
                ...$this->permisos('Producto', ['viewAny', 'view', 'create', 'update', 'ajustarExistencia']),
                ...$this->permisos('Compra', ['viewAny', 'view', 'create']),
                // Crea el proveedor que no está, desde la compra (2026-12-08).
                ...$this->permisos('Proveedor', ['viewAny', 'view', 'create']),
                ...$this->permisos('Categoria', ['viewAny', 'view']),
                ...$this->permisos('CambioPrecio', ['viewAny', 'view']),
                ...$this->permisos('Cliente', ['viewAny', 'view', 'create', 'update']),
                ...$this->permisos('Pedido', ['viewAny', 'view', 'create', 'update', 'delete', 'validar']),
                // Ve las promociones de su bodega; las ponen administración y el rol Promociones (2026-12-16).
                ...$this->permisos('Promocion', ['viewAny', 'view']),
                ...$this->permisos('Ruta', ['viewAny', 'view', 'create', 'update', 'delete']),
                ...$this->permisos('Factura', ['viewAny', 'view']),
                ...$this->permisos('Devolucion', ['viewAny', 'view', 'create']),
                ...self::REPORTES,
                // Ve los grupos y pone los montos de su bodega.
                ...$this->permisos('ComisionGrupo', ['viewAny', 'view', 'escalaBodega']),
                ...$this->permisos('ComisionMeta', ['viewAny', 'view', 'create', 'update', 'delete']),
                'View:Comisiones',
            ],
            // Pone las promociones y los planes del proveedor de todas las bodegas (2026-12-16).
            Rol::Promociones->value => [
                ...$this->permisos('Promocion', ['viewAny', 'view', 'create', 'update', 'delete']),
            ],
            // La factura mensual de servicios a Jaremar (2026-12-30): ni administración la ve.
            Rol::FacturasJaremar->value => [
                ...$this->permisos('FacturaServicio', ['viewAny', 'view', 'create', 'update']),
            ],
            Rol::Vendedor->value => [
                ...$this->permisos('Cliente', ['viewAny', 'view', 'create', 'update']),
                ...$this->permisos('Pedido', ['viewAny', 'view', 'create', 'update', 'delete']),
                ...$this->permisos('Promocion', ['viewAny', 'view']),
                'View:MisMetas',
            ],
        ];

        foreach ($roles as $nombre => $permisos) {
            foreach ($permisos as $permiso) {
                Permission::findOrCreate($permiso, 'web');
            }

            Role::findOrCreate($nombre, 'web')->syncPermissions($permisos);
        }

        // El super admin se queda con TODOS los permisos, incluidos los nuevos.
        Role::findOrCreate(Utils::getSuperAdminName(), 'web')->syncPermissions(Permission::all());

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->command?->info('✓ Roles: '.implode(', ', array_keys($roles)));
    }

    /**
     * @param list<string> $acciones
     *
     * @return list<string>
     */
    private function permisos(string $modelo, array $acciones): array
    {
        return array_map(fn (string $accion): string => ucfirst($accion).':'.$modelo, $acciones);
    }
}
