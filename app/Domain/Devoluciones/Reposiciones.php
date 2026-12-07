<?php

declare(strict_types=1);

namespace App\Domain\Devoluciones;

use App\Domain\Inventario\AbrirSiFaltan;
use App\Domain\Inventario\ModoInventario;
use App\Domain\Inventario\MoverExistencia;
use App\Enums\AccionBitacora;
use App\Enums\EntregaFactura;
use App\Enums\EstadoReposicion;
use App\Enums\TipoMovimiento;
use App\Models\Bitacora;
use App\Models\CargaReposicion;
use App\Models\Devolucion;
use App\Models\Existencia;
use App\Models\Manifiesto;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\Reposicion;
use App\Models\User;

/**
 * Los cambios por entregar: lo que se le debe llevar a un cliente por un
 * cambio por cambio.
 *
 *  - Al registrar el cambio (RegistrarDevolucion) queda Por entregar: al
 *    mismo cliente o, si a él ya se le dio con producto del pedido de otro
 *    cliente, a ese otro (el que se quedó esperando). Es su orden de
 *    cambio (CAM-000001, OrdenesDeCambio).
 *  - Al imprimir la orden por primera vez (apartar()) sale de la bodega
 *    (kárdex "Reposición") y va con el manifiesto abierto de ese día (si ya
 *    se está liquidando, con el del día siguiente: Manifiesto::paraLoQueSigue):
 *    sale en sus hojas y entra en su liquidación (LiquidacionDelManifiesto,
 *    queda En ruta).
 *  - Al liquidar el manifiesto (LiquidarCarga): entregada, o no se entregó y
 *    pasa al manifiesto que sigue (pasarAlSiguiente(); no vuelve a la
 *    bodega, sigue apartada para ese cliente).
 *
 * Las de las cargas de antes salían de la bodega al subirlas al camión: si
 * no se entregaron, regresan a la bodega y vuelven a Por imprimir
 * (noSeEntrego()).
 *
 * Los movimientos del kárdex quedan con el pedido de la devolución (así se
 * deshacen si ese pedido de prueba se borra).
 */
final class Reposiciones
{
    /** Lo que se carga para mostrarlo (quién, su ruta y lo que se le lleva). */
    public const DATOS = ['cliente.municipio', 'pedido.ruta', 'pedido.vendedor', 'devolucion.factura', 'devolucion.items.presentacion.unidadMedida', 'devolucion.items.presentacion.producto'];

    public function __construct(
        private readonly MoverExistencia $mover,
        private readonly AbrirSiFaltan $abrirSiFaltan,
    ) {}

    /**
     * Lo que se le debe por el cambio $devolucion del pedido $pedido: a ese
     * cliente o al del pedido $seLeDebeA (su producto se le dio al primero).
     * En un faltante, lo que le faltó de su factura.
     */
    public function crear(Devolucion $devolucion, Pedido $pedido, ?Pedido $seLeDebeA = null): Reposicion
    {
        $para = $seLeDebeA ?? $pedido;

        return Reposicion::query()->create([
            'devolucion_id' => $devolucion->id,
            'bodega_id'     => $pedido->bodega_id,
            'cliente_id'    => $para->cliente_id,
            'pedido_id'     => $para->id,
            'estado'        => EstadoReposicion::PorEntregar,
            'nota'          => match (true) {
                $seLeDebeA !== null => mb_strtoupper("Se le quedó debiendo: lo de su pedido se le dio a {$pedido->cliente->nombre} ({$devolucion->numero})"),
                $devolucion->falto  => mb_strtoupper("Le faltó en la entrega ({$devolucion->numero})"),
                default             => null,
            },
        ]);
    }

    /**
     * Al imprimir su orden por primera vez: sale de la bodega y va con el
     * manifiesto abierto de hoy (si ya se está liquidando, con el de
     * mañana: Manifiesto::paraLoQueSigue). $reposicion debe venir bloqueada.
     */
    public function apartar(Reposicion $reposicion, User $usuario): void
    {
        $manifiesto = Manifiesto::paraLoQueSigue($reposicion->bodega_id);
        $this->mover($reposicion, -1, $usuario, "VA CON EL MANIFIESTO {$manifiesto->codigo}");
        $reposicion->forceFill(['manifiesto_id' => $manifiesto->id])->save();

        Bitacora::anotar($manifiesto->id, AccionBitacora::Orden, "{$reposicion->numero} · {$reposicion->cliente->nombre} · salió de la bodega: {$reposicion->texto()}", $usuario, $reposicion->pedido_id);
    }

    /**
     * Al liquidar: se le entregó.
     */
    public function entregar(CargaReposicion $renglon): void
    {
        $renglon->forceFill(['estado' => EntregaFactura::Entregada])->save();
        $renglon->reposicion->forceFill(['estado' => EstadoReposicion::Entregada, 'entregada_at' => now()])->save();
    }

    /**
     * Al liquidar un manifiesto: no se le entregó. Sigue apartada (no vuelve
     * a la bodega) y pasa al manifiesto abierto de hoy (en la bitácora de
     * los dos).
     */
    public function pasarAlSiguiente(CargaReposicion $renglon, User $usuario): void
    {
        $reposicion = $renglon->reposicion;
        $antes = $reposicion->manifiesto_id;
        $siguiente = Manifiesto::paraLoQueSigue($reposicion->bodega_id);
        $renglon->forceFill(['estado' => EntregaFactura::OtraCarga])->save();
        $reposicion->forceFill([
            'estado'        => EstadoReposicion::PorEntregar,
            'manifiesto_id' => $siguiente->id,
        ])->save();

        $deAntes = $antes === null ? '' : (string) Manifiesto::query()->whereKey($antes)->value('codigo');
        Bitacora::anotar($antes, AccionBitacora::PasoOrden, "{$reposicion->numero} · {$reposicion->cliente->nombre} · pasa al {$siguiente->codigo}", $usuario, $reposicion->pedido_id);
        Bitacora::anotar($siguiente->id, AccionBitacora::LlegoOrden, "{$reposicion->numero} · {$reposicion->cliente->nombre} · no se entregó en el {$deAntes}", $usuario, $reposicion->pedido_id);
    }

    /**
     * Al liquidar una carga de antes: no se le entregó. Regresa a la bodega y
     * vuelve a Por imprimir (al imprimirla otra vez sale y toma su manifiesto).
     */
    public function noSeEntrego(CargaReposicion $renglon, User $usuario): void
    {
        $reposicion = $renglon->reposicion;
        $this->mover($reposicion, 1, $usuario, "NO SE ENTREGÓ EN LA CARGA {$renglon->carga->numero()}");
        $renglon->forceFill(['estado' => EntregaFactura::OtraCarga])->save();
        $reposicion->forceFill(['estado' => EstadoReposicion::PorEntregar, 'impresa_at' => null, 'manifiesto_id' => null])->save();
    }

    /**
     * Ya se le dio sin pasar por una liquidación (la operación de demostración):
     * sale de la bodega y queda entregada (su orden, como impresa).
     */
    public function entregarSinCarga(Reposicion $reposicion, User $usuario): void
    {
        $this->mover($reposicion, -1, $usuario, 'ENTREGADO');
        $reposicion->forceFill([
            'estado'       => EstadoReposicion::Entregada,
            'entregada_at' => now(),
            'impresa_at'   => $reposicion->impresa_at ?? now(),
            'impresiones'  => max(1, $reposicion->impresiones),
        ])->save();
    }

    /**
     * Saca ($signo = -1) o regresa (1) lo del cambio en la bodega. Si salen
     * sueltas y no alcanzan, se abre sola una caja (AbrirSiFaltan).
     */
    private function mover(Reposicion $reposicion, int $signo, User $usuario, string $detalle): void
    {
        // Con stock infinito (la bodega o el producto) lo del cambio no mueve la existencia.
        if (ModoInventario::stockInfinito($reposicion->bodega_id)) {
            return;
        }

        $devolucion = $reposicion->devolucion;
        $nota = mb_strtoupper("Cambio {$devolucion->numero} · para {$reposicion->cliente->nombre} · {$detalle}");

        $filas = $reposicion->productos();
        $sinLimite = ModoInventario::sinLimite(array_map(fn (array $fila): Producto => $fila['presentacion']->producto, $filas), $reposicion->bodega_id);

        foreach ($filas as $fila) {
            $presentacion = $fila['presentacion'];

            if (in_array($presentacion->producto_id, $sinLimite, true)) {
                continue;
            }

            if ($signo < 0 && $presentacion->es_base) {
                $falta = $fila['cantidad'] - Existencia::de($reposicion->bodega_id, $presentacion->id);
                $this->abrirSiFaltan->ejecutar($reposicion->bodega_id, $presentacion->producto_id, $falta, $usuario, $devolucion->pedido_id, $nota);
            }

            $this->mover->ejecutar($reposicion->bodega_id, $presentacion->refresh(), $signo * $fila['cantidad'], TipoMovimiento::Reposicion, $usuario, pedidoId: $devolucion->pedido_id, nota: $nota);
        }
    }
}
