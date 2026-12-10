<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Abono;
use App\Models\PlanPromocion;
use App\Models\Promocion;
use Database\Seeders\Demo\LimpiarMovimientos;
use Illuminate\Console\Command;

/**
 * Deja la base como nueva para empezar a trabajar de verdad (alianza,
 * 2026-12-10, pedido del cliente: "solo con los productos, sin pedidos ni
 * nada, solo con los clientes y lo necesario"). Borra la operación (lo
 * mismo que Database\Seeders\Demo\LimpiarMovimientos: pedidos, facturas,
 * devoluciones, compras, kárdex y existencias, manifiestos, cargas y
 * liquidaciones, cierres de comisiones y bitácora), los abonos y las
 * notificaciones. La numeración vuelve a empezar en 1 (también la de los
 * CAI de prueba) y todo queda con existencia 0; las bodegas con stock
 * infinito lo conservan.
 *
 * Se quedan el catálogo con sus precios (también los de cada bodega y qué
 * se vende en cada una), los clientes, las rutas, los usuarios, las
 * bodegas, la configuración, los datos fiscales, los CAI, los grupos de
 * comisión y las metas. Las promociones y los planes de proveedores
 * también, salvo con --promociones.
 *
 * No corre en producción ni si hay facturas o notas de crédito de un CAI
 * del SAR. Enseña qué va a borrar y pregunta antes.
 *
 *   php artisan datos:limpiar-operacion
 *   php artisan datos:limpiar-operacion --promociones
 */
class LimpiarOperacion extends Command
{
    /** Además de la operación (van en el mismo TRUNCATE). */
    public const TABLAS = ['abonos', 'notifications'];

    /** Con --promociones. */
    public const PROMOCIONES = ['promocion_bodega', 'promocion_condiciones', 'promocion_topes', 'promociones', 'planes_promocion'];

    protected $signature = 'datos:limpiar-operacion
                            {--promociones : Borra también las promociones y los planes de proveedores}
                            {--force : No pregunta antes de borrar}';

    protected $description = 'Borra la operación (pedidos, facturas, kárdex, existencias…) y deja el catálogo, los precios, los clientes y las rutas. No corre en producción.';

    public function handle(LimpiarMovimientos $limpiar): int
    {
        if (app()->isProduction()) {
            $this->error('Esto es producción: aquí no se borran los datos.');

            return self::FAILURE;
        }

        $documentos = $limpiar->documentosDelSar();

        if ($documentos !== null) {
            $this->error($documentos.': esos no se borran.');

            return self::FAILURE;
        }

        $promociones = (bool) $this->option('promociones');
        $resumen = $limpiar->resumen() + ['Abonos' => Abono::query()->count()];

        if ($promociones) {
            $resumen += [
                'Promociones'           => Promocion::query()->count(),
                'Planes de proveedores' => PlanPromocion::query()->count(),
            ];
        }

        $this->table(['Se borra', 'Cuántos'], array_map(
            fn (string $que, int $cuantos): array => [$que, number_format($cuantos)],
            array_keys($resumen),
            array_values($resumen),
        ));
        $this->line('Todo queda con existencia 0. Se quedan el catálogo con sus precios, los clientes, las rutas, los usuarios, las bodegas, la configuración, los datos fiscales, los CAI y los grupos de comisión'
            .($promociones ? '.' : ', y las promociones y los planes de proveedores (con --promociones se borran).'));

        if (! $this->option('force') && ! $this->confirm('¿Borrar la operación? No se puede deshacer.', false)) {
            $this->info('No se borró nada.');

            return self::SUCCESS;
        }

        $limpiar->ejecutar([...self::TABLAS, ...($promociones ? self::PROMOCIONES : [])], prenderPrueba: false);

        $this->info('✓ Listo: sin pedidos, facturas, devoluciones, compras ni kárdex, y todo con existencia 0'.($promociones ? ', sin promociones.' : '.'));

        return self::SUCCESS;
    }
}
