<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Models\TransicionProceso;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Cierre de la fase Precontractual por el analista de Compras asignado, cuando la unidad ya remitio las certificaciones
 * (proceso "Aprobado"):
 *   1. descarga el Check List (plantilla Word rellenada con los datos del proceso),
 *   2. lo firma y, con "Agregar documentos", lo carga legalizado (PDF, uno solo) junto con los documentos de la
 *      publicacion y del informe de seleccion. El proceso pasa a Generacion del Expediente y sigue en la fase Precontractual (pasa a Contractual al generar la orden de compra).
 * La BD exige Check List, Memorando de respuesta y Publicacion de la necesidad legalizados.
 */
class ServicioCheckList
{
    public const TRANSICION = 'agregar_documentos';

    public const TIPO = 'CHECKLIST';

    /** Texto de {{unidad_requirente}} cuando el usuario que creo el proceso no tiene unidad registrada. */
    public const LEYENDA_UNIDAD = '<<Colocar el nombre de la Unidad Requirente>>';

    /** Plantilla Word con los marcadores {{anio}}, {{mes}}, {{dia}}, {{objeto_contratacion}}, {{unidad_requirente}}, {{analista_nombre}} y {{analista_cargo}}. */
    public const PLANTILLA = 'docx/plantilla_check_list.docx';

    /** Campo del formulario => [codigo de tipo, etiqueta, obligatorio]. Cada uno admite uno o varios PDF. */
    public const DOCUMENTOS = [
        'hoja_ruta_solicitud' => ['HOJA_RUTA_SOLICITUD_PUBLICACION', 'Hoja de Ruta del Memorando de Solicitud de Publicación', false],
        'memorando_respuesta' => ['MEMORANDO_RESPUESTA_PUBLICACION', 'Memorando de Respuesta de la Solicitud de Publicación', true],
        'publicacion_necesidad' => ['PUBLICACION_NECESIDAD', 'Publicación de la Necesidad de Contratación', true],
        'notificacion_correo' => ['NOTIFICACION_CORREO', 'Notificación por correo', false],
        'hoja_ruta_informe' => ['HOJA_RUTA_INFORME_SELECCION', 'Hoja de Ruta del Memorando de Informe de Selección', false],
    ];

    private const MESES = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    public function __construct(
        private readonly ServicioProceso $procesos,
        private readonly ServicioDocumento $documentos,
        private readonly PlantillaWord $plantilla,
    ) {}

    /** El analista asignado, con el proceso Aprobado (la unidad ya remitio las certificaciones). */
    public function puedeDescargar(Proceso $proceso, User $usuario): bool
    {
        return $this->transicion($proceso, $usuario) !== null
            && $usuario->tienePermiso('documentos.registrar_legalizado')
            && $this->procesos->estaAsignado($proceso, $usuario);
    }

    public function nombreArchivo(Proceso $proceso): string
    {
        $codigo = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) ($proceso->codigo ?: 'proceso-'.$proceso->id));

        return 'Check_List_'.$codigo.'.docx';
    }

    /**
     * El analista ya descargo el Check List desde que el proceso quedo Aprobado. Hasta entonces no puede agregar documentos.
     */
    public function descargado(Proceso $proceso): bool
    {
        $aprobado = DB::table('historial_estados_proceso as h')
            ->join('estados_proceso as e', 'e.id', '=', 'h.estado_destino_id')
            ->where('h.proceso_id', $proceso->id)
            ->where('e.codigo', 'APROBADO')
            ->max('h.created_at');

        return DB::table('auditoria')
            ->where('evento', 'proceso.checklist_descargado')
            ->where('entidad', 'procesos')
            ->where('entidad_id', $proceso->id)
            ->when($aprobado, fn ($q) => $q->where('created_at', '>=', $aprobado))
            ->exists();
    }

    public function puedeAgregar(Proceso $proceso, User $usuario): bool
    {
        return $this->puedeDescargar($proceso, $usuario) && $this->descargado($proceso);
    }

    /**
     * Valores de la plantilla. Bloquea si el analista no tiene cargo registrado (lo registra el administrador).
     *
     * @return array<string, string>
     */
    public function valores(Proceso $proceso, User $usuario): array
    {
        if (! $this->puedeDescargar($proceso, $usuario)) {
            throw new DomainException('No puede descargar el Check List en este momento.');
        }
        if (blank($usuario->cargo)) {
            throw new DomainException('Para descargar el Check List debe tener registrado su cargo. Comuníquese con el administrador del sistema para actualizar su información.');
        }

        $hoy = Carbon::now(config('app.zona_usuario'));
        $proceso->loadMissing('creador');

        return [
            'anio' => (string) $hoy->year,
            'mes' => self::MESES[$hoy->month],
            'dia' => (string) $hoy->day,
            'objeto_contratacion' => (string) $proceso->objeto_contratacion,
            // si la unidad no esta registrada no se bloquea: el Check List lleva una leyenda para completarla a mano
            'unidad_requirente' => filled($proceso->creador?->unidad) ? (string) $proceso->creador->unidad : self::LEYENDA_UNIDAD,
            'analista_nombre' => (string) $usuario->name,
            'analista_cargo' => (string) $usuario->cargo,
        ];
    }

    /** Contenido del .docx del Check List; deja constancia en la auditoria. */
    public function generar(Proceso $proceso, User $usuario): string
    {
        $valores = $this->valores($proceso, $usuario);

        // la leyenda de la unidad no registrada va en cursiva y resaltada en amarillo para que se note que hay que completarla
        $cursivas = $valores['unidad_requirente'] === self::LEYENDA_UNIDAD ? ['unidad_requirente'] : [];
        $ruta = $this->plantilla->rellenar(resource_path(self::PLANTILLA), $valores, $cursivas);
        try {
            $contenido = (string) file_get_contents($ruta);
        } finally {
            @unlink($ruta);
        }

        DB::table('auditoria')->insert([
            'user_id' => $usuario->id,
            'evento' => 'proceso.checklist_descargado',
            'entidad' => 'procesos',
            'entidad_id' => $proceso->id,
            'valores_nuevos' => json_encode(['archivo' => $this->nombreArchivo($proceso)]),
        ]);

        return $contenido;
    }

    /**
     * Registra el Check List legalizado y los documentos adicionales y cierra la fase Precontractual.
     *
     * @param  array<string, array<int, array{0: string, 1: string}>>  $archivos  campo (ver DOCUMENTOS) => lista de [ruta temporal, nombre original]
     * @param  array{0: string, 1: string}|array<int, array{0: string, 1: string}>  $checklist  el Check List firmado (un solo PDF)
     */
    public function agregar(Proceso $proceso, User $usuario, array $archivos, array $checklist): void
    {
        $archivos = array_map(fn ($a) => is_string($a[0] ?? null) ? [$a] : array_values(array_filter((array) $a, fn ($p) => ! empty($p[0]))), $archivos);
        $checklist = is_string($checklist[0] ?? null) ? [$checklist] : array_values(array_filter($checklist, fn ($p) => ! empty($p[0])));
        $temporales = collect($archivos)->flatten(1)->merge($checklist)->map(fn ($a) => $a[0] ?? '')->filter()->values()->all();

        try {
            $transicion = $this->transicion($proceso, $usuario)
                ?? throw new DomainException('No puede agregar documentos en este momento.');
            if (! $this->descargado($proceso)) {
                throw new DomainException('Descargue primero el Check List.');
            }
            if (count($checklist) !== 1) {
                throw new DomainException('Cargue el Check List legalizado (un solo PDF).');
            }
            foreach (self::DOCUMENTOS as $campo => [, $etiqueta, $obligatorio]) {
                if ($obligatorio && empty($archivos[$campo])) {
                    throw new DomainException("Cargue {$etiqueta} (al menos un PDF).");
                }
            }

            $tipoCheckList = $this->tipo(self::TIPO);
            $tipos = [];
            foreach (self::DOCUMENTOS as $campo => [$codigo]) {
                $tipos[$campo] = $this->tipo($codigo);
            }

            DB::transaction(function () use ($proceso, $usuario, $transicion, $archivos, $checklist, $tipoCheckList, $tipos) {
                $this->documentos->registrarLegalizadoDirecto($proceso, $tipoCheckList, null, $checklist[0][0], $checklist[0][1] ?: basename($checklist[0][0]), $usuario, 'registrar_legalizado');
                foreach (self::DOCUMENTOS as $campo => [$codigo]) {
                    foreach ($archivos[$campo] ?? [] as [$ruta, $nombre]) {
                        $this->documentos->registrarLegalizadoDirecto($proceso, $tipos[$campo], null, $ruta, $nombre ?: basename($ruta), $usuario, 'registrar_legalizado');
                    }
                }

                DB::table('auditoria')->insert([
                    'user_id' => $usuario->id,
                    'evento' => 'proceso.documentos_agregados',
                    'entidad' => 'procesos',
                    'entidad_id' => $proceso->id,
                    'valores_nuevos' => json_encode(['documentos' => array_merge([self::TIPO], array_column(self::DOCUMENTOS, 0))]),
                ]);

                // La BD comprueba Check List, Memorando de respuesta y Publicacion de la necesidad legalizados.
                $this->procesos->aplicarTransicion($proceso, $transicion, $usuario);
            });
        } catch (QueryException $e) {
            $this->limpiar($temporales);
            throw new DomainException($this->mensajeDeBase($e), 0, $e);
        } catch (Throwable $e) {
            $this->limpiar($temporales);
            throw $e;
        }
    }

    private function transicion(Proceso $proceso, User $usuario): ?TransicionProceso
    {
        return $this->procesos->transicionesDisponibles($proceso, $usuario)->firstWhere('codigo', self::TRANSICION);
    }

    private function tipo(string $codigo): TipoDocumento
    {
        return TipoDocumento::where('codigo', $codigo)->where('activo', true)->first()
            ?? throw new DomainException("El tipo de documento {$codigo} no está disponible.");
    }

    private function limpiar(array $temporales): void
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
