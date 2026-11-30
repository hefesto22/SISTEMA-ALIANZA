<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PlanPromocion;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Los planes del proveedor usan los permisos de promociones (Shield
 * "Accion:Promocion"), sin el vendedor:
 *  - administración los arma y los cambia: el plan es uno solo y ahí
 *    reparte el tope de cada línea entre las bodegas;
 *  - el encargado ve los que valen en su bodega, con lo que le toca a ella;
 *  - el vendedor no los ve: en la preventa ve las promociones del plan.
 * Un plan que ya se dio en pedidos no se borra.
 */
class PlanPromocionPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:Promocion') && ! $user->esVendedor();
    }

    public function view(User $user, PlanPromocion $plan): bool
    {
        return $user->can('View:Promocion') && ! $user->esVendedor() && $plan->esVisiblePara($user);
    }

    public function create(User $user): bool
    {
        return $user->can('Create:Promocion') && $user->veTodasLasBodegas();
    }

    public function update(User $user, PlanPromocion $plan): bool
    {
        return $user->can('Update:Promocion') && $user->veTodasLasBodegas();
    }

    public function delete(User $user, PlanPromocion $plan): bool
    {
        return $user->can('Delete:Promocion') && $user->veTodasLasBodegas() && ! $plan->seUso();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
