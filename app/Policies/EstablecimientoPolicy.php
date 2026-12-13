<?php

namespace App\Policies;

use App\Models\User;

/**
 * Catalogo de establecimientos: lo administra quien tiene establecimientos.crear / establecimientos.editar
 * (Administrador); los demas roles lo consultan. Los establecimientos no se eliminan: se desactivan.
 */
class EstablecimientoPolicy extends PoliticaPorPermiso
{
    protected function modulo(): string
    {
        return 'establecimientos';
    }

    public function delete(User $user, mixed $registro = null): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
