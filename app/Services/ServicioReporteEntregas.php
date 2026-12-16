<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;

/**
 * Reporte de entregas de un proceso: planificadas (orden de distribucion), confirmadas (las que el Administrador cargo con el
 * Excel de la orden: ya no estan «Por recibir») y realizadas (Entregado o Liberado), con sus cantidades.
 * Una «entrega» es un parcial de un item para un establecimiento.
 */
class ServicioReporteEntregas
{
    /** Estados con la entrega ya realizada. */
    public const REALIZADAS = ['ENTREGADO', 'LIBERADO'];

    /** Entregas confirmadas: cargadas con el Excel de la orden de distribucion (cualquier estado menos «Por recibir»). */
    public const CONFIRMADAS = ['EN_TRANSITO', 'ENTREGADO', 'LIBERADO', 'CON_NOVEDAD'];

    /** Genera el archivo y devuelve su ruta temporal (quien lo descarga debe borrarlo). */
    public function generar(int $procesoId): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'rep').'.xlsx';
        $writer = new Writer;
        $writer->openToFile($ruta);
        $negrita = (new Style)->setFontBold();
        $primera = true;
        foreach ($this->hojas($procesoId) as $nombre => $filas) {
            if (! $primera) {
                $writer->addNewSheetAndMakeItCurrent();
            }
            $primera = false;
            $writer->getCurrentSheet()->setName($nombre);
            foreach ($filas as $i => $fila) {
                $writer->addRow(Row::fromValues($fila, $i === 0 ? $negrita : null));
            }
        }
        $writer->close();

        return $ruta;
    }

    /** @return array<string, array<int, array<int, mixed>>> nombre de hoja => filas (la primera es el encabezado) */
    public function hojas(int $procesoId): array
    {
        $filas = $this->entregas($procesoId);

        return ['Resumen' => $this->hojaResumen($filas), 'Por ítem' => $this->hojaItems($filas), 'Entregas' => $this->hojaEntregas($filas)];
    }

    /** @return \Illuminate\Support\Collection<int, object> */
    public function entregas(int $procesoId)
    {
        return collect(DB::select("
            select i.numero_linea, i.cum, i.descripcion, p.numero_parcial, p.fecha_entrega, e.codigo as unicodigo, e.entidad, e.provincia,
                   p.cantidad, p.estado, p.fecha_entrega_real, p.cantidad_entregada, l.id as linea_id,
                   v.fecha_visita, v.observacion as observacion_visita
              from distribucion_parciales p
              join distribucion_lineas l on l.id = p.linea_id
              join distribuciones d on d.id = l.distribucion_id
              join proceso_items i on i.id = d.proceso_item_id
              join establecimientos e on e.id = l.establecimiento_id
              left join visitas_in_situ v on v.proceso_id = p.proceso_id and v.establecimiento_id = e.id
             where p.proceso_id = ?
             order by i.numero_linea, e.codigo, p.numero_parcial", [$procesoId]));
    }

    private function confirmada(object $f): bool
    {
        return in_array($f->estado, self::CONFIRMADAS, true);
    }

    private function realizada(object $f): bool
    {
        return in_array($f->estado, self::REALIZADAS, true);
    }

    private function hojaEntregas($filas): array
    {
        $r = [['Ítem', 'CUM', 'Descripción', 'Número de entrega planificada', 'Fecha de entrega planificada', 'Unicódigo establecimiento', 'Establecimiento',
            'Provincia', 'Cantidad planificada', 'Estado', 'Entrega confirmada', 'Entrega realizada', 'Fecha de entrega realizada',
            'Unicódigo establecimiento entrega realizada', 'Cantidad entregada realizada', 'Fecha de visita in situ', 'Observación de la visita in situ']];
        foreach ($filas as $f) {
            $real = $this->realizada($f);
            $r[] = [$f->numero_linea, $f->cum, $f->descripcion, (int) $f->numero_parcial, $f->fecha_entrega, $f->unicodigo, $f->entidad, $f->provincia,
                (int) $f->cantidad, ServicioEstadosEntrega::ESTADOS[$f->estado] ?? $f->estado, $this->confirmada($f) ? 'Sí' : 'No', $real ? 'Sí' : 'No',
                $real ? $f->fecha_entrega_real : null, $real ? $f->unicodigo : null, $real ? (int) ($f->cantidad_entregada ?? $f->cantidad) : null,
                $f->fecha_visita, $f->observacion_visita];
        }

        return $r;
    }

    private function totales($filas): array
    {
        $real = $filas->filter(fn ($f) => $this->realizada($f));

        return [
            'planificadas' => $filas->count(),
            'cantidad_planificada' => (int) $filas->sum('cantidad'),
            'confirmadas' => $filas->filter(fn ($f) => $this->confirmada($f))->count(),
            'realizadas' => $real->count(),
            'cantidad_entregada' => (int) $real->sum(fn ($f) => (int) ($f->cantidad_entregada ?? $f->cantidad)),
            'establecimientos' => $filas->pluck('unicodigo')->unique()->count(),
            'visitados' => $filas->filter(fn ($f) => $f->fecha_visita !== null)->pluck('unicodigo')->unique()->count(),
        ];
    }

    private function hojaItems($filas): array
    {
        $r = [['Ítem', 'CUM', 'Descripción', 'Número de entregas planificadas', 'Establecimientos', 'Cantidad total planificada',
            'Número de entregas confirmadas', 'Número de entregas realizadas', 'Cantidad total entregada realizada', 'Cantidad pendiente de entregar']];
        foreach ($filas->groupBy('cum') as $cum => $g) {
            $t = $this->totales($g);
            $r[] = [$g->first()->numero_linea, $cum, $g->first()->descripcion, $t['planificadas'], $t['establecimientos'], $t['cantidad_planificada'],
                $t['confirmadas'], $t['realizadas'], $t['cantidad_entregada'], $t['cantidad_planificada'] - $t['cantidad_entregada']];
        }

        return $r;
    }

    private function hojaResumen($filas): array
    {
        $t = $this->totales($filas);

        return [
            ['Indicador', 'Valor'],
            ['Número de entregas planificadas', $t['planificadas']],
            ['Cantidad total planificada', $t['cantidad_planificada']],
            ['Número de entregas confirmadas', $t['confirmadas']],
            ['Número de entregas realizadas', $t['realizadas']],
            ['Cantidad total entregada realizada', $t['cantidad_entregada']],
            ['Establecimientos', $t['establecimientos']],
            ['Establecimientos con visita in situ', $t['visitados']],
            ['Establecimientos con visita in situ pendiente', $t['establecimientos'] - $t['visitados']],
        ];
    }
}
