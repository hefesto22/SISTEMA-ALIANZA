<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\CorregirPedido;
use App\Domain\Pedidos\PreventasConStockInfinito;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Promociones\GuardarPlanPromocion;
use App\Enums\AccionBitacora;
use App\Enums\EstadoPedido;
use App\Filament\Resources\PlanesPromocion\Schemas\PlanPromocionForm;
use App\Models\Bitacora;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\PlanPromocion;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Un producto más en una línea del proveedor, a pedido del cliente:
 *  - 2026-12-19: la Raptor 500 ml del sistema anterior es la 28001095 y
 *    aquí se vende la 28001247 (el mismo con otro código);
 *  - 2026-12-21: el 18+1 del néctar 330 ml FCA (manzana y melocotón, se
 *    mezclan) también vale para la pera 28000251.
 *
 * A cada línea de los planes vigentes que trae {tiene} se le agrega
 * {agregar}, con las reglas de la línea (si se mezclan, se junta con los
 * demás para completar). Después le pone la bonificación a lo que ya se
 * levantó y la cumple con el producto nuevo:
 *  - los pedidos validados sin imprimir se corrigen sin cambiar cantidades
 *    (CorregirPedido: entra el regalo y sale de la bodega);
 *  - las preventas pendientes, con stock infinito o sin él, se vuelven a
 *    calcular como al validarlas (queda en la bitácora del manifiesto);
 *  - los impresos solo se dicen: corregirlos anula su factura.
 * Del más viejo al más nuevo y hasta el tope de cada bodega.
 *
 *   sudo -u app_x php artisan promociones:agregar-producto 28000249 28000251
 */
class AgregarProductoAPromocionCommand extends Command
{
    protected $signature = 'promociones:agregar-producto {tiene : Código de un producto que ya trae la línea} {agregar : Código del producto que se le agrega}';

    protected $description = 'Agrega un producto a las líneas de los planes vigentes que traen otro y les pone la bonificación a los pedidos que ya la cumplen.';

    public function handle(GuardarPlanPromocion $guardar, CorregirPedido $corregir, RecalcularPedido $recalcular): int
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

        $motivo = "BONIFICACIÓN DE LA PROMOCIÓN: {$agregar->codigo} ENTRA CON {$tiene->codigo}";

        // Validados sin imprimir: se corrigen sin cambiar cantidades. Si la
        // bonificación no cambia, CorregirPedido no deja nada.
        $corregidos = [];

        foreach ($this->conElProducto(EstadoPedido::PorImprimir, $agregar) as $pedido) {
            try {
                $corregir->ejecutar($pedido, [], $usuario, $motivo);
                $corregidos[] = (string) $pedido->numero;
            } catch (ReglaNegocioException) {
                continue;
            }
        }

        $this->info($corregidos === []
            ? 'Ningún pedido validado sin imprimir cambió.'
            : 'Validados sin imprimir: se les agregó la bonificación a '.count($corregidos).': '.PreventasConStockInfinito::nombrar($corregidos).'.');

        // Preventas pendientes: se vuelven a calcular como al validarlas.
        $cambiaron = [];

        foreach ($this->conElProducto(EstadoPedido::Pendiente, $agregar) as $pedido) {
            $antes = $pedido->total;
            $regalosAntes = self::regalos($pedido);

            try {
                $recalcular->ejecutar($pedido, preciosVigentes: false, respetarPromocionesDelPedido: true);
            } catch (ReglaNegocioException) {
                continue;
            }

            $pedido->refresh();

            if (self::regalos($pedido) === $regalosAntes) {
                continue;
            }

            Bitacora::anotar($pedido->manifiesto_id, AccionBitacora::Cambio, Bitacora::delPedido($pedido).' · '.$motivo.' · '.lempiras($antes).' → '.lempiras($pedido->total), $usuario, $pedido->id);
            $cambiaron[] = $pedido->numero ?? '#'.$pedido->id;
        }

        $this->info($cambiaron === []
            ? 'Ninguna preventa pendiente cambió.'
            : 'Preventas pendientes: se les agregó la bonificación a '.count($cambiaron).': '.PreventasConStockInfinito::nombrar($cambiaron).'.');

        // Impresos: solo se dicen.
        $impresos = $this->conElProducto(EstadoPedido::Impreso, $agregar)
            ->filter(fn (Pedido $pedido): bool => self::cambiariaElRegalo($pedido, $recalcular))
            ->values();

        if ($impresos->isNotEmpty()) {
            $this->warn('Impresos que cumplen y no llevan el regalo (corregirlos anula su factura y sale otra; solo el día en que se imprimieron):');

            foreach ($impresos as $pedido) {
                $pedido->load('items');
                $this->line("  {$pedido->numero} · {$pedido->cliente->nombre} · ".number_format(self::unidades($pedido, $agregar)).' UN');
            }
        }

        return self::SUCCESS;
    }

    /**
     * Los pedidos en ese estado que llevan $producto (de lo que se cobra),
     * del más viejo al más nuevo.
     *
     * @return Collection<int, Pedido>
     */
    private function conElProducto(EstadoPedido $estado, Producto $producto): Collection
    {
        return Pedido::query()
            ->where('estado', $estado)
            ->whereHas('items', fn (Builder $q): Builder => $q->where('bonificacion', false)->where('producto_id', $producto->id))
            ->with('cliente:id,nombre')
            ->orderBy('fecha')
            ->orderBy('id')
            ->get();
    }

    /**
     * Si al volver a calcular el pedido cambiaría lo que se regala (se
     * calcula y se deshace: el pedido queda como estaba).
     */
    private static function cambiariaElRegalo(Pedido $pedido, RecalcularPedido $recalcular): bool
    {
        $antes = self::regalos($pedido);

        DB::beginTransaction();

        try {
            $recalcular->ejecutar($pedido, preciosVigentes: false, respetarPromocionesDelPedido: true);

            return self::regalos($pedido) !== $antes;
        } catch (ReglaNegocioException) {
            return false;
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Lo que se regala en el pedido: [presentación => cuántas].
     *
     * @return array<int, int>
     */
    private static function regalos(Pedido $pedido): array
    {
        $regalos = [];

        foreach (PedidoItem::query()->where('pedido_id', $pedido->id)->where('bonificacion', true)->get() as $item) {
            $regalos[$item->presentacion_id] = ($regalos[$item->presentacion_id] ?? 0) + $item->cantidadFacturable();
        }

        ksort($regalos);

        return $regalos;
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
