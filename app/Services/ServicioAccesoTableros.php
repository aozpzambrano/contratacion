<?php

namespace App\Services;

use App\Models\User;

/**
 * Quien ve cada tablero (solo lectura). El acceso depende del rol, no de ver todos los procesos:
 *  - Administrador del sistema y Consulta: todos los tableros.
 *  - Jefe de Compras: Tablero Precontractual.
 *  - Jefe de Administradores de Contrato: Tablero Contractual.
 *  - Compras Estrategicas: Tablero Compras Estrategicas.
 *  - Gerente General: Tablero Gerente General.
 *  - Administrador de datos (CARGA_DATOS) y los demas roles: ningun tablero.
 */
class ServicioAccesoTableros
{
    public const PRECONTRACTUAL = 'precontractual';

    public const CONTRACTUAL = 'contractual';

    public const COMPRAS_ESTRATEGICAS = 'compras_estrategicas';

    public const GERENTE_GENERAL = 'gerente_general';

    /** Roles que ven todos los tableros. */
    public const ROLES_TODOS = ['ADMIN', 'CONSULTA'];

    /** tablero => roles propios de ese tablero. */
    public const ROLES = [
        self::PRECONTRACTUAL => ['COMPRAS_JEFE'],
        self::CONTRACTUAL => ['JEFE_ADMIN_CONTRATO'],
        self::COMPRAS_ESTRATEGICAS => ['COMPRAS_ESTRATEGICAS'],
        self::GERENTE_GENERAL => ['GERENTE_GENERAL'],
    ];

    public function puede(?User $usuario, string $tablero): bool
    {
        if ($usuario === null || ! $usuario->activo || ! isset(self::ROLES[$tablero])) {
            return false;
        }
        foreach (array_merge(self::ROLES_TODOS, self::ROLES[$tablero]) as $rol) {
            if ($usuario->tieneRol($rol)) {
                return true;
            }
        }

        return false;
    }

    /** El Gerente General ve el tablero completo aunque no tenga acceso a la lista de procesos. */
    public function veTodosLosProcesosEnSuTablero(User $usuario): bool
    {
        return $usuario->tieneRol('GERENTE_GENERAL');
    }
}
