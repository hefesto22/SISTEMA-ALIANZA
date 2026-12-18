<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\PreventasConStockInfinito;
use App\Domain\Promociones\GuardarPlanPromocion;
use App\Models\Bodega;
use App\Models\PlanPromocion;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Proveedor;
use App\Models\User;
use App\Support\Texto;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;

/**
 * Las promociones de EDT que tenía Ocotepeque en el sistema anterior, en
 * alianza (pedido del cliente, 18/12/2026; capturas de su "Listado de
 * Promociones"): database/seeders/data/alianza/promociones-ocotepeque.json.
 *
 * Queda como un plan de EDT HONDURAS (diciembre; el del Gran Día de octubre
 * se quitó a pedido del cliente), cada línea solo para Ocotepeque (las
 * otras bodegas en 0) y con el tope del bono disponible de ese día.
 * "cajas": N cajas de la presentación más grande del producto; "compra":
 * unidades; "regalo": el producto que se regala (sin él, del mismo). La
 * línea con un producto que no está en el catálogo no se carga y lo dice.
 *
 * Después de guardar cada plan, a las preventas pendientes con stock
 * infinito que cumplen una línea se les agrega la bonificación
 * (PreventasConStockInfinito::delPlan). Se puede volver a correr: el plan
 * que ya existe (por nombre) no se vuelve a armar, pero sí revisa las
 * preventas nuevas.
 *
 * Uso: php artisan db:seed --class=PromocionesOcotepequeAlianzaSeeder --force
 */
class PromocionesOcotepequeAlianzaSeeder extends Seeder
{
    protected string $archivo = 'seeders/data/alianza/promociones-ocotepeque.json';

    public function run(GuardarPlanPromocion $guardar, PreventasConStockInfinito $preventas): void
    {
        /** @var array{bodega: string, proveedor: string, no_cargadas: array<string, string>, planes: list<array{nombre: string, desde: string, hasta: string, lineas: list<array{codigo: string, productos: list<string>, compra?: int, cajas?: int, regala: int, regalo?: string, mezclar?: bool, tope: int}>}>} $datos */
        $datos = json_decode(File::get(database_path($this->archivo)), true, flags: JSON_THROW_ON_ERROR);

        $usuario = User::query()->where('is_active', true)->orderBy('id')->get()->first(fn (User $u): bool => $u->veTodasLasBodegas());
        $bodega = Bodega::query()->where('codigo', $datos['bodega'])->first();
        $proveedor = Proveedor::query()->where('codigo', $datos['proveedor'])->first();

        if (! $usuario instanceof User || ! $bodega instanceof Bodega || ! $proveedor instanceof Proveedor) {
            $this->command?->error('Hace falta un usuario activo de administración, la bodega '.$datos['bodega'].' y el proveedor '.$datos['proveedor'].'.');

            return;
        }

        $bodegas = array_values(array_map(intval(...), Bodega::query()->activas()->pluck('id')->all()));

        foreach ($datos['planes'] as $plan) {
            $guardado = PlanPromocion::query()->where('nombre', Texto::mayusculas($plan['nombre']))->first();

            if ($guardado instanceof PlanPromocion) {
                $this->command?->info("{$guardado->nombre}: ya estaba (no se vuelve a armar).");
            } else {
                $lineas = [];
                $codigos = [];

                foreach ($plan['lineas'] as $linea) {
                    $armada = $this->linea($linea, $proveedor, $bodega->id, $bodegas);

                    if (is_string($armada)) {
                        $this->command?->warn("{$linea['codigo']}: {$armada}. No se cargó.");

                        continue;
                    }

                    $lineas[] = $armada;
                    $codigos[] = $linea['codigo'];
                }

                try {
                    $guardado = $guardar->ejecutar(null, [
                        'proveedor_id'  => $proveedor->id,
                        'nombre'        => $plan['nombre'],
                        'vigente_desde' => $plan['desde'],
                        'vigente_hasta' => $plan['hasta'],
                        'notas'         => "Del sistema anterior de {$bodega->nombre}: ".implode(', ', $codigos).'. Tope: el bono disponible al 18/12/2026. Solo '.$bodega->nombre.'.',
                        'lineas'        => $lineas,
                    ], $usuario);
                } catch (ReglaNegocioException $e) {
                    $this->command?->error("{$plan['nombre']}: {$e->getMessage()}");

                    continue;
                }

                $this->command?->info("{$guardado->nombre}: ".count($lineas).' líneas, solo en '.$bodega->nombre.'.');
            }

            $cambiaron = $preventas->delPlan($guardado, $usuario);

            $this->command?->info($cambiaron === []
                ? '  Ninguna preventa pendiente con stock infinito cumple todavía.'
                : '  Se le agregó la bonificación a '.count($cambiaron).' preventa(s): '.PreventasConStockInfinito::nombrar($cambiaron).'.');
        }

        foreach ($datos['no_cargadas'] as $codigo => $porQue) {
            $this->command?->warn("{$codigo} (no se carga): {$porQue}");
        }
    }

    /**
     * Una línea como la pide GuardarPlanPromocion, o por qué no se puede.
     *
     * @param array{codigo: string, productos: list<string>, compra?: int, cajas?: int, regala: int, regalo?: string, mezclar?: bool, tope: int} $linea
     * @param list<int> $bodegas las activas
     *
     * @return array{id: null, productos: list<int>, compra: int, regala: int, mezclar: bool, regalo_id: int|null, tope: int, topes: array<int, int>}|string
     */
    private function linea(array $linea, Proveedor $proveedor, int $bodegaId, array $bodegas): array|string
    {
        $productos = [];

        foreach ($linea['productos'] as $codigo) {
            $id = $this->producto($codigo, $proveedor);

            if ($id === null) {
                return "el producto {$codigo} no está en el catálogo";
            }

            $productos[] = $id;
        }

        $regalo = isset($linea['regalo']) ? $this->producto($linea['regalo'], $proveedor) : null;

        if (isset($linea['regalo']) && $regalo === null) {
            return "el producto que se regala ({$linea['regalo']}) no está en el catálogo";
        }

        $compra = $linea['compra'] ?? 0;

        if (isset($linea['cajas'])) {
            $caja = (int) Presentacion::query()->where('producto_id', $productos[0])->where('activo', true)->max('contenido');

            if ($caja <= 1) {
                return 'el producto no tiene caja para contar '.$linea['cajas'].' caja(s)';
            }

            $compra = $linea['cajas'] * $caja;
        }

        // Solo en esa bodega: las demás en 0.
        $topes = array_fill_keys($bodegas, 0);
        $topes[$bodegaId] = $linea['tope'];

        return [
            'id'        => null,
            'productos' => $productos,
            'compra'    => $compra,
            'regala'    => $linea['regala'],
            'mezclar'   => $linea['mezclar'] ?? false,
            'regalo_id' => $regalo,
            'tope'      => $linea['tope'],
            'topes'     => $topes,
        ];
    }

    private function producto(string $codigo, Proveedor $proveedor): ?int
    {
        $id = Producto::query()->where('codigo', $codigo)->where('proveedor_id', $proveedor->id)->value('id');

        return $id === null ? null : (int) $id;
    }
}
