<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Consultas del Escritorio (dashboard). Una sola definicion para los recuadros y para las listas
 * a las que llevan, de modo que el numero del recuadro coincide con lo que muestra la lista.
 */
class ServicioEscritorio
{
    public const PERMISO_ASIGNAR = 'procesos.asignar_responsables';

    /** Pestañas de la lista de procesos: clave => [titulo, codigos de estado]. */
    public const PENDIENTES_ANALISTA = [
        'revision_sin_analista' => ['En revisión sin analista', ['EN_REVISION']],
        'legalizados_sin_analista' => ['Legalizados sin analista', ['LEGALIZADO']],
    ];

    /** Quien puede asignar analistas ve los pendientes de asignacion. */
    public function veePendientesDeAnalista(?User $usuario): bool
    {
        return $usuario !== null && $usuario->activo && $usuario->tienePermiso(self::PERMISO_ASIGNAR);
    }

    /**
     * Procesos en el estado indicado que no tienen analista de Compras vigente.
     * Usa subconsultas sobre la tabla `procesos` (sin relaciones del modelo) para funcionar con la consulta
     * que entrega la tabla de Filament, que a veces llega sin modelo asociado.
     */
    public function sinAnalista($consulta, string|array $codigosEstado)
    {
        return $consulta
            ->whereIn('procesos.estado_proceso_id', fn ($s) => $s->select('id')->from('estados_proceso')->whereIn('codigo', (array) $codigosEstado))
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))
                ->from('asignaciones_proceso as a')
                ->join('roles as r', 'r.id', '=', 'a.rol_id')
                ->whereColumn('a.proceso_id', 'procesos.id')
                ->where('a.activo', true)
                ->where('r.codigo', 'COMPRAS_ANALISTA'));
    }

    /** Cuantos procesos (de los que el usuario puede ver) estan en los estados indicados sin analista. */
    public function contarSinAnalista(User $usuario, string|array $codigosEstado): int
    {
        return $this->sinAnalista(Proceso::query()->visiblesPara($usuario), $codigosEstado)->count();
    }

    /** Etapas del embudo: titulo => codigos de estado que agrupa (Inicio no cuenta: la unidad aun no envia nada). */
    public const ETAPAS = [
        'Revisión' => ['EN_REVISION', 'EN_CORRECCION'],
        'Legalización' => ['PARA_LEGALIZAR', 'LEGALIZADO', 'PARA_REPUBLICAR', 'PARA_REAPERTURA'],
        'Publicación' => ['PARA_REVISION', 'PARA_PUBLICAR', 'PUBLICADO'],
        'Comisión' => ['EN_DESIGNACION_COMISION', 'EN_COMISION', 'ESTUDIO_MERCADO'],
        'Certificaciones' => ['PARA_CERTIFICACIONES', 'APROBADO'],
        'Orden de compra' => ['GENERACION_EXPEDIENTE', 'GENERACION_ORDEN_COMPRA'],
        'Ejecución' => ['ASIGNACION_ADMINISTRADOR', 'ADMINISTRACION_CONTRATO', 'PENDIENTE_CIERRE_SOCE'],
        'Finalizados' => ['FINALIZADO_ACTA_DEFINITIVA', 'TERMINADO', 'CERRADO_SOCE', 'CIERRE'],
    ];

    /** Etapa que en Ínfima Cuantía se muestra como «Estudio de mercado». */
    public const ETAPA_COMISION = 'Comisión';

    /** Roles que ven el embudo: los que ven todos los procesos. */
    public function veeEmbudo(?User $usuario): bool
    {
        if ($usuario === null || ! $usuario->activo) {
            return false;
        }
        foreach (Proceso::ROLES_VEN_TODOS as $rol) {
            if ($usuario->tieneRol($rol)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Embudo por tipo de proceso: [tipo_id => ['nombre' => ..., 'total' => n, 'etapas' => [titulo => n]]].
     * Solo tipos activos o con procesos; las etapas siempre aparecen (con 0).
     */
    public function embudo(User $usuario): array
    {
        $porEstado = [];
        foreach (self::ETAPAS as $titulo => $codigos) {
            foreach ($codigos as $codigo) {
                $porEstado[$codigo] = $titulo;
            }
        }

        $filas = Proceso::query()->visiblesPara($usuario)
            ->join('estados_proceso as e', 'e.id', '=', 'procesos.estado_proceso_id')
            ->whereIn('e.codigo', array_keys($porEstado))
            ->groupBy('procesos.tipo_proceso_id', 'e.codigo')
            ->select('procesos.tipo_proceso_id', 'e.codigo', DB::raw('count(*) as total'))
            ->get();

        $cuentas = [];
        foreach ($filas as $f) {
            $etapa = $porEstado[$f->codigo];
            $cuentas[$f->tipo_proceso_id][$etapa] = ($cuentas[$f->tipo_proceso_id][$etapa] ?? 0) + (int) $f->total;
        }

        $resultado = [];
        $tipos = DB::table('tipos_proceso')->orderBy('nombre')->get(['id', 'codigo', 'nombre', 'activo']);
        foreach ($tipos as $t) {
            if (! $t->activo && empty($cuentas[$t->id])) {
                continue;
            }
            $etapas = [];
            foreach (array_keys(self::ETAPAS) as $titulo) {
                // en Ínfima Cuantía no hay comisión: esa etapa es el estudio de mercado del analista
                $etiqueta = $titulo === self::ETAPA_COMISION && $t->codigo === Proceso::TIPO_INFIMA_CUANTIA ? 'Estudio de mercado' : $titulo;
                $etapas[$etiqueta] = $cuentas[$t->id][$titulo] ?? 0;
            }
            $resultado[$t->id] = ['nombre' => $t->nombre, 'total' => array_sum($etapas), 'etapas' => $etapas];
        }

        return $resultado;
    }

    /** Dias sin movimiento a partir de los cuales un proceso se considera detenido (valor inicial del Escritorio). */
    public const DIAS_DETENIDO = 10;

    /** Fecha en que el proceso entro en su estado actual: ultimo movimiento del historial o, si no hay, su creacion. */
    private const ENTRADA_ESTADO = 'coalesce((select max(h.created_at) from historial_estados_proceso h where h.proceso_id = procesos.id), procesos.created_at)';

    /** Procesos en curso (ni finales ni en Inicio) de los que el usuario puede ver. */
    private function enCurso(User $usuario)
    {
        return Proceso::query()->visiblesPara($usuario)
            ->join('estados_proceso as e', 'e.id', '=', 'procesos.estado_proceso_id')
            ->where('e.es_final', false)
            ->where('e.codigo', '<>', 'INICIO');
    }

    /**
     * Carga por analista: procesos en curso con asignacion vigente de analista de Compras y cuantos de ellos
     * estan detenidos (sin movimiento hace mas de $dias dias). Mayor carga primero.
     *
     * @return array<int, array{analista: string, total: int, detenidos: int}>
     */
    public function cargaPorAnalista(User $usuario, int $dias = self::DIAS_DETENIDO, ?CarbonInterface $ahora = null): array
    {
        $limite = ($ahora ?? now())->copy()->subDays($dias);

        return $this->enCurso($usuario)
            ->join('asignaciones_proceso as a', function ($j) {
                $j->on('a.proceso_id', '=', 'procesos.id')->where('a.activo', true);
            })
            ->join('roles as r', 'r.id', '=', 'a.rol_id')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('r.codigo', 'COMPRAS_ANALISTA')
            ->groupBy('u.id', 'u.name')
            ->select('u.name as analista', DB::raw('count(distinct procesos.id) as total'),
                DB::raw('count(distinct case when '.self::ENTRADA_ESTADO.' < ? then procesos.id end) as detenidos'))
            ->addBinding($limite->toDateTimeString(), 'select')
            ->orderByDesc('total')->orderBy('u.name')
            ->get()
            ->map(fn ($f) => ['analista' => $f->analista, 'total' => (int) $f->total, 'detenidos' => (int) $f->detenidos])
            ->all();
    }

    /**
     * Procesos en curso sin movimiento hace mas de $dias dias, los mas antiguos primero.
     *
     * @return array<int, array{id: int, codigo: ?string, objeto: string, estado: string, dias: int, analista: ?string}>
     */
    public function detenidos(User $usuario, int $dias = self::DIAS_DETENIDO, int $maximo = 15, ?CarbonInterface $ahora = null): array
    {
        $ahora = $ahora ?? now();

        return $this->enCurso($usuario)
            ->whereRaw(self::ENTRADA_ESTADO.' < ?', [$ahora->copy()->subDays($dias)->toDateTimeString()])
            ->select('procesos.id', 'procesos.codigo', 'procesos.objeto_contratacion', 'e.nombre as estado',
                DB::raw(self::ENTRADA_ESTADO.' as entrada'),
                DB::raw("(select string_agg(u.name, ', ') from asignaciones_proceso a join roles r on r.id = a.rol_id join users u on u.id = a.user_id
                          where a.proceso_id = procesos.id and a.activo and r.codigo = 'COMPRAS_ANALISTA') as analista"))
            ->orderBy('entrada')->limit($maximo)
            ->get()
            ->map(fn ($f) => [
                'id' => (int) $f->id,
                'codigo' => $f->codigo,
                'objeto' => $f->objeto_contratacion,
                'estado' => $f->estado,
                'dias' => (int) floor(\Carbon\Carbon::parse($f->entrada)->diffInDays($ahora, true)),
                'analista' => $f->analista,
            ])->all();
    }

    /**
     * Tiempo promedio (dias) que los procesos permanecieron en cada etapa, sobre los periodos ya cerrados del
     * historial (entre un cambio de estado y el siguiente). Etapa sin periodos cerrados: null.
     *
     * @return array<string, array{promedio: ?float, periodos: int}>
     */
    public function tiemposPorEtapa(User $usuario): array
    {
        $porEstado = [];
        foreach (self::ETAPAS as $titulo => $codigos) {
            foreach ($codigos as $codigo) {
                $porEstado[$codigo] = $titulo;
            }
        }

        $periodos = DB::table('historial_estados_proceso as h')
            ->whereIn('h.proceso_id', Proceso::query()->visiblesPara($usuario)->select('procesos.id'))
            ->select('h.estado_destino_id', DB::raw('extract(epoch from (lead(h.created_at) over (partition by h.proceso_id order by h.created_at, h.id) - h.created_at)) / 86400.0 as dias'));

        $filas = DB::query()->fromSub($periodos, 'd')
            ->join('estados_proceso as e', 'e.id', '=', 'd.estado_destino_id')
            ->whereNotNull('d.dias')
            ->groupBy('e.codigo')
            ->select('e.codigo', DB::raw('sum(d.dias) as suma'), DB::raw('count(*) as periodos'))
            ->get();

        $suma = $cuenta = [];
        foreach ($filas as $f) {
            if (! isset($porEstado[$f->codigo])) {
                continue;
            }
            $etapa = $porEstado[$f->codigo];
            $suma[$etapa] = ($suma[$etapa] ?? 0) + (float) $f->suma;
            $cuenta[$etapa] = ($cuenta[$etapa] ?? 0) + (int) $f->periodos;
        }

        $resultado = [];
        foreach (array_keys(self::ETAPAS) as $etapa) {
            $n = $cuenta[$etapa] ?? 0;
            $resultado[$etapa] = ['promedio' => $n > 0 ? round($suma[$etapa] / $n, 1) : null, 'periodos' => $n];
        }

        return $resultado;
    }

    /**
     * Tarjetas de seguimiento del Escritorio: clave => [titulo, codigos de estado].
     * "Para actuar" son los estados que esperan una accion de ese rol; "seguimiento", los que ya salieron de sus manos.
     */
    public const TARJETAS = [
        'por_revision' => ['Por revisión', ['EN_REVISION']],
        'para_publicar' => ['Para publicación', ['PARA_PUBLICAR']],
        'publicados' => ['Publicados', ['PUBLICADO']],
        'en_comision' => ['En comisión', ['EN_DESIGNACION_COMISION', 'EN_COMISION', 'ESTUDIO_MERCADO']],
        'por_corregir' => ['Por corregir', ['EN_CORRECCION', 'PARA_REVISION']],
        'para_legalizar' => ['Para legalizar o re-publicar', ['PARA_LEGALIZAR', 'PARA_REPUBLICAR', 'PARA_REAPERTURA']],
        'para_certificaciones' => ['Para certificaciones', ['PARA_CERTIFICACIONES']],
        'publicados_ofertas' => ['Publicados (ofertas y decisión)', ['PUBLICADO']],
        'en_designacion' => ['En designación de comisión', ['EN_DESIGNACION_COMISION']],
        'comision_tecnica' => ['En comisión técnica', ['EN_COMISION']],
        'estudio_mercado' => ['En estudio de mercado', ['ESTUDIO_MERCADO']],
        'generacion_expediente' => ['Generación del expediente', ['GENERACION_EXPEDIENTE']],
        'por_suscribir' => ['Por suscribir y legalizar', ['GENERACION_ORDEN_COMPRA']],
        'por_designar' => ['Por designar administrador', ['ASIGNACION_ADMINISTRADOR']],
        'en_administracion' => ['En administración de contrato', ['ADMINISTRACION_CONTRATO', 'PENDIENTE_CIERRE_SOCE']],
        'finalizados' => ['Finalizados', ['FINALIZADO_ACTA_DEFINITIVA', 'TERMINADO', 'CERRADO_SOCE']],
        'cierre_soce' => ['Pendientes de cierre en SOCE', ['PENDIENTE_CIERRE_SOCE']],
        'aprobados' => ['Aprobados (check list)', ['APROBADO']],
        'en_revision_compras' => ['En revisión en Compras', ['EN_REVISION']],
        'por_publicar' => ['Para publicación', ['LEGALIZADO', 'PARA_PUBLICAR']],
    ];

    /** Tarjetas por rol, en el orden en que se muestran. */
    public const TARJETAS_POR_ROL = [
        'COMPRAS_ANALISTA' => [
            'actuar' => ['por_revision', 'para_publicar', 'publicados_ofertas', 'en_designacion', 'estudio_mercado', 'aprobados', 'generacion_expediente', 'cierre_soce'],
            'seguimiento' => ['comision_tecnica'],
        ],
        'CONTRACTUAL' => [
            'actuar' => ['por_suscribir'],
            'seguimiento' => ['por_designar', 'en_administracion', 'finalizados'],
        ],
        'JEFE_ADMIN_CONTRATO' => [
            'actuar' => ['por_designar'],
            'seguimiento' => ['por_suscribir', 'en_administracion', 'finalizados'],
        ],
        'ADMIN_CONTRATO' => [
            'actuar' => ['en_administracion'],
            'seguimiento' => ['finalizados'],
        ],
        'UNIDAD_REQUIRENTE' => [
            'actuar' => ['por_corregir', 'para_legalizar', 'para_certificaciones'],
            'seguimiento' => ['en_revision_compras', 'por_publicar', 'publicados', 'en_comision'],
        ],
    ];

    /**
     * Tarjetas del usuario segun sus roles activos: ['actuar' => [clave => [titulo, estados]], 'seguimiento' => [...]].
     * Si una clave esta en ambos grupos (por tener varios roles) queda en "actuar".
     */
    public function tarjetasPara(?User $usuario): array
    {
        $resultado = ['actuar' => [], 'seguimiento' => []];
        if ($usuario === null || ! $usuario->activo) {
            return $resultado;
        }

        $roles = $usuario->roles()->where('roles.activo', true)->pluck('roles.codigo')->all();
        foreach (self::TARJETAS_POR_ROL as $rol => $grupos) {
            if (! in_array($rol, $roles, true)) {
                continue;
            }
            foreach ($grupos as $grupo => $claves) {
                foreach ($claves as $clave) {
                    $resultado[$grupo][$clave] = self::TARJETAS[$clave];
                }
            }
        }
        $resultado['seguimiento'] = array_diff_key($resultado['seguimiento'], $resultado['actuar']);

        return $resultado;
    }

    /** Filtra una consulta de procesos por codigos de estado (subconsulta: sirve con la consulta de la tabla de Filament). */
    public function enEstados($consulta, array $codigosEstado)
    {
        return $consulta->whereIn('procesos.estado_proceso_id', fn ($s) => $s->select('id')->from('estados_proceso')->whereIn('codigo', $codigosEstado));
    }

    /** Cuantos procesos (de los que el usuario puede ver) estan en los estados indicados. */
    public function contarEnEstados(User $usuario, array $codigosEstado): int
    {
        return $this->enEstados(Proceso::query()->visiblesPara($usuario), $codigosEstado)->count();
    }
}
