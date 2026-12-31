<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Tableros Precontractual y Contractual (solo lectura). Ambos listan los procesos que ya tienen orden de compra:
 *  - Precontractual: como llegaron a la orden (ronda, analista, publicaciones, ofertas, proveedor adjudicado, orden y monto).
 *  - Contractual: su seguimiento (administrador de contrato, plan de entregas y avance), con tres botones: con orden de
 *    compra (todos), en ejecucion y finalizados, mas la «Matriz de seguimiento» (una fila por contrato, con detalle por establecimiento).
 */
class ServicioTableroFase
{
    public const PRECONTRACTUAL = 'precontractual';

    public const CONTRACTUAL = 'contractual';

    /** modo => [titulo, codigos de estado (null = todos)]. */
    public const MODOS_CONTRACTUAL = [
        'todos' => ['Todos', null],
        'orden' => ['Con orden de compra', null],
        'ejecucion' => ['En ejecución', ['ADMINISTRACION_CONTRATO', 'PENDIENTE_CIERRE_SOCE']],
        'finalizados' => ['Finalizados', ['CERRADO_SOCE', 'FINALIZADO_ACTA_DEFINITIVA', 'TERMINADO']],
        'matriz' => ['Matriz de seguimiento', null],
    ];

    /** Documentos que debe tener LEGALIZADOS un contrato para considerar completa su Fase Contractual del expediente. */
    public const DOCUMENTOS_CONTRACTUALES = [
        'CONTRATO_ORDEN_COMPRA_LEGALIZADA' => 'Contrato u orden de compra legalizada',
        'DESIGNACION_ADMINISTRADOR' => 'Designación del administrador',
        'ORDEN_DISTRIBUCION' => 'Orden de distribución',
        'ACTA_ENTREGA_RECEPCION_DEFINITIVA' => 'Acta entrega-recepción definitiva',
    ];

    public static function esMatriz(string $fase, ?string $modo): bool
    {
        return $fase === self::CONTRACTUAL && $modo === 'matriz';
    }

    /** Botones del tablero Precontractual: todos, con orden de compra, en tramite y devueltos (estos dos sin orden, como en Compras Estrategicas). */
    public const MODOS_PRECONTRACTUAL = [
        'todos' => ['Todos', null],
        'orden' => ['Con orden de compra', null],
        'tramite' => ['En trámite', null],
        'devueltos' => ['Devueltos', null],
    ];

    public static function modos(string $fase): array
    {
        return $fase === self::CONTRACTUAL ? self::MODOS_CONTRACTUAL : self::MODOS_PRECONTRACTUAL;
    }

    /** true cuando la lista no exige orden de compra: «Todos» (en ambos tableros) y, en el Precontractual, En trámite y Devueltos (los arma ServicioGerente). */
    public static function sinOrden(string $fase, ?string $modo): bool
    {
        return in_array($modo, ['todos'], true) || ($fase === self::PRECONTRACTUAL && in_array($modo, ['tramite', 'devueltos'], true));
    }

    /** Cada fase tiene sus roles: Precontractual (Jefe de Compras) y Contractual (Jefe de Administradores de Contrato); Consulta y Admin ven ambos. */
    public function puedeVer(?User $usuario, string $fase = self::CONTRACTUAL): bool
    {
        return app(ServicioAccesoTableros::class)->puede($usuario, $fase);
    }

    public static function modoValido(?string $modo, string $fase = self::CONTRACTUAL): string
    {
        return isset(self::modos($fase)[$modo]) ? $modo : 'orden';
    }

    private function base(User $usuario, string $fase, array $filtros): Builder
    {
        $consulta = DB::table('procesos as p')
            ->join('ordenes_compra as oc', 'oc.proceso_id', '=', 'p.id')
            ->join('proveedores as pr', 'pr.id', '=', 'oc.proveedor_id')
            ->join('estados_proceso as e', 'e.id', '=', 'p.estado_proceso_id')
            ->join('tipos_proceso as t', 't.id', '=', 'p.tipo_proceso_id')
            ->leftJoin('rondas_contratacion as r', 'r.id', '=', 'p.ronda_id')
            ->whereNull('p.deleted_at')
            ->whereIn('p.id', Proceso::query()->visiblesPara($usuario)->select('procesos.id'));

        if ($fase === self::CONTRACTUAL) {
            $codigos = self::MODOS_CONTRACTUAL[self::modoValido($filtros['modo'] ?? null, $fase)][1];
            if ($codigos !== null) {
                $consulta->whereIn('e.codigo', $codigos);
            }
        }
        if (! empty($filtros['tipo'])) {
            $consulta->where('p.tipo_proceso_id', (int) $filtros['tipo']);
        }
        if (! empty($filtros['ronda'])) {
            $consulta->where('p.ronda_id', (int) $filtros['ronda']);
        }
        if (! empty($filtros['categoria'])) {
            $consulta->where('p.categoria_producto', $filtros['categoria']);
        }
        if (! empty($filtros['estado'])) {
            $consulta->where('p.estado_proceso_id', (int) $filtros['estado']);
        }
        if (! empty($filtros['proveedor'])) {
            $consulta->where('oc.proveedor_id', (int) $filtros['proveedor']);
        }
        if (! empty($filtros['anio'])) {
            $consulta->whereRaw('extract(year from oc.fecha_orden) = ?', [(int) $filtros['anio']]);
        }
        $texto = trim((string) ($filtros['texto'] ?? ''));
        if ($texto !== '') {
            $like = '%'.$texto.'%';
            $consulta->where(fn ($q) => $q->where('p.objeto_contratacion', 'ilike', $like)->orWhere('p.codigo', 'ilike', $like)->orWhere('oc.numero', 'ilike', $like));
        }

        return $consulta;
    }

    private function totalSql(): string
    {
        return '(select coalesce(sum(pi.cantidad * oi.precio_unitario), 0) from oferta_items oi
                 join proceso_items pi on pi.id = oi.proceso_item_id where oi.oferta_id = oc.oferta_id)';
    }

    public function cifras(User $usuario, string $fase, array $filtros): array
    {
        if (self::sinOrden($fase, $filtros['modo'] ?? null)) {
            return app(ServicioGerente::class)->cifras($usuario, $filtros);
        }
        $f = $this->base($usuario, $fase, $filtros)
            ->selectRaw('count(*) as procesos, coalesce(sum((select count(*) from oferta_items oi where oi.oferta_id = oc.oferta_id)), 0) as items,
                         count(distinct oc.proveedor_id) as proveedores, coalesce(sum('.$this->totalSql().'), 0) as monto')
            ->first();

        return ['procesos' => (int) $f->procesos, 'items' => (int) $f->items, 'proveedores' => (int) $f->proveedores, 'monto' => (float) $f->monto];
    }

    public function procesos(User $usuario, string $fase, array $filtros, int $porPagina = 10): LengthAwarePaginator
    {
        if (self::sinOrden($fase, $filtros['modo'] ?? null)) {
            return app(ServicioGerente::class)->procesos($usuario, $filtros, $porPagina);
        }
        if (self::esMatriz($fase, $filtros['modo'] ?? null)) {
            $pagina = $this->consultaMatriz($usuario, $filtros)->paginate($porPagina);
            $pagina->setCollection($this->decorarMatriz($pagina->getCollection()));

            return $pagina;
        }
        $pagina = $this->consulta($usuario, $fase, $filtros)->paginate($porPagina);
        $pagina->setCollection($this->decorar($pagina->getCollection(), $fase));

        return $pagina;
    }

    private function consulta(User $usuario, string $fase, array $filtros): Builder
    {
        $columnas = ['p.id', 'p.codigo', 'p.objeto_contratacion as objeto', 'p.categoria_producto as categoria', 'p.ciclo', 'r.nombre as ronda',
            'oc.numero as numero_orden', 'oc.fecha_orden', 'oc.oferta_id', 'oc.administrador_nombre as administrador', 'pr.razon_social as proveedor',
            'e.codigo as estado_codigo', 'e.nombre as estado', 't.nombre as tipo', DB::raw($this->totalSql().' as total')];

        if ($fase === self::PRECONTRACTUAL) {
            $columnas[] = DB::raw("(select string_agg(u.name, ', ') from asignaciones_proceso a join roles ro on ro.id = a.rol_id join users u on u.id = a.user_id
                where a.proceso_id = p.id and a.activo and ro.codigo = 'COMPRAS_ANALISTA') as analista");
            $columnas[] = DB::raw('(select count(*) from publicaciones pu where pu.proceso_id = p.id) as publicaciones');
            $columnas[] = DB::raw('(select pu.codigo_nc from publicaciones pu where pu.proceso_id = p.id order by pu.ciclo desc, pu.secuencia desc limit 1) as ultima_nc');
            $columnas[] = DB::raw('(select count(*) from ofertas o where o.proceso_id = p.id and o.deleted_at is null) as ofertas');
        } else {
            $columnas[] = DB::raw('(select count(*) from publicaciones pu where pu.proceso_id = p.id) as publicaciones');
            $columnas[] = 'oc.multas_estado';
            $columnas[] = 'oc.tramite_pago_estado';
            $columnas[] = DB::raw("(select count(*) from entregas en where en.proceso_id = p.id) as plan_entregas");
            $columnas[] = DB::raw("(select string_agg(en.numero_entrega || ': ' || trim(trailing '.' from trim(trailing '0' from en.porcentaje::text)) || ' %', ' · ' order by en.numero_entrega)
                from entregas en where en.proceso_id = p.id) as plan_porcentajes");
            $columnas[] = DB::raw('(select count(*) from distribucion_parciales dp where dp.proceso_id = p.id) as entregas_total');
            $columnas[] = DB::raw("(select count(*) from distribucion_parciales dp where dp.proceso_id = p.id and dp.estado in ('ENTREGADO','LIBERADO')) as entregas_realizadas");
            $columnas[] = DB::raw('(select coalesce(sum(dp.cantidad), 0) from distribucion_parciales dp where dp.proceso_id = p.id) as unidades_planificadas');
            $columnas[] = DB::raw("(select coalesce(sum(dp.cantidad_entregada), 0) from distribucion_parciales dp where dp.proceso_id = p.id and dp.estado in ('ENTREGADO','LIBERADO')) as unidades_entregadas");
            $columnas[] = DB::raw('(select cc.numero_acta_final from cierres_contrato cc where cc.proceso_id = p.id) as acta_final');
            $columnas[] = DB::raw('(select cc.fecha_acta_final from cierres_contrato cc where cc.proceso_id = p.id) as fecha_acta_final');
        }

        return $this->base($usuario, $fase, $filtros)->select($columnas)->orderByDesc('oc.fecha_orden')->orderByDesc('p.id');
    }

    /** Agrega los items y, en el Contractual, las entregas pendientes, el avance y los estados con su nombre. */
    private function decorar($filas, string $fase)
    {
        $items = $this->items($filas->pluck('oferta_id')->all())->groupBy('oferta_id');
        $multas = ServicioDatosOrden::SEGUIMIENTO['multas'][2];
        $pago = ServicioDatosOrden::SEGUIMIENTO['tramite_pago'][2];

        return $filas->map(function ($f) use ($items, $fase, $multas, $pago) {
            $f->items = ($items[$f->oferta_id] ?? collect())->values();
            if ($fase === self::CONTRACTUAL) {
                $f->entregas_pendientes = max(0, (int) $f->entregas_total - (int) $f->entregas_realizadas);
                $f->avance = (int) $f->unidades_planificadas > 0 ? (int) round(100 * (int) $f->unidades_entregadas / (int) $f->unidades_planificadas) : null;
                $f->multas = $multas[$f->multas_estado] ?? $f->multas_estado;
                $f->tramite_pago = $pago[$f->tramite_pago_estado] ?? $f->tramite_pago_estado;
            }

            return $f;
        });
    }

    /** Una fila por item de cada proceso filtrado (la primera es el encabezado), para exportar. */
    public function filasExportacion(User $usuario, string $fase, array $filtros): array
    {
        if (self::sinOrden($fase, $filtros['modo'] ?? null)) {
            return app(ServicioGerente::class)->filasExportacion($usuario, $filtros);
        }
        if (self::esMatriz($fase, $filtros['modo'] ?? null)) {
            return $this->filasMatriz($usuario, $filtros);
        }
        $contractual = $fase === self::CONTRACTUAL;
        $filas = [array_merge(
            ['Objeto de la contratación', 'Código del proceso', 'Ronda', 'Categoría', 'Estado', 'Número de la orden de compra', 'Fecha de la orden de compra', 'Proveedor'],
            $contractual
                ? ['Publicaciones', 'Administrador de contrato', 'Número de entregas (plan)', 'Porcentajes del plan', 'Entregas realizadas', 'Entregas pendientes', '% de unidades entregadas', 'Multas', 'Trámite de pago', 'Acta entrega recepción final', 'Fecha del acta final']
                : ['Analista', 'Publicaciones', 'Última NC de publicación', 'Ofertas recibidas'],
            ['CUM/CUDIM', 'Descripción', 'Cantidad', 'Precio unitario', 'Total del ítem', 'Total del proceso'],
        )];

        foreach ($this->decorar($this->consulta($usuario, $fase, $filtros)->get(), $fase) as $p) {
            $cabecera = [$p->objeto, $p->codigo, $p->ronda, Proceso::CATEGORIAS[$p->categoria] ?? '', $p->estado, $p->numero_orden, $p->fecha_orden, $p->proveedor];
            $propios = $contractual
                ? [(int) $p->publicaciones, $p->administrador, (int) $p->plan_entregas, $p->plan_porcentajes, (int) $p->entregas_realizadas, $p->entregas_pendientes, $p->avance, $p->multas, $p->tramite_pago, $p->acta_final, $p->fecha_acta_final]
                : [$p->analista, (int) $p->publicaciones, $p->ultima_nc, (int) $p->ofertas];
            foreach ($p->items as $i) {
                $filas[] = array_merge($cabecera, $propios, [$i->cum, $i->descripcion, (float) $i->cantidad, (float) $i->precio, (float) $i->total, (float) $p->total]);
            }
        }

        return $filas;
    }

    // ---------------------------------------------------------------- matriz de seguimiento

    /** Una fila por contrato (proceso con orden de compra), con el avance de las entregas y el seguimiento agregados. */
    private function consultaMatriz(User $usuario, array $filtros): Builder
    {
        $docs = "'".implode("','", array_keys(self::DOCUMENTOS_CONTRACTUALES))."'";
        $columnas = ['p.id', 'p.codigo', 'p.objeto_contratacion as objeto', 'p.categoria_producto as categoria', 'r.nombre as ronda',
            'oc.numero as numero_orden', 'oc.fecha_orden', 'oc.oferta_id', 'oc.administrador_nombre as administrador', 'pr.razon_social as proveedor',
            'e.codigo as estado_codigo', 'e.nombre as estado', 'oc.multas_estado', 'oc.suspension_estado',
            'oc.multas_observacion', 'oc.suspension_observacion', 'oc.tramite_pago_estado', 'oc.grupo', 'oc.plazo_dias', 'oc.compromiso_presupuestario',
            'ab.name as abogado',
            DB::raw('(select min(en.fecha_maxima) from entregas en where en.proceso_id = p.id) as fecha_primera_entrega'),
            DB::raw('(select max(en.fecha_maxima) from entregas en where en.proceso_id = p.id) as fecha_ultima_entrega'),
            DB::raw($this->totalSql().' as total'),
            DB::raw('(select count(*) from entregas en where en.proceso_id = p.id) as plan_entregas'),
            DB::raw('coalesce(a.total, 0) as entregas_total'), DB::raw('coalesce(a.realizadas, 0) as entregas_realizadas'),
            DB::raw('coalesce(a.entregadas, 0) as entregas_entregadas'), DB::raw('coalesce(a.liberadas, 0) as entregas_liberadas'),
            DB::raw('coalesce(a.en_transito, 0) as entregas_en_transito'), DB::raw('coalesce(a.por_recibir, 0) as entregas_por_recibir'),
            DB::raw('coalesce(a.novedad, 0) as entregas_novedad'),
            DB::raw('coalesce(a.planificadas, 0) as unidades_planificadas'), DB::raw('coalesce(a.unidades_entregadas, 0) as unidades_entregadas'),
            DB::raw('(select count(distinct l.establecimiento_id) from distribucion_lineas l join distribuciones d on d.id = l.distribucion_id where d.proceso_id = p.id) as establecimientos'),
            DB::raw('(select count(*) from visitas_in_situ v where v.proceso_id = p.id) as visitados'),
            DB::raw("(select string_agg(distinct t.codigo, ',') from documentos dc join tipos_documento t on t.id = dc.tipo_documento_id
                join estados_documento ed on ed.id = dc.estado_documento_id
                where dc.proceso_id = p.id and dc.deleted_at is null and ed.codigo = 'LEGALIZADO' and t.codigo in ({$docs})) as documentos_presentes")];

        return $this->base($usuario, self::CONTRACTUAL, $filtros)
            ->leftJoin('users as ab', 'ab.id', '=', 'oc.abogado_id')
            ->leftJoinSub(
                DB::table('distribucion_parciales as dp')->selectRaw("dp.proceso_id, count(*) as total,
                    count(*) filter (where dp.estado in ('ENTREGADO','LIBERADO')) as realizadas,
                    count(*) filter (where dp.estado = 'ENTREGADO') as entregadas, count(*) filter (where dp.estado = 'LIBERADO') as liberadas,
                    count(*) filter (where dp.estado = 'EN_TRANSITO') as en_transito, count(*) filter (where dp.estado = 'POR_RECIBIR') as por_recibir,
                    count(*) filter (where dp.estado in ('CON_NOVEDAD','RECHAZADO')) as novedad,
                    coalesce(sum(dp.cantidad), 0) as planificadas,
                    coalesce(sum(coalesce(dp.cantidad_entregada, dp.cantidad)) filter (where dp.estado in ('ENTREGADO','LIBERADO')), 0) as unidades_entregadas")
                    ->groupBy('dp.proceso_id'),
                'a', 'a.proceso_id', '=', 'p.id')
            ->select($columnas)->orderByDesc('oc.fecha_orden')->orderByDesc('p.id');
    }

    private function decorarMatriz($filas)
    {
        $items = $this->items($filas->pluck('oferta_id')->all())->groupBy('oferta_id');
        $multas = ServicioDatosOrden::SEGUIMIENTO['multas'][2];
        $suspension = ServicioDatosOrden::SEGUIMIENTO['suspension'][2];

        return $filas->map(function ($f) use ($items, $multas, $suspension) {
            $it = ($items[$f->oferta_id] ?? collect())->values();
            $f->items = $it;
            $f->cums = $it->pluck('cum')->implode(', ');
            $f->cantidad = (float) $it->sum('cantidad');
            $f->precio = $it->count() === 1 ? (float) $it->first()->precio : null;   // con varios items no hay un solo precio
            $f->avance = (int) $f->unidades_planificadas > 0 ? (int) round(100 * (int) $f->unidades_entregadas / (int) $f->unidades_planificadas) : null;
            $f->multas = $multas[$f->multas_estado] ?? $f->multas_estado;
            $f->suspension = $suspension[$f->suspension_estado] ?? $f->suspension_estado;
            $presentes = array_filter(explode(',', (string) $f->documentos_presentes));
            $f->documentos_faltantes = array_values(array_diff_key(self::DOCUMENTOS_CONTRACTUALES, array_flip($presentes)));
            $f->expediente_completo = $f->documentos_faltantes === [];
            // plazo: el que registro Contractual; si no hay, dias entre la orden de compra y la ultima fecha maxima del plan de entregas
            $f->plazo = $f->plazo_dias !== null ? (int) $f->plazo_dias
                : ($f->fecha_ultima_entrega !== null ? (int) \Illuminate\Support\Carbon::parse($f->fecha_orden)->startOfDay()->diffInDays(\Illuminate\Support\Carbon::parse($f->fecha_ultima_entrega)->startOfDay(), false) : null);
            if ($f->plazo !== null && $f->plazo < 1) {
                $f->plazo = null;
            }
            // entrega parcial: solo si el plan tiene mas de una entrega (la primera); la definitiva es la ultima
            $f->entrega_parcial = (int) $f->plan_entregas > 1 ? $f->fecha_primera_entrega : null;
            $f->entrega_definitiva = $f->fecha_ultima_entrega;
            $f->compromiso = $f->compromiso_presupuestario === null ? '—' : ($f->compromiso_presupuestario ? 'Sí' : 'No');
            $f->observacion = $this->observacionContrato($f);
            $f->cierre_soce = match ($f->estado_codigo) {
                'CERRADO_SOCE' => 'Cerrado en SOCE',
                'PENDIENTE_CIERRE_SOCE' => 'Pendiente de cierre en SOCE',
                default => '—',
            };

            return $f;
        });
    }

    /** Multas, suspension y tramite de pago (este solo si ya salio de Pendiente), con su observacion. */
    private function observacionContrato(object $f): string
    {
        $partes = [];
        foreach ([['Multas', 'multas', $f->multas_estado, $f->multas_observacion, 'NO_APLICA'], ['Suspensión', 'suspension', $f->suspension_estado, $f->suspension_observacion, 'NO_APLICA']] as [$titulo, $campo, $estado, $obs, $inicial]) {
            if ($estado !== $inicial) {
                $partes[] = $titulo.': '.mb_strtolower(ServicioDatosOrden::SEGUIMIENTO[$campo][2][$estado] ?? $estado).($obs ? ' — '.$obs : '');
            }
        }
        if ($f->tramite_pago_estado !== 'PENDIENTE') {
            $partes[] = 'Trámite de pago: '.mb_strtolower(ServicioDatosOrden::SEGUIMIENTO['tramite_pago'][2][$f->tramite_pago_estado] ?? $f->tramite_pago_estado);
        }

        return implode(' | ', $partes);
    }

    /** Matriz para exportar: una fila por contrato. */
    private function filasMatriz(User $usuario, array $filtros): array
    {
        $liberacion = ServicioEstadosEntrega::liberacionHabilitada();
        $filas = [array_merge(
            ['#', 'NRO. CONTRATO/OC', 'DESCRIPCIÓN', 'PLAZO', 'ENTREGA PARCIAL', 'ENTREGA DEFINITIVA', 'CANTIDAD TOTAL', 'VALOR TOTAL ADJUDICADO', 'ADMINISTRADOR DEL CONTRATO',
                'CONTRATISTA', 'GRUPO', 'ABOGADO', 'OBSERVACION', 'COMPROMISO PRESUPUESTARIO', 'CONVENIOS (RONDA)',
                'Código del proceso', 'CUM/CUDIM', 'Fecha de la orden de compra', 'Precio unitario', 'Estado del proceso', 'Entregas planificadas', 'Entregas realizadas'],
            $liberacion ? ['Entregas liberadas'] : [],
            ['Entregas entregadas', 'Entregas en tránsito', 'Entregas por recibir', 'Entregas con novedad', '% de unidades entregadas', 'Multas', 'Suspensión',
                'Establecimientos', 'Con visita in situ', 'Expediente contractual completo', 'Documentos que faltan', 'Cierre SOCE'],
        )];
        $n = 0;
        foreach ($this->decorarMatriz($this->consultaMatriz($usuario, $filtros)->get()) as $p) {
            $fmt = fn (?string $f) => $f ? \Illuminate\Support\Carbon::parse($f)->format('d/m/Y') : null;
            $filas[] = array_merge(
                [++$n, $p->numero_orden, $p->objeto, $p->plazo, $fmt($p->entrega_parcial), $fmt($p->entrega_definitiva), $p->cantidad, (float) $p->total, $p->administrador,
                    $p->proveedor, $p->grupo, $p->abogado, $p->observacion, $p->compromiso, $p->ronda,
                    $p->codigo, $p->cums, $fmt($p->fecha_orden), $p->precio, $p->estado, (int) $p->plan_entregas, (int) $p->entregas_realizadas],
                $liberacion ? [(int) $p->entregas_liberadas] : [],
                [(int) $p->entregas_entregadas, (int) $p->entregas_en_transito, (int) $p->entregas_por_recibir, (int) $p->entregas_novedad, $p->avance, $p->multas, $p->suspension,
                    (int) $p->establecimientos, (int) $p->visitados, $p->expediente_completo ? 'Sí' : 'No', implode('; ', $p->documentos_faltantes), $p->cierre_soce],
            );
        }

        return $filas;
    }

    /** Detalle por establecimiento de un contrato de la matriz (solo si el usuario puede ver el proceso). */
    public function detalleEstablecimientos(User $usuario, int $procesoId): array
    {
        if (! Proceso::query()->visiblesPara($usuario)->where('procesos.id', $procesoId)->exists()) {
            return [];
        }

        return DB::select("
            select e.id, e.codigo, e.entidad, e.provincia, e.canton, v.fecha_visita, v.observacion as observacion_visita,
                   coalesce(a.total, 0) as entregas, coalesce(a.realizadas, 0) as realizadas, coalesce(a.en_transito, 0) as en_transito,
                   coalesce(a.planificadas, 0) as planificadas, coalesce(a.entregadas, 0) as entregadas
              from establecimientos e
              left join visitas_in_situ v on v.proceso_id = ? and v.establecimiento_id = e.id
              left join lateral (
                    select count(*) as total, count(*) filter (where dp.estado in ('ENTREGADO','LIBERADO')) as realizadas,
                           count(*) filter (where dp.estado = 'EN_TRANSITO') as en_transito, coalesce(sum(dp.cantidad), 0) as planificadas,
                           coalesce(sum(coalesce(dp.cantidad_entregada, dp.cantidad)) filter (where dp.estado in ('ENTREGADO','LIBERADO')), 0) as entregadas
                      from distribucion_parciales dp join distribucion_lineas l2 on l2.id = dp.linea_id
                     where dp.proceso_id = ? and l2.establecimiento_id = e.id) a on true
             where e.id in (select l.establecimiento_id from distribucion_lineas l join distribuciones d on d.id = l.distribucion_id where d.proceso_id = ?)
             order by e.codigo", [$procesoId, $procesoId, $procesoId]);
    }

    /** Excel de la matriz: hoja «Matriz» (una fila por contrato) y hoja «Por establecimiento» (detalle de cada contrato). */
    public function generarExcelMatriz(User $usuario, array $filtros): string
    {
        $detalle = [['Código del proceso', 'Número de la orden de compra', 'Unicódigo', 'Establecimiento', 'Provincia', 'Cantón', 'Entregas planificadas', 'Entregas realizadas',
            'Unidades planificadas', 'Unidades entregadas', 'Fecha de visita in situ', 'Observación de la visita in situ']];
        foreach ($this->consultaMatriz($usuario, $filtros)->get() as $p) {
            foreach ($this->detalleEstablecimientos($usuario, (int) $p->id) as $e) {
                $detalle[] = [$p->codigo, $p->numero_orden, $e->codigo, $e->entidad, $e->provincia, $e->canton, (int) $e->entregas, (int) $e->realizadas,
                    (int) $e->planificadas, (int) $e->entregadas, $e->fecha_visita, $e->observacion_visita];
            }
        }

        $ruta = tempnam(sys_get_temp_dir(), 'mtz').'.xlsx';
        $writer = new \OpenSpout\Writer\XLSX\Writer;
        $writer->openToFile($ruta);
        $negrita = (new \OpenSpout\Common\Entity\Style\Style)->setFontBold();
        foreach (['Matriz de seguimiento' => $this->filasMatriz($usuario, $filtros), 'Por establecimiento' => $detalle] as $nombre => $filas) {
            if ($nombre !== 'Matriz de seguimiento') {
                $writer->addNewSheetAndMakeItCurrent();
            }
            $writer->getCurrentSheet()->setName($nombre);
            foreach ($filas as $i => $fila) {
                $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues($fila, $i === 0 ? $negrita : null));
            }
        }
        $writer->close();

        return $ruta;
    }

    /** Escribe las filas en un Excel de una hoja y devuelve la ruta temporal (quien lo descarga debe borrarla). */
    public function generarExcel(array $filas, string $hoja): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'tab').'.xlsx';
        $writer = new \OpenSpout\Writer\XLSX\Writer;
        $writer->openToFile($ruta);
        $writer->getCurrentSheet()->setName(mb_substr($hoja, 0, 31));
        $negrita = (new \OpenSpout\Common\Entity\Style\Style)->setFontBold();
        foreach ($filas as $i => $fila) {
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues($fila, $i === 0 ? $negrita : null));
        }
        $writer->close();

        return $ruta;
    }

    private function items(array $ofertas)
    {
        if ($ofertas === []) {
            return collect();
        }

        return DB::table('oferta_items as oi')->join('proceso_items as pi', 'pi.id', '=', 'oi.proceso_item_id')
            ->whereIn('oi.oferta_id', $ofertas)->orderBy('pi.numero_linea')
            ->get(['oi.oferta_id', 'pi.cum', 'pi.descripcion', 'pi.cantidad', 'oi.precio_unitario as precio', DB::raw('pi.cantidad * oi.precio_unitario as total')]);
    }

    public function opciones(User $usuario, string $fase, string $modo = 'orden'): array
    {
        if (self::sinOrden($fase, $modo)) {
            return app(ServicioGerente::class)->opciones($usuario, $modo);
        }
        $base = $this->base($usuario, $fase, ['modo' => 'orden']);
        $estados = DB::table('estados_proceso as e')->whereExists(fn ($s) => $s->select(DB::raw(1))->from('procesos as p')
            ->join('ordenes_compra as oc', 'oc.proceso_id', '=', 'p.id')->whereColumn('p.estado_proceso_id', 'e.id'))->orderBy('e.orden');
        if ($fase === self::CONTRACTUAL && (self::MODOS_CONTRACTUAL[self::modoValido($modo, $fase)][1] ?? null) !== null) {
            $estados->whereIn('e.codigo', self::MODOS_CONTRACTUAL[self::modoValido($modo, $fase)][1]);
        }

        return [
            'tipos' => DB::table('tipos_proceso')->orderBy('nombre')->pluck('nombre', 'id')->all(),
            'rondas' => DB::table('rondas_contratacion')->orderBy('id')->pluck('nombre', 'id')->all(),
            'categorias' => Proceso::CATEGORIAS,
            'estados' => $estados->pluck('e.nombre', 'e.id')->all(),
            'anios' => (clone $base)->selectRaw('distinct extract(year from oc.fecha_orden)::int as anio')->orderByDesc('anio')->pluck('anio')->all(),
        ];
    }
}
