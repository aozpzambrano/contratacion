<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Models\TransicionProceso;
use App\Models\User;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Fase Ejecucion Contractual: gestion del Administrador de Contrato (el asignado al proceso).
 *  - Antes de todo registra las entregas del contrato (ServicioEntregas): sin ellas no se habilita nada de lo siguiente.
 *  - Registra documentos legalizados (PDF): actas de entrega-recepcion provisionales (una o varias, segun el proceso),
 *    documentos de entrega, solicitudes de pago y otros documentos de la gestion.
 *  - Finaliza con el Acta Entrega Recepcion Definitiva o da por terminado el contrato (motivo y documento).
 *    Ambos son estados finales: el proceso ya no se edita.
 */
class ServicioEjecucion
{
    public const ESTADO = 'ADMINISTRACION_CONTRATO';

    public const FASE = 'EJECUCION_CONTRACTUAL';

    public const TRANSICION_ACTA_DEFINITIVA = 'finalizar_acta_definitiva';

    public const TRANSICION_TERMINAR = 'terminar_contrato';

    /** Cierre de la ejecucion: el Administrador cierra su gestion y el analista de Compras confirma el cierre en SOCE. */
    public const TRANSICION_CERRAR_EN_SOCE = 'cerrar_en_soce';

    public const TRANSICION_CIERRE_SOCE = 'cierre_soce';

    public const TIPO_ACTA_DEFINITIVA = 'ACTA_ENTREGA_RECEPCION_DEFINITIVA';

    public const TIPO_TERMINACION = 'TERMINACION_CONTRATO';

    /** Documentos que el administrador registra durante la gestion (las actas definitiva y de terminacion van con su boton). */
    public const TIPOS_GESTION = [
        'ACTA_ENTREGA_RECEPCION_PROVISIONAL', 'ACTA_LIBERACION', 'DOCUMENTO_ENTREGA', 'SOLICITUD_PAGO', 'DOCUMENTO_GESTION_CONTRATO',
        'RECEPCION_TECNICA', 'ACTA_RECEPCION_CENTRO_LOGISTICO', 'ACTA_RECEPCION_ORIGEN', 'ACTA_REGULARIZACION',
        'ACTA_PARCIAL_DEFINITIVA', 'ORDEN_DISTRIBUCION', 'PROPUESTA_ENTREGA', 'DOCUMENTO_SANITARIO_LOTE', 'FACTURA', 'INFORME_ADMINISTRACION',
    ];

    public function __construct(
        private readonly ServicioProceso $procesos,
        private readonly ServicioDocumento $documentos,
        private readonly ServicioEntregas $entregas,
    ) {}

    /**
     * Datos que registra el Administrador al cerrar su gestion: acta final (numero y fecha) y solicitud de pago / envio de expediente.
     *
     * @return array<string, mixed> datos limpios listos para guardar
     */
    public function validarDatosCierre(array $d): array
    {
        $numero = trim((string) ($d['numero_acta_final'] ?? ''));
        if ($numero === '' || mb_strlen($numero) > 100) {
            throw new DomainException('Ingrese el número del Acta Entrega Recepción Final (hasta 100 caracteres).');
        }
        $fecha = $this->fechaDelCierre($d['fecha_acta_final'] ?? null, 'Acta Entrega Recepción Final');
        $solicita = $d['solicita_pago'] ?? null;
        if (! in_array($solicita, [true, false, 1, 0, '1', '0'], true)) {
            throw new DomainException('Indique si hay Solicitud de Pago / Envío de expediente (Sí o No).');
        }
        $solicita = in_array($solicita, [true, 1, '1'], true);

        $fechaPago = $memorando = null;
        if ($solicita) {
            $fechaPago = $this->fechaDelCierre($d['fecha_solicitud_pago'] ?? null, 'Solicitud de Pago / Envío de expediente');
            $memorando = trim((string) ($d['numero_memorando_pago'] ?? ''));
            if ($memorando === '' || mb_strlen($memorando) > 100) {
                throw new DomainException('Ingrese el número del Memorando de Solicitud de Pago / Envío de expediente (hasta 100 caracteres).');
            }
        }

        return [
            'numero_acta_final' => $numero, 'fecha_acta_final' => $fecha, 'solicita_pago' => $solicita,
            'fecha_solicitud_pago' => $fechaPago, 'numero_memorando_pago' => $memorando,
        ];
    }

    private function fechaDelCierre(mixed $valor, string $nombre): string
    {
        try {
            $f = \Illuminate\Support\Carbon::parse((string) $valor, config('app.zona_usuario', 'America/Guayaquil'))->startOfDay();
        } catch (Throwable) {
            throw new DomainException("Ingrese la fecha de {$nombre}.");
        }
        if (blank($valor)) {
            throw new DomainException("Ingrese la fecha de {$nombre}.");
        }
        if ($f->gt(now(config('app.zona_usuario', 'America/Guayaquil'))->endOfDay())) {
            throw new DomainException("La fecha de {$nombre} no puede ser futura.");
        }

        return $f->toDateString();
    }

    public function guardarDatosCierre(Proceso $proceso, User $usuario, array $d): void
    {
        DB::table('cierres_contrato')->updateOrInsert(['proceso_id' => $proceso->id], $d + [
            'registrado_por' => $usuario->id, 'created_at' => now(), 'updated_at' => now(),
        ]);
        if (! empty($d['solicita_pago'])) {
            $this->marcarPagado($proceso, $usuario, $d);
        }
    }

    /** Con la solicitud de pago / envio de expediente (Si) el tramite de pago pasa de Pendiente o En tramite a Pagado. Con No no cambia. */
    private function marcarPagado(Proceso $proceso, User $usuario, array $d): void
    {
        $orden = DB::table('ordenes_compra')->where('proceso_id', $proceso->id)->whereIn('tramite_pago_estado', ['PENDIENTE', 'EN_TRAMITE'])->first();
        if ($orden === null) {
            return;
        }
        $fecha = \Illuminate\Support\Carbon::parse($d['fecha_solicitud_pago'])->format('d/m/Y');
        $observacion = "Solicitud de pago / envío de expediente: memorando {$d['numero_memorando_pago']} del {$fecha}.";
        DB::table('ordenes_compra')->where('id', $orden->id)->update([
            'tramite_pago_estado' => 'PAGADO', 'tramite_pago_observacion' => $observacion, 'updated_at' => DB::raw('now()'),
        ]);
        DB::table('auditoria')->insert([
            'user_id' => $usuario->id, 'evento' => 'orden_compra.tramite_pago_pagado', 'entidad' => 'ordenes_compra', 'entidad_id' => $orden->id,
            'valores_anteriores' => json_encode(['tramite_pago_estado' => $orden->tramite_pago_estado, 'tramite_pago_observacion' => $orden->tramite_pago_observacion]),
            'valores_nuevos' => json_encode(['tramite_pago_estado' => 'PAGADO', 'tramite_pago_observacion' => $observacion]),
        ]);
    }

    public function datosCierre(Proceso $proceso): ?object
    {
        return DB::table('cierres_contrato')->where('proceso_id', $proceso->id)->first();
    }

    /** Resumen de los datos del cierre del Administrador, para mostrarlos al analista que confirma el cierre. */
    public function textoDatosCierre(Proceso $proceso): string
    {
        $c = $this->datosCierre($proceso);
        if ($c === null) {
            return '';
        }
        $f = fn (?string $x) => $x ? \Illuminate\Support\Carbon::parse($x)->format('d/m/Y') : '-';
        $texto = "Acta Entrega Recepción Final N° {$c->numero_acta_final} del {$f($c->fecha_acta_final)}. ";
        $texto .= $c->solicita_pago
            ? "Solicitud de pago / envío de expediente: Sí, memorando {$c->numero_memorando_pago} del {$f($c->fecha_solicitud_pago)}."
            : 'Solicitud de pago / envío de expediente: No.';

        return $texto;
    }

    private function transicion(Proceso $proceso, User $usuario, string $codigo): ?TransicionProceso
    {
        return $this->procesos->transicionesDisponibles($proceso, $usuario)->firstWhere('codigo', $codigo);
    }

    /** Finalizar y terminar se habilitan cuando el administrador ya registro las entregas del contrato. */
    public function puedeFinalizar(Proceso $proceso, User $usuario): bool
    {
        return $this->transicion($proceso, $usuario, self::TRANSICION_ACTA_DEFINITIVA) !== null && $this->entregas->tienePlan($proceso);
    }

    public function puedeTerminar(Proceso $proceso, User $usuario): bool
    {
        return $this->transicion($proceso, $usuario, self::TRANSICION_TERMINAR) !== null && $this->entregas->tienePlan($proceso);
    }

    /**
     * Solo el Administrador de Contrato asignado, mientras el proceso esta en Administracion de Contrato y
     * despues de registrar las entregas del contrato.
     */
    public function puedeRegistrar(Proceso $proceso, User $usuario): bool
    {
        return $this->entregas->puedeGestionar($proceso, $usuario) && $this->entregas->tienePlan($proceso);
    }

    /** @return Collection<int, string> id => nombre */
    public function tiposRegistrables(): Collection
    {
        return TipoDocumento::query()->where('activo', true)->whereIn('codigo', self::TIPOS_GESTION)->orderBy('nombre')->pluck('nombre', 'id');
    }

    /**
     * Registra uno o varios PDF legalizados del tipo elegido (un documento por archivo).
     *
     * @param  array<int, array{0: string, 1: string}>  $archivos  [ruta temporal, nombre original]
     * @return int cantidad de documentos registrados
     */
    public function registrar(Proceso $proceso, User $usuario, ?int $tipoId, ?string $titulo, array $archivos): int
    {
        $archivos = array_values(array_filter($archivos, fn ($a) => ! empty($a[0])));
        $temporales = array_column($archivos, 0);

        try {
            if (! $this->entregas->puedeGestionar($proceso, $usuario)) {
                throw new DomainException('Solo el Administrador de Contrato asignado puede registrar documentos mientras el proceso está en Administración de Contrato.');
            }
            if (! $this->entregas->tienePlan($proceso)) {
                throw new DomainException('Registre primero las entregas del contrato (porcentajes y fechas máximas).');
            }
            // sin tipo: carga libre; el documento queda como «Otros documentos de la gestión del contrato» con el nombre del archivo como titulo
            $libre = $tipoId === null;
            $tipo = TipoDocumento::query()->where('activo', true)->whereIn('codigo', self::TIPOS_GESTION)
                ->when($libre, fn ($q) => $q->where('codigo', 'DOCUMENTO_GESTION_CONTRATO'), fn ($q) => $q->where('id', $tipoId))->first()
                ?? throw new DomainException('Seleccione el tipo de documento.');
            if ($archivos === []) {
                throw new DomainException("Cargue al menos un PDF de «{$tipo->nombre}».");
            }
            foreach ($archivos as [$ruta, $nombre]) {
                $this->validarPdf((string) $ruta, (string) $nombre, "«{$tipo->nombre}»");
            }
            $titulo = filled($titulo) ? trim($titulo) : null;

            DB::transaction(function () use ($proceso, $usuario, $tipo, $titulo, $archivos, $libre) {
                foreach ($archivos as $i => $archivo) {
                    $tituloDoc = $titulo !== null && count($archivos) > 1 ? $titulo.' ('.($i + 1).')' : $titulo;
                    if ($tituloDoc === null && $libre) {
                        $tituloDoc = mb_substr((string) pathinfo((string) ($archivo[1] ?? ''), PATHINFO_FILENAME), 0, 200) ?: null;
                    }
                    $this->registrarDocumento($proceso, $usuario, $tipo, $tituloDoc, $archivo);
                }

                DB::table('auditoria')->insert([
                    'user_id' => $usuario->id,
                    'evento' => 'ejecucion.documentos_registrados',
                    'entidad' => 'procesos',
                    'entidad_id' => $proceso->id,
                    'valores_nuevos' => json_encode(['tipo' => $tipo->codigo, 'cantidad' => count($archivos)]),
                ]);
            });

            return count($archivos);
        } catch (QueryException $e) {
            $this->limpiar($temporales);
            throw new DomainException($this->mensajeDeBase($e), 0, $e);
        } catch (Throwable $e) {
            $this->limpiar($temporales);
            throw $e;
        }
    }

    /**
     * Finaliza el contrato con el Acta Entrega Recepcion Definitiva (PDF legalizado). Estado final: Finalizado por Acta Definitiva.
     *
     * @param  array{0: string, 1: string}  $archivo
     */
    public function finalizarConActaDefinitiva(Proceso $proceso, User $usuario, array $archivo): void
    {
        $this->finalizar($proceso, $usuario, self::TRANSICION_ACTA_DEFINITIVA, self::TIPO_ACTA_DEFINITIVA, $archivo, null);
    }

    /**
     * Termina el contrato: motivo (texto libre, obligatorio) y documento de terminacion (PDF legalizado). Estado final: Contrato terminado.
     *
     * @param  array{0: string, 1: string}  $archivo
     */
    public function terminar(Proceso $proceso, User $usuario, string $motivo, array $archivo): void
    {
        $motivo = trim($motivo);
        if ($motivo === '') {
            $this->limpiar([(string) ($archivo[0] ?? '')]);
            throw new DomainException('Indique el motivo de la terminación del contrato.');
        }
        $this->finalizar($proceso, $usuario, self::TRANSICION_TERMINAR, self::TIPO_TERMINACION, $archivo, $motivo);
    }

    private function finalizar(Proceso $proceso, User $usuario, string $codigoTransicion, string $codigoTipo, array $archivo, ?string $motivo): void
    {
        $temporal = (string) ($archivo[0] ?? '');

        try {
            $transicion = $this->transicion($proceso, $usuario, $codigoTransicion)
                ?? throw new DomainException('Solo el Administrador de Contrato asignado puede finalizar el contrato, y solo mientras está en Administración de Contrato.');
            if (! $this->entregas->tienePlan($proceso)) {
                throw new DomainException('Registre primero las entregas del contrato (porcentajes y fechas máximas).');
            }
            $tipo = TipoDocumento::where('codigo', $codigoTipo)->where('activo', true)->first()
                ?? throw new DomainException("El tipo de documento {$codigoTipo} no está disponible.");
            $this->validarPdf($temporal, (string) ($archivo[1] ?? ''), "«{$tipo->nombre}»");

            DB::transaction(function () use ($proceso, $usuario, $transicion, $tipo, $archivo, $motivo) {
                $this->registrarDocumento($proceso, $usuario, $tipo, null, $archivo);

                DB::table('auditoria')->insert([
                    'user_id' => $usuario->id,
                    'evento' => $motivo === null ? 'ejecucion.finalizada_acta_definitiva' : 'ejecucion.contrato_terminado',
                    'entidad' => 'procesos',
                    'entidad_id' => $proceso->id,
                    'valores_nuevos' => json_encode(['documento' => $tipo->codigo, 'motivo' => $motivo]),
                ]);

                // La BD exige el documento legalizado y, al terminar, el motivo (queda en el historial del proceso)
                $this->procesos->aplicarTransicion($proceso, $transicion, $usuario, $motivo);
            });
        } catch (QueryException $e) {
            $this->limpiar([$temporal]);
            throw new DomainException($this->mensajeDeBase($e), 0, $e);
        } catch (Throwable $e) {
            $this->limpiar([$temporal]);
            throw $e;
        }
    }

    /** Guarda el PDF (ya legalizado) como documento: registrado sin revision y Legalizado. */
    /**
     * Registra un PDF legalizado de un tipo concreto y devuelve el documento (lo usan las acciones que ademas actualizan datos,
     * como el Acta de liberacion). Debe llamarse dentro de una transaccion.
     *
     * @param  array{0: string, 1: string}  $archivo
     */
    public function registrarPdf(Proceso $proceso, User $usuario, TipoDocumento $tipo, ?string $titulo, array $archivo): \App\Models\Documento
    {
        $this->validarPdf((string) ($archivo[0] ?? ''), (string) ($archivo[1] ?? ''), "«{$tipo->nombre}»");

        return $this->registrarDocumento($proceso, $usuario, $tipo, $titulo, $archivo);
    }

    private function registrarDocumento(Proceso $proceso, User $usuario, TipoDocumento $tipo, ?string $titulo, array $archivo): \App\Models\Documento
    {
        $documento = $this->documentos->guardarInterno($proceso, $tipo, $titulo, $archivo[0], ($archivo[1] ?? '') ?: basename($archivo[0]), null, $usuario);
        $documento->refresh();
        DB::select('select aplicar_transicion_documento(?, ?, ?, ?)', [$documento->id, 'registrar_ejecucion', $usuario->id, null]);

        DB::table('legalizaciones')->insert([
            'documento_version_id' => $documento->version_actual_id,
            'user_id' => $usuario->id,
            'archivo_id' => DB::table('documento_versiones')->where('id', $documento->version_actual_id)->value('archivo_id'),
        ]);
        DB::select('select aplicar_transicion_documento(?, ?, ?, ?)', [$documento->id, 'legalizar_ejecucion', $usuario->id, null]);

        return $documento;
    }

    private function validarPdf(string $ruta, string $nombre, string $que): void
    {
        $disco = Storage::disk(ServicioDocumento::DISCO);
        if ($ruta === '' || ! $disco->exists($ruta)) {
            throw new DomainException("Cargue {$que} (PDF).");
        }
        if (strtolower(pathinfo($nombre, PATHINFO_EXTENSION)) !== 'pdf') {
            throw new DomainException("{$que} debe ser un archivo PDF.");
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

    /** Borra los archivos temporales subidos cuando la operacion no se completa. */
    public function limpiar(array $temporales): void
    {
        Storage::disk(ServicioDocumento::DISCO)->delete(array_filter($temporales));
        $this->documentos->descartarRutasNuevas();
    }

    private function mensajeDeBase(QueryException $e): string
    {
        $mensaje = ($e->getPrevious() ?? $e)->getMessage();

        return preg_match('/ERROR:\s+(.+?)(?:\R|$)/s', $mensaje, $m) ? trim($m[1]) : 'No se pudo completar la acción.';
    }
}
