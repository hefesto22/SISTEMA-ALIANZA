<?php

declare(strict_types=1);

namespace App\Domain\Cargas;

use App\Domain\Devoluciones\Reposiciones;
use App\Domain\Exceptions\ReglaNegocioException;
use App\Domain\Pedidos\AnularNoEntregado;
use App\Enums\AccionBitacora;
use App\Enums\EntregaFactura;
use App\Enums\EstadoCarga;
use App\Enums\MotivoDiferencia;
use App\Enums\MotivoNoEntrega;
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
 *    bodega). La que no se entregó lleva por qué (MotivoNoEntrega,
 *    obligatorio desde el 2026-12-10; "Otro" con la explicación): queda en
 *    su renglón, en el motivo de la factura anulada y en la bitácora. Las
 *    que se anularon al corregir el pedido quedan anuladas.
 *  - Cada orden de cambio que iba: entregada (lo normal) o no se entregó:
 *    pasa al manifiesto abierto de hoy (en una carga de antes, regresa a la
 *    bodega; Reposiciones).
 *  - Lo que trajo: efectivo, y los cheques y las transferencias uno por
 *    uno (de qué factura, banco, número o referencia, monto).
 *  - Se guarda el cuadre (CuentaCarga). Una diferencia de centavos (menos
 *    de L 1.00) se liquida en número cerrado, sin motivo (redondeo). Si
 *    falta o sobra L 1.00 o más, se escoge por qué (MotivoDiferencia) y la
 *    nota, que lo explica, es obligatoria. Los dos quedan en la liquidación
 *    y en la bitácora del manifiesto.
 *
 * Un manifiesto no se liquida si se imprimió una factura suya después de
 * abrir la liquidación. Sus pedidos que no se imprimieron (no salieron)
 * pasan al manifiesto que sigue (2026-12-19; antes no dejaban liquidarlo);
 * la de solo un vendedor sí pide impresos los suyos. Queda Liquidada (y el
 * manifiesto, liquidado) y ya no cambia.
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
     *     no_entregas?: array<int, array{motivo?: MotivoNoEntrega|string|null, nota?: string|null}>,
     *     cambios?: array<int, string>,
     *     efectivo: float,
     *     cheques: list<array{factura_id?: int|null, banco?: string|null, referencia?: string|null, monto: float}>,
     *     transferencias: list<array{factura_id?: int|null, banco?: string|null, referencia?: string|null, monto: float}>,
     *     motivo?: MotivoDiferencia|string|null,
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

            // Cada factura que no se entregó, con por qué (antes de anular nada).
            $anuladas = self::noSeEntregaron($carga, $datos['entregas'], $datos['no_entregas'] ?? []);

            $cuenta = CuentaCarga::de(
                $carga,
                $datos['entregas'],
                $datos['efectivo'],
                array_map(fn (array $pago): float => (float) $pago['monto'], $datos['cheques']),
                array_map(fn (array $pago): float => (float) $pago['monto'], $datos['transferencias']),
            );

            $nota = trim((string) ($datos['nota'] ?? ''));
            $motivo = self::motivo($datos['motivo'] ?? null, $cuenta['diferencia'], $nota);

            $this->entregas($carga, $datos['entregas'], $anuladas, $usuario);
            $pasan = $this->cambios($carga, $datos['cambios'] ?? [], $usuario);
            $this->pagos($carga, CargaPago::CHEQUE, $datos['cheques']);
            $this->pagos($carga, CargaPago::TRANSFERENCIA, $datos['transferencias']);

            $carga->forceFill([
                'estado'            => EstadoCarga::Liquidada,
                'entregado'         => $cuenta['entregado'],
                'credito'           => $cuenta['credito'],
                'no_entregado'      => $cuenta['no_entregado'],
                'devuelto'          => $cuenta['devuelto'],
                'debe_traer'        => $cuenta['debe_traer'],
                'efectivo'          => $cuenta['efectivo'],
                'cheques'           => $cuenta['cheques'],
                'transferencias'    => $cuenta['transferencias'],
                'trajo'             => $cuenta['trajo'],
                'diferencia'        => $cuenta['diferencia'],
                'motivo_diferencia' => $motivo,
                'nota'              => $nota === '' ? null : mb_strtoupper($nota),
                'liquidada_at'      => now(),
                'liquidada_por'     => $usuario->id,
            ])->save();

            // Ya liquidado, el manifiesto no recibe más: lo que no se entregó va al abierto de hoy.
            // La de solo un vendedor no lo cierra: falta la general, con lo de los demás.
            // Lo que no se imprimió no salió: pasa al que sigue (ya liquidado, este no lo recibe).
            $manifiesto = $carga->esDeUnVendedor() ? null : $carga->manifiesto;

            if ($manifiesto !== null) {
                $manifiesto->forceFill(['liquidado_at' => now()])->save();
                LiquidacionDelManifiesto::pasarLoQueNoSeImprimio($manifiesto, $usuario);
            }

            foreach ($pasan as $renglon) {
                $this->reposiciones->pasarAlSiguiente($renglon, $usuario);
            }

            $detalle = "Entregadas {$cuenta['entregadas']} de ".($cuenta['entregadas'] + count($anuladas)).' · debía traer '.lempiras($cuenta['debe_traer']).' · trajo '.lempiras($cuenta['trajo']).' · '.CuentaCarga::texto($cuenta['diferencia'])
                .($motivo === null ? '' : ' · '.$motivo->getLabel())
                .($carga->nota === null ? '' : ' · '.$carga->nota);

            // Una salida queda en la bitácora de cada manifiesto suyo, y el que ya no tiene nada que liquidar se cierra.
            if ($carga->esSalida()) {
                foreach (array_keys(Salidas::manifiestosDe($carga)) as $manifiestoId) {
                    Bitacora::anotar($manifiestoId, AccionBitacora::LiquidoSalida, $carga->nombre().' · '.$detalle, $usuario);
                }

                Salidas::cerrarManifiestos($carga, $usuario);
            } else {
                Bitacora::anotar(
                    $carga->manifiesto_id,
                    AccionBitacora::Liquido,
                    ($carga->esDeUnVendedor() ? 'Solo las de '.$carga->nombreDelVendedor().' · ' : '').$detalle,
                    $usuario,
                );
            }

            return $carga;
        });
    }

    /**
     * El motivo, si la diferencia lo pide (falta o sobra L 1.00 o más): tiene
     * que servir para esa diferencia y la nota tiene que explicarlo. Con
     * centavos o si cuadra, no lleva motivo.
     */
    private static function motivo(mixed $motivo, float $diferencia, string $nota): ?MotivoDiferencia
    {
        if (! CuentaCarga::pideMotivo($diferencia)) {
            return null;
        }

        $motivo = $motivo instanceof MotivoDiferencia ? $motivo : (is_string($motivo) ? MotivoDiferencia::tryFrom($motivo) : null);

        if ($motivo === null || ! $motivo->sirvePara($diferencia)) {
            throw new ReglaNegocioException(CuentaCarga::texto($diferencia).': escoja por qué '.($diferencia < 0 ? 'falta' : 'sobra').'.');
        }

        if ($nota === '') {
            throw new ReglaNegocioException(CuentaCarga::texto($diferencia).': explique en la nota qué pasó.');
        }

        return $motivo;
    }

    /**
     * Las facturas vigentes que no se entregaron, cada una con por qué: es
     * obligatorio, y "Otro" lleva la explicación.
     *
     * @param array<int, string> $entregas
     * @param array<int, array{motivo?: MotivoNoEntrega|string|null, nota?: string|null}> $porQue
     *
     * @return array<int, array{motivo: MotivoNoEntrega, nota: string|null}>
     */
    private static function noSeEntregaron(Carga $carga, array $entregas, array $porQue): array
    {
        $anuladas = [];

        /** @var CargaFactura $renglon */
        foreach ($carga->renglones as $renglon) {
            $factura = $renglon->factura;

            if ($factura->estaAnulada() || ($entregas[$factura->id] ?? CuentaCarga::ENTREGADA) !== CuentaCarga::ANULAR) {
                continue;
            }

            $dato = $porQue[$factura->id] ?? [];
            $motivo = $dato['motivo'] ?? null;
            $motivo = $motivo instanceof MotivoNoEntrega ? $motivo : (is_string($motivo) ? MotivoNoEntrega::tryFrom($motivo) : null);
            $nota = mb_strtoupper(trim((string) ($dato['nota'] ?? '')));
            $cual = 'Factura '.HojaDeCarga::corto($factura->numero).' ('.$factura->cliente_nombre.')';

            if ($motivo === null) {
                throw new ReglaNegocioException("{$cual}: escoja por qué no se entregó.");
            }

            if ($motivo->pideNota() && $nota === '') {
                throw new ReglaNegocioException("{$cual}: explique por qué no se entregó.");
            }

            $anuladas[$factura->id] = ['motivo' => $motivo, 'nota' => $motivo->pideNota() ? mb_substr($nota, 0, 150) : null];
        }

        return $anuladas;
    }

    /**
     * @param array<int, string> $entregas
     * @param array<int, array{motivo: MotivoNoEntrega, nota: string|null}> $anuladas las que no se entregaron, con por qué
     */
    private function entregas(Carga $carga, array $entregas, array $anuladas, User $usuario): void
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
                ['motivo' => $motivo, 'nota' => $nota] = $anuladas[$factura->id];

                // "NO SE ENTREGÓ: CLIENTE CERRADO · MANIFIESTO MAN-SB-00002" (en "Otro", la explicación).
                $this->anular->ejecutar(
                    $factura->pedido,
                    $usuario,
                    mb_strtoupper($motivo->pideNota() ? (string) $nota : $motivo->getLabel()).' · '.match (true) {
                        $carga->esSalida()             => "SALIDA {$carga->nombre()}",
                        $carga->manifiesto_id === null => "CARGA {$carga->numero()}",
                        default                        => "MANIFIESTO {$carga->nombre()}",
                    },
                );

                $renglon->forceFill(['motivo_no_entrega' => $motivo, 'nota_no_entrega' => $nota]);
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
            } elseif ($carga->manifiesto_id === null && ! $carga->esSalida()) {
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
