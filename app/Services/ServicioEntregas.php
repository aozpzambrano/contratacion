<?php

namespace App\Services;

use App\Models\Entrega;
use App\Models\OrdenCompra;
use App\Models\Proceso;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Plan de entregas del contrato. El Administrador de Contrato asignado, al entrar en «Administración de Contrato»:
 *  1. Registra cuantas entregas son (1, 2, 3...), el porcentaje de cada una (suman 100) y su fecha maxima.
 *     Con una sola entrega es el 100 %. Mientras no esten registradas no se habilita registrar documentos de la gestion,
 *     finalizar ni terminar el contrato (la base de datos tambien lo exige).
 *  2. Puede corregir el plan mientras no haya documentos de entrega ni actas registrados ni entregas cumplidas.
 *  3. Despues registra la fecha real de cada entrega.
 */
class ServicioEntregas
{
    public const MAX_ENTREGAS = 10;

    /** Documentos que, una vez registrados, cierran el plan (ya no se puede corregir). */
    public const TIPOS_QUE_BLOQUEAN = [
        'DOCUMENTO_ENTREGA', 'ACTA_ENTREGA_RECEPCION_PROVISIONAL', 'ACTA_ENTREGA_RECEPCION_DEFINITIVA',
    ];

    private const TRIGGER_PLAN = 'trg_plan_entregas';

    public function __construct(private readonly ServicioProceso $procesos) {}

    public function orden(Proceso $proceso): ?OrdenCompra
    {
        return OrdenCompra::where('proceso_id', $proceso->id)->orderByDesc('id')->first();
    }

    /** @return Collection<int, Entrega> */
    public function plan(Proceso $proceso): Collection
    {
        return Entrega::where('proceso_id', $proceso->id)->orderBy('numero_entrega')->get();
    }

    /** Hay entregas registradas y sus porcentajes suman 100. */
    public function tienePlan(Proceso $proceso): bool
    {
        $total = DB::table('entregas')->where('proceso_id', $proceso->id)->selectRaw('count(*) as n, coalesce(sum(porcentaje), 0) as suma')->first();

        return (int) $total->n > 0 && round((float) $total->suma, 2) === 100.0;
    }

    /** Solo el Administrador de Contrato asignado, mientras el proceso esta en Administracion de Contrato. */
    public function puedeGestionar(Proceso $proceso, User $usuario): bool
    {
        $proceso->loadMissing('estadoProceso');

        return $usuario->activo
            && $proceso->estadoProceso?->codigo === ServicioEjecucion::ESTADO
            && $usuario->tienePermiso('ejecucion.registrar')
            && $usuario->tienePermisoEnFase('ejecucion.registrar', ServicioEjecucion::FASE)
            && $this->procesos->estaAsignado($proceso, $usuario);
    }

    /** El plan ya no se corrige si hay documentos de entrega o actas registrados, o alguna entrega cumplida. */
    public function bloqueado(Proceso $proceso): bool
    {
        $conDocumentos = DB::table('documentos as d')
            ->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->join('estados_documento as e', 'e.id', '=', 'd.estado_documento_id')
            ->where('d.proceso_id', $proceso->id)->whereNull('d.deleted_at')
            ->whereIn('t.codigo', self::TIPOS_QUE_BLOQUEAN)->where('e.codigo', '<>', 'ANULADO')
            ->exists();

        return $conDocumentos
            || DB::table('entregas')->where('proceso_id', $proceso->id)->whereNotNull('fecha_entrega')->exists();
    }

    public function puedeRegistrarPlan(Proceso $proceso, User $usuario): bool
    {
        return $this->puedeGestionar($proceso, $usuario)
            && $this->orden($proceso) !== null
            && ! $this->bloqueado($proceso);
    }

    public function puedeRegistrarFechaReal(Proceso $proceso, User $usuario): bool
    {
        return $this->puedeGestionar($proceso, $usuario) && $this->tienePlan($proceso);
    }

    /** Valores iniciales del formulario: el plan actual o una sola entrega al 100 %. */
    public function datosFormulario(Proceso $proceso): array
    {
        $plan = $this->plan($proceso);
        if ($plan->isEmpty()) {
            return ['cantidad' => 1, 'entregas' => [['porcentaje' => 100, 'fecha_maxima' => null]]];
        }

        return [
            'cantidad' => $plan->count(),
            'entregas' => $plan->map(fn (Entrega $e) => [
                'porcentaje' => (float) $e->porcentaje,
                'fecha_maxima' => $e->fecha_maxima?->toDateString(),
            ])->values()->all(),
        ];
    }

    /** @return Collection<int, string> id => "Entrega N - 80 % (maxima dd/mm/aaaa)" */
    public function opcionesEntregas(Proceso $proceso): Collection
    {
        return $this->plan($proceso)->mapWithKeys(fn (Entrega $e) => [
            $e->id => 'Entrega '.$e->numero_entrega.' - '.rtrim(rtrim((string) $e->porcentaje, '0'), '.').' % (máxima '.$e->fecha_maxima->format('d/m/Y').')'
                .($e->fecha_entrega ? ' - cumplida el '.$e->fecha_entrega->format('d/m/Y') : ''),
        ]);
    }

    /**
     * Registra o reemplaza el plan de entregas.
     *
     * @param  array<int, array{porcentaje: mixed, fecha_maxima: mixed}>  $filas  una por entrega, en orden
     */
    public function guardarPlan(Proceso $proceso, User $usuario, array $filas): void
    {
        if (! $this->puedeGestionar($proceso, $usuario)) {
            throw new DomainException('Solo el Administrador de Contrato asignado puede registrar las entregas, mientras el proceso está en Administración de Contrato.');
        }
        if ($this->orden($proceso) === null) {
            throw new DomainException('El proceso no tiene orden de compra registrada.');
        }
        if ($this->bloqueado($proceso)) {
            throw new DomainException('Ya hay documentos de entrega, actas o entregas cumplidas registradas: el plan de entregas ya no se puede modificar.');
        }

        $filas = array_values($filas);
        if ($filas === [] || count($filas) > self::MAX_ENTREGAS) {
            throw new DomainException('Indique entre 1 y '.self::MAX_ENTREGAS.' entregas.');
        }

        $entregas = [];
        $centavos = 0;
        foreach ($filas as $i => $fila) {
            $n = $i + 1;
            $porcentaje = $this->porcentaje($fila['porcentaje'] ?? null, $n);
            $centavos += (int) round($porcentaje * 100);
            $entregas[] = ['numero' => $n, 'porcentaje' => $porcentaje, 'fecha_maxima' => $this->fecha($fila['fecha_maxima'] ?? null, "la fecha máxima de la entrega {$n}", false)];
        }
        if ($centavos !== 10000) {
            throw new DomainException('Los porcentajes de las entregas deben sumar 100 % (suman '.rtrim(rtrim(number_format($centavos / 100, 2, '.', ''), '0'), '.').' %).');
        }

        $orden = $this->orden($proceso);

        try {
            DB::transaction(function () use ($proceso, $usuario, $orden, $entregas) {
                // La suma se verifica al final de la operacion, para poder reemplazar el plan completo
                DB::statement('SET CONSTRAINTS '.self::TRIGGER_PLAN.' DEFERRED');
                try {
                    DB::table('entregas')->where('orden_compra_id', $orden->id)->delete();
                    foreach ($entregas as $e) {
                        DB::table('entregas')->insert([
                            'proceso_id' => $proceso->id,
                            'orden_compra_id' => $orden->id,
                            'numero_entrega' => $e['numero'],
                            'porcentaje' => $e['porcentaje'],
                            'fecha_maxima' => $e['fecha_maxima'],
                            'responsable_id' => $usuario->id,
                        ]);
                    }
                    DB::statement('SET CONSTRAINTS '.self::TRIGGER_PLAN.' IMMEDIATE');
                } finally {
                    DB::statement('SET CONSTRAINTS '.self::TRIGGER_PLAN.' DEFERRED');
                }

                DB::table('auditoria')->insert([
                    'user_id' => $usuario->id,
                    'evento' => 'ejecucion.plan_entregas',
                    'entidad' => 'procesos',
                    'entidad_id' => $proceso->id,
                    'valores_nuevos' => json_encode(array_map(fn ($e) => ['entrega' => $e['numero'], 'porcentaje' => $e['porcentaje'], 'fecha_maxima' => $e['fecha_maxima']], $entregas)),
                ]);
            });
        } catch (QueryException $e) {
            throw new DomainException($this->mensajeDeBase($e), 0, $e);
        }
    }

    /** Registra la fecha real en que se cumplio una entrega (no posterior a hoy). */
    public function registrarFechaReal(Proceso $proceso, User $usuario, int $entregaId, ?string $fecha): void
    {
        if (! $this->puedeGestionar($proceso, $usuario)) {
            throw new DomainException('Solo el Administrador de Contrato asignado puede registrar las entregas, mientras el proceso está en Administración de Contrato.');
        }
        $entrega = Entrega::where('proceso_id', $proceso->id)->find($entregaId)
            ?? throw new DomainException('Seleccione la entrega.');
        $fecha = $this->fecha($fecha, 'la fecha real de entrega', true);

        DB::transaction(function () use ($proceso, $usuario, $entrega, $fecha) {
            DB::table('entregas')->where('id', $entrega->id)->update([
                'fecha_entrega' => $fecha, 'responsable_id' => $usuario->id, 'updated_at' => DB::raw('now()'),
            ]);
            DB::table('auditoria')->insert([
                'user_id' => $usuario->id,
                'evento' => 'ejecucion.entrega_cumplida',
                'entidad' => 'procesos',
                'entidad_id' => $proceso->id,
                'valores_nuevos' => json_encode(['entrega' => $entrega->numero_entrega, 'fecha_entrega' => $fecha]),
            ]);
        });
    }

    private function porcentaje(mixed $valor, int $n): float
    {
        $texto = str_replace(',', '.', trim((string) $valor));
        if ($texto === '' || ! is_numeric($texto)) {
            throw new DomainException("Indique el porcentaje de la entrega {$n}.");
        }
        $p = round((float) $texto, 2);
        if ($p <= 0 || $p > 100) {
            throw new DomainException("El porcentaje de la entrega {$n} debe estar entre 0 y 100.");
        }

        return $p;
    }

    /** Fecha Y-m-d valida; con $noFutura no puede ser posterior a hoy (zona horaria del usuario). */
    private function fecha(mixed $valor, string $que, bool $noFutura): string
    {
        $texto = trim((string) $valor);
        if ($texto === '') {
            throw new DomainException('Registre '.$que.'.');
        }
        try {
            $f = Carbon::createFromFormat('Y-m-d', substr($texto, 0, 10), config('app.zona_usuario'));
        } catch (Throwable) {
            throw new DomainException(ucfirst($que).' no es válida.');
        }
        if ($f === false || $f->format('Y-m-d') !== substr($texto, 0, 10)) {
            throw new DomainException(ucfirst($que).' no es válida.');
        }
        if ($noFutura && $f->toDateString() > now(config('app.zona_usuario'))->toDateString()) {
            throw new DomainException(ucfirst($que).' no puede ser posterior a hoy.');
        }

        return $f->toDateString();
    }

    private function mensajeDeBase(QueryException $e): string
    {
        $mensaje = ($e->getPrevious() ?? $e)->getMessage();

        return preg_match('/ERROR:\s+(.+?)(?:\R|$)/s', $mensaje, $m) ? trim($m[1]) : 'No se pudo completar la acción.';
    }
}
