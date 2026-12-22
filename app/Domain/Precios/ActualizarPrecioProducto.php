<?php

declare(strict_types=1);

namespace App\Domain\Precios;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\MotivoCambioPrecio;
use App\Models\CambioPrecio;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * ÚNICA puerta para cambiar los costos o los precios de un producto.
 *
 * El costo es UNO por unidad del producto (sin ISV): cada presentación
 * (UN, CJ de 32, CJ de 48…) cuesta ese costo por lo que trae, venga de la
 * caja que venga. Su precio, de la presentación completa y sin ISV, sale de
 * SU costo con SU % de utilidad (el propio o, si no tiene, el del producto
 * o su categoría), salvo que se mande un precio a mano o que tenga precio
 * fijo (ahí se queda el que tiene: una compra o un cambio de margen no lo
 * mueven). Sin costo todavía un precio calculado se queda como está.
 *
 * El costo nuevo llega en $costos (de una compra, corregido a mano o al
 * unificar): de la presentación que viene sale el costo por unidad (de la
 * base si viene; si no, de la que trae más) y todas quedan con ese × lo que
 * traen. Sin $costos cada una se queda con el suyo.
 *
 * Con $bodegaId cambia los de ESA bodega (PreciosDeBodega): parte de los
 * que tiene ahí (o de los de base si todavía no tiene los suyos), los deja
 * guardados para todas las presentaciones del producto y su % queda escrito
 * (ya no sigue al del producto). Sin bodega cambia los de base del catálogo,
 * en las presentaciones: los usan las bodegas que no tienen los suyos.
 *
 * Deja en el historial un renglón por cada presentación que se vende y le
 * cambió el costo o el precio (todas la primera vez en base): quién,
 * cuándo, de qué bodega (vacía: base) y de cuánto a cuánto.
 *
 * Si no cambió nada no escribe historial y devuelve [] (si solo cambió lo
 * de precio fijo o un % que no mueve el precio, lo guarda sin historial).
 */
final class ActualizarPrecioProducto
{
    private const TOLERANCIA = 0.00005;

    /** Medio centavo: lo que se mueve un precio calculado solo por redondeo. */
    private const REDONDEO = 0.005;

    /**
     * @param array<int, array{precio?: float|null, fijo?: bool|null, margen?: float|null}> $precios por presentación (id): precio sin ISV de la presentación completa (null = el que le toca), si queda fijo (null = como está) y su % de utilidad propio (0.10 = 10 %; si viene null, el del producto; si no viene, el que tiene)
     * @param array<int, float> $costos por presentación (id): su costo nuevo sin ISV, de la presentación completa (con una basta: de ella sale el de todas)
     * @param int|null $bodegaId los de esa bodega; null, los de base
     * @param bool $porUnidad true: de un costo sale el de todas (compras, conteos); false: cada presentación de $costos con el suyo y las demás como están (corrección a mano, 2026-12-22)
     *
     * @return list<CambioPrecio> lo que quedó en el historial
     */
    public function ejecutar(
        Producto $producto,
        MotivoCambioPrecio $motivo,
        ?User $usuario = null,
        array $precios = [],
        ?string $nota = null,
        array $costos = [],
        ?int $bodegaId = null,
        bool $porUnidad = true,
    ): array {
        if ($bodegaId === null) {
            $producto->loadMissing(['categoria', 'presentaciones.unidadMedida']);
        } else {
            // Recién leídas, con los de esa bodega (o los de base si no tiene los suyos).
            $producto->loadMissing('categoria')->load('presentaciones.unidadMedida');
            PreciosDeBodega::aProductos([$producto], $bodegaId);
        }

        $margenProducto = $producto->margenAplicado();
        $primera = $bodegaId === null && $producto->precio_actualizado_at === null;
        $costos = $porUnidad ? self::porUnidad($producto, $costos) : $costos;
        $planes = [];

        foreach ($producto->presentaciones as $presentacion) {
            $costo = round(array_key_exists($presentacion->id, $costos) ? $costos[$presentacion->id] : $presentacion->costo, 4);

            if ($costo < 0) {
                throw new ReglaNegocioException("El costo de {$presentacion->sigla()} de {$producto->codigo} no puede ser negativo.");
            }

            $pide = $precios[$presentacion->id] ?? [];
            $dado = isset($pide['precio']) ? round($pide['precio'], 4) : null;
            $fijo = $pide['fijo'] ?? $presentacion->precio_fijo;
            $propio = array_key_exists('margen', $pide) ? ($pide['margen'] === null ? null : round($pide['margen'], 4)) : $presentacion->margen;

            // En una bodega el % queda escrito: no sigue al del producto.
            if ($bodegaId !== null) {
                $propio ??= $margenProducto;
            }

            $margen = $propio ?? $margenProducto;

            if ($margen < 0 || $margen >= 1) {
                throw new ReglaNegocioException("La utilidad de {$presentacion->sigla()} de {$producto->codigo} debe ser de 0 % a 99.99 %.");
            }

            // Fijo y sin precio nuevo: se queda el que tiene.
            $mantiene = $dado === null && $fijo && $presentacion->precio > 0;

            $nuevo = match (true) {
                $dado !== null => $dado,
                $mantiene      => $presentacion->precio,
                $costo > 0     => CalculadoraPrecio::precioVenta($costo, $margen),
                default        => $presentacion->precio,
            };

            // Calculado que se mueve menos de medio centavo: es solo redondeo
            // (p. ej. la CJ12 guardada como 12 × la UN contra su costo con
            // el %); se queda el que tiene y no deja historial.
            if ($dado === null && ! $mantiene && $presentacion->precio > 0 && abs($nuevo - $presentacion->precio) < self::REDONDEO) {
                $nuevo = $presentacion->precio;
            }

            if ($dado !== null && $dado <= 0) {
                throw new ReglaNegocioException("El precio de {$presentacion->sigla()} de {$producto->codigo} debe ser mayor que cero.");
            }

            $planes[] = [
                'presentacion' => $presentacion,
                'costo'        => $costo,
                'precio'       => $nuevo,
                'fijo'         => $fijo,
                'propio'       => $propio,
                'margen'       => $margen,
                'aMano'        => $dado !== null || $mantiene || $costo <= 0,
                'mantiene'     => $mantiene,
                'cambiaCosto'  => abs($costo - $presentacion->costo) >= self::TOLERANCIA,
                'cambia'       => abs($nuevo - $presentacion->precio) >= self::TOLERANCIA,
                // Algo distinto de lo que tiene (también el % o si es fijo).
                'distinto' => abs($costo - $presentacion->costo) >= self::TOLERANCIA
                    || abs($nuevo - $presentacion->precio) >= self::TOLERANCIA
                    || $fijo !== $presentacion->precio_fijo
                    || abs($margen - ($presentacion->margen ?? $margenProducto)) >= self::TOLERANCIA,
            ];
        }

        $cambiaAlgo = collect($planes)->contains(fn (array $plan): bool => $plan['cambia'] || $plan['cambiaCosto']);

        // En una bodega se guardan si ya tiene los suyos o si algo cambia:
        // abrir y guardar sin cambiar nada la deja con los de base.
        $enBodega = $bodegaId !== null
            && (PreciosDeBodega::tienePropios($bodegaId, $producto->id) || collect($planes)->contains(fn (array $plan): bool => $plan['distinto']));

        return DB::transaction(function () use ($producto, $motivo, $usuario, $nota, $planes, $primera, $cambiaAlgo, $bodegaId, $enBodega): array {
            $cambios = [];

            foreach ($planes as $plan) {
                /** @var Presentacion $presentacion */
                $presentacion = $plan['presentacion'];

                if ($presentacion->activo && ($primera || $plan['cambiaCosto'] || $plan['cambia'])) {
                    // Precio a mano (o el fijo que se quedó): se guarda el margen que de verdad deja.
                    // (Topado a lo que cabe en el historial: muy por debajo del costo da un margen muy negativo.)
                    $margenGuardado = $plan['aMano'] ? max(-99.9999, CalculadoraPrecio::margenReal($plan['costo'], $plan['precio'])) : $plan['margen'];

                    $cambios[] = CambioPrecio::query()->create([
                        'producto_id'     => $producto->id,
                        'presentacion_id' => $presentacion->id,
                        'user_id'         => $usuario?->id,
                        'bodega_id'       => $bodegaId,
                        'motivo'          => $motivo,
                        'costo_anterior'  => $primera ? null : $presentacion->costo,
                        'costo_nuevo'     => $plan['costo'],
                        'precio_anterior' => $primera ? null : $presentacion->precio,
                        'precio_nuevo'    => $plan['precio'],
                        'margen'          => $margenGuardado,
                        'nota'            => $plan['mantiene'] ? ($nota === null ? 'PRECIO FIJO' : "{$nota} · PRECIO FIJO") : $nota,
                    ]);
                }

                if ($bodegaId === null) {
                    if ($plan['cambia'] || $plan['cambiaCosto'] || $plan['fijo'] !== $presentacion->precio_fijo || $plan['propio'] !== $presentacion->margen) {
                        $presentacion->forceFill(['precio' => $plan['precio'], 'costo' => $plan['costo'], 'precio_fijo' => $plan['fijo'], 'margen' => $plan['propio']])->save();
                    }
                } elseif ($enBodega) {
                    // Todas, aunque no cambien: la bodega queda con los suyos de este producto.
                    PreciosDeBodega::guardar($presentacion, $bodegaId, $plan['costo'], $plan['precio'], $plan['margen'], $plan['fijo']);
                }
            }

            if ($cambiaAlgo || $primera) {
                $producto->forceFill([
                    'precio_actualizado_at'  => now(),
                    'precio_actualizado_por' => $usuario?->id,
                ])->save();
            }

            $producto->unsetRelation('presentaciones');

            return $cambios;
        });
    }

    /**
     * El costo de todas las presentaciones con el costo por unidad que sale
     * de $costos: la presentación de donde sale se queda con el que vino y
     * las demás con ese por unidad × lo que traen. Sin $costos, [].
     *
     * @param array<int, float> $costos
     *
     * @return array<int, float>
     */
    public static function porUnidad(Producto $producto, array $costos): array
    {
        $fuente = $producto->presentaciones
            ->filter(fn (Presentacion $presentacion): bool => array_key_exists($presentacion->id, $costos))
            ->sortByDesc(fn (Presentacion $presentacion): int => $presentacion->es_base ? PHP_INT_MAX : $presentacion->contenido)
            ->first();

        if (! $fuente instanceof Presentacion) {
            return [];
        }

        $unidad = $costos[$fuente->id] / max(1, $fuente->contenido);
        $todas = [];

        foreach ($producto->presentaciones as $presentacion) {
            $todas[$presentacion->id] = $presentacion->id === $fuente->id
                ? $costos[$fuente->id]
                : round($unidad * max(1, $presentacion->contenido), 4);
        }

        return $todas;
    }
}
