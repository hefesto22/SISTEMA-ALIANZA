<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\EstadoPedido;
use App\Models\Pedido;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Permisos Shield ("Accion:Pedido") + a quién le toca cada pedido:
 *  - el vendedor solo toca los suyos y solo mientras están pendientes;
 *  - el encargado de bodega ve, valida, corrige e imprime los de los
 *    vendedores de SU bodega;
 *  - administración puede con todos.
 */
class PedidoPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:Pedido');
    }

    public function view(User $user, Pedido $pedido): bool
    {
        return $user->can('View:Pedido') && $pedido->esVisiblePara($user);
    }

    public function create(User $user): bool
    {
        return $user->can('Create:Pedido');
    }

    public function update(User $user, Pedido $pedido): bool
    {
        return $user->can('Update:Pedido')
            && $pedido->estaPendiente()
            && $pedido->esVisiblePara($user);
    }

    /**
     * En la práctica "eliminar" es anular: el pedido queda con historial.
     */
    public function delete(User $user, Pedido $pedido): bool
    {
        return $user->can('Delete:Pedido')
            && $pedido->estaPendiente()
            && $pedido->esVisiblePara($user);
    }

    /**
     * Bodega valida lo que sale de un pedido pendiente.
     */
    public function validar(User $user, Pedido $pedido): bool
    {
        return $pedido->estaPendiente() && $this->leTocaABodega($user, $pedido);
    }

    /**
     * Corregir lo que sale de un pedido impreso el mismo día de su factura
     * (Pedido::seCorrigeTodavia), o de uno ya corregido que espera su
     * reimpresión. Uno validado que nunca se imprimió no se corrige: se
     * regresa a pendiente (regresarAPendiente; 2026-12-28, pedido del
     * cliente: «ese botón corregir que ya no aparezca»).
     */
    public function corregir(User $user, Pedido $pedido): bool
    {
        return $pedido->estaValidado() && ! self::regresaAPendiente($pedido) && $pedido->seCorrigeTodavia() && $this->leTocaABodega($user, $pedido);
    }

    /**
     * Pasarlo a crédito o a contado: bodega o administración, antes de
     * imprimir su factura (pendiente o por imprimir).
     */
    public function cambiarCondicion(User $user, Pedido $pedido): bool
    {
        return in_array($pedido->estado, [EstadoPedido::Pendiente, EstadoPedido::PorImprimir], true) && $this->leTocaABodega($user, $pedido);
    }

    /**
     * Regresarlo a Pendiente tal cual se validó (RegresarAPendiente,
     * 2026-12-28): bodega o administración, mientras esté por imprimir y no
     * se haya impreso nunca (lo impreso no se toca).
     */
    public function regresarAPendiente(User $user, Pedido $pedido): bool
    {
        return self::regresaAPendiente($pedido) && $this->leTocaABodega($user, $pedido);
    }

    /**
     * Validado y nunca impreso: por imprimir y sin una corrección que espere
     * su reimpresión.
     */
    private static function regresaAPendiente(Pedido $pedido): bool
    {
        return $pedido->estado === EstadoPedido::PorImprimir && ! $pedido->esReimpresion();
    }

    /**
     * Anular la factura de un pedido impreso que todavía no se liquidó
     * (AnularFacturaEnBodega, 2026-12-21): bodega o administración.
     */
    public function anularFactura(User $user, Pedido $pedido): bool
    {
        return $pedido->estado === EstadoPedido::Impreso && $this->leTocaABodega($user, $pedido);
    }

    /**
     * Imprimirlo cuenta como impresión (pasa a Impreso); los demás solo ven la hoja.
     */
    public function imprimir(User $user, Pedido $pedido): bool
    {
        return $pedido->estaValidado() && $this->leTocaABodega($user, $pedido);
    }

    /**
     * Administración, o el encargado de la bodega del pedido (las preventas
     * de hoy, desde la hora en que ya las ve: Pedido::bodegaTodaviaNoLoVe).
     */
    private function leTocaABodega(User $user, Pedido $pedido): bool
    {
        if (! $user->can('Validar:Pedido')) {
            return false;
        }

        return $user->veTodasLasBodegas()
            || ($user->bodega_id !== null && $pedido->bodega_id === $user->bodega_id && ! $pedido->bodegaTodaviaNoLoVe($user));
    }
}
