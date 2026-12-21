<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\User;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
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
            ->leftJoin('users as u', 'u.id', '=', 'h.user_id')
            ->where('h.parcial_id', $parcialId)
            ->orderByDesc('h.id')
            ->select('h.*')->selectRaw("coalesce(u.name, 'Sistema (automático)') as usuario")
            ->get();
    }

    public const ZONA_HORARIA = 'America/Guayaquil';

    /** Hora local (HH:MM, 24 h) a partir de la cual, el dia de la fecha de entrega, la entrega pasa sola a «Entregado». */
    public const HORA_ENTREGA_AUTOMATICA = '23:59';

    /**
     * Pasa a «Entregado» las entregas «En transito» cuya fecha de entrega ya llego: el dia de la fecha, desde las 23:59 (hora de
     * Ecuador), o antes si la fecha ya paso. La fecha real queda igual a la fecha de entrega programada; el historial anota que fue
     * automatico (sin usuario). El Administrador puede corregir la fecha real con una observacion (corregirFechaReal).
     *
     * @return int entregas actualizadas
     */
    public function entregarVencidas(?Carbon $ahora = null): int
    {
        $ahora = ($ahora ?? now())->copy()->setTimezone(self::ZONA_HORARIA);
        $hoy = $ahora->toDateString();
        [$h, $m] = array_map('intval', explode(':', self::HORA_ENTREGA_AUTOMATICA));
        $pasoLaHora = $ahora->hour * 60 + $ahora->minute >= $h * 60 + $m;

        return DB::transaction(function () use ($hoy, $pasoLaHora) {
            $filas = DB::table('distribucion_parciales')
                ->where('estado', 'EN_TRANSITO')->whereNotNull('fecha_entrega')
                ->where(fn ($q) => $q->where('fecha_entrega', '<', $hoy)->orWhere(fn ($h) => $pasoLaHora ? $h->where('fecha_entrega', $hoy) : $h->whereRaw('false')))
                ->orderBy('id')->lockForUpdate()->get();
            if ($filas->isEmpty()) {
                return 0;
            }
            foreach ($filas as $f) {
                DB::table('distribucion_estados_historial')->insert([
                    'proceso_id' => $f->proceso_id,
                    'parcial_id' => $f->id,
                    'estado_anterior' => 'EN_TRANSITO',
                    'estado_nuevo' => 'ENTREGADO',
                    'observacion' => 'Entrega automática: llegó la fecha de entrega programada.',
                    'user_id' => null,
                    'datos' => json_encode(['origen' => 'automatico', 'anterior' => ['fecha_entrega_real' => $f->fecha_entrega_real], 'nuevo' => ['fecha_entrega_real' => $f->fecha_entrega]]),
                ]);
            }
            DB::table('distribucion_parciales')->whereIn('id', $filas->pluck('id'))
                ->update(['estado' => 'ENTREGADO', 'fecha_entrega_real' => DB::raw('fecha_entrega'), 'estado_actualizado_at' => now()]);
            foreach ($filas->groupBy('proceso_id') as $procesoId => $grupo) {
                DB::table('auditoria')->insert([
                    'user_id' => null,
                    'evento' => 'distribucion.entrega_automatica',
                    'entidad' => 'procesos',
                    'entidad_id' => (int) $procesoId,
                    'valores_nuevos' => json_encode(['estado' => 'ENTREGADO', 'cantidad' => $grupo->count()]),
                ]);
            }

            return $filas->count();
        });
    }

    /**
     * El Administrador corrige la fecha real de entrega de entregas «Entregado» (p. ej. llego otro dia) y deja la observacion.
     * El estado no cambia; el historial guarda la fecha anterior y la nueva.
     *
     * @param  array<int,int>  $parcialIds
     */
    public function corregirFechaReal(Proceso $proceso, User $usuario, array $parcialIds, string $fecha, ?string $observacion): int
    {
        if (! $this->puedeGestionar($proceso, $usuario)) {
            throw new DomainException('Solo el Administrador de Contrato asignado puede corregir la fecha real de entrega.');
        }
        $fecha = trim($fecha);
        $f = \DateTimeImmutable::createFromFormat('!Y-m-d', $fecha);
        if (! $f || $f->format('Y-m-d') !== $fecha) {
            throw new DomainException('Indique una fecha real de entrega válida.');
        }
        if ($fecha > now(self::ZONA_HORARIA)->toDateString()) {
            throw new DomainException('La fecha real de entrega no puede ser futura.');
        }
        $observacion = trim((string) preg_replace('/\s+/u', ' ', (string) $observacion));
        if (mb_strlen($observacion) < 5) {
            throw new DomainException('Registre la observación de lo ocurrido (al menos 5 caracteres).');
        }
        $ids = array_values(array_unique(array_map('intval', $parcialIds)));
        if ($ids === []) {
            throw new DomainException('Seleccione al menos una entrega.');
        }

        return DB::transaction(function () use ($proceso, $usuario, $ids, $fecha, $observacion) {
            $filas = DB::table('distribucion_parciales')->whereIn('id', $ids)->where('proceso_id', $proceso->id)->lockForUpdate()->get();
            if ($filas->count() !== count($ids)) {
                throw new DomainException('Hay entregas que no pertenecen a este proceso.');
            }
            $noEntregadas = $filas->where('estado', '!=', 'ENTREGADO')->count();
            if ($noEntregadas > 0) {
                throw new DomainException("Hay {$noEntregadas} entrega(s) que no están «Entregado»: la fecha real solo se corrige en entregas entregadas.");
            }
            $iguales = $filas->where('fecha_entrega_real', $fecha)->count();
            if ($iguales > 0) {
                throw new DomainException("Hay {$iguales} entrega(s) que ya tienen esa fecha real.");
            }
            foreach ($filas as $fila) {
                DB::table('distribucion_estados_historial')->insert([
                    'proceso_id' => $proceso->id,
                    'parcial_id' => $fila->id,
                    'estado_anterior' => 'ENTREGADO',
                    'estado_nuevo' => 'ENTREGADO',
                    'observacion' => $observacion,
                    'user_id' => $usuario->id,
                    'datos' => json_encode(['origen' => 'correccion_fecha_real', 'anterior' => ['fecha_entrega_real' => $fila->fecha_entrega_real], 'nuevo' => ['fecha_entrega_real' => $fecha]]),
                ]);
            }
            DB::table('distribucion_parciales')->whereIn('id', $ids)->update(['fecha_entrega_real' => $fecha, 'estado_actualizado_at' => now()]);
            DB::table('auditoria')->insert([
                'user_id' => $usuario->id,
                'evento' => 'distribucion.fecha_real_corregida',
                'entidad' => 'procesos',
                'entidad_id' => $proceso->id,
                'valores_nuevos' => json_encode(['fecha_entrega_real' => $fecha, 'cantidad' => count($ids), 'observacion' => $observacion]),
            ]);

            return count($ids);
        });
    }

    /**
     * El Administrador registra cuantas unidades se recibieron realmente en una entrega ya «Entregado» (o «Liberado»).
     * Por defecto la base la deja igual a la cantidad programada; se corrige cuando llego menos o mas (hasta el total del establecimiento). Exige observacion.
     */
    public function corregirCantidadEntregada(Proceso $proceso, User $usuario, int $parcialId, int $cantidad, ?string $observacion): void
    {
        if (! $this->puedeGestionar($proceso, $usuario)) {
            throw new DomainException('Solo el Administrador de Contrato asignado puede registrar la cantidad entregada.');
        }
        $observacion = trim((string) preg_replace('/\s+/u', ' ', (string) $observacion));
        if (mb_strlen($observacion) < 5) {
            throw new DomainException('Registre la observación de lo ocurrido (al menos 5 caracteres).');
        }

        DB::transaction(function () use ($proceso, $usuario, $parcialId, $cantidad, $observacion) {
            $fila = DB::table('distribucion_parciales')->where('id', $parcialId)->where('proceso_id', $proceso->id)->lockForUpdate()->first();
            if ($fila === null) {
                throw new DomainException('La entrega no pertenece a este proceso.');
            }
            if (! in_array($fila->estado, ['ENTREGADO', 'LIBERADO', 'CON_NOVEDAD'], true)) {
                throw new DomainException('La cantidad entregada solo se registra en entregas «Entregado» o «Con novedad».');
            }
            // puede superar la cantidad programada de este parcial (p. ej. se entregó todo de una vez), pero lo entregado en todos los
            // parciales del establecimiento no puede superar la cantidad que le corresponde
            $requerida = (int) DB::table('distribucion_lineas')->where('id', $fila->linea_id)->value('cantidad_requerida');
            $otros = (int) DB::table('distribucion_parciales')->where('linea_id', $fila->linea_id)->where('id', '!=', $fila->id)->sum('cantidad_entregada');
            $maximo = $requerida - $otros;
            if ($cantidad < 0 || $cantidad > $maximo) {
                throw new DomainException("La cantidad entregada debe estar entre 0 y {$maximo}: lo que queda por entregar al establecimiento (le corresponden {$requerida} y ya se registraron {$otros} en sus otros parciales).");
            }
            if ($fila->cantidad_entregada !== null && (int) $fila->cantidad_entregada === $cantidad) {
                throw new DomainException('La entrega ya tiene esa cantidad entregada.');
            }
            DB::table('distribucion_estados_historial')->insert([
                'proceso_id' => $proceso->id, 'parcial_id' => $fila->id,
                'estado_anterior' => $fila->estado, 'estado_nuevo' => $fila->estado,
                'observacion' => $observacion, 'user_id' => $usuario->id,
                'datos' => json_encode(['origen' => 'correccion_cantidad_entregada', 'anterior' => ['cantidad_entregada' => $fila->cantidad_entregada], 'nuevo' => ['cantidad_entregada' => $cantidad]]),
            ]);
            DB::table('distribucion_parciales')->where('id', $fila->id)->update(['cantidad_entregada' => $cantidad, 'estado_actualizado_at' => now()]);
            DB::table('auditoria')->insert([
                'user_id' => $usuario->id, 'evento' => 'distribucion.cantidad_entregada_corregida', 'entidad' => 'procesos', 'entidad_id' => $proceso->id,
                'valores_nuevos' => json_encode(['parcial_id' => $fila->id, 'cantidad_entregada' => $cantidad, 'observacion' => $observacion]),
            ]);
        });
    }

    /** Estados que el Administrador puede aplicar a mano en forma masiva; los demas se calculan o vienen del Excel. */
    public const ESTADOS_MASIVOS = ['LIBERADO', 'CON_NOVEDAD'];

    /** «Liberado» esta oculto mientras config('entregas.liberacion_habilitada') sea falso (se activa con ENTREGAS_LIBERACION_HABILITADA). */
    public static function liberacionHabilitada(): bool
    {
        return (bool) config('entregas.liberacion_habilitada', false);
    }

    /** Estados que se muestran y se eligen en pantalla. @return array<string,string> */
    public static function estadosVisibles(): array
    {
        return self::liberacionHabilitada() ? self::ESTADOS : array_diff_key(self::ESTADOS, ['LIBERADO' => true]);
    }

    /** Estados que el Administrador puede aplicar a mano en forma masiva, segun lo que este habilitado. @return array<int,string> */
    public static function estadosMasivosActivos(): array
    {
        return array_values(array_filter(self::ESTADOS_MASIVOS, fn ($e) => $e !== 'LIBERADO' || self::liberacionHabilitada()));
    }

    /**
     * Avance de un item: establecimientos (distintos), cuantos tienen todas sus entregas entregadas o liberadas,
     * y entregas (parciales) totales / entregadas (Entregado + Liberado).
     *
     * @return array{establecimientos:int, completos:int, entregas:int, entregadas:int}
     */
    public function avanceItem(int $itemId): array
    {
        $r = DB::table('distribucion_parciales as p')
            ->join('distribucion_lineas as l', 'l.id', '=', 'p.linea_id')
            ->join('distribuciones as d', 'd.id', '=', 'l.distribucion_id')
            ->where('d.proceso_item_id', $itemId)
            ->selectRaw("l.id as linea, count(*) as total, count(*) filter (where p.estado in ('ENTREGADO','LIBERADO')) as hechas")
            ->groupBy('l.id')->get();

        return [
            'establecimientos' => $r->count(),
            'completos' => $r->filter(fn ($x) => (int) $x->total === (int) $x->hechas)->count(),
            'entregas' => (int) $r->sum('total'),
            'entregadas' => (int) $r->sum('hechas'),
        ];
    }

    /** Entregas por establecimiento del proceso: [establecimiento_id => ['total' => n, 'entregadas' => n]] (para agrupar la tabla). */
    public function entregasPorEstablecimiento(int $procesoId): array
    {
        return DB::table('distribucion_parciales as p')
            ->join('distribucion_lineas as l', 'l.id', '=', 'p.linea_id')
            ->where('p.proceso_id', $procesoId)
            ->selectRaw("l.establecimiento_id, count(*) as total, count(*) filter (where p.estado in ('ENTREGADO','LIBERADO')) as entregadas")
            ->groupBy('l.establecimiento_id')->get()
            ->mapWithKeys(fn ($x) => [(int) $x->establecimiento_id => ['total' => (int) $x->total, 'entregadas' => (int) $x->entregadas]])->all();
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
            if ($e === 'LIBERADO' && ! self::liberacionHabilitada()) {
                continue;
            }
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
