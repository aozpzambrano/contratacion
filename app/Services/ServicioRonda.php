<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\Ronda;
use App\Models\SolicitudPublicacionRonda;
use App\Models\TipoDocumento;
use App\Models\TipoProceso;
use App\Models\User;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Rondas de contratacion y la solicitud de publicacion compartida: el Jefe de Compras registra UNA vez el memorando,
 * su numero y las publicaciones con sus horas para los procesos de un tipo y una ronda que la unidad ya remitio
 * legalizado (estado "Legalizado"). Cada proceso recibe su propio memorando y su propia solicitud de publicacion.
 */
class ServicioRonda
{
    public const ESTADO_LISTO = 'LEGALIZADO';

    /** Lo tienen el Jefe de Compras (y el Administrador): registran el memorando compartido de la ronda. */
    public const PERMISO = 'rondas.registrar_memorando';

    /**
     * Grupos de estados del avance de la ronda (etiqueta => codigos de estado). Los estados que no estan en ningun
     * grupo (comision, adjudicacion, contrato...) se muestran juntos como «Posteriores».
     */
    public const GRUPOS_AVANCE = [
        'Inicio' => ['INICIO'],
        'En revisión/en corrección' => ['EN_REVISION', 'EN_CORRECCION'],
        'Legalización' => ['PARA_LEGALIZAR', 'LEGALIZADO', 'PARA_REVISION', 'PARA_REPUBLICAR', 'PARA_REAPERTURA'],
        'Publicado' => ['PARA_PUBLICAR', 'PUBLICADO'],
    ];

    public function __construct(
        private readonly ServicioLegalizacion $legalizacion,
        private readonly ServicioDocumento $documentos,
        private readonly ServicioProceso $procesos,
    ) {}

    /** Procesos de la ronda que el usuario ve y que aun no tienen solicitud de publicacion (en cualquier estado). */
    private function sinMemorando(Ronda $ronda, User $usuario, ?int $tipoProcesoId = null)
    {
        return Proceso::query()
            ->visiblesPara($usuario)
            ->where('ronda_id', $ronda->id)
            ->when($tipoProcesoId, fn ($q) => $q->where('tipo_proceso_id', $tipoProcesoId))
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('solicitud_ronda_procesos as sp')->whereColumn('sp.proceso_id', 'procesos.id'))
            ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('solicitudes_publicacion as sx')->whereColumn('sx.proceso_id', 'procesos.id')->where('sx.estado', 'remitida'))
            ->with(['tipoProceso:id,nombre', 'estadoProceso:id,codigo,nombre'])
            ->orderBy('id');
    }

    /**
     * Procesos de la ronda que el usuario ve, ya Legalizados (la unidad remitio sus documentos) y sin solicitud de publicacion.
     *
     * @return Collection<int, Proceso>
     */
    public function elegibles(Ronda $ronda, User $usuario, ?int $tipoProcesoId = null): Collection
    {
        // el Administrador de datos incluye procesos en cualquier estado (carga de datos reales ya avanzados en el flujo)
        if ($this->esCargaDatos($usuario)) {
            return $this->sinMemorando($ronda, $usuario, $tipoProcesoId)->get();
        }

        return $this->sinMemorando($ronda, $usuario, $tipoProcesoId)
            ->whereHas('estadoProceso', fn ($q) => $q->where('codigo', self::ESTADO_LISTO))
            ->get();
    }

    public function esCargaDatos(User $usuario): bool
    {
        return $usuario->tieneRol(Proceso::ROL_CARGA_DATOS);
    }

    /**
     * Procesos del mismo tipo y ronda que aun NO estan Legalizados y siguen sin memorando. Ya no bloquean el memorando:
     * el Jefe de Compras elige los procesos que incluye y confirma que los demas quedan pendientes.
     *
     * @return Collection<int, Proceso>
     */
    public function pendientes(Ronda $ronda, User $usuario, ?int $tipoProcesoId): Collection
    {
        if ($this->esCargaDatos($usuario)) {
            return new Collection;
        }

        return $this->sinMemorando($ronda, $usuario, $tipoProcesoId)
            ->whereHas('estadoProceso', fn ($q) => $q->where('codigo', '!=', self::ESTADO_LISTO))
            ->get();
    }

    /** Mensaje de bloqueo (o null si todos los procesos del tipo estan Legalizados). */
    /**
     * Aviso de los procesos de la ronda y el tipo que quedan SIN este memorando (no estan Legalizados, o estan Legalizados
     * pero no se marcaron), con su estado. Null si no queda ninguno. Para registrar el memorando hay que confirmarlo.
     *
     * @param  array<int, int|string>  $seleccionados  ids de los procesos que se incluyen en el memorando
     */
    public function mensajePendientes(Ronda $ronda, User $usuario, ?int $tipoProcesoId, array $seleccionados = []): ?string
    {
        if ($this->esCargaDatos($usuario)) {
            return null; // el Administrador de datos registra el memorando de los procesos que indique, sin aviso de pendientes
        }
        $seleccionados = array_map('intval', $seleccionados);
        $fuera = $this->sinMemorando($ronda, $usuario, $tipoProcesoId)->with('estadoProceso')->orderBy('id')->get()
            ->reject(fn (Proceso $p) => in_array($p->id, $seleccionados, true));
        if ($fuera->isEmpty()) {
            return null;
        }
        // cantidad por estado, en el orden del flujo
        $detalle = $fuera->groupBy(fn (Proceso $p) => $p->estadoProceso->nombre)
            ->sortBy(fn ($grupo) => $grupo->first()->estadoProceso->orden)
            ->map(fn ($grupo, string $estado) => $grupo->count().' '.$estado)->implode(', ');

        return 'Quedan '.$fuera->count().' proceso(s) de este tipo y ronda sin incluir en este memorando: '.$detalle.'.';
    }

    /** Tipos de proceso con procesos de la ronda sin memorando para el usuario (id => nombre). */
    public function tiposElegibles(Ronda $ronda, User $usuario): array
    {
        return $this->sinMemorando($ronda, $usuario)->get()->pluck('tipoProceso.nombre', 'tipo_proceso_id')->all();
    }

    public function puedeRegistrar(Ronda $ronda, User $usuario): bool
    {
        return $usuario->tienePermiso(self::PERMISO) && $this->sinMemorando($ronda, $usuario)->exists();
    }

    /**
     * @param  array<int, int|string>  $procesoIds  procesos que incluye el memorando (todos deben estar Legalizado)
     * @param  bool  $confirmaPendientes  el usuario confirma registrar el memorando aunque queden procesos de la ronda y el tipo sin incluir
     * @param  array{0: string, 1: string}  $memorando  [ruta temporal, nombre original] (PDF)
     * @param  array<int, int|string>  $horas  horas de cada publicacion, en orden
     * @param  array<int, bool>  $soloSinOfertas  por publicacion (misma posicion que $horas): true = solo si las anteriores no recibieron ofertas (desde la 2.a)
     */
    public function registrarSolicitud(Ronda $ronda, int $tipoProcesoId, User $usuario, array $procesoIds, array $memorando, string $numeroMemorando, array $horas, bool $confirmaPendientes = false, array $soloSinOfertas = []): SolicitudPublicacionRonda
    {
        $disco = Storage::disk(ServicioDocumento::DISCO);
        $temporal = (string) ($memorando[0] ?? '');
        $definitivo = null;
        $copias = [];
        $datos = $this->esCargaDatos($usuario);

        try {
            if (! $usuario->tienePermiso(self::PERMISO)) {
                throw new DomainException('No tiene permiso para registrar la solicitud de publicación.');
            }
            $tipo = TipoProceso::find($tipoProcesoId) ?? throw new DomainException('Seleccione el tipo de proceso.');
            $numeroMemorando = trim($numeroMemorando);
            $horas = $this->legalizacion->validarDatos($numeroMemorando, $horas);
            $soloSinOfertas = $this->legalizacion->condiciones($horas, $soloSinOfertas);

            $procesoIds = array_values(array_unique(array_map('intval', $procesoIds)));
            if ($procesoIds === []) {
                throw new DomainException('Seleccione al menos un proceso.');
            }
            $elegibles = $this->elegibles($ronda, $usuario, $tipo->id)->keyBy('id');
            foreach ($procesoIds as $id) {
                if (! $elegibles->has($id)) {
                    throw new DomainException($datos
                        ? "El proceso N.° {$id} no puede incluirse: debe ser de esta ronda y de este tipo y no tener ya un memorando de solicitud de publicación."
                        : "El proceso N.° {$id} no está listo para incluirse: debe ser de esta ronda y de este tipo, estar «Legalizado» (la unidad ya remitió sus documentos) y no tener ya un memorando de solicitud de publicación.");
                }
            }

            // Procesos de la ronda y el tipo que quedan fuera (en cualquier estado): se registra solo si el usuario lo confirma
            if (! $confirmaPendientes && ($mensaje = $this->mensajePendientes($ronda, $usuario, $tipo->id, $procesoIds)) !== null) {
                throw new DomainException($mensaje.' Confirme para registrar el memorando.');
            }

            $this->validarMemorando($temporal, (string) ($memorando[1] ?? ''));

            $solicitud = DB::transaction(function () use ($ronda, $tipo, $usuario, $procesoIds, $memorando, $numeroMemorando, $horas, $soloSinOfertas, $disco, $temporal, $elegibles, $confirmaPendientes, $datos, &$definitivo, &$copias) {
                $definitivo = "rondas/{$ronda->id}/solicitudes/".Str::uuid().'.pdf';
                $disco->move($temporal, $definitivo);

                $id = DB::table('solicitudes_publicacion_ronda')->insertGetId([
                    'ronda_id' => $ronda->id,
                    'tipo_proceso_id' => $tipo->id,
                    'numero_memorando' => $numeroMemorando,
                    'archivo_ruta' => $definitivo,
                    'archivo_nombre' => ($memorando[1] ?? '') ?: basename($definitivo),
                    'registrada_por' => $usuario->id,
                    'carga_datos' => $datos,
                ]);
                foreach ($horas as $i => $h) {
                    DB::table('solicitud_ronda_detalle')->insert(['solicitud_id' => $id, 'numero_publicacion' => $i + 1, 'horas' => $h, 'solo_si_sin_ofertas' => $soloSinOfertas[$i]]);
                }
                foreach ($procesoIds as $procesoId) {
                    DB::table('solicitud_ronda_procesos')->insert(['solicitud_id' => $id, 'proceso_id' => $procesoId]);
                }
                // Cada proceso queda con su propio memorando (documento) y su solicitud de publicacion, como si la unidad la
                // hubiera remitido: el resto del flujo (autorizar publicacion, tope de publicaciones, expediente) no cambia.
                $tipoMemorando = TipoDocumento::where('codigo', ServicioLegalizacion::TIPO_MEMORANDO)->where('activo', true)->first()
                    ?? throw new DomainException('El tipo de documento "Memorando de solicitud de publicación" no está disponible.');
                foreach ($procesoIds as $procesoId) {
                    $proceso = $elegibles->get($procesoId);
                    $copia = 'temporal/'.Str::uuid().'.tmp';
                    $disco->copy($definitivo, $copia);
                    $copias[] = $copia;
                    $doc = $this->documentos->guardarInterno(
                        $proceso, $tipoMemorando, "Memorando N.° {$numeroMemorando}", $copia, ($memorando[1] ?? '') ?: basename($definitivo), null, $usuario
                    );
                    if ($doc->estadoDocumento?->codigo !== 'LEGALIZADO') { // lo que sube el Administrador de datos ya nace legalizado
                        DB::select('select aplicar_transicion_documento(?, ?, ?, ?)', [$doc->id, 'registrar_memorando_ronda', $usuario->id, null]);
                    }

                    $solicitudProceso = DB::table('solicitudes_publicacion')->insertGetId([
                        'proceso_id' => $proceso->id,
                        'ciclo' => $proceso->ciclo,
                        'numero_memorando' => $numeroMemorando,
                        'memorando_documento_id' => $doc->id,
                        'remitida_por' => $usuario->id,
                    ]);
                    foreach ($horas as $i => $h) {
                        DB::table('solicitud_publicacion_detalle')->insert(['solicitud_id' => $solicitudProceso, 'numero_publicacion' => $i + 1, 'horas' => $h, 'solo_si_sin_ofertas' => $soloSinOfertas[$i]]);
                    }
                }

                DB::table('auditoria')->insert([
                    'user_id' => $usuario->id,
                    'evento' => 'ronda.solicitud_registrada',
                    'entidad' => 'rondas_contratacion',
                    'entidad_id' => $ronda->id,
                    'valores_nuevos' => json_encode([
                        'carga_datos' => $datos,
                        'solicitud_id' => $id,
                        'tipo_proceso_id' => $tipo->id,
                        'numero_memorando' => $numeroMemorando,
                        'horas' => $horas,
                        'solo_si_sin_ofertas' => $soloSinOfertas,
                        'procesos' => $procesoIds,
                        'confirmo_pendientes' => $confirmaPendientes,
                    ]),
                ]);

                return SolicitudPublicacionRonda::findOrFail($id);
            });

            // Procesos cuyo analista ya estaba asignado: pasan a Para publicar y reciben su numero (no se deshace el memorando si uno falla)
            $publicados = 0;
            foreach ($datos ? [] : $procesoIds as $procesoId) { // el Administrador de datos no mueve el flujo
                try {
                    if ($this->procesos->publicarSiYaTieneAnalista($elegibles->get($procesoId), $usuario)) {
                        $publicados++;
                    }
                } catch (DomainException $e) {
                    report($e);
                }
            }
            $solicitud->setAttribute('publicados', $publicados);

            return $solicitud;
        } catch (QueryException $e) {
            $this->limpiar($temporal, $definitivo, $copias);
            throw new DomainException($this->mensajeDeBase($e), 0, $e);
        } catch (Throwable $e) {
            $this->limpiar($temporal, $definitivo, $copias);
            throw $e;
        }
    }

    /**
     * Avance de la ronda por tipo de proceso y estado, solo con los procesos que ve el usuario.
     *
     * @return array<int, array{tipo: string, total: int, estados: array<string, int>, con_memorando: int}>
     */
    public function resumen(Ronda $ronda, User $usuario): array
    {
        $procesos = Proceso::query()->visiblesPara($usuario)->where('ronda_id', $ronda->id)
            ->with(['tipoProceso:id,nombre', 'estadoProceso:id,codigo,nombre'])->orderBy('tipo_proceso_id')->get();
        $conMemorando = DB::table('solicitud_ronda_procesos')->whereIn('proceso_id', $procesos->modelKeys())->pluck('proceso_id')->flip();

        return $procesos->groupBy('tipo_proceso_id')->map(function (Collection $grupo) use ($conMemorando) {
            $porCodigo = $grupo->countBy(fn (Proceso $p) => $p->estadoProceso->codigo);
            $estados = [];
            foreach (self::GRUPOS_AVANCE as $etiqueta => $codigos) {
                $estados[$etiqueta] = (int) collect($codigos)->sum(fn ($c) => $porCodigo[$c] ?? 0);
            }
            $estados['Posteriores'] = $grupo->count() - array_sum($estados);

            return [
                'tipo' => $grupo->first()->tipoProceso->nombre,
                'total' => $grupo->count(),
                'estados' => $estados,
                'con_memorando' => $grupo->filter(fn (Proceso $p) => $conMemorando->has($p->id))->count(),
            ];
        })->values()->all();
    }

    /**
     * Una linea por tipo: "Abastecimiento Centralizado: 3 proceso(s) — Inicio: 3 — En revisión/en corrección: - — Legalización: - — Publicado: -".
     * Los grupos sin procesos se muestran con «-»; «Posteriores» y el memorando de la ronda solo si hay procesos.
     */
    public function resumenTexto(Ronda $ronda, User $usuario): string
    {
        $lineas = array_map(function (array $t) {
            $partes = [];
            foreach ($t['estados'] as $etiqueta => $n) {
                if ($etiqueta === 'Posteriores' && $n === 0) {
                    continue;
                }
                $partes[] = $etiqueta.': '.($n > 0 ? $n : '-');
            }
            if ($t['con_memorando'] > 0) {
                $partes[] = "Con memorando de la ronda: {$t['con_memorando']}";
            }

            return "{$t['tipo']}: {$t['total']} proceso(s) — ".implode(' — ', $partes);
        }, $this->resumen($ronda, $usuario));

        return $lineas === [] ? 'Aún no hay procesos en esta ronda.' : implode("\n", $lineas);
    }

    private function validarMemorando(string $ruta, string $nombre): void
    {
        $disco = Storage::disk(ServicioDocumento::DISCO);
        if ($ruta === '' || ! $disco->exists($ruta)) {
            throw new DomainException('Cargue el memorando de solicitud de publicación (PDF).');
        }
        if (strtolower(pathinfo($nombre, PATHINFO_EXTENSION)) !== 'pdf') {
            throw new DomainException('El memorando debe ser un archivo PDF.');
        }
        $flujo = $disco->readStream($ruta);
        $cabecera = $flujo ? fread($flujo, 5) : '';
        if (is_resource($flujo)) {
            fclose($flujo);
        }
        if ($cabecera !== '%PDF-') {
            throw new DomainException('El archivo no es un PDF válido.');
        }
    }

    private function limpiar(string $temporal, ?string $definitivo, array $copias = []): void
    {
        $disco = Storage::disk(ServicioDocumento::DISCO);
        $disco->delete($copias);
        $this->documentos->descartarRutasNuevas();
        if ($temporal !== '') {
            $disco->delete($temporal);
        }
        if ($definitivo !== null) {
            $disco->delete($definitivo);
        }
    }

    private function mensajeDeBase(QueryException $e): string
    {
        $mensaje = ($e->getPrevious() ?? $e)->getMessage();

        return preg_match('/ERROR:\s+(.+?)(?:\R|$)/s', $mensaje, $m) ? trim($m[1]) : 'No se pudo completar la acción.';
    }
}
