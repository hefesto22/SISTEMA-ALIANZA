<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\CorregirPedido;
use App\Domain\Pedidos\PreventasConStockInfinito;
use App\Domain\Promociones\GuardarPlanPromocion;
use App\Enums\EstadoPedido;
use App\Filament\Resources\PlanesPromocion\Schemas\PlanPromocionForm;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\PlanPromocion;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * El mismo producto con otro código (2026-12-19, pedido del cliente: la
 * Raptor 500 ml del sistema anterior es la 28001095 y aquí se vende la
 * 28001247): a cada línea de los planes vigentes que trae {tiene} se le
 * agrega {agregar}, que cuenta aparte y regala de sí mismo como la línea.
 *
 * Después le pone la bonificación a lo que ya se levantó:
 *  - los pedidos validados sin imprimir que la cumplen se corrigen sin
 *    cambiar cantidades (CorregirPedido: entra el regalo y sale de la bodega);
 *  - las preventas pendientes con stock infinito (PreventasConStockInfinito::delPlan);
 *  - los impresos que la cumplen solo se dicen: corregirlos anula su factura.
 *
 *   sudo -u app_x php artisan promociones:agregar-producto 28001095 28001247
 */
class AgregarProductoAPromocionCommand extends Command
{
    protected $signature = 'promociones:agregar-producto {tiene : Código del producto que ya trae la línea} {agregar : Código del producto que se le agrega (el mismo con otro código)}';

    protected $description = 'Agrega un producto a las líneas de los planes vigentes que traen otro y les pone la bonificación a los pedidos que ya la cumplen.';

    public function handle(GuardarPlanPromocion $guardar, PreventasConStockInfinito $preventas, CorregirPedido $corregir): int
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

        $this->line("Ya está: {$tiene->codigo} {$tiene->descripcion} (caja de ".self::caja($tiene).').');
        $this->line("Se agrega: {$agregar->codigo} {$agregar->descripcion} (caja de ".self::caja($agregar).').');

        /** @var Collection<int, Promocion> $lineas */
        $lineas = Promocion::query()
            ->vigentes()
            ->whereNotNull('plan_id')
            ->whereHas('condiciones', fn (Builder $q): Builder => $q->where('producto_id', $tiene->id))
            ->whereDoesntHave('condiciones', fn (Builder $q): Builder => $q->where('producto_id', $agregar->id))
            ->orderBy('id')
            ->get();

        foreach ($lineas->groupBy('plan_id') as $planId => $suyas) {
            $plan = PlanPromocion::query()->findOrFail($planId);
            $ids = array_values(array_map(intval(...), $suyas->pluck('id')->all()));
            $form = PlanPromocionForm::llenar($plan, $plan->attributesToArray());

            foreach ($form['lineas'] as $i => $fila) {
                if (in_array($fila['id'], $ids, true)) {
                    $form['lineas'][$i]['productos'][] = $agregar->id;
                }
            }

            try {
                $guardar->ejecutar($plan, PlanPromocionForm::datos($form), $usuario);
            } catch (ReglaNegocioException $e) {
                $this->error("{$plan->nombre}: {$e->getMessage()}");

                return self::FAILURE;
            }

            $this->info("{$plan->nombre}: {$agregar->codigo} entra a ".(count($ids) === 1 ? '1 línea' : count($ids).' líneas').' ('.implode(', ', $suyas->pluck('codigo')->all()).').');
        }

        // Todas las líneas que ya lo traen (las de ahora y las de una corrida anterior).
        /** @var Collection<int, Promocion> $conEl */
        $conEl = Promocion::query()
            ->vigentes()
            ->whereNotNull('plan_id')
            ->whereHas('condiciones', fn (Builder $q): Builder => $q->where('producto_id', $agregar->id))
            ->get();

        if ($conEl->isEmpty()) {
            $this->warn("Ningún plan vigente trae {$tiene->codigo}: no se cambió nada.");

            return self::SUCCESS;
        }

        $compra = (int) $conEl->min('compra_unidades');
        $promos = array_values(array_map(intval(...), $conEl->pluck('id')->all()));

        // Validados sin imprimir: se corrigen sin cambiar cantidades.
        $corregidos = [];

        foreach ($this->sinElRegalo(EstadoPedido::PorImprimir, $agregar, $promos, $compra) as $pedido) {
            try {
                $corregir->ejecutar($pedido, [], $usuario, "BONIFICACIÓN DE LA PROMOCIÓN: {$agregar->codigo} ES EL MISMO {$tiene->codigo}");
                $corregidos[] = (string) $pedido->numero;
            } catch (ReglaNegocioException) {
                continue;
            }
        }

        $this->info($corregidos === []
            ? 'Ningún pedido validado sin imprimir cumple.'
            : 'Validados sin imprimir: se les agregó la bonificación a '.count($corregidos).': '.PreventasConStockInfinito::nombrar($corregidos).'.');

        // Preventas pendientes.
        $cambiaron = [];

        foreach (PlanPromocion::query()->whereKey($conEl->pluck('plan_id')->unique()->all())->get() as $plan) {
            $cambiaron = [...$cambiaron, ...$preventas->delPlan($plan, $usuario)];
        }

        $this->info($cambiaron === []
            ? 'Ninguna preventa pendiente con stock infinito cambió.'
            : 'Preventas pendientes: se les agregó la bonificación a '.count($cambiaron).': '.PreventasConStockInfinito::nombrar($cambiaron).'.');

        // Impresos: solo se dicen.
        $impresos = $this->sinElRegalo(EstadoPedido::Impreso, $agregar, $promos, $compra);

        if ($impresos->isNotEmpty()) {
            $this->warn('Impresos que cumplen y no llevan el regalo (corregirlos anula su factura y sale otra; solo el día en que se imprimieron):');

            foreach ($impresos as $pedido) {
                $this->line("  {$pedido->numero} · {$pedido->cliente->nombre} · ".number_format(self::unidades($pedido, $agregar)).' UN');
            }
        }

        return self::SUCCESS;
    }

    /**
     * Los pedidos en ese estado que llevan al menos $compra unidades de
     * $producto y no traen regalo de esas promociones, del más viejo al más nuevo.
     *
     * @param list<int> $promos
     *
     * @return Collection<int, Pedido>
     */
    private function sinElRegalo(EstadoPedido $estado, Producto $producto, array $promos, int $compra): Collection
    {
        return Pedido::query()
            ->where('estado', $estado)
            ->whereHas('items', fn (Builder $q): Builder => $q->where('bonificacion', false)->where('producto_id', $producto->id))
            ->whereDoesntHave('items', fn (Builder $q): Builder => $q->where('bonificacion', true)->whereIn('promocion_id', $promos))
            ->with(['items', 'cliente:id,nombre'])
            ->orderBy('fecha')
            ->orderBy('id')
            ->get()
            ->filter(fn (Pedido $pedido): bool => self::unidades($pedido, $producto) >= $compra)
            ->values();
    }

    private static function unidades(Pedido $pedido, Producto $producto): int
    {
        return (int) $pedido->items
            ->filter(fn (PedidoItem $item): bool => ! $item->bonificacion && $item->producto_id === $producto->id)
            ->sum(fn (PedidoItem $item): int => $item->unidades());
    }

    private static function caja(Producto $producto): int
    {
        return (int) $producto->presentaciones()->where('activo', true)->max('contenido');
    }
}
