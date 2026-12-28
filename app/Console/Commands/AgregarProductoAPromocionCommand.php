<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\PreventasConStockInfinito;
use App\Domain\Promociones\BonificacionEnPedidos;
use App\Domain\Promociones\GuardarPlanPromocion;
use App\Filament\Resources\PlanesPromocion\Schemas\PlanPromocionForm;
use App\Models\PlanPromocion;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Un producto más en una línea del proveedor, a pedido del cliente:
 *  - 2026-12-19: la Raptor 500 ml del sistema anterior es la 28001095 y
 *    aquí se vende la 28001247 (el mismo con otro código);
 *  - 2026-12-21: el 18+1 del néctar 330 ml FCA (manzana y melocotón, se
 *    mezclan) también vale para la pera 28000251;
 *  - 2026-12-28: la del melocotón lata 320 ml también vale para manzana,
 *    pera y piña lata 320, mezclados (--mezclar).
 *
 * Con --mezclar, las líneas que traen {tiene} quedan además con «Se pueden
 * mezclar» (aunque ya trajeran {agregar}), y se ponen al día los pedidos de
 * los dos productos. Las promociones vigentes que traen {tiene} y no son de
 * un plan no se tocan: se dicen, para cambiarlas en Promociones.
 *
 * A cada línea de los planes vigentes que trae {tiene} se le agrega
 * {agregar}, con las reglas de la línea (si se mezclan, se junta con los
 * demás para completar). Después le pone la bonificación a lo que ya se
 * levantó y la cumple con el producto nuevo (BonificacionEnPedidos):
 * validados sin imprimir y preventas pendientes; los impresos solo se
 * dicen.
 *
 *   sudo -u app_x php artisan promociones:agregar-producto 28000249 28000251
 */
class AgregarProductoAPromocionCommand extends Command
{
    protected $signature = 'promociones:agregar-producto {tiene : Código de un producto que ya trae la línea} {agregar : Código del producto que se le agrega} {--mezclar : Que los productos de la línea se puedan mezclar para completar}';

    protected $description = 'Agrega un producto a las líneas de los planes vigentes que traen otro y les pone la bonificación a los pedidos que ya la cumplen.';

    public function handle(GuardarPlanPromocion $guardar, BonificacionEnPedidos $bonificacion): int
    {
        $codigoTiene = is_string($this->argument('tiene')) ? $this->argument('tiene') : '';
        $codigoAgregar = is_string($this->argument('agregar')) ? $this->argument('agregar') : '';
        $usuario = User::query()->where('is_active', true)->orderBy('id')->get()->first(fn (User $u): bool => $u->veTodasLasBodegas() && $u->poneLasPromociones());
        $tiene = Producto::query()->where('codigo', $codigoTiene)->first();
        $agregar = Producto::query()->where('codigo', $codigoAgregar)->first();

        if (! $usuario instanceof User || ! $tiene instanceof Producto || ! $agregar instanceof Producto) {
            $this->error("Hace falta un usuario activo de administración y los dos productos en el catálogo ({$codigoTiene} y {$codigoAgregar}).");

            return self::FAILURE;
        }

        $mezclar = (bool) $this->option('mezclar');

        $this->line("Ya está: {$tiene->codigo} {$tiene->descripcion} (caja de ".self::caja($tiene).').');
        $this->line("Se agrega: {$agregar->codigo} {$agregar->descripcion} (caja de ".self::caja($agregar).').'.($mezclar ? ' Se pueden mezclar.' : ''));

        // Las que no son de un plan no se tocan aquí: se dicen.
        foreach (Promocion::query()->vigentes()->whereNull('plan_id')->whereHas('condiciones', fn (Builder $q): Builder => $q->where('producto_id', $tiene->id))->orderBy('id')->get() as $suelta) {
            $this->warn("{$suelta->codigo} no es de un plan: cámbiela en Promociones ({$suelta->resumen()}).");
        }

        /** @var Collection<int, Promocion> $lineas */
        $lineas = Promocion::query()
            ->vigentes()
            ->whereNotNull('plan_id')
            ->whereHas('condiciones', fn (Builder $q): Builder => $q->where('producto_id', $tiene->id))
            ->where(fn (Builder $q): Builder => $q
                ->whereDoesntHave('condiciones', fn (Builder $c): Builder => $c->where('producto_id', $agregar->id))
                ->when($mezclar, fn (Builder $o): Builder => $o->orWhere('se_mezclan', false)))
            ->orderBy('id')
            ->get();

        foreach ($lineas->groupBy('plan_id') as $planId => $suyas) {
            $plan = PlanPromocion::query()->findOrFail($planId);
            $ids = array_values(array_map(intval(...), $suyas->pluck('id')->all()));
            $form = PlanPromocionForm::llenar($plan, $plan->attributesToArray());

            foreach ($form['lineas'] as $i => $fila) {
                if (in_array($fila['id'], $ids, true)) {
                    if (! in_array($agregar->id, $fila['productos'], true)) {
                        $form['lineas'][$i]['productos'][] = $agregar->id;
                    }

                    if ($mezclar) {
                        $form['lineas'][$i]['mezclar'] = true;
                    }
                }
            }

            try {
                $guardar->ejecutar($plan, PlanPromocionForm::datos($form), $usuario);
            } catch (ReglaNegocioException $e) {
                $this->error("{$plan->nombre}: {$e->getMessage()}");

                return self::FAILURE;
            }

            $this->info("{$plan->nombre}: {$agregar->codigo} entra a ".(count($ids) === 1 ? '1 línea' : count($ids).' líneas').' ('.implode(', ', $suyas->pluck('codigo')->all()).')'.($mezclar ? ', se pueden mezclar' : '').'.');

            foreach (Promocion::query()->whereKey($ids)->orderBy('id')->get() as $linea) {
                $this->line("  {$linea->codigo}: {$linea->resumen()}");
            }
        }

        // Las líneas que ya lo traen (las de ahora y las de una corrida anterior).
        $conEl = Promocion::query()
            ->vigentes()
            ->whereNotNull('plan_id')
            ->whereHas('condiciones', fn (Builder $q): Builder => $q->where('producto_id', $agregar->id))
            ->exists();

        if (! $conEl) {
            $this->warn("Ningún plan vigente trae {$tiene->codigo}: no se cambió nada.");

            return self::SUCCESS;
        }

        // Al mezclar, también cambian los pedidos que solo traen el que ya estaba.
        $resultado = $bonificacion->aplicar($mezclar ? [$agregar->id, $tiene->id] : [$agregar->id], $usuario, "BONIFICACIÓN DE LA PROMOCIÓN: {$agregar->codigo} ENTRA CON {$tiene->codigo}".($mezclar ? ' (SE MEZCLAN)' : ''));

        $this->info($resultado['validados'] === []
            ? 'Ningún pedido validado sin imprimir cambió.'
            : 'Validados sin imprimir: se les agregó la bonificación a '.count($resultado['validados']).': '.PreventasConStockInfinito::nombrar($resultado['validados']).'.');

        $this->info($resultado['pendientes'] === []
            ? 'Ninguna preventa pendiente cambió.'
            : 'Preventas pendientes: se les agregó la bonificación a '.count($resultado['pendientes']).': '.PreventasConStockInfinito::nombrar($resultado['pendientes']).'.');

        if ($resultado['impresos']->isNotEmpty()) {
            $this->warn('Impresos que cumplen y no llevan el regalo (corregirlos anula su factura y sale otra; solo el día en que se imprimieron):');

            foreach ($resultado['impresos'] as $pedido) {
                $this->line("  {$pedido->numero} · {$pedido->cliente->nombre} · ".number_format(BonificacionEnPedidos::unidades($pedido, [$agregar->id])).' UN');
            }
        }

        return self::SUCCESS;
    }

    private static function caja(Producto $producto): int
    {
        return (int) $producto->presentaciones()->where('activo', true)->max('contenido');
    }
}
