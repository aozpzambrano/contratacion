<?php

namespace App\Policies;

use App\Models\User;

/**
 * Rondas de contratacion: las ven los roles con "rondas.ver"; las crean y editan el Jefe de Compras y el Administrador.
 * No se eliminan: agrupan procesos con historial (se desactivan).
 */
class RondaPolicy extends PoliticaPorPermiso
{
    protected function modulo(): string
    {
        return 'rondas';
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
