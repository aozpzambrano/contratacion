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
 *    compra (todos), en ejecucion y finalizados.
 */
class ServicioTableroFase
{
    public const PRECONTRACTUAL = 'precontractual';

    public const CONTRACTUAL = 'contractual';

    /** modo => [titulo, codigos de estado (null = todos)]. */
    public const MODOS_CONTRACTUAL = [
        'orden' => ['Con orden de compra', null],
        'ejecucion' => ['En ejecución', ['ADMINISTRACION_CONTRATO', 'PENDIENTE_CIERRE_SOCE']],
        'finalizados' => ['Finalizados', ['CERRADO_SOCE', 'FINALIZADO_ACTA_DEFINITIVA', 'TERMINADO']],
    ];

    /** Botones del tablero Precontractual: con orden de compra, en tramite y devueltos (estos dos sin orden, como en Compras Estrategicas). */
    public const MODOS_PRECONTRACTUAL = [
        'orden' => ['Con orden de compra', null],
        'tramite' => ['En trámite', null],
        'devueltos' => ['Devueltos', null],
    ];

    public static function modos(string $fase): array
    {
        return $fase === self::CONTRACTUAL ? self::MODOS_CONTRACTUAL : self::MODOS_PRECONTRACTUAL;
    }

    /** true en el Precontractual cuando se miran los procesos aun sin orden de compra (los arma ServicioGerente). */
    public static function sinOrden(string $fase, ?string $modo): bool
    {
        return $fase === self::PRECONTRACTUAL && in_array($modo, ['tramite', 'devueltos'], true);
    }

    public function puedeVer(?User $usuario): bool
    {
        return app(ServicioGerente::class)->puedeVer($usuario);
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
        $contractual = $fase === self::CONTRACTUAL;
        $filas = [array_merge(
            ['Objeto de la contratación', 'Código del proceso', 'Ronda', 'Categoría', 'Estado', 'Número de la orden de compra', 'Fecha de la orden de compra', 'Proveedor'],
            $contractual
                ? ['Administrador de contrato', 'Número de entregas (plan)', 'Porcentajes del plan', 'Entregas realizadas', 'Entregas pendientes', '% de unidades entregadas', 'Multas', 'Trámite de pago', 'Acta entrega recepción final', 'Fecha del acta final']
                : ['Analista', 'Publicaciones', 'Última NC de publicación', 'Ofertas recibidas'],
            ['CUM/CUDIM', 'Descripción', 'Cantidad', 'Precio unitario', 'Total del ítem', 'Total del proceso'],
        )];

        foreach ($this->decorar($this->consulta($usuario, $fase, $filtros)->get(), $fase) as $p) {
            $cabecera = [$p->objeto, $p->codigo, $p->ronda, Proceso::CATEGORIAS[$p->categoria] ?? '', $p->estado, $p->numero_orden, $p->fecha_orden, $p->proveedor];
            $propios = $contractual
                ? [$p->administrador, (int) $p->plan_entregas, $p->plan_porcentajes, (int) $p->entregas_realizadas, $p->entregas_pendientes, $p->avance, $p->multas, $p->tramite_pago, $p->acta_final, $p->fecha_acta_final]
                : [$p->analista, (int) $p->publicaciones, $p->ultima_nc, (int) $p->ofertas];
            foreach ($p->items as $i) {
                $filas[] = array_merge($cabecera, $propios, [$i->cum, $i->descripcion, (float) $i->cantidad, (float) $i->precio, (float) $i->total, (float) $p->total]);
            }
        }

        return $filas;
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
