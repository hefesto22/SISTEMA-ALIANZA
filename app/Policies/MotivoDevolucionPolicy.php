<?php

declare(strict_types=1);

namespace App\Policies;

use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

/**
 * Permisos en formato Shield ("Accion:MotivoDevolucion"); se asignan por rol
 * desde el panel (Roles) o con RolesSistemaSeeder. No se borran: se
 * desactivan (las devoluciones los conservan).
 */
class MotivoDevolucionPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:MotivoDevolucion');
    }

    public function view(AuthUser $authUser): bool
    {
        return $authUser->can('View:MotivoDevolucion');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:MotivoDevolucion');
    }

    public function update(AuthUser $authUser): bool
    {
        return $authUser->can('Update:MotivoDevolucion');
    }

    public function delete(): bool
    {
        return false;
    }

    public function deleteAny(): bool
    {
        return false;
    }
}
