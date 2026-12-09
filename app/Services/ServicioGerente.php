<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Reporte Gerencial (solo lectura): procesos con orden de compra, con su proveedor, administrador, estado y los
 * items adjudicados (cantidad, precio unitario y total de la oferta seleccionada en la orden).
 */
class ServicioGerente
{
    /** Roles que ven esta vista: los que ven todos los procesos. */
    public function puedeVer(?User $usuario): bool
    {
        return app(ServicioEscritorio::class)->veeEmbudo($usuario);
    }

    /** Procesos con orden de compra, filtrados. Filtros: tipo (id), estado (id), proveedor (id), anio, texto. */
    private function baseOrden(User $usuario, array $filtros): Builder
    {
        $consulta = DB::table('procesos as p')
            ->join('ordenes_compra as oc', 'oc.proceso_id', '=', 'p.id')
            ->join('proveedores as pr', 'pr.id', '=', 'oc.proveedor_id')
            ->join('estados_proceso as e', 'e.id', '=', 'p.estado_proceso_id')
            ->join('tipos_proceso as t', 't.id', '=', 'p.tipo_proceso_id')
            ->whereNull('p.deleted_at')
            ->whereIn('p.id', Proceso::query()->visiblesPara($usuario)->select('procesos.id'));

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
        if (! empty(trim((string) ($filtros['texto'] ?? '')))) {
            $texto = '%'.trim($filtros['texto']).'%';
            $consulta->where(fn ($q) => $q->where('p.objeto_contratacion', 'ilike', $texto)
                ->orWhere('p.codigo', 'ilike', $texto)->orWhere('oc.numero', 'ilike', $texto));
        }

        return $consulta;
    }

    /** Total de cada proceso (suma de cantidad x precio unitario de la oferta de la orden). */
    private function totalSql(): string
    {
        return '(select coalesce(sum(pi.cantidad * oi.precio_unitario), 0) from oferta_items oi
                 join proceso_items pi on pi.id = oi.proceso_item_id
                 where oi.oferta_id = oc.oferta_id)';
    }

    /**
     * Procesos de la pagina con sus items: cada elemento trae objeto, codigo, numero y fecha de la orden, proveedor,
     * administrador, estado, total e items [cum, descripcion, cantidad, precio, total].
     */
    public function procesos(User $usuario, array $filtros, int $porPagina = 10): LengthAwarePaginator
    {
        if ($this->enTramite($filtros)) {
            return $this->procesosEnTramite($usuario, $filtros, $porPagina);
        }

        $pagina = $this->baseOrden($usuario, $filtros)
            ->select('p.id', 'p.codigo', 'p.objeto_contratacion as objeto', 'oc.numero as numero_orden', 'oc.fecha_orden',
                'pr.razon_social as proveedor', 'oc.administrador_nombre as administrador', 'e.nombre as estado', 't.nombre as tipo',
                'p.categoria_producto as categoria', 'oc.oferta_id', DB::raw($this->totalSql().' as total'))
            ->orderByDesc('oc.fecha_orden')->orderByDesc('p.id')
            ->paginate($porPagina);

        $items = $this->items($pagina->getCollection()->pluck('oferta_id')->all())->groupBy('oferta_id');

        $pagina->setCollection($pagina->getCollection()->map(function ($f) use ($items) {
            $f->items = ($items[$f->oferta_id] ?? collect())->values();

            return $f;
        }));

        return $pagina;
    }

    /** Items adjudicados de las ofertas indicadas. */
    private function items(array $ofertas)
    {
        if ($ofertas === []) {
            return collect();
        }

        return DB::table('oferta_items as oi')
            ->join('proceso_items as pi', 'pi.id', '=', 'oi.proceso_item_id')
            ->whereIn('oi.oferta_id', $ofertas)
            ->orderBy('pi.numero_linea')
            ->get(['oi.oferta_id', 'pi.cum', 'pi.descripcion', 'pi.cantidad', 'oi.precio_unitario as precio',
                DB::raw('pi.cantidad * oi.precio_unitario as total')]);
    }

    /** Cifras globales de los procesos filtrados. */
    public function cifras(User $usuario, array $filtros): array
    {
        if ($this->enTramite($filtros)) {
            $f = $this->baseTramite($usuario, $filtros)
                ->selectRaw('count(*) as procesos, coalesce(sum((select count(*) from proceso_items pi where pi.proceso_id = p.id)), 0) as items, count(*) filter (where '.$this->proveedorSeleccionadoSql().' is not null) as con_proveedor')
                ->first();

            return ['procesos' => (int) $f->procesos, 'items' => (int) $f->items, 'con_proveedor' => (int) $f->con_proveedor];
        }

        $f = $this->baseOrden($usuario, $filtros)
            ->selectRaw('count(*) as procesos, coalesce(sum((select count(*) from oferta_items oi where oi.oferta_id = oc.oferta_id)), 0) as items, count(distinct oc.proveedor_id) as proveedores, coalesce(sum('.$this->totalSql().'), 0) as monto')
            ->first();

        return ['procesos' => (int) $f->procesos, 'items' => (int) $f->items, 'proveedores' => (int) $f->proveedores, 'monto' => (float) $f->monto];
    }

    /** Filas para exportar: una por item de cada proceso filtrado. Primera fila: encabezados. */
    public function filasExportacion(User $usuario, array $filtros): array
    {
        if ($this->enTramite($filtros)) {
            return $this->filasEnTramite($usuario, $filtros);
        }

        $filas = [['Objeto de la contratación', 'Código del proceso', 'CUM', 'Número de la orden de compra', 'Fecha de la orden de compra',
            'Proveedor', 'Administrador de contrato', 'Cantidad', 'Precio unitario', 'Total', 'Estado', 'Categoría']];

        $procesos = $this->baseOrden($usuario, $filtros)
            ->select('p.codigo', 'p.objeto_contratacion as objeto', 'oc.numero as numero_orden', 'oc.fecha_orden', 'pr.razon_social as proveedor',
                'oc.administrador_nombre as administrador', 'e.nombre as estado', 'p.categoria_producto as categoria', 'oc.oferta_id')
            ->orderByDesc('oc.fecha_orden')->orderByDesc('p.id')->get();

        $items = $this->items($procesos->pluck('oferta_id')->all())->groupBy('oferta_id');

        foreach ($procesos as $p) {
            foreach ($items[$p->oferta_id] ?? [] as $i) {
                $filas[] = [$p->objeto, $p->codigo, $i->cum, $p->numero_orden, $p->fecha_orden, $p->proveedor, $p->administrador,
                    $i->cantidad, number_format((float) $i->precio, 4, '.', ''), number_format((float) $i->total, 2, '.', ''), $p->estado, Proceso::CATEGORIAS[$p->categoria] ?? ''];
            }
        }

        return $filas;
    }

    /** Listas de los filtros. */
    public function opciones(User $usuario): array
    {
        $base = $this->baseOrden($usuario, []);

        return [
            'tipos' => DB::table('tipos_proceso')->orderBy('nombre')->pluck('nombre', 'id')->all(),
            'rondas' => DB::table('rondas_contratacion')->orderBy('id')->pluck('nombre', 'id')->all(),
            'categorias' => Proceso::CATEGORIAS,
            'estados' => DB::table('estados_proceso')->orderBy('orden')->pluck('nombre', 'id')->all(),
            'proveedores' => (clone $base)->orderBy('pr.razon_social')->distinct()->pluck('pr.razon_social', 'pr.id')->all(),
            'anios' => (clone $base)->selectRaw('distinct extract(year from oc.fecha_orden)::int as anio')->orderByDesc('anio')->pluck('anio')->all(),
        ];
    }

    // ---- Procesos en tramite (aun sin orden de compra) ----

    /** Modo de la vista: 'orden' (con orden de compra, por defecto) o 'tramite' (sin orden de compra). */
    private function enTramite(array $filtros): bool
    {
        return ($filtros['modo'] ?? 'orden') === 'tramite';
    }

    private function proveedorSeleccionadoSql(): string
    {
        return "(select pr.razon_social from ofertas o join estados_oferta eo on eo.id = o.estado_oferta_id
                 join proveedores pr on pr.id = o.proveedor_id
                 where o.proceso_id = p.id and o.deleted_at is null and eo.resultado = 'favorable' limit 1)";
    }

    /** Procesos en curso (ni Inicio ni finales) que todavia no tienen orden de compra. Filtros: tipo, estado, texto. */
    private function baseTramite(User $usuario, array $filtros): Builder
    {
        $consulta = DB::table('procesos as p')
            ->join('estados_proceso as e', 'e.id', '=', 'p.estado_proceso_id')
            ->join('tipos_proceso as t', 't.id', '=', 'p.tipo_proceso_id')
            ->whereNull('p.deleted_at')
            ->whereNotIn('e.codigo', ['INICIO', 'FINALIZADO_ACTA_DEFINITIVA', 'TERMINADO'])   // CIERRE (devuelto sin orden) si cuenta
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('ordenes_compra as oc')->whereColumn('oc.proceso_id', 'p.id'))
            ->whereIn('p.id', Proceso::query()->visiblesPara($usuario)->select('procesos.id'));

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
        if (! empty(trim((string) ($filtros['texto'] ?? '')))) {
            $texto = '%'.trim($filtros['texto']).'%';
            $consulta->where(fn ($q) => $q->where('p.objeto_contratacion', 'ilike', $texto)->orWhere('p.codigo', 'ilike', $texto));
        }

        return $consulta;
    }

    private function columnasTramite(): array
    {
        return [
            'p.id', 'p.codigo', 'p.objeto_contratacion as objeto', 'e.nombre as estado', 't.nombre as tipo', 'p.categoria_producto as categoria',
            DB::raw('coalesce((select max(h.created_at) from historial_estados_proceso h where h.proceso_id = p.id), p.created_at) as entrada'),
            DB::raw("(select string_agg(u.name, ', ') from asignaciones_proceso a join roles r on r.id = a.rol_id join users u on u.id = a.user_id
                      where a.proceso_id = p.id and a.activo and r.codigo = 'COMPRAS_ANALISTA') as analista"),
            DB::raw($this->proveedorSeleccionadoSql().' as proveedor'),
        ];
    }

    private function itemsEnTramite(array $procesos)
    {
        if ($procesos === []) {
            return collect();
        }

        return DB::table('proceso_items')->whereIn('proceso_id', $procesos)->orderBy('numero_linea')
            ->get(['proceso_id', 'cum', 'descripcion', 'cantidad']);
    }

    private function procesosEnTramite(User $usuario, array $filtros, int $porPagina): LengthAwarePaginator
    {
        $pagina = $this->baseTramite($usuario, $filtros)
            ->select($this->columnasTramite())
            ->orderBy('entrada')->orderBy('p.id')
            ->paginate($porPagina);

        $items = $this->itemsEnTramite($pagina->getCollection()->pluck('id')->all())->groupBy('proceso_id');

        $pagina->setCollection($pagina->getCollection()->map(function ($f) use ($items) {
            $f->items = ($items[$f->id] ?? collect())->values();
            $f->dias = (int) floor(\Carbon\Carbon::parse($f->entrada)->diffInDays(now(), true));

            return $f;
        }));

        return $pagina;
    }

    private function filasEnTramite(User $usuario, array $filtros): array
    {
        $filas = [['Objeto de la contratación', 'Código del proceso', 'CUM', 'Cantidad', 'Estado', 'Días en el estado', 'Analista', 'Proveedor seleccionado', 'Categoría']];

        $procesos = $this->baseTramite($usuario, $filtros)->select($this->columnasTramite())->orderBy('entrada')->orderBy('p.id')->get();
        $items = $this->itemsEnTramite($procesos->pluck('id')->all())->groupBy('proceso_id');

        foreach ($procesos as $p) {
            $dias = (int) floor(\Carbon\Carbon::parse($p->entrada)->diffInDays(now(), true));
            foreach ($items[$p->id] ?? [] as $i) {
                $filas[] = [$p->objeto, $p->codigo, $i->cum, $i->cantidad, $p->estado, $dias, $p->analista, $p->proveedor, Proceso::CATEGORIAS[$p->categoria] ?? ''];
            }
        }

        return $filas;
    }
}
