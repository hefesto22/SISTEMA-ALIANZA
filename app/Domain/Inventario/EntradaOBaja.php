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
 *
 * Se dice cuántas de cada presentación (cajas cerradas y unidades sueltas
 * aparte). Cada una queda en el kárdex como "Entrada sin compra" o "Baja",
 * con el motivo (y el detalle) en la nota y el costo de la presentación en
 * esa bodega; el costo no cambia. Todo o nada. Mueve aunque haya stock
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
            $mover[$presentacion->id] = [$presentacion, $cantidad];
        }

        if ($mover === []) {
            throw new ReglaNegocioException($tipo === TipoMovimiento::Baja ? 'Escriba cuántas se dan de baja.' : 'Escriba cuántas entran.');
        }

        // En orden de presentación: dos movimientos al mismo tiempo bloquean en el mismo orden.
        ksort($mover);

        return DB::transaction(function () use ($bodegaId, $mover, $tipo, $nota, $usuario, $producto): int {
            foreach ($mover as [$presentacion, $cantidad]) {
                if ($tipo === TipoMovimiento::Baja) {
                    $hay = MoverExistencia::bloquear($bodegaId, $presentacion)->cantidad;

                    if ($cantidad > $hay) {
                        throw new ReglaNegocioException(sprintf(
                            'De %s hay %s en la bodega y se quieren dar de baja %d. Si hay más, primero regístrelo con «Entrada» o «Contar».',
                            $producto->descripcion,
                            $hay.' '.$presentacion->sigla(),
                            $cantidad,
                        ));
                    }
                }

                $this->mover->ejecutar($bodegaId, $presentacion, $tipo === TipoMovimiento::Baja ? -$cantidad : $cantidad, $tipo, $usuario, nota: $nota);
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
