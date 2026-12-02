<?php

namespace App\Policies;

use App\Models\User;

/**
 * Modulo Proveedores: solo quien puede editarlos (Jefe de Compras y Administrador).
 * El analista y la unidad requirente registran ofertas, pero no administran proveedores.
 */
class ProveedorPolicy extends PoliticaPorPermiso
{
    protected function modulo(): string
    {
        return 'proveedores';
    }

    public function viewAny(User $user): bool
    {
        return $this->puede($user, 'editar');
    }

    public function view(User $user, mixed $registro = null): bool
    {
        return $this->puede($user, 'editar');
    }

    public function create(User $user): bool
    {
        return $this->puede($user, 'crear');
    }

    public function update(User $user, mixed $registro = null): bool
    {
        return $this->puede($user, 'editar');
    }

    /** Tienen ofertas asociadas: se desactivan o se fusionan, no se eliminan. */
    public function delete(User $user, mixed $registro = null): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
