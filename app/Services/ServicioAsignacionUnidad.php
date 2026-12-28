<?php

namespace App\Services;

use App\Models\AsignacionProceso;
use App\Models\Fase;
use App\Models\Proceso;
use App\Models\Rol;
use App\Models\User;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Asignacion de la unidad requirente a procesos ya existentes (p. ej. los de la carga inicial, que nacen sin unidad).
 * La hace el Administrador de datos o el Administrador del sistema (permiso procesos.asignar_unidad_requirente).
 * Un usuario de la unidad puede tener varios procesos; un proceso puede tener mas de una persona de la unidad.
 */
class ServicioAsignacionUnidad
{
    public const ROL = 'UNIDAD_REQUIRENTE';

    public const PERMISO = 'procesos.asignar_unidad_requirente';

    public function puedeAsignar(User $usuario): bool
    {
        return $usuario->activo && $usuario->tienePermiso(self::PERMISO);
    }

    /** Usuarios activos con el rol Unidad requirente: [id => nombre]. */
    public function unidades(): array
    {
        return User::query()->where('activo', true)
            ->whereHas('roles', fn ($q) => $q->where('roles.codigo', self::ROL)->where('roles.activo', true))
            ->orderBy('name')->pluck('name', 'id')->all();
    }

    /** Personas de la unidad asignadas hoy al proceso. */
    public function asignadas(Proceso $proceso): Collection
    {
        return $proceso->asignaciones()->where('activo', true)
            ->where('rol_id', Rol::where('codigo', self::ROL)->value('id'))
            ->with('usuario:id,name')->get()->pluck('usuario.name');
    }

    /**
     * Asigna la unidad a los procesos indicados (todo o nada). Con $reemplazar se cierran las demas asignaciones de unidad
     * de cada proceso; sin ello se suma a las que ya tiene. Si la persona ya esta asignada no se duplica.
     *
     * @param  array<int, int|string>  $procesoIds
     * @return array{asignados: int, ya_asignados: int}
     */
    public function asignar(array $procesoIds, User $unidad, User $por, bool $reemplazar = false): array
    {
        if (! $this->puedeAsignar($por)) {
            throw new DomainException('No tiene permiso para asignar la unidad requirente.');
        }
        if (! $unidad->activo || ! $unidad->tieneRol(self::ROL)) {
            throw new DomainException('El usuario elegido no es un usuario activo de la unidad requirente.');
        }
        $ids = collect($procesoIds)->map(fn ($i) => (int) $i)->unique()->values();
        if ($ids->isEmpty()) {
            throw new DomainException('Seleccione al menos un proceso.');
        }

        $rolId = Rol::where('codigo', self::ROL)->value('id');
        $faseId = Fase::where('codigo', 'PREPARATORIA')->value('id');
        $resultado = ['asignados' => 0, 'ya_asignados' => 0];

        DB::transaction(function () use ($ids, $unidad, $por, $reemplazar, $rolId, $faseId, &$resultado) {
            $procesos = Proceso::query()->whereIn('id', $ids)->get()->keyBy('id');
            if ($procesos->count() !== $ids->count()) {
                throw new DomainException('Alguno de los procesos seleccionados ya no existe.');
            }

            foreach ($procesos as $proceso) {
                if ($reemplazar) {
                    $proceso->asignaciones()->where('rol_id', $rolId)->where('activo', true)->where('user_id', '!=', $unidad->id)
                        ->update([
                            'activo' => false,
                            // hora de la base y nunca anterior al inicio (restriccion fecha_fin >= fecha_inicio)
                            'fecha_fin' => DB::raw('GREATEST(now(), fecha_inicio)'),
                            'updated_at' => DB::raw('now()'),
                        ]);
                }

                if ($proceso->asignaciones()->where('rol_id', $rolId)->where('activo', true)->where('user_id', $unidad->id)->exists()) {
                    $resultado['ya_asignados']++;

                    continue;
                }

                AsignacionProceso::create([
                    'proceso_id' => $proceso->id,
                    'user_id' => $unidad->id,
                    'rol_id' => $rolId,
                    'fase_id' => $faseId,
                    'asignado_por' => $por->id,
                ]);
                $resultado['asignados']++;

                DB::table('auditoria')->insert([
                    'user_id' => $por->id,
                    'evento' => 'proceso.unidad_asignada',
                    'entidad' => 'procesos',
                    'entidad_id' => $proceso->id,
                    'valores_nuevos' => json_encode(['unidad_id' => $unidad->id, 'reemplazar' => $reemplazar]),
                ]);
            }
        });

        return $resultado;
    }

    /** Texto para la notificacion tras asignar. */
    public static function mensaje(array $resultado, string $nombre): string
    {
        $texto = "{$resultado['asignados']} proceso(s) asignado(s) a {$nombre}";

        return $resultado['ya_asignados'] > 0 ? $texto.". {$resultado['ya_asignados']} ya lo estaba(n)." : $texto.'.';
    }
}
