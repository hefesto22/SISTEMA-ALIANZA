<?php

declare(strict_types=1);

namespace App\Domain\Cargas;

use App\Domain\Devoluciones\Reposiciones;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\AnularNoEntregado;
use App\Enums\AccionBitacora;
use App\Enums\EntregaFactura;
use App\Enums\EstadoCarga;
use App\Models\Bitacora;
use App\Models\Carga;
use App\Models\CargaFactura;
use App\Models\CargaPago;
use App\Models\CargaReposicion;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Liquida un manifiesto (LiquidacionDelManifiesto), o una carga de antes,
 * con un solo cuadre.
 *
 *  - Cada factura: entregada (lo normal) o no se entregó y se anula
 *    (AnularNoEntregado: la factura se anula y lo que salió regresa a la
 *    bodega). Las que se anularon al corregir el pedido quedan anuladas.
 *  - Cada orden de cambio que iba: entregada (lo normal) o no se entregó:
 *    pasa al manifiesto abierto de hoy (en una carga de antes, regresa a la
 *    bodega; Reposiciones).
 *  - Lo que trajo: efectivo, y los cheques y las transferencias uno por
 *    uno (de qué factura, banco, número o referencia, monto).
 *  - Se guarda el cuadre (CuentaCarga). Si no cuadra, la nota es
 *    obligatoria: por qué falta o sobra.
 *
 * Un manifiesto no se liquida si le faltan pedidos por imprimir o si se
 * imprimió una factura suya después de abrir la liquidación. Queda
 * Liquidada (y el manifiesto, liquidado) y ya no cambia.
 */
final class LiquidarCarga
{
    public function __construct(
        private readonly AnularNoEntregado $anular,
        private readonly Reposiciones $reposiciones,
    ) {}

    /**
     * Lo entregado a crédito no se cobra: queda en Cuentas por cobrar.
     *
     * @param array{
     *     entregas: array<int, string>,
     *     cambios?: array<int, string>,
     *     efectivo: float,
     *     cheques: list<array{factura_id?: int|null, banco?: string|null, referencia?: string|null, monto: float}>,
     *     transferencias: list<array{factura_id?: int|null, banco?: string|null, referencia?: string|null, monto: float}>,
     *     nota?: string|null
     * } $datos
     */
    public function ejecutar(Carga $carga, array $datos, User $usuario): Carga
    {
        return DB::transaction(function () use ($carga, $datos, $usuario): Carga {
            $carga = Carga::query()->lockForUpdate()->findOrFail($carga->id);

            if (! $carga->enRuta()) {
                throw new ReglaNegocioException("{$carga->nombre()} ya se liquidó.");
            }

            LiquidacionDelManifiesto::revisarAntesDeLiquidar($carga);

            if ($datos['efectivo'] < 0) {
                throw new ReglaNegocioException('El efectivo no puede ser negativo.');
            }

            foreach ([...$datos['cheques'], ...$datos['transferencias']] as $pago) {
                if ($pago['monto'] <= 0) {
                    throw new ReglaNegocioException('Cada cheque y cada transferencia lleva su monto (mayor que cero).');
                }
            }

            $cuenta = CuentaCarga::de(
                $carga,
                $datos['entregas'],
                $datos['efectivo'],
                array_map(fn (array $pago): float => (float) $pago['monto'], $datos['cheques']),
                array_map(fn (array $pago): float => (float) $pago['monto'], $datos['transferencias']),
            );

            $nota = trim((string) ($datos['nota'] ?? ''));

            if (abs($cuenta['diferencia']) >= 0.005 && $nota === '') {
                throw new ReglaNegocioException(CuentaCarga::texto($cuenta['diferencia']).': escriba en la nota por qué no cuadra.');
            }

            // Para la bitácora: de las vigentes, las que no se entregaron.
            $noSeEntregaron = $carga->renglones
                ->filter(fn (CargaFactura $renglon): bool => ! $renglon->factura->estaAnulada() && ($datos['entregas'][$renglon->factura_id] ?? CuentaCarga::ENTREGADA) === CuentaCarga::ANULAR)
                ->count();

            $this->entregas($carga, $datos['entregas'], $usuario);
            $pasan = $this->cambios($carga, $datos['cambios'] ?? [], $usuario);
            $this->pagos($carga, CargaPago::CHEQUE, $datos['cheques']);
            $this->pagos($carga, CargaPago::TRANSFERENCIA, $datos['transferencias']);

            $carga->forceFill([
                'estado'         => EstadoCarga::Liquidada,
                'entregado'      => $cuenta['entregado'],
                'credito'        => $cuenta['credito'],
                'no_entregado'   => $cuenta['no_entregado'],
                'devuelto'       => $cuenta['devuelto'],
                'debe_traer'     => $cuenta['debe_traer'],
                'efectivo'       => $cuenta['efectivo'],
                'cheques'        => $cuenta['cheques'],
                'transferencias' => $cuenta['transferencias'],
                'trajo'          => $cuenta['trajo'],
                'diferencia'     => $cuenta['diferencia'],
                'nota'           => $nota === '' ? null : mb_strtoupper($nota),
                'liquidada_at'   => now(),
                'liquidada_por'  => $usuario->id,
            ])->save();

            // Ya liquidado, el manifiesto no recibe más: lo que no se entregó va al abierto de hoy.
            $carga->manifiesto?->forceFill(['liquidado_at' => now()])->save();

            foreach ($pasan as $renglon) {
                $this->reposiciones->pasarAlSiguiente($renglon, $usuario);
            }

            Bitacora::anotar(
                $carga->manifiesto_id,
                AccionBitacora::Liquido,
                "Entregadas {$cuenta['entregadas']} de ".($cuenta['entregadas'] + $noSeEntregaron).' · debía traer '.lempiras($cuenta['debe_traer']).' · trajo '.lempiras($cuenta['trajo']).' · '.CuentaCarga::texto($cuenta['diferencia'])
                    .($carga->nota === null ? '' : ' · '.$carga->nota),
                $usuario,
            );

            return $carga;
        });
    }

    /**
     * @param array<int, string> $entregas
     */
    private function entregas(Carga $carga, array $entregas, User $usuario): void
    {
        $carga->load('renglones.factura.pedido');

        /** @var CargaFactura $renglon */
        foreach ($carga->renglones as $renglon) {
            $factura = $renglon->factura;
            $decision = $entregas[$factura->id] ?? CuentaCarga::ENTREGADA;

            $estado = match (true) {
                $factura->estaAnulada()           => EntregaFactura::Anulada,
                $decision === CuentaCarga::ANULAR => EntregaFactura::Anulada,
                default                           => EntregaFactura::Entregada,
            };

            if (! $factura->estaAnulada() && $decision === CuentaCarga::ANULAR) {
                $this->anular->ejecutar($factura->pedido, $usuario, $carga->manifiesto_id === null ? "CARGA {$carga->numero()}" : "MANIFIESTO {$carga->nombre()}");
            }

            $renglon->forceFill(['estado' => $estado])->save();
        }
    }

    /**
     * Los cambios que llevaba: entregados, salvo los que se marcaron "No se
     * entregó". En una carga de antes regresan a la bodega; los de un
     * manifiesto pasan al siguiente (se devuelven para hacerlo ya liquidado).
     *
     * @param array<int, string> $cambios [id del cambio (reposición) => entregada | otra_carga]
     *
     * @return list<CargaReposicion> los que pasan al manifiesto siguiente
     */
    private function cambios(Carga $carga, array $cambios, User $usuario): array
    {
        $renglones = $carga->cambios()->where('estado', EntregaFactura::EnRuta->value)->with(['carga', 'reposicion'])->get();
        $pasan = [];

        /** @var CargaReposicion $renglon */
        foreach ($renglones as $renglon) {
            if (($cambios[$renglon->reposicion_id] ?? CuentaCarga::ENTREGADA) !== CuentaCarga::OTRA_CARGA) {
                $this->reposiciones->entregar($renglon);
            } elseif ($carga->manifiesto_id === null) {
                $this->reposiciones->noSeEntrego($renglon, $usuario);
            } else {
                $pasan[] = $renglon;
            }
        }

        return $pasan;
    }

    /**
     * @param list<array{factura_id?: int|null, banco?: string|null, referencia?: string|null, monto: float}> $pagos
     */
    private function pagos(Carga $carga, string $tipo, array $pagos): void
    {
        $facturas = $carga->renglones->pluck('factura_id')->map(fn (mixed $id): int => (int) $id)->all();

        foreach ($pagos as $pago) {
            $facturaId = $pago['factura_id'] ?? null;

            $carga->pagos()->create([
                'tipo'       => $tipo,
                'factura_id' => $facturaId !== null && in_array($facturaId, $facturas, true) ? $facturaId : null,
                'banco'      => filled($pago['banco'] ?? null) ? mb_strtoupper(trim((string) $pago['banco'])) : null,
                'referencia' => filled($pago['referencia'] ?? null) ? mb_strtoupper(trim((string) $pago['referencia'])) : null,
                'monto'      => round($pago['monto'], 2),
            ]);
        }
    }
}
