<?php

namespace App\Services;

use App\Models\Proceso;
use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Excel completo del Tablero Compras Estratégicas, con la estructura del Excel de precios (MSP vs EP):
 * una fila por ítem con estado, responsable, publicaciones, proveedores y precios, adjudicación, orden de compra,
 * administrador y entregas. Hojas de apoyo: Publicaciones (todos los ciclos), Ofertas (una fila por precio ofertado)
 * y Entregas. Solo incluye lo que el sistema registra: los precios referenciales MSP no se guardan en la base.
 */
class ServicioReporteExcel
{
    public const MAX_PROVEEDORES = 7;

    private const RESPONSABLE = "(select u.name from users u where u.id = (select a.user_id from asignaciones_proceso a
        join roles ro on ro.id = a.rol_id where a.proceso_id = p.id and a.activo and ro.codigo = 'COMPRAS_ANALISTA' order by a.id desc limit 1))";

    /** Genera el archivo y devuelve su ruta temporal (quien lo descarga debe borrarlo). */
    public function generar(array $procesoIds): string
    {
        $hojas = $this->hojas($procesoIds);
        $ruta = tempnam(sys_get_temp_dir(), 'rep').'.xlsx';

        $writer = new Writer;
        $writer->openToFile($ruta);
        $negrita = (new Style)->setFontBold();
        $primera = true;
        foreach ($hojas as $nombre => $filas) {
            if ($primera) {
                $primera = false;
            } else {
                $writer->addNewSheetAndMakeItCurrent();
            }
            $writer->getCurrentSheet()->setName($nombre);
            foreach ($filas as $i => $fila) {
                $writer->addRow(Row::fromValues($fila, $i === 0 ? $negrita : null));
            }
        }
        $writer->close();

        return $ruta;
    }

    /** @return array<string, array<int, array<int, mixed>>> nombre de hoja => filas (la primera es el encabezado) */
    public function hojas(array $procesoIds): array
    {
        $procesoIds = array_values(array_unique(array_map('intval', $procesoIds)));
        $publicaciones = $this->publicaciones($procesoIds);
        $ofertas = $this->ofertas($procesoIds);

        return [
            'Procesos e ítems' => $this->hojaItems($procesoIds, $publicaciones, $ofertas),
            'Publicaciones' => $this->hojaPublicaciones($publicaciones),
            'Ofertas' => $this->hojaOfertas($ofertas),
            'Entregas' => $this->hojaEntregas($procesoIds),
        ];
    }

    private function fecha($valor, bool $hora = true): string
    {
        return $valor ? substr((string) $valor, 0, $hora ? 16 : 10) : '';
    }

    /** @return array<int, \Illuminate\Support\Collection> publicaciones por proceso (todos los ciclos) con su número de ofertas */
    private function publicaciones(array $ids)
    {
        if ($ids === []) {
            return collect();
        }

        return DB::table('publicaciones as pu')
            ->join('procesos as p', 'p.id', '=', 'pu.proceso_id')
            ->whereIn('pu.proceso_id', $ids)
            ->orderBy('pu.proceso_id')->orderBy('pu.ciclo')->orderBy('pu.secuencia')
            ->selectRaw('pu.*, p.codigo as proceso_codigo, p.ciclo as ciclo_actual,
                (select count(*) from ofertas o where o.publicacion_id = pu.id and o.deleted_at is null) as n_ofertas')
            ->get()->groupBy('proceso_id');
    }

    /** Una fila por precio ofertado (oferta × ítem), agrupadas por proceso. */
    private function ofertas(array $ids)
    {
        if ($ids === []) {
            return collect();
        }

        return DB::table('oferta_items as oi')
            ->join('ofertas as o', 'o.id', '=', 'oi.oferta_id')
            ->join('publicaciones as pu', 'pu.id', '=', 'o.publicacion_id')
            ->join('proveedores as pr', 'pr.id', '=', 'o.proveedor_id')
            ->join('estados_oferta as eo', 'eo.id', '=', 'o.estado_oferta_id')
            ->join('proceso_items as i', 'i.id', '=', 'oi.proceso_item_id')
            ->join('procesos as p', 'p.id', '=', 'o.proceso_id')
            ->leftJoin('ordenes_compra as oc', 'oc.oferta_id', '=', 'o.id')
            ->whereIn('o.proceso_id', $ids)->whereNull('o.deleted_at')
            ->orderBy('o.proceso_id')->orderBy('pu.ciclo')->orderBy('pu.secuencia')->orderBy('o.id')->orderBy('i.numero_linea')
            ->selectRaw('o.proceso_id, o.id as oferta_id, p.codigo as proceso_codigo, pu.ciclo, pu.secuencia, i.id as item_id, i.numero_linea,
                i.cum, i.cantidad, pr.razon_social as proveedor, pr.ruc, eo.nombre as estado_oferta, oi.precio_unitario,
                o.fecha_presentacion, o.fecha_entrega, (oc.id is not null) as adjudicada')
            ->get()->groupBy('proceso_id');
    }

    private function hojaItems(array $ids, $publicaciones, $ofertas): array
    {
        $enc = ['Ronda', 'Categoría', 'Tipo de proceso', 'Código del proceso', 'N.º ítem', 'Código CPC', 'CUM', 'Descripción del producto', 'Cantidad',
            'Estado', 'Responsable', 'Memorando de publicación'];
        foreach ([1, 2] as $n) {
            array_push($enc, "Publicación {$n} - NC", "Publicación {$n} - enlace", "Publicación {$n} - fecha", "Publicación {$n} - fecha límite", "Publicación {$n} - n.º de ofertas");
        }
        for ($k = 1; $k <= self::MAX_PROVEEDORES; $k++) {
            array_push($enc, "Proveedor {$k}", "Precio unitario proveedor {$k}", "Valor total proveedor {$k}");
        }
        array_push($enc, 'RUC proveedor adjudicado', 'Proveedor adjudicado', 'Representante legal', 'Valor unitario adjudicado', 'Valor total adjudicado',
            'N.º orden de compra', 'Fecha de la orden de compra', 'Administrador de la orden de compra', 'Correo del administrador',
            'N.º de entregas', 'Última fecha de entrega', 'Motivo de devolución', 'Días en el estado', 'Observación');
        $filas = [$enc];
        if ($ids === []) {
            return $filas;
        }

        $items = DB::table('proceso_items as i')
            ->join('procesos as p', 'p.id', '=', 'i.proceso_id')
            ->join('estados_proceso as e', 'e.id', '=', 'p.estado_proceso_id')
            ->join('tipos_proceso as t', 't.id', '=', 'p.tipo_proceso_id')
            ->leftJoin('rondas_contratacion as r', 'r.id', '=', 'p.ronda_id')
            ->leftJoin('ordenes_compra as oc', 'oc.proceso_id', '=', 'p.id')
            ->leftJoin('proveedores as pa', 'pa.id', '=', 'oc.proveedor_id')
            ->whereIn('p.id', $ids)
            ->orderBy('p.id')->orderBy('i.numero_linea')
            ->selectRaw('i.id as item_id, i.numero_linea, i.cum, i.descripcion, i.cantidad,
                p.id as proceso_id, p.codigo, p.codigo_cpc, p.categoria_producto, p.observacion, p.ciclo,
                r.nombre as ronda, t.nombre as tipo, e.nombre as estado, '.self::RESPONSABLE.' as responsable,
                (select s.numero_memorando from solicitudes_publicacion s where s.proceso_id = p.id and s.estado = \'remitida\' order by s.id desc limit 1) as memorando,
                oc.id as oc_id, oc.oferta_id as oc_oferta, oc.numero as oc_numero, oc.fecha_orden, oc.representante_legal, oc.administrador_nombre, oc.administrador_correo,
                pa.ruc as ruc_adjudicado, pa.razon_social as proveedor_adjudicado,
                (select count(*) from entregas en where en.orden_compra_id = oc.id) as n_entregas,
                (select max(en.fecha_entrega) from entregas en where en.orden_compra_id = oc.id) as ultima_entrega,
                (select d.motivo from devoluciones d where d.proceso_id = p.id order by d.id desc limit 1) as motivo_devolucion,
                floor(extract(epoch from (now() - coalesce((select max(h.created_at) from historial_estados_proceso h where h.proceso_id = p.id), p.created_at))) / 86400) as dias')
            ->get();

        foreach ($items as $it) {
            $pubs = ($publicaciones->get($it->proceso_id) ?? collect())->where('ciclo', $it->ciclo)->keyBy('secuencia');
            $precios = $ofertas->get($it->proceso_id) ?? collect();

            $fila = [$it->ronda, Proceso::CATEGORIAS[$it->categoria_producto] ?? '', $it->tipo, $it->codigo, $it->numero_linea, $it->codigo_cpc, $it->cum,
                $it->descripcion, (int) $it->cantidad, $it->estado, $it->responsable, $it->memorando];
            foreach ([1, 2] as $n) {
                $pu = $pubs->get($n);
                array_push($fila, $pu?->codigo_nc, $pu?->enlace, $pu ? $this->fecha($pu->fecha_publicacion) : '', $pu ? $this->fecha($pu->fecha_limite) : '', $pu ? (int) $pu->n_ofertas : '');
            }

            // Proveedores del ciclo actual (hasta 7) y su precio para este ítem
            $delItem = $precios->where('ciclo', $it->ciclo)->where('item_id', $it->item_id)->groupBy('proveedor');
            $proveedores = $precios->where('ciclo', $it->ciclo)->pluck('proveedor')->unique()->values();
            for ($k = 0; $k < self::MAX_PROVEEDORES; $k++) {
                $nombre = $proveedores[$k] ?? null;
                $precio = $nombre ? optional($delItem->get($nombre)?->first())->precio_unitario : null;
                array_push($fila, $nombre ?? '', $precio !== null ? (float) $precio : '', $precio !== null ? round((float) $precio * (int) $it->cantidad, 2) : '');
            }

            $adj = $it->oc_oferta ? $precios->where('oferta_id', $it->oc_oferta)->where('item_id', $it->item_id)->first() : null;
            array_push($fila, $it->ruc_adjudicado, $it->proveedor_adjudicado, $it->representante_legal,
                $adj ? (float) $adj->precio_unitario : '', $adj ? round((float) $adj->precio_unitario * (int) $it->cantidad, 2) : '',
                $it->oc_numero, $this->fecha($it->fecha_orden, false), $it->administrador_nombre, $it->administrador_correo,
                $it->oc_id ? (int) $it->n_entregas : '', $this->fecha($it->ultima_entrega, false), $it->motivo_devolucion, (int) $it->dias, $it->observacion);
            $filas[] = $fila;
        }

        return $filas;
    }

    private function hojaPublicaciones($publicaciones): array
    {
        $filas = [['Código del proceso', 'Ciclo', 'Publicación', 'NC de la publicación', 'Enlace', 'Fecha de publicación', 'Fecha límite', 'N.º de ofertas', 'Ofertas registradas el', 'Observación']];
        foreach ($publicaciones->flatten(1) as $pu) {
            $filas[] = [$pu->proceso_codigo, (int) $pu->ciclo, (int) $pu->secuencia, $pu->codigo_nc, $pu->enlace, $this->fecha($pu->fecha_publicacion),
                $this->fecha($pu->fecha_limite), (int) $pu->n_ofertas, $this->fecha($pu->ofertas_registradas_en), $pu->observacion];
        }

        return $filas;
    }

    private function hojaOfertas($ofertas): array
    {
        $filas = [['Código del proceso', 'Ciclo', 'Publicación', 'N.º ítem', 'CUM', 'RUC', 'Proveedor', 'Estado de la oferta', 'Cantidad', 'Precio unitario',
            'Valor total', 'Adjudicada', 'Fecha de presentación', 'Fecha de entrega de la oferta']];
        foreach ($ofertas->flatten(1) as $o) {
            $filas[] = [$o->proceso_codigo, (int) $o->ciclo, (int) $o->secuencia, (int) $o->numero_linea, $o->cum, $o->ruc, $o->proveedor, $o->estado_oferta,
                (int) $o->cantidad, (float) $o->precio_unitario, round((float) $o->precio_unitario * (int) $o->cantidad, 2), $o->adjudicada ? 'Sí' : 'No',
                $this->fecha($o->fecha_presentacion), $this->fecha($o->fecha_entrega)];
        }

        return $filas;
    }

    private function hojaEntregas(array $ids): array
    {
        $filas = [['Código del proceso', 'N.º orden de compra', 'Proveedor', 'N.º de entrega', 'Porcentaje', 'Fecha máxima', 'Fecha de entrega', 'Responsable', 'Observación']];
        if ($ids === []) {
            return $filas;
        }
        $entregas = DB::table('entregas as en')
            ->join('ordenes_compra as oc', 'oc.id', '=', 'en.orden_compra_id')
            ->join('procesos as p', 'p.id', '=', 'en.proceso_id')
            ->join('proveedores as pr', 'pr.id', '=', 'oc.proveedor_id')
            ->leftJoin('users as u', 'u.id', '=', 'en.responsable_id')
            ->whereIn('en.proceso_id', $ids)
            ->orderBy('en.proceso_id')->orderBy('en.numero_entrega')
            ->get(['p.codigo', 'oc.numero', 'pr.razon_social', 'en.numero_entrega', 'en.porcentaje', 'en.fecha_maxima', 'en.fecha_entrega', 'u.name as responsable', 'en.observacion']);
        foreach ($entregas as $e) {
            $filas[] = [$e->codigo, $e->numero, $e->razon_social, (int) $e->numero_entrega, (float) $e->porcentaje, $this->fecha($e->fecha_maxima, false),
                $this->fecha($e->fecha_entrega, false), $e->responsable, $e->observacion];
        }

        return $filas;
    }
}
