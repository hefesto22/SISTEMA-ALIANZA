<?php

declare(strict_types=1);

namespace App\Domain\Inventario;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\TipoMovimiento;
use App\Models\Existencia;
use App\Models\Presentacion;
use App\Models\Producto;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Lo que entra o sale de una bodega sin compra ni venta (Inventario →
 * Productos y existencias), con su motivo:
 *
 *  - Entrada: mercadería que está en la bodega y no se había registrado,
 *    un sobrante, lo que llegó de otra bodega… Suma a la existencia.
 *  - Baja: lo que sale y no se vende: dañado, vencido, pérdida o robo,
 *    consumo o muestra… Resta de la existencia y no se da de baja más de
 *    lo que hay (si hay más, primero se registra la entrada o el conteo).
 *  - Conteo interno: mientras se cuadra la bodega (antes de empezar a
 *    facturar), se escribe cuánto hay ahora de cada presentación y se
 *    mueve la diferencia: si había 100 y hay 80, baja 20; si hay 120,
 *    sube 20. Sin más motivo que el cuadre; nunca queda en negativo.
 *
 * Se dice cuántas de cada presentación (cajas cerradas y unidades sueltas
 * aparte). Cada una queda en el kárdex como "Entrada sin compra", "Baja" o
 * "Conteo interno", con el motivo (y el detalle) en la nota y el costo de
 * la presentación en esa bodega; el costo no cambia. Todo o nada. Mueve aunque haya stock
 * infinito, como los conteos.
 */
final class EntradaOBaja
{
    /** Motivos de una entrada: [clave => como se lee]. */
    public const ENTRADAS = [
        'NO REGISTRADO' => 'No se había registrado',
        'SOBRANTE'      => 'Sobrante',
        'TRASLADO'      => 'Llegó de otra bodega',
        'OTRO'          => 'Otro',
    ];

    /** Motivos de una baja: [clave => como se lee]. */
    public const BAJAS = [
        'DAÑADO'   => 'Dañado',
        'VENCIDO'  => 'Vencido',
        'PERDIDA'  => 'Pérdida o robo',
        'CONSUMO'  => 'Consumo o muestra',
        'TRASLADO' => 'Se mandó a otra bodega',
        'OTRO'     => 'Otro',
    ];

    /** Más que esto de una presentación de una vez es un error de dedo. */
    public const MAXIMO = 99999;

    public function __construct(private readonly MoverExistencia $mover) {}

    /**
     * @param array<int, int> $cantidades [presentacion_id => cuántas entran]
     *
     * @return int cuántas presentaciones se movieron
     *
     * @throws ReglaNegocioException
     */
    public function entrada(int $bodegaId, Producto $producto, array $cantidades, string $motivo, ?string $detalle, User $usuario): int
    {
        return $this->mover($bodegaId, $producto, $cantidades, TipoMovimiento::Entrada, self::nota(self::ENTRADAS, $motivo, $detalle), $usuario);
    }

    /**
     * @param array<int, int> $cantidades [presentacion_id => cuántas salen]
     *
     * @return int cuántas presentaciones se movieron
     *
     * @throws ReglaNegocioException
     */
    public function baja(int $bodegaId, Producto $producto, array $cantidades, string $motivo, ?string $detalle, User $usuario): int
    {
        return $this->mover($bodegaId, $producto, $cantidades, TipoMovimiento::Baja, self::nota(self::BAJAS, $motivo, $detalle), $usuario);
    }

    /**
     * Conteo interno: cuánto hay ahora de cada presentación; se mueve la
     * diferencia con lo que había (100 → 80 baja 20; 100 → 120 sube 20).
     * Las que ya estaban así no se tocan.
     *
     * @param array<int, int> $quedan [presentacion_id => cuánto hay ahora]
     *
     * @return int cuántas presentaciones cambiaron (0: ya había eso)
     *
     * @throws ReglaNegocioException
     */
    public function conteoInterno(int $bodegaId, Producto $producto, array $quedan, ?string $detalle, User $usuario): int
    {
        $producto->loadMissing('presentaciones.unidadMedida');
        $presentaciones = $producto->presentaciones->keyBy('id');
        $contar = [];

        foreach ($quedan as $id => $cantidad) {
            $presentacion = $presentaciones->get($id);

            if (! $presentacion instanceof Presentacion) {
                throw new ReglaNegocioException("Esa presentación no es de {$producto->descripcion}.");
            }

            if ($cantidad < 0 || $cantidad > self::MAXIMO) {
                throw new ReglaNegocioException("Lo que hay de {$presentacion->palabra(2)} de {$producto->descripcion} debe ser de 0 a ".number_format(self::MAXIMO).'.');
            }

            $presentacion->setRelation('producto', $producto);
            $contar[$presentacion->id] = [$presentacion, $cantidad];
        }

        if ($contar === []) {
            throw new ReglaNegocioException('Escriba cuánto hay de alguna presentación.');
        }

        $detalle = trim((string) $detalle);
        $nota = mb_substr('Conteo interno'.($detalle === '' ? '' : ' · '.$detalle), 0, 255);

        // En orden de presentación: dos movimientos al mismo tiempo bloquean en el mismo orden.
        ksort($contar);

        return DB::transaction(function () use ($bodegaId, $contar, $nota, $usuario): int {
            $cambiaron = 0;

            foreach ($contar as [$presentacion, $cantidad]) {
                // Contra lo que hay en este momento (bloqueado): se mueve solo la diferencia.
                $cambio = $cantidad - MoverExistencia::bloquear($bodegaId, $presentacion)->cantidad;

                if ($cambio !== 0) {
                    $this->mover->ejecutar($bodegaId, $presentacion, $cambio, TipoMovimiento::ConteoInterno, $usuario, nota: $nota);
                    $cambiaron++;
                }
            }

            return $cambiaron;
        });
    }

    /**
     * "Dañado · se mojó con la lluvia": el motivo y, si hay, el detalle
     * ("Otro" lo pide).
     *
     * @param array<string, string> $motivos
     *
     * @throws ReglaNegocioException
     */
    public static function nota(array $motivos, string $motivo, ?string $detalle): string
    {
        $detalle = trim((string) $detalle);

        if (! array_key_exists($motivo, $motivos)) {
            throw new ReglaNegocioException('Escoja el motivo.');
        }

        if ($motivo === 'OTRO' && $detalle === '') {
            throw new ReglaNegocioException('Con «Otro», escriba el detalle del motivo.');
        }

        return mb_substr($motivos[$motivo].($detalle === '' ? '' : ' · '.$detalle), 0, 255);
    }

    /**
     * Entrada o baja: cuántas de cada presentación (de 1 en adelante).
     *
     * @param array<int, int> $cantidades
     *
     * @throws ReglaNegocioException
     */
    private function mover(int $bodegaId, Producto $producto, array $cantidades, TipoMovimiento $tipo, string $nota, User $usuario): int
    {
        $producto->loadMissing('presentaciones.unidadMedida');
        $presentaciones = $producto->presentaciones->keyBy('id');
        $mover = [];

        foreach ($cantidades as $id => $cantidad) {
            if ($cantidad === 0) {
                continue;
            }

            $presentacion = $presentaciones->get($id);

            if (! $presentacion instanceof Presentacion) {
                throw new ReglaNegocioException("Esa presentación no es de {$producto->descripcion}.");
            }

            if ($cantidad < 0 || $cantidad > self::MAXIMO) {
                throw new ReglaNegocioException("Las {$presentacion->palabra(2)} de {$producto->descripcion} deben ser de 1 a ".number_format(self::MAXIMO).'.');
            }

            $presentacion->setRelation('producto', $producto);
            // Lo que se mueve: la baja resta.
            $mover[$presentacion->id] = [$presentacion, $tipo === TipoMovimiento::Baja ? -$cantidad : $cantidad];
        }

        if ($mover === []) {
            throw new ReglaNegocioException($tipo === TipoMovimiento::Baja ? 'Escriba cuántas se dan de baja.' : 'Escriba cuántas entran.');
        }

        // En orden de presentación: dos movimientos al mismo tiempo bloquean en el mismo orden.
        ksort($mover);

        return DB::transaction(function () use ($bodegaId, $mover, $tipo, $nota, $usuario, $producto): int {
            foreach ($mover as [$presentacion, $cambio]) {
                // La baja no deja la presentación en negativo.
                if ($cambio < 0) {
                    $hay = MoverExistencia::bloquear($bodegaId, $presentacion)->cantidad;

                    if ($hay + $cambio < 0) {
                        throw new ReglaNegocioException(sprintf(
                            'De %s hay %s en la bodega y se quieren dar de baja %d. Si hay más, primero regístrelo con «Entrada» o «Contar».',
                            $producto->descripcion,
                            $hay.' '.$presentacion->sigla(),
                            -$cambio,
                        ));
                    }
                }

                $this->mover->ejecutar($bodegaId, $presentacion, $cambio, $tipo, $usuario, nota: $nota);
            }

            return count($mover);
        });
    }

    /**
     * Lo que hay del producto en la bodega, para leer: "2 CJ12 · 5 UN".
     */
    public static function hay(int $bodegaId, Producto $producto): string
    {
        return $producto->existenciaPorPresentacion(Existencia::porPresentacion($bodegaId, $producto->id));
    }
}
