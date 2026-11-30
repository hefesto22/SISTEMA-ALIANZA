<?php

declare(strict_types=1);

namespace App\Domain\Promociones;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Models\Bodega;
use App\Models\PedidoItem;
use App\Models\PlanPromocion;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Arma o cambia un plan del proveedor con sus líneas, como viene en la hoja.
 * Cada línea es una promoción del plan (gratis, contando unidades, con
 * tope): "24+1 de NÉCTAR PERA o PIÑA, se regala NÉCTAR MANZANA, 1,000
 * unidades". Cada producto cuenta aparte (salvo que la línea deje mezclar:
 * "mezclar") y se regala, en su unidad, el producto de la hoja (regalo_id)
 * o, sin él, de ese mismo producto (si se mezclan, el primero de la línea).
 * Las fechas y las bodegas del plan pasan a sus promociones.
 *
 * Al cambiarlo: las líneas que siguen se actualizan (lo ya regalado sigue
 * contando para su tope), las nuevas se crean y las que se quitan se
 * borran; una que ya se dio en pedidos no se quita (para cerrarla se le baja
 * el tope a lo que ya se regaló).
 *
 * El plan es uno solo y lo arma administración. De las unidades autorizadas
 * de cada línea (tope: 500) dice cuántas van a cada bodega donde vale
 * (topes: 150, 150 y 200), y tienen que sumar el total; las que deja
 * vacías se reparten lo que falta en partes iguales (todas vacías: 167, 167
 * y 166). Cada bodega regala hasta lo suyo (PromocionTope). Sin topes (las
 * líneas de antes), un tope para todas juntas.
 */
final class GuardarPlanPromocion
{
    /**
     * @param array{
     *     proveedor_id: int,
     *     nombre: string,
     *     vigente_desde: string,
     *     vigente_hasta: string,
     *     archivo?: string|null,
     *     notas?: string|null,
     *     bodegas?: list<int>,
     *     lineas: list<array{id?: int|null, productos: list<int>, compra: int, regala: int, mezclar?: bool, regalo_id?: int|null, tope: int, topes?: array<int, int>, activa?: bool}>
     * } $datos
     */
    public function ejecutar(?PlanPromocion $plan, array $datos, User $usuario): PlanPromocion
    {
        if (! $usuario->veTodasLasBodegas()) {
            throw new ReglaNegocioException('Los planes del proveedor los arma administración: el plan es uno solo y ahí se reparte el tope entre las bodegas.');
        }

        $desde = Carbon::parse($datos['vigente_desde'])->startOfDay();
        $hasta = Carbon::parse($datos['vigente_hasta'])->startOfDay();

        if ($hasta->lt($desde)) {
            throw new ReglaNegocioException('La fecha "hasta" del plan no puede ser antes de "desde".');
        }

        if ($datos['lineas'] === []) {
            throw new ReglaNegocioException('El plan necesita al menos una línea autorizada.');
        }

        $bodegas = array_values(array_unique($datos['bodegas'] ?? []));
        // Donde vale (ninguna escogida = todas): entre esas se reparte el tope.
        $dondeVale = $bodegas !== [] ? $bodegas : array_values(array_map(intval(...), Bodega::query()->activas()->orderBy('id')->pluck('id')->all()));

        return DB::transaction(function () use ($plan, $datos, $usuario, $desde, $hasta, $bodegas, $dondeVale): PlanPromocion {
            $plan ??= new PlanPromocion(['created_by' => $usuario->id]);
            $plan->fill([
                'proveedor_id'  => $datos['proveedor_id'],
                'nombre'        => $datos['nombre'],
                'vigente_desde' => $desde->toDateString(),
                'vigente_hasta' => $hasta->toDateString(),
                'archivo'       => $datos['archivo'] ?? null,
                'notas'         => $datos['notas'] ?? null,
            ])->save();
            $plan->bodegas()->sync($bodegas);

            $actuales = $plan->promociones()->get()->keyBy('id');
            $siguen = [];

            foreach ($datos['lineas'] as $numero => $linea) {
                $id = $linea['id'] ?? null;
                $promocion = $id !== null ? $actuales->get($id) : null;
                $promocion = $this->guardarLinea($plan, $promocion instanceof Promocion ? $promocion : null, $linea, $numero + 1, $usuario);
                $promocion->bodegas()->sync($bodegas);
                $this->repartir($promocion, $linea['topes'] ?? null, $dondeVale, $numero + 1);
                $siguen[$promocion->id] = true;
            }

            foreach ($actuales as $id => $promocion) {
                if (isset($siguen[$id])) {
                    continue;
                }

                if (PedidoItem::query()->where('promocion_id', $id)->exists()) {
                    throw new ReglaNegocioException("La línea {$promocion->mecanica()} de {$promocion->productoBeneficio->descripcion} ({$promocion->codigo}) ya se dio en pedidos: no se quita. Para cerrarla, bájele el tope a lo que ya se regaló.");
                }

                $promocion->delete();
            }

            return $plan->refresh();
        });
    }

    /**
     * Una línea de la hoja: la promoción gratis que cuenta unidades, con su
     * tope y su regalo, en su unidad. Sin regalo_id regala del mismo que se
     * compró: queda guardado el primero (para el nombre y la sigla); si se
     * mezclan, regala el primero.
     *
     * @param array{id?: int|null, productos: list<int>, compra: int, regala: int, mezclar?: bool, regalo_id?: int|null, tope: int, topes?: array<int, int>, activa?: bool} $linea
     */
    private function guardarLinea(PlanPromocion $plan, ?Promocion $promocion, array $linea, int $numero, User $usuario): Promocion
    {
        $productos = Producto::query()->whereKey(array_values(array_unique($linea['productos'])))->with('presentaciones')->get();

        if ($productos->isEmpty()) {
            throw new ReglaNegocioException("Línea {$numero}: escoja los productos que compra el cliente.");
        }

        if ($linea['compra'] < 1 || $linea['regala'] < 1) {
            throw new ReglaNegocioException("Línea {$numero}: la mecánica es cuántas compra y cuántas se regalan (por ejemplo 24 + 1).");
        }

        if ($linea['tope'] < 0) {
            throw new ReglaNegocioException("Línea {$numero}: el tope son las unidades de regalo que autorizó el proveedor (0 o más).");
        }

        $compra = $productos->sortBy(fn (Producto $p): int => (int) array_search($p->id, $linea['productos'], true))->values();
        $mezclar = (bool) ($linea['mezclar'] ?? false);
        $sinRegalo = ($linea['regalo_id'] ?? null) === null;
        $regalo = $sinRegalo ? $compra->first() : Producto::query()->with('presentaciones')->find($linea['regalo_id']);
        $baseRegalo = $regalo?->presentaciones->first(fn (Presentacion $p): bool => $p->es_base);

        if (! $regalo instanceof Producto) {
            throw new ReglaNegocioException("Línea {$numero}: el producto que se regala no existe.");
        }

        if (! $baseRegalo instanceof Presentacion) {
            throw new ReglaNegocioException("Línea {$numero}: {$regalo->descripcion} no tiene unidad base para regalarlo.");
        }

        $nombre = "{$linea['compra']}+{$linea['regala']} {$compra->first()?->descripcion}".($compra->count() > 1 ? ' Y '.($compra->count() - 1).' MÁS' : '');

        $promocion ??= new Promocion(['created_by' => $usuario->id, 'activa' => true]);
        $promocion->fill([
            'plan_id'                   => $plan->id,
            'nombre'                    => Str::limit($nombre, 250, ''),
            'descripcion'               => null,
            'producto_beneficio_id'     => $regalo->id,
            'beneficio_presentacion_id' => $baseRegalo->id,
            'cantidad_beneficio'        => $linea['regala'],
            'descuento_porcentaje'      => 100,
            'compra_unidades'           => $linea['compra'],
            'se_mezclan'                => $mezclar,
            'regala_el_mismo'           => $sinRegalo && ! $mezclar,
            'tope_unidades'             => $linea['tope'],
            'vigente_desde'             => $plan->vigente_desde->toDateString(),
            'vigente_hasta'             => $plan->vigente_hasta->toDateString(),
        ]);

        if (array_key_exists('activa', $linea)) {
            $promocion->activa = $linea['activa'];
        }

        $promocion->save();

        // Los productos que cuentan (cada uno en su unidad base).
        $promocion->condiciones()->delete();

        foreach ($compra as $producto) {
            $base = $producto->presentaciones->first(fn (Presentacion $p): bool => $p->es_base);

            if (! $base instanceof Presentacion) {
                throw new ReglaNegocioException("Línea {$numero}: {$producto->descripcion} no tiene unidad base.");
            }

            $promocion->condiciones()->create([
                'producto_id'     => $producto->id,
                'presentacion_id' => $base->id,
                'cantidad'        => $linea['compra'],
            ]);
        }

        return $promocion;
    }

    /**
     * El tope de la línea repartido entre las bodegas donde vale: lo que se
     * puso a cada una y, entre las que se dejaron vacías, lo que falta en
     * partes iguales. Lo puesto no puede pasar del total y, si no quedó
     * ninguna vacía, tiene que sumarlo. Sin topes (null) o si vale en una
     * sola, un tope para todas juntas.
     *
     * @param array<int, int>|null $topes [bodega_id => unidades]
     * @param list<int> $dondeVale
     */
    private function repartir(Promocion $promocion, ?array $topes, array $dondeVale, int $numero): void
    {
        $promocion->topes()->delete();

        if ($topes === null || count($dondeVale) < 2) {
            return;
        }

        $puestas = [];
        $vacias = [];

        foreach ($dondeVale as $bodegaId) {
            if (! array_key_exists($bodegaId, $topes)) {
                $vacias[] = $bodegaId;

                continue;
            }

            if ($topes[$bodegaId] < 0) {
                throw new ReglaNegocioException("Línea {$numero}: lo de cada bodega es 0 o más unidades.");
            }

            $puestas[$bodegaId] = $topes[$bodegaId];
        }

        $total = (int) $promocion->tope_unidades;
        $repartido = array_sum($puestas);

        if ($repartido > $total || ($vacias === [] && $repartido !== $total)) {
            throw new ReglaNegocioException("Línea {$numero}: repartió ".number_format($repartido).' de '.number_format($total).' unidades entre las bodegas; tienen que sumar '.number_format($total).'.');
        }

        $reparto = $puestas + self::parejo($total - $repartido, $vacias);

        foreach ($dondeVale as $bodegaId) {
            $promocion->topes()->create(['bodega_id' => $bodegaId, 'unidades' => $reparto[$bodegaId]]);
        }

        $promocion->unsetRelation('topes');
    }

    /**
     * Unidades en partes iguales entre esas bodegas; lo que no se puede
     * partir, una más a cada una de las primeras: 500 entre 3 = 167, 167 y
     * 166.
     *
     * @param list<int> $bodegas
     *
     * @return array<int, int> [bodega_id => unidades]
     */
    public static function parejo(int $unidades, array $bodegas): array
    {
        if ($bodegas === []) {
            return [];
        }

        $cada = intdiv($unidades, count($bodegas));
        $sobran = $unidades - $cada * count($bodegas);
        $reparto = [];

        foreach (array_values($bodegas) as $orden => $bodegaId) {
            $reparto[$bodegaId] = $cada + ($orden < $sobran ? 1 : 0);
        }

        return $reparto;
    }

    /**
     * Lo que vale al costo la unidad del regalo de una línea: la del regalo
     * o, si cada producto regala del mismo, el promedio de sus unidades (las
     * que tienen costo). Null si ninguna tiene.
     *
     * @param iterable<Presentacion|null> $bases
     */
    public static function costoDelRegalo(iterable $bases): ?float
    {
        $costos = [];

        foreach ($bases as $base) {
            if ($base instanceof Presentacion && $base->costo > 0) {
                $costos[] = $base->costo;
            }
        }

        return $costos === [] ? null : round(array_sum($costos) / count($costos), 4);
    }

    /**
     * El % que da la mecánica al costo: lo que vale el regalo ÷ lo que vale
     * lo que compra. "24+1" del mismo producto = 4.17 %. Null si falta el costo.
     */
    public static function porcentaje(int $compra, int $regala, ?Presentacion $baseCompra, ?Presentacion $baseRegalo): ?float
    {
        if ($compra < 1 || $regala < 1 || $baseCompra === null || $baseRegalo === null || $baseCompra->costo <= 0 || $baseRegalo->costo <= 0) {
            return null;
        }

        return round($regala * $baseRegalo->costo / ($compra * $baseCompra->costo) * 100, 2);
    }
}
