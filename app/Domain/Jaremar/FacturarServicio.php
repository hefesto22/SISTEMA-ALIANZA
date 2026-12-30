<?php

declare(strict_types=1);

namespace App\Domain\Jaremar;

use App\Domain\Exceptions\ReglaNegocioException;
use App\Enums\EstadoFactura;
use App\Models\Bodega;
use App\Models\Cai;
use App\Models\DatosFiscales;
use App\Models\FacturaServicio;
use App\Models\FacturaServicioItem;
use App\Models\User;
use App\Support\Texto;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Emite, vuelve a imprimir y anula la factura del mes a Jaremar
 * (ServicioJaremar), con el siguiente número del CAI de Santa Rosa de
 * Copán: el mismo correlativo que las facturas de los pedidos (el CAI queda
 * tomado hasta terminar, así no se repite ni se salta un número).
 *
 * Una vigente por mes: si está mala se anula y se hace otra, que sale como
 * la que la sustituye.
 */
final class FacturarServicio
{
    /**
     * @param array<array-key, mixed> $ventas [código de la sede => venta para pago]
     * @param array<array-key, mixed> $tarifas [código de la sede => por ciento]
     *
     * @throws ReglaNegocioException
     */
    public function emitir(CarbonInterface $mes, array $ventas, array $tarifas, User $usuario): FacturaServicio
    {
        return DB::transaction(function () use ($mes, $ventas, $tarifas, $usuario): FacturaServicio {
            self::revisar($mes, $ventas, $tarifas);

            $bodega = self::bodega();
            $cai = Cai::paraBodega($bodega->id, bloquear: true) ?? throw self::sinCai($bodega);

            // Con el CAI tomado, otra persona ya no puede hacer la del mismo mes al mismo tiempo.
            if (self::delMes($mes) !== null) {
                throw self::yaTiene($mes);
            }

            $correlativo = $cai->siguiente;
            $cai->siguiente = $correlativo + 1;
            $cai->save();

            [$datos, $renglones] = self::datos($mes, $ventas, $tarifas, $bodega, $cai, $correlativo);

            $factura = FacturaServicio::query()->create($datos + [
                'emitida_por'    => $usuario->id,
                'impresiones'    => 1,
                'reemplaza_a_id' => self::porSustituir($mes)?->id,
            ]);
            $factura->items()->createMany($renglones);

            return $factura;
        });
    }

    /**
     * La factura como saldría ahora, con el siguiente número del CAI, sin
     * guardarla ni gastar el número: para verla antes de facturar.
     *
     * @param array<array-key, mixed> $ventas
     * @param array<array-key, mixed> $tarifas
     *
     * @throws ReglaNegocioException
     */
    public static function borrador(CarbonInterface $mes, array $ventas, array $tarifas): FacturaServicio
    {
        self::revisar($mes, $ventas, $tarifas);

        $bodega = self::bodega();
        $cai = Cai::paraBodega($bodega->id) ?? throw self::sinCai($bodega);
        [$datos, $renglones] = self::datos($mes, $ventas, $tarifas, $bodega, $cai, $cai->siguiente);

        return (new FacturaServicio)
            ->forceFill($datos)
            ->setRelation('bodega', $bodega)
            ->setRelation('reemplazaA', self::porSustituir($mes))
            ->setRelation('items', new Collection(array_map(fn (array $renglon): FacturaServicioItem => (new FacturaServicioItem)->forceFill($renglon), $renglones)));
    }

    /**
     * Otra vez la misma hoja; se cuenta.
     *
     * @throws ReglaNegocioException
     */
    public function reimprimir(FacturaServicio $factura): FacturaServicio
    {
        if ($factura->estaAnulada()) {
            throw new ReglaNegocioException("La factura {$factura->numero} está anulada: no se imprime.");
        }

        $factura->increment('impresiones');

        return $factura;
    }

    /**
     * Anulada no se borra: la hoja se retira y se guarda marcada ANULADA (Art. 41, Acuerdo 481-2017).
     *
     * @throws ReglaNegocioException
     */
    public function anular(FacturaServicio $factura, User $usuario, string $motivo): FacturaServicio
    {
        $motivo = trim($motivo);

        if ($motivo === '') {
            throw new ReglaNegocioException('Escriba por qué se anula.');
        }

        return DB::transaction(function () use ($factura, $usuario, $motivo): FacturaServicio {
            $factura = FacturaServicio::query()->lockForUpdate()->findOrFail($factura->id);

            if (! $factura->estaAnulada()) {
                $factura->forceFill([
                    'estado'           => EstadoFactura::Anulada,
                    'anulada_at'       => now(),
                    'anulada_por'      => $usuario->id,
                    'motivo_anulacion' => mb_substr(Texto::mayusculas($motivo), 0, 255),
                ])->save();
            }

            return $factura;
        });
    }

    /**
     * La factura vigente de ese mes, si ya se hizo.
     */
    public static function delMes(CarbonInterface $mes): ?FacturaServicio
    {
        return FacturaServicio::query()->vigentes()->whereDate('mes', $mes->toDateString())->first();
    }

    /**
     * La última anulada de ese mes que ninguna otra sustituyó.
     */
    private static function porSustituir(CarbonInterface $mes): ?FacturaServicio
    {
        return FacturaServicio::query()
            ->where('estado', EstadoFactura::Anulada)
            ->whereDate('mes', $mes->toDateString())
            ->whereDoesntHave('reemplazo')
            ->latest('id')
            ->first();
    }

    /**
     * @param array<array-key, mixed> $ventas
     * @param array<array-key, mixed> $tarifas
     */
    private static function revisar(CarbonInterface $mes, array $ventas, array $tarifas): void
    {
        if (! DatosFiscales::actual()->estanCompletos()) {
            throw new ReglaNegocioException('Faltan los datos fiscales (razón social, RTN y dirección). Llénelos en Administración > CAI y datos fiscales.');
        }

        if (self::delMes($mes) !== null) {
            throw self::yaTiene($mes);
        }

        if (ServicioJaremar::renglones($mes, $ventas, $tarifas) === []) {
            throw new ReglaNegocioException('Escriba la venta para pago de las sedes, como viene en la hoja de Jaremar.');
        }
    }

    private static function bodega(): Bodega
    {
        return ServicioJaremar::bodega() ?? throw new ReglaNegocioException('No existe la bodega '.ServicioJaremar::BODEGA.', con cuyo CAI se le factura a Jaremar.');
    }

    private static function sinCai(Bodega $bodega): ReglaNegocioException
    {
        return new ReglaNegocioException("La bodega {$bodega->nombre} no tiene un CAI vigente (sin configurar, vencido o sin números disponibles). Configúrelo en Administración > CAI y datos fiscales.");
    }

    private static function yaTiene(CarbonInterface $mes): ReglaNegocioException
    {
        return new ReglaNegocioException(ServicioJaremar::nombreDelMes($mes).' ya tiene factura ('.self::delMes($mes)?->numero.'). Si está mala, anúlela en el listado antes de hacer otra.');
    }

    /**
     * Lo que se guarda: la autorización, el cliente y los montos quedan como copia del momento en que se emitió.
     *
     * @param array<array-key, mixed> $ventas
     * @param array<array-key, mixed> $tarifas
     *
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     */
    private static function datos(CarbonInterface $mes, array $ventas, array $tarifas, Bodega $bodega, Cai $cai, int $correlativo): array
    {
        $renglones = ServicioJaremar::renglones($mes, $ventas, $tarifas);
        $gravado = round(array_sum(array_column($renglones, 'subtotal')), 2);
        $isv = round(array_sum(array_column($renglones, 'isv')), 2);

        return [[
            'mes'               => $mes->toDateString(),
            'bodega_id'         => $bodega->id,
            'cai_id'            => $cai->id,
            'numero'            => $cai->numero($correlativo),
            'correlativo'       => $correlativo,
            'cai'               => $cai->cai,
            'rango_desde'       => $cai->numero($cai->rango_desde),
            'rango_hasta'       => $cai->numero($cai->rango_hasta),
            'fecha_limite'      => $cai->fecha_limite,
            'fecha_emision'     => now(),
            'cliente_nombre'    => ServicioJaremar::CLIENTE,
            'cliente_rtn'       => ServicioJaremar::CLIENTE_RTN,
            'cliente_telefono'  => ServicioJaremar::CLIENTE_TELEFONO,
            'cliente_direccion' => ServicioJaremar::CLIENTE_DIRECCION,
            'vendedor'          => ServicioJaremar::VENDEDOR,
            'importe_gravado'   => $gravado,
            'isv'               => $isv,
            'total'             => round($gravado + $isv, 2),
        ], $renglones];
    }
}
