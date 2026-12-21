<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\PreventasConStockInfinito;
use App\Domain\Promociones\BonificacionEnPedidos;
use App\Domain\Promociones\GuardarPlanPromocion;
use App\Models\PlanPromocion;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Texto;
use Illuminate\Database\Seeder;

/**
 * La promoción de las toallas Saba de SURTIDORA INTERNACIONAL (500004) en
 * las bodegas de hosana (2026-12-21, pedido del cliente: «Clásica 3+1,
 * Nocturna 6+1, Diarios 6+1»). Todo diciembre 2026, sin límite (tope alto,
 * para todas las bodegas juntas). Cada producto cuenta aparte y regala de
 * sí mismo (no se mezclan):
 *  - Clásica (en la lista de Santa Bárbara, «Económica») 3 + 1: con alas
 *    E1030301 y sin alas E1030302;
 *  - Nocturna (Buenas Noches) 6 + 1: con alas E1030202 y sin alas E1030201;
 *  - Diarios (Protector Saba Largo) 6 + 1: E1030703.
 *
 * Después le pone la bonificación a lo ya levantado con esos productos
 * (BonificacionEnPedidos): validados sin imprimir y preventas pendientes;
 * los impresos no se tocan, solo se dicen. Se puede volver a correr: el
 * plan que ya existe no se vuelve a armar, pero sí revisa los pedidos.
 *
 * Uso: php artisan db:seed --class=PromocionesSabaHosanaSeeder --force
 */
class PromocionesSabaHosanaSeeder extends Seeder
{
    public const PLAN = 'SURTIDORA SABA DICIEMBRE 2026';

    /** Sin límite: un tope alto, para todas las bodegas juntas. */
    public const TOPE = 99999;

    /** @var list<array{nombre: string, productos: list<string>, compra: int}> */
    private const LINEAS = [
        ['nombre' => 'Clásica', 'productos' => ['E1030301', 'E1030302'], 'compra' => 3],
        ['nombre' => 'Nocturna', 'productos' => ['E1030202', 'E1030201'], 'compra' => 6],
        ['nombre' => 'Diarios', 'productos' => ['E1030703'], 'compra' => 6],
    ];

    public function run(GuardarPlanPromocion $guardar, BonificacionEnPedidos $bonificacion): void
    {
        $usuario = User::query()->where('is_active', true)->orderBy('id')->get()->first(fn (User $u): bool => $u->veTodasLasBodegas() && $u->poneLasPromociones());
        $proveedor = Proveedor::query()->where('codigo', '500004')->first();

        if (! $usuario instanceof User || ! $proveedor instanceof Proveedor) {
            $this->command?->error('Hace falta un usuario activo de administración y el proveedor 500004 (SURTIDORA INTERNACIONAL).');

            return;
        }

        $codigos = array_merge(...array_column(self::LINEAS, 'productos'));
        $ids = [];

        foreach (Producto::query()->where('proveedor_id', $proveedor->id)->whereIn('codigo', $codigos)->get() as $producto) {
            $ids[(string) $producto->codigo] = $producto->id;
        }

        $faltan = array_values(array_diff($codigos, array_keys($ids)));

        if ($faltan !== []) {
            $this->command?->error('No están en el catálogo de '.$proveedor->nombre.': '.implode(', ', $faltan).'. No se cargó nada.');

            return;
        }

        $plan = PlanPromocion::query()->where('nombre', Texto::mayusculas(self::PLAN))->first();

        if ($plan instanceof PlanPromocion) {
            $this->command?->info("{$plan->nombre}: ya estaba (no se vuelve a armar).");
        } else {
            try {
                $plan = $guardar->ejecutar(null, [
                    'proveedor_id'  => $proveedor->id,
                    'nombre'        => self::PLAN,
                    'vigente_desde' => '2026-12-01',
                    'vigente_hasta' => '2026-12-31',
                    'notas'         => 'Pedido del cliente (21/12/2026): Clásica 3+1, Nocturna 6+1 y Diarios 6+1. Cada producto aparte y regala del mismo. Sin límite, en todas las bodegas.',
                    'lineas'        => array_map(fn (array $linea): array => [
                        'id'        => null,
                        'productos' => array_map(fn (string $codigo): int => $ids[$codigo], $linea['productos']),
                        'compra'    => $linea['compra'],
                        'regala'    => 1,
                        'mezclar'   => false,
                        'regalo_id' => null,
                        'tope'      => self::TOPE,
                    ], self::LINEAS),
                ], $usuario);
            } catch (ReglaNegocioException $e) {
                $this->command?->error(self::PLAN.": {$e->getMessage()}");

                return;
            }

            $this->command?->info("{$plan->nombre}: ".count(self::LINEAS).' líneas (Clásica 3+1, Nocturna 6+1, Diarios 6+1), en todas las bodegas.');
        }

        $resultado = $bonificacion->aplicar(array_values($ids), $usuario, "BONIFICACIÓN DE LA PROMOCIÓN {$plan->nombre}");

        $this->command?->info($resultado['validados'] === []
            ? '  Ningún pedido validado sin imprimir cambió.'
            : '  Validados sin imprimir: se les agregó la bonificación a '.count($resultado['validados']).': '.PreventasConStockInfinito::nombrar($resultado['validados']).'.');

        $this->command?->info($resultado['pendientes'] === []
            ? '  Ninguna preventa pendiente cambió.'
            : '  Preventas pendientes: se les agregó la bonificación a '.count($resultado['pendientes']).': '.PreventasConStockInfinito::nombrar($resultado['pendientes']).'.');

        if ($resultado['impresos']->isNotEmpty()) {
            $this->command?->warn('  Impresos que cumplen y no llevan el regalo (no se tocan):');

            foreach ($resultado['impresos'] as $pedido) {
                $this->command?->line("    {$pedido->numero} · {$pedido->cliente->nombre} · ".number_format(BonificacionEnPedidos::unidades($pedido, array_values($ids))).' UN');
            }
        }
    }
}
