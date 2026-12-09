<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Creditos\CuentaDelCliente;
use App\Domain\Inventario\Disponible;
use App\Domain\Inventario\ModoInventario;
use App\Domain\Pedidos\RecalcularPedido;
use App\Domain\Precios\PreciosDeBodega;
use App\Enums\EstadoPedido;
use App\Enums\Rol;
use App\Models\Bodega;
use App\Models\Cliente;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Preventas de demostración de hoy, para enseñar o grabar cómo se trabaja
 * (2026-12-08, pedido del cliente: "súbeme tres preventas del día de hoy,
 * es para grabar un video").
 *
 * Crea N pedidos pendientes de hoy en una bodega, como si cada vendedor los
 * hubiera levantado desde el teléfono: cada uno de un vendedor de ruta de la
 * bodega (uno distinto por pedido mientras haya), a un cliente activo de
 * los municipios de sus rutas que no deba nada, con 3 a 5 productos que se
 * venden en la bodega, en su caja más grande y alguno también en sueltas.
 * Las cantidades caben en lo disponible (lo que hay menos lo apartado en
 * otros pedidos), salvo los de stock infinito. Entran al manifiesto del día
 * con los precios de hoy y las promociones (RecalcularPedido). No corre en
 * producción.
 *
 * Con --dias, de días atrás (2026-12-09, "agrega otros dos manifiestos para
 * verificar cómo se vería"): entran al manifiesto de ese día, con la hora de
 * la mañana de ese día. Si ese día ya tiene un manifiesto con pedidos
 * validados o impresos, no se mezclan: se pide otro día.
 *
 *   php artisan demo:preventas                          3 en COP (Santa Rosa de Copán)
 *   php artisan demo:preventas --bodega=OCO --cantidad=5
 *   php artisan demo:preventas --dias=1                 3 de ayer, en el manifiesto de ayer
 */
class PreventasDemo extends Command
{
    protected $signature = 'demo:preventas
                            {--bodega=COP : Código de la bodega (COP es Santa Rosa de Copán; OCO, SB)}
                            {--cantidad=3 : Cuántas preventas (de 1 a 20)}
                            {--dias=0 : De hace cuántos días (0 es hoy, 1 ayer; hasta 30): van al manifiesto de ese día}';

    protected $description = 'Crea preventas de demostración (pendientes) de hoy o de días atrás en una bodega. No corre en producción.';

    /** @var array<int, array<int, int>> lo disponible que queda: [producto_id => [presentacion_id => cantidad]] */
    private array $quedan = [];

    /** @var list<int> los productos sin límite en la bodega */
    private array $sinLimite = [];

    public function handle(RecalcularPedido $recalcular): int
    {
        if (app()->isProduction()) {
            $this->error('Esto es producción: aquí no se crean preventas de demostración.');

            return self::FAILURE;
        }

        // Sin decir otra, Santa Rosa de Copán (COP).
        $opcion = $this->option('bodega');
        $codigo = mb_strtoupper(trim(is_string($opcion) && trim($opcion) !== '' ? $opcion : 'COP'));
        $bodega = Bodega::query()->where('codigo', $codigo)->first();

        if (! $bodega instanceof Bodega) {
            $this->error("No hay una bodega {$codigo}. Las bodegas son: ".implode(', ', Bodega::query()->orderBy('codigo')->pluck('codigo')->all()).'.');

            return self::FAILURE;
        }

        $pedidas = $this->option('cantidad');
        $cantidad = max(1, min(20, is_numeric($pedidas) ? (int) $pedidas : 3));
        $atras = $this->option('dias');
        $dias = max(0, min(30, is_numeric($atras) ? (int) $atras : 0));
        $dia = now()->startOfDay()->subDays($dias);
        $cual = $dias === 0 ? 'de hoy' : 'del '.$dia->format('d/m/Y');

        // Que no se mezclen con los pedidos ya validados o impresos de un manifiesto de ese día.
        $yaHay = Manifiesto::query()
            ->where('bodega_id', $bodega->id)
            ->whereDate('fecha', $dia->toDateString())
            ->whereNull('liquidado_at')
            ->whereHas('pedidos', fn (Builder $pedidos): Builder => $pedidos->where('estado', '!=', EstadoPedido::Pendiente))
            ->value('codigo');

        if (is_string($yaHay)) {
            $this->error("El manifiesto {$cual} ({$yaHay}) ya tiene pedidos validados o impresos: escoja otro día con --dias.");

            return self::FAILURE;
        }

        $vendedores = User::query()
            ->active()
            ->where('bodega_id', $bodega->id)
            ->whereHas('roles', fn (Builder $roles): Builder => $roles->where('name', Rol::Vendedor->value))
            ->whereHas('rutas', fn (Builder $rutas): Builder => $rutas->where('activa', true))
            ->orderBy('codigo')
            ->get()
            ->values();

        if ($vendedores->isEmpty()) {
            $this->error("{$bodega->nombre} no tiene vendedores de ruta activos con una ruta.");

            return self::FAILURE;
        }

        $productos = $this->productos($bodega);

        if (count($productos) < 3) {
            $this->error("En {$bodega->nombre} no hay suficientes productos con precio y existencia para armar las preventas.");

            return self::FAILURE;
        }

        $creados = [];
        $usados = [];

        for ($i = 0; $i < $cantidad; $i++) {
            /** @var User $vendedor */
            $vendedor = $vendedores[$i % $vendedores->count()];
            $cliente = $this->cliente($bodega, $vendedor, $usados);

            if ($cliente === null) {
                $this->warn("{$vendedor->name} no tiene clientes (activos y sin deuda) en los municipios de sus rutas: se salta.");

                continue;
            }

            $lineas = $this->lineas($productos);

            if ($lineas === []) {
                $this->warn('Ya no alcanza lo disponible para otra preventa.');

                break;
            }

            $usados[] = $cliente->id;

            $pedido = DB::transaction(function () use ($bodega, $vendedor, $cliente, $lineas, $recalcular, $dia, $dias): Pedido {
                $pedido = Pedido::query()->create([
                    'bodega_id'   => $bodega->id,
                    'cliente_id'  => $cliente->id,
                    'vendedor_id' => $vendedor->id,
                    'fecha'       => $dia->toDateString(),
                ]);

                // De días atrás: como si se hubiera levantado en la mañana de ese día.
                if ($dias > 0) {
                    $pedido->forceFill(['created_at' => $dia->copy()->setTime(random_int(7, 11), random_int(0, 59))])->saveQuietly();
                }

                foreach ($lineas as $linea) {
                    $pedido->items()->create($linea);
                }

                return $recalcular->ejecutar($pedido, preciosVigentes: true);
            });

            $creados[] = [$pedido->numero, $pedido->manifiesto?->codigo, trim(($vendedor->codigo ?? '').' '.$vendedor->name), $cliente->nombre, $pedido->items()->count(), lempiras($pedido->total)];
        }

        if ($creados === []) {
            $this->error('No se creó ninguna preventa.');

            return self::FAILURE;
        }

        $this->table(['Pedido', 'Manifiesto', 'Vendedor', 'Cliente', 'Líneas', 'Total'], $creados);
        $this->info('✓ '.(count($creados) === 1 ? '1 preventa' : count($creados).' preventas')." {$cual} en {$bodega->nombre}, pendientes de validar.");

        return self::SUCCESS;
    }

    /**
     * Los productos que se pueden pedir en la bodega: activos, que se venden
     * ahí, con alguna presentación con precio; y lo disponible de cada uno.
     *
     * @return list<Producto>
     */
    private function productos(Bodega $bodega): array
    {
        $productos = Producto::query()
            ->activos()
            ->seVendeEn($bodega->id)
            ->with('presentaciones.unidadMedida')
            ->orderBy('id')
            ->get();

        PreciosDeBodega::aProductos($productos, $bodega->id);
        $this->sinLimite = ModoInventario::stockInfinito($bodega->id)
            ? array_values(array_map(intval(...), $productos->modelKeys()))
            : ModoInventario::sinLimite($productos, $bodega->id);
        $this->quedan = Disponible::porPresentacion($bodega->id, $productos->modelKeys());

        return array_values($productos
            ->filter(fn (Producto $producto): bool => $this->vendibles($producto) !== [] && $this->hayAlgo($producto))
            ->all());
    }

    /**
     * Las presentaciones que se venden en la bodega, la más grande primero.
     *
     * @return list<Presentacion>
     */
    private function vendibles(Producto $producto): array
    {
        return array_values($producto->presentaciones
            ->filter(fn (Presentacion $presentacion): bool => $presentacion->activo && $presentacion->precio > 0 && $presentacion->seVendeEnBodega)
            ->sortByDesc('contenido')
            ->all());
    }

    private function hayAlgo(Producto $producto): bool
    {
        if (in_array($producto->id, $this->sinLimite, true)) {
            return true;
        }

        foreach ($this->vendibles($producto) as $presentacion) {
            if (($this->quedan[$producto->id][$presentacion->id] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Un cliente activo de los municipios de las rutas del vendedor, de la
     * bodega, que no deba nada y que no tenga ya otra de estas preventas.
     *
     * @param list<int> $usados
     */
    private function cliente(Bodega $bodega, User $vendedor, array $usados): ?Cliente
    {
        $candidatos = Cliente::query()
            ->visiblePara($vendedor)
            ->where('bodega_id', $bodega->id)
            ->where('activo', true)
            ->whereNotIn('id', $usados)
            ->inRandomOrder()
            ->limit(25)
            ->get();

        foreach ($candidatos as $cliente) {
            if (CuentaDelCliente::impedimento($cliente->id) === null) {
                return $cliente;
            }
        }

        return null;
    }

    /**
     * De 3 a 5 productos al azar: de cada uno, 1 a 3 de su caja más grande
     * (o de la que tenga) y, a veces, unas sueltas. Lo que se toma ya no
     * queda para la siguiente.
     *
     * @param list<Producto> $productos
     *
     * @return list<array{producto_id: int, presentacion_id: int, cantidad: int}>
     */
    private function lineas(array $productos): array
    {
        shuffle($productos);
        $quiere = random_int(3, 5);
        $lineas = [];

        foreach ($productos as $producto) {
            if (count(array_unique(array_column($lineas, 'producto_id'))) >= $quiere) {
                break;
            }

            $vendibles = $this->vendibles($producto);
            $caja = $vendibles[0] ?? null;

            foreach ($vendibles as $indice => $presentacion) {
                $esCaja = $presentacion === $caja;

                // La caja siempre; las sueltas (u otra presentación) una de cada tres veces.
                if (! $esCaja && random_int(1, 3) !== 1) {
                    continue;
                }

                $tomar = $this->tomar($producto, $presentacion, $esCaja ? random_int(1, 3) : random_int(2, 6));

                if ($tomar > 0) {
                    $lineas[] = ['producto_id' => $producto->id, 'presentacion_id' => $presentacion->id, 'cantidad' => $tomar];
                } elseif ($indice === 0 && isset($vendibles[1])) {
                    // Sin cajas disponibles: que la siguiente presentación cuente como la principal.
                    $caja = $vendibles[1];
                }
            }
        }

        return $lineas;
    }

    /**
     * Cuántas se pueden tomar (hasta $quiere) de lo disponible; las aparta.
     */
    private function tomar(Producto $producto, Presentacion $presentacion, int $quiere): int
    {
        if (in_array($producto->id, $this->sinLimite, true)) {
            return $quiere;
        }

        $hay = $this->quedan[$producto->id][$presentacion->id] ?? 0;
        $toma = max(0, min($quiere, $hay));
        $this->quedan[$producto->id][$presentacion->id] = $hay - $toma;

        return $toma;
    }
}
