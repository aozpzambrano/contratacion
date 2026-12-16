<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\User;
use DateTimeInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Visita in situ por establecimiento: fecha (obligatoria; puede ser futura porque la visita se programa) y observacion (opcional). Una sola por proceso y
 * establecimiento; se puede corregir y cada cambio queda en la auditoria. La registra el Administrador de Contrato asignado,
 * desde la pantalla de Estados de entrega o con las columnas FECHA VISITA IN SITU y OBSERVACION VISITA IN SITU del Excel de la
 * orden de distribucion (ServicioCargaEntregas).
 */
class ServicioVisitasInSitu
{
    public const MAX_OBSERVACION = 2000;

    public function __construct(private readonly ServicioEntregas $entregas) {}

    public function hayDistribucion(Proceso $proceso): bool
    {
        return DB::table('distribucion_parciales')->where('proceso_id', $proceso->id)->exists();
    }

    /** Solo el Administrador de Contrato asignado, en Administracion de Contrato, y con la distribucion cargada. */
    public function puedeRegistrar(Proceso $proceso, User $usuario): bool
    {
        return $this->entregas->puedeGestionar($proceso, $usuario) && $this->hayDistribucion($proceso);
    }

    /** Establecimientos del proceso con su visita: [establecimiento_id => [codigo, entidad, provincia, canton, fecha, observacion]]. */
    public function establecimientos(int $procesoId): array
    {
        $filas = DB::select('
            select distinct e.id, e.codigo, e.entidad, e.provincia, e.canton, v.fecha_visita, v.observacion
              from distribucion_lineas l
              join distribuciones d on d.id = l.distribucion_id
              join establecimientos e on e.id = l.establecimiento_id
              left join visitas_in_situ v on v.proceso_id = d.proceso_id and v.establecimiento_id = e.id
             where d.proceso_id = ?
             order by e.codigo', [$procesoId]);

        $r = [];
        foreach ($filas as $f) {
            $r[(int) $f->id] = ['codigo' => $f->codigo, 'entidad' => $f->entidad, 'provincia' => $f->provincia, 'canton' => $f->canton,
                'fecha' => $f->fecha_visita, 'observacion' => $f->observacion];
        }

        return $r;
    }

    /** @return array{establecimientos: int, visitados: int, pendientes: int} */
    public function resumen(int $procesoId): array
    {
        $todos = $this->establecimientos($procesoId);
        $visitados = count(array_filter($todos, fn ($e) => $e['fecha'] !== null));

        return ['establecimientos' => count($todos), 'visitados' => $visitados, 'pendientes' => count($todos) - $visitados];
    }

    public function textoResumen(int $procesoId): string
    {
        $r = $this->resumen($procesoId);

        return "Visitas in situ: {$r['visitados']} de {$r['establecimientos']} establecimiento(s) · {$r['pendientes']} pendiente(s)";
    }

    // ------------------------------------------------------------ registro desde la pantalla

    public function registrar(Proceso $proceso, User $usuario, int $establecimientoId, mixed $fecha, ?string $observacion): bool
    {
        if (! $this->puedeRegistrar($proceso, $usuario)) {
            throw new DomainException('No puede registrar visitas in situ en este proceso.');
        }
        if (! array_key_exists($establecimientoId, $this->establecimientos($proceso->id))) {
            throw new DomainException('El establecimiento no pertenece a la distribución de este proceso.');
        }
        $fecha = $this->validarFecha($fecha) ?? throw new DomainException('Ingrese la fecha de la visita in situ.');
        $observacion = $this->validarObservacion($observacion);

        return DB::transaction(fn () => $this->guardar($proceso->id, $usuario, $establecimientoId, $fecha, $observacion));
    }

    /** Crea o actualiza; devuelve true si la visita ya existia (correccion). */
    private function guardar(int $procesoId, User $usuario, int $establecimientoId, string $fecha, ?string $observacion): bool
    {
        $antes = DB::table('visitas_in_situ')->where('proceso_id', $procesoId)->where('establecimiento_id', $establecimientoId)->first();
        $nuevos = ['fecha_visita' => $fecha, 'observacion' => $observacion];

        if ($antes === null) {
            $id = DB::table('visitas_in_situ')->insertGetId($nuevos + ['proceso_id' => $procesoId, 'establecimiento_id' => $establecimientoId, 'registrado_por' => $usuario->id]);
        } else {
            $id = (int) $antes->id;
            if ($antes->fecha_visita === $fecha && $antes->observacion === $observacion) {
                return true;
            }
            DB::table('visitas_in_situ')->where('id', $id)->update($nuevos + ['registrado_por' => $usuario->id, 'updated_at' => DB::raw('now()')]);
        }

        DB::table('auditoria')->insert([
            'user_id' => $usuario->id,
            'evento' => $antes === null ? 'ejecucion.visita_in_situ_registrada' : 'ejecucion.visita_in_situ_corregida',
            'entidad' => 'visitas_in_situ',
            'entidad_id' => $id,
            'valores_anteriores' => $antes === null ? null : json_encode(['fecha_visita' => $antes->fecha_visita, 'observacion' => $antes->observacion]),
            'valores_nuevos' => json_encode($nuevos + ['proceso_id' => $procesoId, 'establecimiento_id' => $establecimientoId]),
        ]);

        return $antes !== null;
    }

    private function validarFecha(mixed $valor): ?string
    {
        if ($valor === null || (is_string($valor) && trim($valor) === '')) {
            return null;
        }
        $fecha = $this->fecha($valor) ?? throw new DomainException('La fecha de la visita in situ no es válida.');

        return $fecha;
    }

    private function validarObservacion(?string $texto): ?string
    {
        $texto = trim((string) preg_replace('/[ \t]+/u', ' ', (string) $texto));
        if (mb_strlen($texto) > self::MAX_OBSERVACION) {
            throw new DomainException('La observación no puede superar '.self::MAX_OBSERVACION.' caracteres.');
        }

        return $texto === '' ? null : $texto;
    }

    /**
     * Guarda varias visitas (las del Excel de la orden de distribucion). Todo o nada; el llamador ya valido los datos.
     *
     * @param  array<int, array{establecimiento_id: int, fecha: string, observacion: ?string}>  $filas
     * @return array{registradas: int, corregidas: int}
     */
    public function guardarVarias(Proceso $proceso, User $usuario, array $filas): array
    {
        if (! $this->puedeRegistrar($proceso, $usuario)) {
            throw new DomainException('No puede registrar visitas in situ en este proceso.');
        }
        $registradas = $corregidas = 0;
        DB::transaction(function () use ($proceso, $usuario, $filas, &$registradas, &$corregidas) {
            foreach ($filas as $f) {
                $this->guardar($proceso->id, $usuario, (int) $f['establecimiento_id'], $f['fecha'], $f['observacion']) ? $corregidas++ : $registradas++;
            }
        });

        return ['registradas' => $registradas, 'corregidas' => $corregidas];
    }

    /** Observacion normalizada (publico: tambien la usa la carga del Excel de la orden). */
    public function observacionValida(?string $texto): ?string
    {
        return $this->validarObservacion($texto);
    }

    /** Fecha del Excel (fecha, numero de serie o texto dd/mm/aaaa, aaaa-mm-dd, dd-mm-aaaa) como «Y-m-d»; null si no es valida. */
    public function fecha(mixed $valor): ?string
    {
        if ($valor instanceof DateTimeInterface) {
            return $valor->format('Y-m-d');
        }
        if (is_int($valor) || is_float($valor) || (is_string($valor) && preg_match('/^\d{5}(\.\d+)?$/', trim($valor)))) {
            $serie = (float) $valor;

            return ($serie >= 20000 && $serie <= 80000)
                ? (new \DateTimeImmutable('1899-12-30'))->modify('+'.(int) floor($serie).' days')->format('Y-m-d')
                : null;
        }
        $t = trim((string) $valor);
        foreach (['!d/m/Y', '!d-m-Y', '!Y-m-d', '!Y/m/d'] as $formato) {
            $f = \DateTimeImmutable::createFromFormat($formato, $t);
            $err = \DateTimeImmutable::getLastErrors();
            if ($f && (! $err || ($err['warning_count'] === 0 && $err['error_count'] === 0)) && (int) $f->format('Y') >= 2000 && (int) $f->format('Y') <= 2100) {
                return $f->format('Y-m-d');
            }
        }

        return null;
    }
}
