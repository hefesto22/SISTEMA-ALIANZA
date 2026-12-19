<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\Proveedor;
use App\Models\Ruta;
use Database\Seeders\Demo\LimpiarMovimientos;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Deja la base sin nada de prueba para empezar con los datos de verdad
 * (alianza, 2026-12-01, pedido del cliente): borra la operación (lo mismo
 * que Database\Seeders\Demo\LimpiarMovimientos: pedidos, facturas,
 * devoluciones, compras, kárdex, existencias, manifiestos, liquidaciones,
 * cierres de comisiones y bitácora), los abonos, las promociones y sus
 * planes, el catálogo (proveedores, categorías, productos, presentaciones,
 * precios de cada bodega e historial de precios), los clientes y las rutas. La numeración vuelve a
 * empezar en 1 y las bodegas quedan sin stock infinito: todo con stock 0.
 *
 * No toca usuarios, bodegas, configuración, datos fiscales, CAI ni grupos
 * de comisión (sí sus productos: se van con el catálogo). No corre en producción ni si hay documentos o CAI activos
 * del SAR. Enseña qué va a borrar y pregunta antes.
 *
 *   php artisan datos:empezar-de-cero
 */
class EmpezarDeCero extends Command
{
    /**
     * Además de la operación (van en el mismo TRUNCATE: se apuntan entre sí).
     * Los proveedores van aparte (borrarProveedores()).
     */
    public const TABLAS = [
        'abonos',
        'promocion_bodega',
        'promocion_condiciones',
        'promocion_topes',
        'promociones',
        'planes_promocion',
        'cambios_precio',
        'precios_bodega',
        'producto_bodega',
        'comision_grupo_productos',
        'producto_proveedor',
        'presentaciones',
        'productos',
        'categorias',
        'ruta_municipio',
        'ruta_vendedor',
        'rutas',
        'clientes',
    ];

    protected $signature = 'datos:empezar-de-cero
                            {--force : No pregunta antes de borrar}';

    protected $description = 'Borra lo de prueba (operación, catálogo, clientes y rutas) y deja todo con stock 0. No corre en producción.';

    public function handle(LimpiarMovimientos $limpiar): int
    {
        if (app()->isProduction()) {
            $this->error('Esto es producción: aquí no se borran los datos.');

            return self::FAILURE;
        }

        $impedimento = $limpiar->impedimento();

        if ($impedimento !== null) {
            $this->error($impedimento);

            return self::FAILURE;
        }

        $resumen = $limpiar->resumen() + [
            'Proveedores' => Proveedor::query()->count(),
            'Productos'   => Producto::query()->count(),
            'Promociones' => Promocion::query()->count(),
            'Clientes'    => Cliente::query()->count(),
            'Rutas'       => Ruta::query()->count(),
        ];

        $this->table(['Se borra', 'Cuántos'], array_map(
            fn (string $que, int $cuantos): array => [$que, number_format($cuantos)],
            array_keys($resumen),
            array_values($resumen),
        ));
        $this->line('Se quedan los usuarios, las bodegas, la configuración, los datos fiscales, los CAI y los grupos de comisión.');

        if (! $this->option('force') && ! $this->confirm('¿Borrar todo eso? No se puede deshacer.', false)) {
            $this->info('No se borró nada.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($limpiar): void {
            $limpiar->ejecutar(self::TABLAS);
            self::borrarProveedores();
            Bodega::query()->where('stock_infinito', true)->update(['stock_infinito' => false]);
        });

        $this->info('✓ Listo: sin operación, sin catálogo, sin clientes ni rutas, y todo con stock 0 (sin stock infinito).');

        return self::SUCCESS;
    }

    /**
     * Los proveedores no caben en el TRUNCATE: los usuarios, que se quedan,
     * los apuntan (users.descuento_proveedor_id, desde el 2026-12-18) y
     * PostgreSQL no deja vaciar con TRUNCATE una tabla a la que apunta otra
     * que no se vacía. Se borran con DELETE (al usuario se le queda el
     * descuento en todo, como dice su llave) y su numeración vuelve a 1.
     */
    private static function borrarProveedores(): void
    {
        DB::table('proveedores')->delete();
        DB::statement("SELECT setval(pg_get_serial_sequence('proveedores', 'id'), 1, false)");
    }
}
