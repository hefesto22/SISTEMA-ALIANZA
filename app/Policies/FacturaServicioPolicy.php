<?php

declare(strict_types=1);

namespace App\Policies;

use App\Domain\Jaremar\ServicioJaremar;
use App\Models\FacturaServicio;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

/**
 * Facturas a Jaremar: solo quien tiene el rol Facturas a Jaremar (Sophia) y
 * el super admin, y solo donde se le factura (en hosana, no). Emitidas no se
 * editan ni se borran: se anulan.
 */
class FacturaServicioPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return ServicioJaremar::activo() && $user->can('ViewAny:FacturaServicio');
    }

    public function view(User $user, FacturaServicio $factura): bool
    {
        return ServicioJaremar::activo() && $user->can('View:FacturaServicio');
    }

    public function create(User $user): bool
    {
        return ServicioJaremar::activo() && $user->can('Create:FacturaServicio');
    }

    /**
     * Volver a imprimirla o anularla.
     */
    public function anular(User $user, FacturaServicio $factura): bool
    {
        return ServicioJaremar::activo() && ! $factura->estaAnulada() && $user->can('Update:FacturaServicio');
    }

    public function update(): bool
    {
        return false;
    }

    public function delete(): bool
    {
        return false;
    }
}
