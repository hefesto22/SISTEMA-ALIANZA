<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Compra;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Permisos Shield ("Accion:Compra") + de qué bodega es la compra:
 * administración ve todas; el encargado, solo las de su bodega.
 *
 * La compra por validar se edita (2026-12-21); la validada ya no: movió
 * existencia y costos. Cualquiera de las dos se anula (AnularCompra). No
 * se borran.
 */
class CompraPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:Compra');
    }

    public function view(User $user, Compra $compra): bool
    {
        return $user->can('View:Compra')
            && ($user->veTodasLasBodegas() || ($user->bodega_id !== null && $compra->bodega_id === $user->bodega_id));
    }

    public function create(User $user): bool
    {
        return $user->can('Create:Compra');
    }

    /**
     * Solo la que está por validar, quien registra compras y en su bodega.
     */
    public function update(User $user, Compra $compra): bool
    {
        return ! $compra->estaValidada() && $this->anular($user, $compra);
    }

    /**
     * La que no está anulada, quien registra compras y en su bodega.
     */
    public function anular(User $user, Compra $compra): bool
    {
        return ! $compra->estaAnulada()
            && $user->can('Create:Compra')
            && ($user->veTodasLasBodegas() || ($user->bodega_id !== null && $compra->bodega_id === $user->bodega_id));
    }

    public function delete(User $user, Compra $compra): bool
    {
        return false;
    }
}
