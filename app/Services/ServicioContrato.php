<?php

namespace App\Services;

use App\Models\AsignacionProceso;
use App\Models\Fase;
use App\Models\Proceso;
use App\Models\Rol;
use App\Models\TipoDocumento;
use App\Models\TransicionProceso;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Fase Contractual. Dos pasos, cada uno con su rol y su documento:
 *  1. Suscripcion y legalizacion (rol Contractual): registra la orden de compra (numero y fecha), carga el contrato u orden de
 *     de compra legalizada y remite el proceso.
 *  2. Designacion (Jefe de Administradores de Contrato): elige al Administrador de Contrato, carga la designacion y
 *     el proceso pasa a «Administracion de Contrato». El administrador solo ve los procesos que se le asignan.
 */
class ServicioContrato
{
    public const TRANSICION_LEGALIZAR = 'remitir_designacion_administrador';

    public const TRANSICION_DESIGNAR = 'asignar_administrador';

    public const TIPO_CONTRATO = 'CONTRATO_ORDEN_COMPRA_LEGALIZADA';

    public const TIPO_DESIGNACION = 'DESIGNACION_ADMINISTRADOR';

    public const ROL_ADMINISTRADOR = 'ADMIN_CONTRATO';

    public function __construct(
        private readonly ServicioProceso $procesos,
        private readonly ServicioDocumento $documentos,
    ) {}

    private function transicion(Proceso $proceso, User $usuario, string $codigo): ?TransicionProceso
    {
        return $this->procesos->transicionesDisponibles($proceso, $usuario)->firstWhere('codigo', $codigo);
    }

    public function puedeLegalizar(Proceso $proceso, User $usuario): bool
    {
        return $this->transicion($proceso, $usuario, self::TRANSICION_LEGALIZAR) !== null;
    }

    public function puedeDesignar(Proceso $proceso, User $usuario): bool
    {
        return $this->transicion($proceso, $usuario, self::TRANSICION_DESIGNAR) !== null;
    }

    /**
     * Rol Contractual: registra la orden de compra (numero y fecha) y el contrato u orden de compra legalizada (PDF),
     * y remite el proceso al Jefe de Administradores.
     *
     * @param  array{0: string, 1: string}  $archivo  [ruta temporal, nombre original]
     * @param  string|null  $numeroOrden  numero de la orden de compra (obligatorio)
     * @param  string|null  $fechaOrden  fecha de la orden de compra (Y-m-d): obligatoria y no posterior a hoy
     * @param  array{grupo?: mixed, abogado_id?: mixed, compromiso_presupuestario?: mixed}  $datos  grupo (1, 2, 3...), abogado (usuario con rol ABOGADO) y compromiso presupuestario (Si/No): opcionales, se completan despues (Administrador de Contrato o Administrador de datos)
     */
    public function legalizar(Proceso $proceso, User $usuario, array $archivo, ?string $numeroOrden = null, ?string $fechaOrden = null, array $datos = []): void
    {
        $temporal = (string) ($archivo[0] ?? '');

        try {
            $transicion = $this->transicion($proceso, $usuario, self::TRANSICION_LEGALIZAR)
                ?? throw new DomainException('No puede suscribir y legalizar este proceso en este momento.');
            $numero = $this->validarNumeroOrden($numeroOrden);
            $fecha = $this->validarFechaOrden($fechaOrden);
            $datosOrden = app(ServicioDatosOrden::class)->validarDatos($datos) + ['plazo_dias' => app(ServicioDatosOrden::class)->validarPlazo($datos['plazo_dias'] ?? null)];
            $this->validarPdf($temporal, (string) ($archivo[1] ?? ''), 'el contrato u orden de compra legalizada');
            $oferta = $this->ofertaSeleccionada($proceso);

            DB::transaction(function () use ($proceso, $usuario, $transicion, $archivo, $numero, $fecha, $oferta, $datosOrden) {
                // La orden de compra (una por proceso y proveedor) se crea con la oferta seleccionada; si ya existe, se actualiza
                DB::table('ordenes_compra')->updateOrInsert(
                    ['proceso_id' => $proceso->id, 'proveedor_id' => $oferta->proveedor_id],
                    ['oferta_id' => $oferta->id, 'numero' => $numero, 'fecha_orden' => $fecha, 'updated_at' => DB::raw('now()')] + $datosOrden,
                );

                $this->registrarDocumento($proceso, $usuario, self::TIPO_CONTRATO, 'registrar_contrato', 'legalizar_contrato', $archivo);

                DB::table('auditoria')->insert([
                    'user_id' => $usuario->id,
                    'evento' => 'contrato.legalizado',
                    'entidad' => 'procesos',
                    'entidad_id' => $proceso->id,
                    'valores_nuevos' => json_encode(['documento' => self::TIPO_CONTRATO, 'numero_orden_compra' => $numero, 'fecha_orden_compra' => $fecha] + $datosOrden),
                ]);

                // La BD exige el contrato legalizado y la orden de compra registrada
                $this->procesos->aplicarTransicion($proceso, $transicion, $usuario);
            });
        } catch (QueryException $e) {
            $this->limpiar($temporal);
            throw new DomainException($this->mensajeDeBase($e), 0, $e);
        } catch (Throwable $e) {
            $this->limpiar($temporal);
            throw $e;
        }
    }

    /** La oferta seleccionada (favorable) del proceso: id y proveedor. */
    private function ofertaSeleccionada(Proceso $proceso): object
    {
        return DB::table('ofertas as o')
            ->join('estados_oferta as e', 'e.id', '=', 'o.estado_oferta_id')
            ->where('o.proceso_id', $proceso->id)->whereNull('o.deleted_at')->where('e.resultado', 'favorable')
            ->select('o.id', 'o.proveedor_id')->first()
            ?? throw new DomainException('El proceso no tiene una oferta seleccionada: no se puede registrar la orden de compra.');
    }

    private function validarNumeroOrden(?string $numero): string
    {
        $numero = trim((string) $numero);
        if ($numero === '') {
            throw new DomainException('Registre el número de la orden de compra.');
        }
        if (mb_strlen($numero) > 60) {
            throw new DomainException('El número de la orden de compra no puede tener más de 60 caracteres.');
        }

        return $numero;
    }

    /**
     * Administradores de contrato activos con su carga: "Nombre - (N procesos asignados)".
     *
     * @return Collection<int, string> id => texto
     */
    public function administradoresConCarga(): Collection
    {
        $rolId = Rol::where('codigo', self::ROL_ADMINISTRADOR)->value('id');
        $conteos = DB::table('asignaciones_proceso')->where('rol_id', $rolId)->where('activo', true)
            ->selectRaw('user_id, count(*) as total')->groupBy('user_id')->pluck('total', 'user_id');

        return User::query()
            ->where('activo', true)
            ->whereHas('roles', fn ($q) => $q->where('roles.codigo', self::ROL_ADMINISTRADOR)->where('roles.activo', true))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->map(fn (string $nombre, int $id) => $nombre.' - ('.(int) ($conteos[$id] ?? 0).' procesos asignados)');
    }

    /**
     * Jefe de Administradores: designa al administrador (una unica asignacion vigente por proceso), carga el documento
     * de designacion y el proceso pasa a «Administracion de Contrato».
     *
     * @param  array{0: string, 1: string}  $archivo  [ruta temporal, nombre original]
     */
    public function designar(Proceso $proceso, User $administrador, User $jefe, array $archivo): void
    {
        $temporal = (string) ($archivo[0] ?? '');

        try {
            $transicion = $this->transicion($proceso, $jefe, self::TRANSICION_DESIGNAR)
                ?? throw new DomainException('No puede designar al administrador de este proceso en este momento.');
            if (! $administrador->activo || ! $administrador->tieneRol(self::ROL_ADMINISTRADOR)) {
                throw new DomainException('El usuario elegido no es un Administrador de Contrato activo.');
            }
            $this->validarPdf($temporal, (string) ($archivo[1] ?? ''), 'la designación del administrador');

            $rolId = Rol::where('codigo', self::ROL_ADMINISTRADOR)->value('id');
            $faseId = $proceso->estadoMacro?->fase_id ?? Fase::where('codigo', 'CONTRACTUAL')->value('id');

            DB::transaction(function () use ($proceso, $administrador, $jefe, $archivo, $transicion, $rolId, $faseId) {
                $this->registrarDocumento($proceso, $jefe, self::TIPO_DESIGNACION, 'registrar_designacion', 'legalizar_designacion', $archivo);

                $proceso->asignaciones()->where('rol_id', $rolId)->where('activo', true)
                    ->where('user_id', '!=', $administrador->id)
                    ->update([
                        'activo' => false,
                        'fecha_fin' => DB::raw('GREATEST(now(), fecha_inicio)'),
                        'updated_at' => DB::raw('now()'),
                    ]);
                if (! $proceso->asignaciones()->where('rol_id', $rolId)->where('activo', true)->where('user_id', $administrador->id)->exists()) {
                    AsignacionProceso::create([
                        'proceso_id' => $proceso->id,
                        'user_id' => $administrador->id,
                        'rol_id' => $rolId,
                        'fase_id' => $faseId,
                        'asignado_por' => $jefe->id,
                    ]);
                }

                // Si ya existe la orden de compra, queda registrado en ella el administrador
                DB::table('ordenes_compra')->where('proceso_id', $proceso->id)->update([
                    'administrador_user_id' => $administrador->id,
                    'administrador_nombre' => $administrador->name,
                    'administrador_correo' => $administrador->email,
                    'updated_at' => DB::raw('now()'),
                ]);

                DB::table('auditoria')->insert([
                    'user_id' => $jefe->id,
                    'evento' => 'contrato.administrador_designado',
                    'entidad' => 'procesos',
                    'entidad_id' => $proceso->id,
                    'valores_nuevos' => json_encode(['administrador_id' => $administrador->id]),
                ]);

                // La BD exige el documento de designacion y el administrador asignado
                $this->procesos->aplicarTransicion($proceso, $transicion, $jefe);
            });
        } catch (QueryException $e) {
            $this->limpiar($temporal);
            throw new DomainException($this->mensajeDeBase($e), 0, $e);
        } catch (Throwable $e) {
            $this->limpiar($temporal);
            throw $e;
        }
    }

    /** Guarda el PDF (ya legalizado) como documento del proceso: registrado sin revision y Legalizado, como los demas documentos legalizados. */
    private function registrarDocumento(Proceso $proceso, User $usuario, string $codigoTipo, string $transicionRegistro, string $transicionLegalizar, array $archivo): void
    {
        $tipo = TipoDocumento::where('codigo', $codigoTipo)->where('activo', true)->first()
            ?? throw new DomainException("El tipo de documento {$codigoTipo} no está disponible.");
        $documento = $this->documentos->guardarInterno($proceso, $tipo, null, $archivo[0], ($archivo[1] ?? '') ?: basename($archivo[0]), null, $usuario);
        $documento->refresh();
        DB::select('select aplicar_transicion_documento(?, ?, ?, ?)', [$documento->id, $transicionRegistro, $usuario->id, null]);

        DB::table('legalizaciones')->insert([
            'documento_version_id' => $documento->version_actual_id,
            'user_id' => $usuario->id,
            'archivo_id' => DB::table('documento_versiones')->where('id', $documento->version_actual_id)->value('archivo_id'),
        ]);
        DB::select('select aplicar_transicion_documento(?, ?, ?, ?)', [$documento->id, $transicionLegalizar, $usuario->id, null]);
    }

    /** Fecha de la orden de compra: obligatoria, valida y no posterior a hoy (zona horaria del usuario). */
    private function validarFechaOrden(?string $fecha): string
    {
        if (blank($fecha)) {
            throw new DomainException('Registre la fecha de la orden de compra.');
        }
        try {
            $f = Carbon::createFromFormat('Y-m-d', substr(trim($fecha), 0, 10), config('app.zona_usuario'));
        } catch (Throwable) {
            throw new DomainException('La fecha de la orden de compra no es válida.');
        }
        if ($f === false || $f->format('Y-m-d') !== substr(trim($fecha), 0, 10)) {
            throw new DomainException('La fecha de la orden de compra no es válida.');
        }
        if ($f->toDateString() > now(config('app.zona_usuario'))->toDateString()) {
            throw new DomainException('La fecha de la orden de compra no puede ser posterior a hoy.');
        }

        return $f->toDateString();
    }

    private function validarPdf(string $ruta, string $nombre, string $que): void
    {
        $disco = Storage::disk(ServicioDocumento::DISCO);
        if ($ruta === '' || ! $disco->exists($ruta)) {
            throw new DomainException("Cargue {$que} (PDF).");
        }
        if (strtolower(pathinfo($nombre, PATHINFO_EXTENSION)) !== 'pdf') {
            throw new DomainException(ucfirst($que).' debe ser un archivo PDF.');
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

    private function limpiar(string $temporal): void
    {
        if ($temporal !== '') {
            Storage::disk(ServicioDocumento::DISCO)->delete($temporal);
        }
        $this->documentos->descartarRutasNuevas();
    }

    private function mensajeDeBase(QueryException $e): string
    {
        $mensaje = ($e->getPrevious() ?? $e)->getMessage();

        return preg_match('/ERROR:\s+(.+?)(?:\R|$)/s', $mensaje, $m) ? trim($m[1]) : 'No se pudo completar la acción.';
    }
}
