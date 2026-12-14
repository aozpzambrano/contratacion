<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\User;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Estado de cada entrega (establecimiento + parcial) de la distribucion.
 *
 * Por recibir (aun no entregado, no forma parte del inventario) -> En transito (despachado, aun no recibido: orden de
 * distribucion) -> Entregado (recibido en el establecimiento: fechas reales de entrega) -> Liberado (acta de liberacion /
 * entrega-recepcion en establecimiento). Con novedad y Rechazado exigen observacion.
 * Los cambios se hacen por lote (todo o nada), quedan en un historial inmutable y solo los hace el Administrador de Contrato asignado.
 * El estado «Liberado» de un ITEM se calcula: lo esta cuando todas sus entregas estan liberadas.
 */
class ServicioEstadosEntrega
{
    public const POR_RECIBIR = 'POR_RECIBIR';

    public const ESTADOS = [
        'POR_RECIBIR' => 'Por recibir',
        'EN_TRANSITO' => 'En tránsito',
        'ENTREGADO' => 'Entregado',
        'LIBERADO' => 'Liberado',
        'CON_NOVEDAD' => 'Con novedad',
        'RECHAZADO' => 'Rechazado',
    ];

    public const COLORES = [
        'POR_RECIBIR' => 'gray',
        'EN_TRANSITO' => 'info',
        'ENTREGADO' => 'warning',
        'LIBERADO' => 'success',
        'CON_NOVEDAD' => 'warning',
        'RECHAZADO' => 'danger',
    ];

    public const REQUIEREN_OBSERVACION = ['CON_NOVEDAD', 'RECHAZADO'];

    public function __construct(
        private readonly ServicioEntregas $entregas,
    ) {}

    public function puedeGestionar(Proceso $proceso, User $usuario): bool
    {
        return $this->entregas->puedeGestionar($proceso, $usuario);
    }

    /** ¿Alguna entrega del item ya avanzo (estado distinto de «Por recibir» o con historial)? Bloquea el reemplazo del distributivo. */
    public function itemConAvance(int $itemId): bool
    {
        $parciales = DB::table('distribucion_parciales as p')
            ->join('distribucion_lineas as l', 'l.id', '=', 'p.linea_id')
            ->join('distribuciones as d', 'd.id', '=', 'l.distribucion_id')
            ->where('d.proceso_item_id', $itemId);

        return (clone $parciales)->where('p.estado', '<>', self::POR_RECIBIR)->exists()
            || DB::table('distribucion_estados_historial')->whereIn('parcial_id', (clone $parciales)->select('p.id'))->exists();
    }

    /**
     * Cambia el estado de varias entregas a la vez. Todo o nada.
     *
     * @param  array<int, int|string>  $parcialIds
     * @return int cantidad de entregas actualizadas
     */
    public function cambiarEstado(Proceso $proceso, User $usuario, array $parcialIds, string $estado, ?string $observacion): int
    {
        if (! $this->puedeGestionar($proceso, $usuario)) {
            throw new DomainException('Solo el Administrador de Contrato asignado puede cambiar el estado de las entregas.');
        }
        if (! isset(self::ESTADOS[$estado])) {
            throw new DomainException('Seleccione un estado válido.');
        }
        $observacion = $observacion === null ? null : trim((string) preg_replace('/\s+/u', ' ', $observacion));
        $observacion = $observacion === '' ? null : $observacion;
        if (in_array($estado, self::REQUIEREN_OBSERVACION, true) && mb_strlen((string) $observacion) < 5) {
            throw new DomainException('Para «'.self::ESTADOS[$estado].'» registre la observación (al menos 5 caracteres).');
        }
        $ids = array_values(array_unique(array_map('intval', $parcialIds)));
        if ($ids === []) {
            throw new DomainException('Seleccione al menos una entrega.');
        }

        try {
            return DB::transaction(function () use ($proceso, $usuario, $ids, $estado, $observacion) {
                $filas = DB::table('distribucion_parciales')->whereIn('id', $ids)->where('proceso_id', $proceso->id)->lockForUpdate()->get();
                if ($filas->count() !== count($ids)) {
                    throw new DomainException('Hay entregas que no pertenecen a este proceso.');
                }
                $iguales = $filas->where('estado', $estado);
                if ($iguales->isNotEmpty()) {
                    throw new DomainException('Hay '.$iguales->count().' entrega(s) que ya están en «'.self::ESTADOS[$estado].'». Quítelas de la selección.');
                }

                foreach ($filas as $fila) {
                    DB::table('distribucion_estados_historial')->insert([
                        'proceso_id' => $proceso->id,
                        'parcial_id' => $fila->id,
                        'estado_anterior' => $fila->estado,
                        'estado_nuevo' => $estado,
                        'observacion' => $observacion,
                        'user_id' => $usuario->id,
                    ]);
                }
                DB::table('distribucion_parciales')->whereIn('id', $ids)->update(['estado' => $estado, 'estado_actualizado_at' => now()]);

                DB::table('auditoria')->insert([
                    'user_id' => $usuario->id,
                    'evento' => 'distribucion.estado_cambiado',
                    'entidad' => 'procesos',
                    'entidad_id' => $proceso->id,
                    'valores_nuevos' => json_encode(['estado' => $estado, 'cantidad' => count($ids), 'observacion' => $observacion]),
                ]);

                return count($ids);
            });
        } catch (QueryException $e) {
            $mensaje = ($e->getPrevious() ?? $e)->getMessage();
            throw new DomainException(preg_match('/ERROR:\s+(.+?)(?:\R|$)/s', $mensaje, $m) ? trim($m[1]) : 'No se pudo cambiar el estado.', 0, $e);
        }
    }

    /** Historial de cambios de estado de una entrega, del mas reciente al mas antiguo. */
    public function historial(int $parcialId): Collection
    {
        return DB::table('distribucion_estados_historial as h')
            ->join('users as u', 'u.id', '=', 'h.user_id')
            ->where('h.parcial_id', $parcialId)
            ->orderByDesc('h.id')
            ->select('h.*', 'u.name as usuario')
            ->get();
    }

    /** Estado calculado del item: «LIBERADO» si todas sus entregas estan liberadas; si no, null. */
    public function estadoItem(int $itemId): ?string
    {
        $r = DB::table('distribucion_parciales as p')
            ->join('distribucion_lineas as l', 'l.id', '=', 'p.linea_id')
            ->join('distribuciones as d', 'd.id', '=', 'l.distribucion_id')
            ->where('d.proceso_item_id', $itemId)
            ->selectRaw("count(*) as total, count(*) filter (where p.estado = 'LIBERADO') as liberadas")->first();

        return $r && (int) $r->total > 0 && (int) $r->total === (int) $r->liberadas ? 'LIBERADO' : null;
    }

    /**
     * Resumen del proceso para el Tablero. Cada vista cuenta por estado:
     *  - entregas: entregas (establecimiento + parcial);
     *  - cantidad: unidades de esas entregas;
     *  - establecimientos: establecimientos por item (un establecimiento con dos parciales cuenta una vez; su estado es el del
     *    parcial menos avanzado, salvo que alguno este Rechazado o Con novedad);
     *  - items: items con distribucion; «LIBERADO» solo si todas sus entregas lo estan, los demas «EN_CURSO».
     *
     * @return array{entregas: array<string,int>, cantidad: array<string,int>, establecimientos: array<string,int>, items: array<string,int>}
     */
    public function resumen(int $procesoId): array
    {
        $cero = array_fill_keys(array_keys(self::ESTADOS), 0);
        $res = ['entregas' => $cero, 'cantidad' => $cero, 'establecimientos' => $cero, 'items' => ['LIBERADO' => 0, 'EN_CURSO' => 0]];

        foreach (DB::table('distribucion_parciales')->where('proceso_id', $procesoId)
            ->selectRaw('estado, count(*) as n, coalesce(sum(cantidad), 0) as unidades')->groupBy('estado')->get() as $f) {
            $res['entregas'][$f->estado] = (int) $f->n;
            $res['cantidad'][$f->estado] = (int) $f->unidades;
        }

        $lineas = DB::select("
            select estado, count(*) as n from (
                select p.linea_id,
                       case when bool_or(p.estado = 'RECHAZADO') then 'RECHAZADO'
                            when bool_or(p.estado = 'CON_NOVEDAD') then 'CON_NOVEDAD'
                            else (array['POR_RECIBIR','EN_TRANSITO','ENTREGADO','LIBERADO'])[min(
                                case p.estado when 'POR_RECIBIR' then 1 when 'EN_TRANSITO' then 2 when 'ENTREGADO' then 3 else 4 end)]
                       end as estado
                  from distribucion_parciales p
                 where p.proceso_id = ?
                 group by p.linea_id
            ) x group by estado", [$procesoId]);
        foreach ($lineas as $f) {
            $res['establecimientos'][$f->estado] = (int) $f->n;
        }

        $items = DB::select("
            select bool_and(p.estado = 'LIBERADO') as liberado, count(*) as n from (
                select d.proceso_item_id, p.estado
                  from distribucion_parciales p
                  join distribucion_lineas l on l.id = p.linea_id
                  join distribuciones d on d.id = l.distribucion_id
                 where p.proceso_id = ?
            ) p group by p.proceso_item_id", [$procesoId]);
        foreach ($items as $f) {
            $res['items'][$f->liberado ? 'LIBERADO' : 'EN_CURSO']++;
        }

        return $res;
    }

    /** Frase del Tablero, p. ej. «Entregas: 35 Liberados, 25 En tránsito, 30 Entregados. Total: 90». */
    public function textoResumen(int $procesoId, string $vista = 'entregas'): string
    {
        $conteo = $this->resumen($procesoId)[$vista];
        $plural = ['POR_RECIBIR' => 'Por recibir', 'EN_TRANSITO' => 'En tránsito', 'ENTREGADO' => 'Entregados', 'LIBERADO' => 'Liberados', 'CON_NOVEDAD' => 'Con novedad', 'RECHAZADO' => 'Rechazados'];
        $partes = [];
        foreach (['LIBERADO', 'EN_TRANSITO', 'ENTREGADO', 'POR_RECIBIR', 'CON_NOVEDAD', 'RECHAZADO'] as $e) {
            if (($conteo[$e] ?? 0) > 0) {
                $partes[] = number_format($conteo[$e], 0, ',', '.').' '.$plural[$e];
            }
        }
        $titulo = ['entregas' => 'Entregas', 'cantidad' => 'Unidades', 'establecimientos' => 'Establecimientos'][$vista] ?? 'Entregas';

        return $partes === [] ? "{$titulo}: sin distribución." : "{$titulo}: ".implode(', ', $partes).'. Total: '.number_format(array_sum($conteo), 0, ',', '.');
    }

    /** Conteo de entregas por estado de un item (para el resumen de avance). @return array<string,int> */
    public function resumenItem(int $itemId): array
    {
        $filas = DB::table('distribucion_parciales as p')
            ->join('distribucion_lineas as l', 'l.id', '=', 'p.linea_id')
            ->join('distribuciones as d', 'd.id', '=', 'l.distribucion_id')
            ->where('d.proceso_item_id', $itemId)
            ->selectRaw('p.estado, count(*) as n')->groupBy('p.estado')->pluck('n', 'estado');
        $res = array_fill_keys(array_keys(self::ESTADOS), 0);
        foreach ($filas as $estado => $n) {
            $res[$estado] = (int) $n;
        }

        return $res;
    }
}
