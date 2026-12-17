<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\PlanPromocion;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Los planes del proveedor usan los permisos de promociones (Shield
 * "Accion:Promocion"), sin el vendedor:
 *  - administración y el rol Promociones los arman y los cambian: el plan
 *    es uno solo, vale en todas las bodegas y ahí reparte el tope de cada
 *    línea entre ellas;
 *  - el encargado los ve, con lo que le toca a su bodega;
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
        return $user->can('View:Promocion') && ! $user->esVendedor();
    }

    public function create(User $user): bool
    {
        return $user->can('Create:Promocion') && $user->poneLasPromociones();
    }

    public function update(User $user, PlanPromocion $plan): bool
    {
        return $user->can('Update:Promocion') && $user->poneLasPromociones();
    }

    public function delete(User $user, PlanPromocion $plan): bool
    {
        return $user->can('Delete:Promocion') && $user->poneLasPromociones() && ! $plan->seUso();
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
