<?php

namespace App\Services;

use App\Models\AsignacionProceso;
use App\Models\Fase;
use App\Models\Proceso;
use App\Models\Rol;
use App\Models\TransicionProceso;
use App\Models\User;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Acciones sobre un proceso. Las reglas de negocio viven en la base de datos
 * (aplicar_transicion_proceso, asignar_codigo_proceso); aqui solo se decide que
 * mostrar a cada usuario y se traducen los errores de la base a mensajes legibles.
 */
class ServicioProceso
{
    /** Transiciones del proceso que envian a revision los documentos cargados. */
    public const TRANSICIONES_QUE_ENVIAN_DOCUMENTOS = ['enviar_a_revision', 'reenviar_a_revision'];

    /**
     * Transiciones que el analista (si no es Jefe) solo ve una vez que el Jefe lo asigno de nuevo en la etapa:
     * hasta entonces conserva solo "ver" del proceso.
     */
    public const TRANSICIONES_DEL_ANALISTA_TRAS_REASIGNACION = ['devolver_legalizacion'];

    public function estaAsignado(Proceso $proceso, User $usuario): bool
    {
        return $proceso->asignaciones()->where('user_id', $usuario->id)->where('activo', true)->exists();
    }

    /** Transiciones que el usuario puede ejecutar ahora: permiso, fase del rol y asignacion. */
    public function transicionesDisponibles(Proceso $proceso, User $usuario): Collection
    {
        if (! $usuario->activo) {
            return collect();
        }

        $faseId = $proceso->estadoMacro?->fase_id;
        $fase = $faseId ? Fase::whereKey($faseId)->value('codigo') : null;
        $asignado = $this->estaAsignado($proceso, $usuario);

        return TransicionProceso::prevalecientes(
            TransicionProceso::with(['permiso', 'estadoDestino'])
                ->paraProceso($proceso)
                ->where('activo', true)
                ->where('estado_origen_id', $proceso->estado_proceso_id)
                ->orderBy('id')
                ->get()
        )
            ->filter(function (TransicionProceso $t) use ($proceso, $usuario, $asignado, $fase) {
                $codigo = $t->permiso->codigo;

                // "Autorizar publicacion" ya no es un boton: ocurre al asignar el analista (ver asignarAnalista).
                if ($t->codigo === 'autorizar_publicacion') {
                    return false;
                }

                $rolReasignado = $t->validaciones['asignacion_desde_estado_actual'] ?? null;

                if (in_array($t->codigo, self::TRANSICIONES_DEL_ANALISTA_TRAS_REASIGNACION, true)
                    && $usuario->tieneRol('COMPRAS_ANALISTA') && ! $usuario->tieneRol('COMPRAS_JEFE')
                    && ! $this->tieneAsignacionDesdeEstado($proceso, 'COMPRAS_ANALISTA', $usuario)) {
                    return false;
                }

                return $usuario->tienePermiso($codigo)
                    && (! $t->permiso->requiere_asignacion || $asignado)
                    && ($fase === null || $usuario->tienePermisoEnFase($codigo, $fase))
                    // p. ej. "Autorizar publicacion": el Jefe debe haber vuelto a asignar al analista en esta etapa
                    && ($rolReasignado === null || $this->tieneAsignacionDesdeEstado($proceso, $rolReasignado));
            })
            ->values();
    }

    /**
     * @param  array{documentos?: array<int>|null}  $opciones  documentos: ids con observaciones (solo "Remitir observaciones")
     */
    /**
     * Tras una devolucion la unidad remite las correcciones. Si el proceso ya tiene numero y un analista asignado,
     * este recibe de nuevo el proceso (Para publicar) sin que el Jefe lo asigne otra vez.
     */
    private function publicarAlRemitirCorreccion(Proceso $proceso): void
    {
        $proceso = $proceso->fresh();
        $rolId = Rol::where('codigo', 'COMPRAS_ANALISTA')->value('id');
        $vigente = $proceso->codigo === null ? null
            : $proceso->asignaciones()->where('rol_id', $rolId)->where('activo', true)->orderByDesc('id')->first();
        $analista = $vigente ? User::find($vigente->user_id) : null;
        if ($analista === null || ! $analista->activo) {
            return; // sin analista asignado: lo asigna el Jefe como siempre
        }

        // "Autorizar publicacion" exige una asignacion de esta etapa: se renueva la del mismo analista
        $proceso->asignaciones()->where('rol_id', $rolId)->where('activo', true)->update([
            'activo' => false,
            'fecha_fin' => DB::raw('GREATEST(now(), fecha_inicio)'),
            'updated_at' => DB::raw('now()'),
        ]);
        AsignacionProceso::create([
            'proceso_id' => $proceso->id,
            'user_id' => $analista->id,
            'rol_id' => $rolId,
            'fase_id' => $proceso->estadoMacro?->fase_id ?? $vigente->fase_id,
            'asignado_por' => $vigente->asignado_por,
        ]);
        DB::table('auditoria')->insert([
            'user_id' => $analista->id,
            'evento' => 'proceso.analista_habilitado_tras_correccion',
            'entidad' => 'procesos',
            'entidad_id' => $proceso->id,
            'valores_nuevos' => json_encode(['analista_id' => $analista->id]),
        ]);

        $this->publicarAlAsignar($proceso->fresh(), $analista, null, 'La unidad requirente remitió las correcciones: se habilita al analista asignado para su publicación');
    }

    /** Ejecuta $principal y despues $despues; devuelve lo del principal. */
    private function tras(callable $principal, callable $despues): mixed
    {
        $resultado = $principal();
        $despues();

        return $resultado;
    }

    /**
     * Tras validar la documentacion el analista deja el proceso: lo asigna de nuevo el Jefe cuando este Legalizado
     * (ahi se genera el numero del proceso y continua el flujo).
     */
    private function retirarAnalista(Proceso $proceso): void
    {
        $rolId = Rol::where('codigo', 'COMPRAS_ANALISTA')->value('id');
        $proceso->asignaciones()->where('rol_id', $rolId)->where('activo', true)->update([
            'activo' => false,
            'fecha_fin' => DB::raw('GREATEST(now(), fecha_inicio)'),
            'updated_at' => DB::raw('now()'),
        ]);
    }

    public function aplicarTransicion(Proceso $proceso, TransicionProceso $transicion, User $usuario, ?string $comentario = null, array $opciones = []): void
    {
        $comentario = filled($comentario) ? trim($comentario) : null;

        $this->ejecutar(function () use ($proceso, $transicion, $usuario, $comentario, $opciones) {
            // con una version nueva del analista hay cambios pendientes: no se valida la documentacion
            if ($transicion->codigo === 'validar_documentacion') {
                $documentos = app(ServicioDocumento::class);
                $pendiente = $documentos->documentosEnRevision($proceso)->first(fn ($d) => $documentos->tieneVersionDelAnalista($d));
                if ($pendiente !== null) {
                    throw new DomainException("No se puede validar la documentación: \"{$pendiente->titulo}\" tiene una nueva versión con cambios pendientes. Remita observaciones para que la unidad lo corrija.");
                }
            }

            $cierre = $transicion->codigo === ServicioEjecucion::TRANSICION_CERRAR_EN_SOCE
                ? app(ServicioEjecucion::class)->validarDatosCierre($opciones['cierre'] ?? [])
                : null;

            DB::select(
                'select aplicar_transicion_proceso(?, ?, ?, ?)',
                [$proceso->id, $transicion->codigo, $usuario->id, $comentario]
            );

            if ($cierre !== null) {
                app(ServicioEjecucion::class)->guardarDatosCierre($proceso, $usuario, $cierre);
            }

            // Los documentos acompanan al proceso en la misma transaccion: si algo falla, no queda nada a medias.
            $documentos = app(ServicioDocumento::class);
            match (true) {
                // enviar / reenviar: borradores y corregidos pasan a "Pendiente de revision"
                in_array($transicion->codigo, self::TRANSICIONES_QUE_ENVIAN_DOCUMENTOS, true)
                    => $documentos->enviarDocumentosARevision($proceso, $usuario),
                // remitir observaciones: los documentos en revision pasan a "Con observaciones"
                $transicion->codigo === 'solicitar_correcciones'
                    => $documentos->registrarObservaciones($proceso, $usuario, $comentario, $opciones['documentos'] ?? null),
                // validar documentacion: los documentos en revision quedan aprobados
                // la unidad remite las correcciones de un proceso ya asignado: se habilita al analista sin esperar al Jefe
                $transicion->codigo === 'remitir_correccion'
                    => $this->publicarAlRemitirCorreccion($proceso),
                $transicion->codigo === 'validar_documentacion'
                    => $this->tras(fn () => $documentos->aprobarDocumentos($proceso, $usuario), fn () => $this->retirarAnalista($proceso)),
                default => null,
            };
        });
    }

    /** Hay una asignacion vigente del rol hecha despues de que el proceso entro en su estado actual. */
    public function tieneAsignacionDesdeEstado(Proceso $proceso, string $rol, ?User $usuario = null): bool
    {
        return (bool) DB::selectOne(
            'select proceso_tiene_asignacion_desde_estado(?, ?, ?) as ok',
            [$proceso->id, $rol, $usuario?->id]
        )->ok;
    }

    public function puedeGenerarCodigo(Proceso $proceso, User $usuario): bool
    {
        return $proceso->codigo === null
            && $proceso->estadoProceso?->permite_asignar_codigo
            && $usuario->tienePermiso('procesos.asignar_codigo')
            && $this->estaAsignado($proceso, $usuario);
    }

    public function generarCodigo(Proceso $proceso, User $usuario): string
    {
        return $this->ejecutar(fn () => DB::selectOne(
            'select asignar_codigo_proceso(?, ?) as codigo',
            [$proceso->id, $usuario->id]
        )->codigo);
    }

    /**
     * Asignar analista solo procede cuando la unidad requirente ya envio el proceso a revision:
     * no en el estado inicial ni en los finales (se usan las marcas es_inicial / es_final del catalogo).
     */
    public function puedeAsignarAnalista(Proceso $proceso, User $usuario): bool
    {
        $estado = $proceso->estadoProceso;

        return $usuario->tienePermiso('procesos.asignar_responsables')
            && $estado !== null
            && ! $estado->es_inicial
            && ! $estado->es_final;
    }

    /** Analistas de Compras activos (candidatos a responsable del proceso). */
    public function analistasDisponibles(): Collection
    {
        return User::query()
            ->where('activo', true)
            ->whereHas('roles', fn ($query) => $query->where('roles.codigo', 'COMPRAS_ANALISTA')->where('roles.activo', true))
            ->orderBy('name')
            ->pluck('name', 'id');
    }

    /** Grupos de estados con los que se muestra la carga de cada analista al asignar. */
    public const GRUPOS_CARGA = [
        'En revisión' => ['EN_REVISION', 'EN_CORRECCION'],
        'Para publicar' => ['PARA_REVISION', 'PARA_PUBLICAR'],
        'Comisión' => ['EN_DESIGNACION_COMISION', 'EN_COMISION', 'ESTUDIO_MERCADO'],
    ];

    /** Texto de ayuda: que estados entran en cada grupo. */
    public function descripcionGruposCarga(): string
    {
        $nombres = DB::table('estados_proceso')->pluck('nombre', 'codigo');

        return collect(self::GRUPOS_CARGA)->map(fn (array $codigos, string $grupo) => $grupo.' = '
            .collect($codigos)->map(fn ($c) => $nombres[$c] ?? $c)->implode(' + '))->implode('; ').'.';
    }

    /**
     * Analistas con su carga actual para elegir al asignar: "Nombre - (N procesos "En revisión") - (M procesos "Para publicar") - (K procesos "Comisión")".
     * Cuenta los procesos donde el analista tiene la asignacion vigente, agrupando los estados segun GRUPOS_CARGA.
     *
     * @return Collection<int, string> id => texto
     */
    public function analistasConCarga(): Collection
    {
        $analistas = $this->analistasDisponibles();
        $grupoDe = [];
        foreach (self::GRUPOS_CARGA as $grupo => $codigos) {
            foreach ($codigos as $codigo) {
                $grupoDe[$codigo] = $grupo;
            }
        }

        $conteos = DB::table('asignaciones_proceso as a')
            ->join('procesos as p', 'p.id', '=', 'a.proceso_id')
            ->join('estados_proceso as e', 'e.id', '=', 'p.estado_proceso_id')
            ->join('roles as r', 'r.id', '=', 'a.rol_id')
            ->where('a.activo', true)
            ->where('r.codigo', 'COMPRAS_ANALISTA')
            ->whereNull('p.deleted_at')
            ->whereIn('a.user_id', $analistas->keys())
            ->whereIn('e.codigo', array_keys($grupoDe))
            ->groupBy('a.user_id', 'e.codigo')
            ->selectRaw('a.user_id, e.codigo, count(distinct p.id) as total')
            ->get()
            ->groupBy('user_id');

        return $analistas->map(function (string $nombre, int $id) use ($conteos, $grupoDe) {
            $porGrupo = array_fill_keys(array_keys(self::GRUPOS_CARGA), 0);
            foreach ($conteos->get($id) ?? [] as $fila) {
                $porGrupo[$grupoDe[$fila->codigo]] += (int) $fila->total;
            }

            return $nombre.collect($porGrupo)->map(fn (int $n, string $grupo) => ' - ('.$n.' '.($n === 1 ? 'proceso' : 'procesos').' "'.$grupo.'")')->implode('');
        });
    }

    /**
     * El jefe de Compras asigna al analista que revisa y sigue el proceso.
     * Hay un unico analista responsable por proceso: asignar a otro cierra la asignacion vigente.
     */
    public function asignarAnalista(Proceso $proceso, User $analista, User $jefe): void
    {
        if (! $jefe->tienePermiso('procesos.asignar_responsables')) {
            throw new DomainException('No tiene permiso para asignar responsables.');
        }
        if (! $this->puedeAsignarAnalista($proceso, $jefe)) {
            throw new DomainException('Solo se puede asignar analista despues de que la unidad requirente envie el proceso a revision.');
        }
        if (! $analista->activo || ! $analista->tieneRol('COMPRAS_ANALISTA')) {
            throw new DomainException('El usuario elegido no es un analista de Compras activo.');
        }

        $rolId = Rol::where('codigo', 'COMPRAS_ANALISTA')->value('id');
        $faseId = $proceso->estadoMacro?->fase_id ?? Fase::where('codigo', 'PREPARATORIA')->value('id');

        DB::transaction(function () use ($proceso, $analista, $jefe, $rolId, $faseId) {
            // Si el analista ya fue asignado en esta etapa no se duplica; si su asignacion es de una etapa
            // anterior, se cierra y se abre otra (asi "Autorizar publicacion" exige la reasignacion del Jefe).
            $yaVigente = $this->tieneAsignacionDesdeEstado($proceso, 'COMPRAS_ANALISTA', $analista);

            $proceso->asignaciones()
                ->where('rol_id', $rolId)->where('activo', true)
                ->when($yaVigente, fn ($query) => $query->where('user_id', '!=', $analista->id))
                ->update([
                    'activo' => false,
                    // hora de la base y nunca anterior al inicio (restriccion fecha_fin >= fecha_inicio)
                    'fecha_fin' => DB::raw('GREATEST(now(), fecha_inicio)'),
                    'updated_at' => DB::raw('now()'),
                ]);

            if (! $yaVigente) {
                AsignacionProceso::create([
                    'proceso_id' => $proceso->id,
                    'user_id' => $analista->id,
                    'rol_id' => $rolId,
                    'fase_id' => $faseId,
                    'asignado_por' => $jefe->id,
                ]);
            }

            DB::table('auditoria')->insert([
                'user_id' => $jefe->id,
                'evento' => 'proceso.analista_asignado',
                'entidad' => 'procesos',
                'entidad_id' => $proceso->id,
                'valores_nuevos' => json_encode(['analista_id' => $analista->id]),
            ]);

            $this->publicarAlAsignar($proceso->fresh(), $analista, $jefe);
        });
    }

    /**
     * Cuando la unidad ya remitio los documentos legalizados y el Jefe asigna al analista, el proceso pasa solo
     * a "Para publicar" y se genera su numero (PE-AILEP-AAAA-NNN). La accion queda registrada a nombre del analista
     * asignado, que es quien tiene el permiso, con un comentario que indica el origen automatico.
     */
    private function publicarAlAsignar(Proceso $proceso, User $analista, ?User $jefe, ?string $comentario = null): void
    {
        $proceso->loadMissing('estadoProceso');
        if ($proceso->estadoProceso?->codigo !== 'LEGALIZADO' || $proceso->solicitudRemitida() === null) {
            return;
        }

        $autorizar = TransicionProceso::paraProceso($proceso)->where('codigo', 'autorizar_publicacion')->orderByRaw('tipo_proceso_id is null')->firstOrFail();
        $this->aplicarTransicion($proceso, $autorizar, $analista, $comentario ?? "{$jefe?->name} asignó el proceso para su publicación");

        $proceso = $proceso->fresh();
        if ($proceso->codigo === null) {
            $this->generarCodigo($proceso, $analista);
        }
    }

    /**
     * El Jefe pudo asignar al analista ANTES de que Compras registrara el memorando de la ronda: en ese caso el proceso
     * sigue Legalizado sin codigo. Al registrarse el memorando se completa el paso pendiente (Para publicar + numero).
     * Devuelve true si el proceso paso a Para publicar.
     */
    public function publicarSiYaTieneAnalista(Proceso $proceso, User $registrador): bool
    {
        $proceso = $proceso->fresh(['estadoProceso']);
        if ($proceso->estadoProceso?->codigo !== 'LEGALIZADO' || $proceso->solicitudRemitida() === null) {
            return false;
        }

        $rolId = Rol::where('codigo', 'COMPRAS_ANALISTA')->value('id');
        $analista = $proceso->asignaciones()->where('rol_id', $rolId)->where('activo', true)->latest('id')->first()?->usuario;
        if ($analista === null || ! $this->tieneAsignacionDesdeEstado($proceso, 'COMPRAS_ANALISTA', $analista)) {
            return false;
        }

        $this->publicarAlAsignar($proceso, $analista, $registrador, "{$registrador->name} registró el memorando de la ronda: el proceso pasa a publicación");

        return true;
    }

    /** Ejecuta dentro de una transaccion (savepoint si ya hay una) y traduce el error de la base. */
    private function ejecutar(callable $accion): mixed
    {
        try {
            return DB::transaction($accion);
        } catch (QueryException $e) {
            throw new DomainException($this->mensajeDeBase($e), 0, $e);
        }
    }

    private function mensajeDeBase(QueryException $e): string
    {
        $mensaje = ($e->getPrevious() ?? $e)->getMessage();

        if (preg_match('/ERROR:\s+(.+?)(?:\R|$)/s', $mensaje, $m)) {
            return trim($m[1]);
        }

        return 'No se pudo completar la acción.';
    }
}
