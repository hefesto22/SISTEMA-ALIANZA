<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Promocion;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Permisos Shield ("Accion:Promocion") + quién pone las promociones:
 *  - administración y el rol Promociones arman y cambian las de todas las
 *    bodegas (2026-12-16: solo Sophia, administración y el super admin);
 *  - el encargado ve las que valen en su bodega, sin cambiarlas;
 *  - el vendedor ve las que valen en su bodega.
 */
class PromocionPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->can('ViewAny:Promocion');
    }

    public function view(User $user, Promocion $promocion): bool
    {
        return $user->can('View:Promocion') && $promocion->esVisiblePara($user);
    }

    public function create(User $user): bool
    {
        return $user->can('Create:Promocion') && $user->poneLasPromociones();
    }

    public function update(User $user, Promocion $promocion): bool
    {
        return $user->can('Update:Promocion') && $promocion->esEditablePor($user);
    }

    public function delete(User $user, Promocion $promocion): bool
    {
        return $user->can('Delete:Promocion') && $promocion->esEditablePor($user);
    }

    public function restore(User $user, Promocion $promocion): bool
    {
        return $user->can('Restore:Promocion') && $promocion->esEditablePor($user);
    }

    public function forceDelete(User $user, Promocion $promocion): bool
    {
        return $user->can('ForceDelete:Promocion') && $promocion->esEditablePor($user);
    }

    public function forceDeleteAny(User $user): bool
    {
        return $user->can('ForceDeleteAny:Promocion');
    }

    public function restoreAny(User $user): bool
    {
        return $user->can('RestoreAny:Promocion');
    }

    public function replicate(User $user, Promocion $promocion): bool
    {
        return $user->can('Replicate:Promocion') && $promocion->esEditablePor($user);
    }

    public function reorder(User $user): bool
    {
        return $user->can('Reorder:Promocion');
    }
}
