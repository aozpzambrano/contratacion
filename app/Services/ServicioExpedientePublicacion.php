<?php

namespace App\Services;

use App\Models\Documento;
use App\Models\Proceso;
use App\Models\User;
use DomainException;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

/**
 * "Generar Expediente": un .zip con los documentos del proceso y los documentos para publicar (fijos) que se elijan, ordenados por fases.
 *
 *   Fase Preparatoria/            01. Informe de Necesidad ... 08. Stock de Bodega, el Memorando de solicitud de publicacion
 *                                 y los documentos para publicar (en la raiz de la fase) y la carpeta "Otros documentos"
 *   Fase Precontractual/          09. Publicacion para la recepcion de ofertas (con las ofertas), 10. Revision y recomendacion
 *                                 de seleccion, 11. POA, 12. PAC, 13. Certificacion Presupuestaria, 14. Autorizacion de Inicio,
 *                                 el Check List en la raiz y la carpeta "Otros documentos"
 *   Fase Contractual/             01. Orden de compra, 02. Designacion del Administrador de Contrato, 03. Orden de distribucion y entregas
 *                                 (con el reporte de entregas y visitas in situ), 04. Facturas y solicitudes de pago, 05. Actas de
 *                                 entrega-recepcion, 06. Informes de administracion, 07. Terminacion del contrato y "Otros documentos"
 *
 * Documentos del proceso: la version vigente (o el PDF legalizado si lo tienen). Plantillas: rellenadas con el proceso.
 */
class ServicioExpedientePublicacion
{
    public const FASE_PREPARATORIA = 'Fase Preparatoria';

    public const FASE_PRECONTRACTUAL = 'Fase Precontractual';

    public const FASE_CONTRACTUAL = 'Fase Contractual';

    public const OTROS = 'Otros documentos';

    private const C03 = '03. Orden de distribución y entregas';

    private const F09 = '09. Publicación para la recepción de ofertas';

    private const F10 = '10. Revisión y recomendación de selección';

    /**
     * Ubicacion de cada tipo de documento: [fase, carpeta]. Carpeta null = raiz de la fase. Lo que no figura aqui va a la
     * carpeta "Otros documentos" de la fase que le corresponde.
     */
    public const UBICACION = [
        'INFORME_NECESIDAD' => [self::FASE_PREPARATORIA, '01. Informe de Necesidad'],
        'ESPECIFICACIONES_TECNICAS' => [self::FASE_PREPARATORIA, '02. Especificaciones Técnicas'],
        'DISTRIBUTIVO' => [self::FASE_PREPARATORIA, '03. Distributivo'],
        'DISTRIBUTIVO_LEGALIZADO' => [self::FASE_PREPARATORIA, '03. Distributivo'],
        'FICHAS_TECNICAS' => [self::FASE_PREPARATORIA, '04. Fichas'],
        'CERTIFICADO_NO_CATALOGADO' => [self::FASE_PREPARATORIA, '05. Certificado de no catalogado'],
        'VALIDACION_FIRMAS_ELECTRONICAS' => [self::FASE_PREPARATORIA, '06. Validación de Firmas'],
        'AUTORIZACION_REQUERIMIENTO' => [self::FASE_PREPARATORIA, '07. Autorización del Requerimiento'],
        'STOCK_BODEGA' => [self::FASE_PREPARATORIA, '08. Stock de Bodega'],
        'MEMORANDO_SOLICITUD_PUBLICACION' => [self::FASE_PREPARATORIA, null],
        'PERSONAL_DESIGNACION' => [self::FASE_PRECONTRACTUAL, self::F09],
        'HOJA_RUTA_SOLICITUD_PUBLICACION' => [self::FASE_PRECONTRACTUAL, self::F09],
        'MEMORANDO_RESPUESTA_PUBLICACION' => [self::FASE_PRECONTRACTUAL, self::F09],
        'PUBLICACION_NECESIDAD' => [self::FASE_PRECONTRACTUAL, self::F09],
        'NOTIFICACION_CORREO' => [self::FASE_PRECONTRACTUAL, self::F09],
        'NECESIDAD_CONTRATACION_FINALIZADA' => [self::FASE_PRECONTRACTUAL, self::F09],
        'MEMORANDO_SOLICITUD_DESIGNACION_COMISION' => [self::FASE_PRECONTRACTUAL, self::F10],
        'MEMORANDO_DESIGNACION_COMISION' => [self::FASE_PRECONTRACTUAL, self::F10],
        'MEMORANDO_REMISION_INFORME' => [self::FASE_PRECONTRACTUAL, self::F10],
        'INFORME_SELECCION_PROVEEDOR' => [self::FASE_PRECONTRACTUAL, self::F10],
        'ACTA_RECEPCION_PROFORMAS' => [self::FASE_PRECONTRACTUAL, self::F10],
        'VALIDACION_FIRMAS_INFORME' => [self::FASE_PRECONTRACTUAL, self::F10],
        'HOJA_RUTA_INFORME_SELECCION' => [self::FASE_PRECONTRACTUAL, self::F10],
        'CERTIFICACION_POA' => [self::FASE_PRECONTRACTUAL, '11. POA'],
        'PAC' => [self::FASE_PRECONTRACTUAL, '12. PAC'],
        'CERTIFICACION_PRESUPUESTARIA' => [self::FASE_PRECONTRACTUAL, '13. Certificación Presupuestaria'],
        'AUTORIZACION_GASTO' => [self::FASE_PRECONTRACTUAL, '14. Autorización del gasto e inicio del procedimiento'],
        'CHECKLIST' => [self::FASE_PRECONTRACTUAL, null],
        // Fase Contractual: desde la orden de compra hasta el cierre de la ejecucion
        'ORDEN_COMPRA' => [self::FASE_CONTRACTUAL, '01. Orden de compra'],
        'CONTRATO_ORDEN_COMPRA_LEGALIZADA' => [self::FASE_CONTRACTUAL, '01. Orden de compra'],
        'DESIGNACION_ADMINISTRADOR' => [self::FASE_CONTRACTUAL, '02. Designación del Administrador de Contrato'],
        'ORDEN_DISTRIBUCION' => [self::FASE_CONTRACTUAL, self::C03],
        'PROPUESTA_ENTREGA' => [self::FASE_CONTRACTUAL, self::C03],
        'DOCUMENTO_ENTREGA' => [self::FASE_CONTRACTUAL, self::C03],
        'DOCUMENTO_SANITARIO_LOTE' => [self::FASE_CONTRACTUAL, self::C03],
        'ACTA_RECEPCION_CENTRO_LOGISTICO' => [self::FASE_CONTRACTUAL, self::C03],
        'ACTA_RECEPCION_ORIGEN' => [self::FASE_CONTRACTUAL, self::C03],
        'ACTA_LIBERACION' => [self::FASE_CONTRACTUAL, self::C03],
        'FACTURA' => [self::FASE_CONTRACTUAL, '04. Facturas y solicitudes de pago'],
        'SOLICITUD_PAGO' => [self::FASE_CONTRACTUAL, '04. Facturas y solicitudes de pago'],
        'ACTA_ENTREGA_RECEPCION_PROVISIONAL' => [self::FASE_CONTRACTUAL, '05. Actas de entrega-recepción'],
        'ACTA_ENTREGA_RECEPCION_DEFINITIVA' => [self::FASE_CONTRACTUAL, '05. Actas de entrega-recepción'],
        'ACTA_PARCIAL_DEFINITIVA' => [self::FASE_CONTRACTUAL, '05. Actas de entrega-recepción'],
        'ACTA_REGULARIZACION' => [self::FASE_CONTRACTUAL, '05. Actas de entrega-recepción'],
        'RECEPCION_TECNICA' => [self::FASE_CONTRACTUAL, '05. Actas de entrega-recepción'],
        'INFORME_ADMINISTRACION' => [self::FASE_CONTRACTUAL, '06. Informes de administración del contrato'],
        'TERMINACION_CONTRATO' => [self::FASE_CONTRACTUAL, '07. Terminación del contrato'],
    ];

    /** Fases de tipo de documento que pertenecen a la Fase Contractual del expediente. */
    private const FASES_CONTRACTUALES = ['CONTRACTUAL', 'EJECUCION_CONTRACTUAL'];

    private const ORDEN_FASES = [self::FASE_PREPARATORIA => 0, self::FASE_PRECONTRACTUAL => 1, self::FASE_CONTRACTUAL => 2];

    /** Orden en que se muestran los documentos del proceso (modal de la unidad, Documentos y descarga del expediente). */
    public const ORDEN_TIPOS = [
        'INFORME_NECESIDAD', 'ESPECIFICACIONES_TECNICAS', 'DISTRIBUTIVO', 'DISTRIBUTIVO_LEGALIZADO', 'FICHAS_TECNICAS', 'CERTIFICADO_NO_CATALOGADO',
        'VALIDACION_FIRMAS_ELECTRONICAS', 'AUTORIZACION_REQUERIMIENTO', 'MEMORANDO_SOLICITUD_PUBLICACION',
    ];

    /** Posicion de un tipo en ORDEN_TIPOS; los demas tipos van despues. */
    public static function posicionTipo(?string $codigo): int
    {
        $i = array_search($codigo, self::ORDEN_TIPOS, true);

        return $i === false ? count(self::ORDEN_TIPOS) : $i;
    }

    /** Fragmento SQL (para ORDER BY sobre la tabla documentos) con la posicion del tipo de cada documento. */
    public static function sqlPosicionTipo(): string
    {
        $casos = collect(self::ORDEN_TIPOS)->map(fn ($c, $i) => "when '{$c}' then {$i}")->implode(' ');

        return "(select case t.codigo {$casos} else ".count(self::ORDEN_TIPOS).' end from tipos_documento t where t.id = documentos.tipo_documento_id)';
    }

    public function __construct(
        private readonly ServicioDocumentoFijo $fijos,
        private readonly ServicioDocumento $documentos,
        private readonly ServicioOferta $ofertas,
        private readonly ServicioReporteEntregas $reporteEntregas,
    ) {}

    /** Estados en los que el Administrador de Contrato asignado puede generar el expediente. */
    public const ESTADOS_ADMINISTRADOR = ['ADMINISTRACION_CONTRATO', 'PENDIENTE_CIERRE_SOCE', 'CERRADO_SOCE', 'FINALIZADO_ACTA_DEFINITIVA', 'TERMINADO'];

    /**
     * Compras (con los documentos fijos a la vista) o la unidad requirente cuando el proceso ya esta Legalizado
     * (su zip lleva solo los documentos del proceso, sin los fijos).
     */
    public function puedeGenerar(Proceso $proceso, User $usuario): bool
    {
        if ($this->fijos->puedeVer($proceso, $usuario)) {
            return true;
        }

        // La Comision Tecnica asignada exporta el expediente mientras el proceso esta en comision
        if ($usuario->activo && $usuario->tieneRol('COMISION_TECNICA') && $usuario->tienePermiso('expedientes.descargar')) {
            return $proceso->estadoProceso?->codigo === 'EN_COMISION'
                && $proceso->asignaciones()->where('user_id', $usuario->id)->where('activo', true)->exists();
        }

        // El Administrador de Contrato asignado exporta el expediente completo durante la ejecucion y despues
        if ($usuario->tieneRol('ADMIN_CONTRATO') && ! $usuario->tieneRol('COMPRAS_JEFE') && ! $usuario->tieneRol('COMPRAS_ANALISTA')) {
            return $this->esAdministradorConExpediente($proceso, $usuario);
        }

        // El rol Contractual exporta el expediente completo de los procesos que ve
        if ($this->esContractualConExpediente($proceso, $usuario)) {
            return true;
        }

        return $usuario->activo
            && $usuario->tieneRol('UNIDAD_REQUIRENTE')
            && $usuario->tienePermiso('expedientes.descargar')
            && $this->documentos->puedeVerProceso($proceso, $usuario)
            && $proceso->estadoProceso?->codigo === 'LEGALIZADO';
    }

    /** Rol Contractual (solo): exporta el expediente completo de los procesos que puede ver. */
    private function esContractualConExpediente(Proceso $proceso, User $usuario): bool
    {
        return $usuario->activo
            && $usuario->tieneRol('CONTRACTUAL')
            && ! $usuario->tieneRol('COMPRAS_JEFE') && ! $usuario->tieneRol('COMPRAS_ANALISTA')
            && $usuario->tienePermiso('expedientes.descargar')
            && $this->documentos->puedeVerProceso($proceso, $usuario);
    }

    /** Administrador de Contrato asignado al proceso, en un estado de la ejecucion contractual o posterior. */
    private function esAdministradorConExpediente(Proceso $proceso, User $usuario): bool
    {
        return $usuario->activo
            && $usuario->tieneRol('ADMIN_CONTRATO')
            && $usuario->tienePermiso('expedientes.descargar')
            && in_array($proceso->estadoProceso?->codigo, self::ESTADOS_ADMINISTRADOR, true)
            && $this->documentos->puedeVerProceso($proceso, $usuario)
            && $proceso->asignaciones()->where('user_id', $usuario->id)->where('activo', true)
                ->whereHas('rol', fn ($q) => $q->where('codigo', 'ADMIN_CONTRATO'))->exists();
    }

    /**
     * Elementos que se pueden incluir, ordenados por fase y carpeta (ver UBICACION): documentos del proceso, ofertas y
     * documentos fijos. Cada uno trae su fase y carpeta (null = raiz de la fase).
     *
     * @return Collection<string, array{clave: string, etiqueta: string, marcado: bool, fase: string, carpeta: ?string, tipo_en_nombre: bool}>
     */
    public function opciones(Proceso $proceso, ?User $usuario = null): Collection
    {
        $items = collect();
        // con las ofertas en el expediente, la Necesidad finalizada de cada publicacion ya va dentro de ellas
        // el expediente es completo para quien lo genera: el Administrador de Contrato asignado lleva tambien las ofertas y los fijos
        $completo = $usuario !== null && ($this->esAdministradorConExpediente($proceso, $usuario) || $this->esContractualConExpediente($proceso, $usuario));
        $conOfertas = $usuario === null ? $this->tieneOfertas($proceso)
            : ($completo ? $proceso->publicaciones()->whereNotNull('ofertas_registradas_en')->exists() : $this->ofertas->puedeDescargarTodas($proceso, $usuario));
        $conPublicacion = $proceso->publicaciones()->exists();

        $docs = Documento::query()
            ->where('proceso_id', $proceso->id)
            ->whereHas('estadoDocumento', fn ($q) => $q->where('codigo', '!=', 'ANULADO'))
            ->whereNotNull('version_actual_id')
            ->with(['tipoDocumento.fase', 'estadoDocumento', 'versionActual.archivo'])
            ->orderBy('id')
            ->get();

        $momentoPrecontractual = $this->primeraEntradaMacro($proceso, 'PRECONTRACTUAL');
        $momentoContractual = $this->primeraEntradaMacro($proceso, 'CONTRACTUAL');
        foreach ($docs as $doc) {
            $tipo = $doc->tipoDocumento->codigo;
            if ($conOfertas && $tipo === 'NECESIDAD_CONTRATACION_FINALIZADA') {
                continue;
            }

            [$fase, $carpeta] = $this->ubicar($doc, $momentoPrecontractual, $momentoContractual);
            $items->push($this->opcion("doc_{$doc->id}", $this->etiquetaDocumento($doc), $fase, $carpeta, $tipo));

            // el Memorando de solicitud de publicacion tambien va con la publicacion de las ofertas
            if ($tipo === 'MEMORANDO_SOLICITUD_PUBLICACION' && $conPublicacion) {
                $items->push($this->opcion("dup_{$doc->id}", $this->etiquetaDocumento($doc), self::FASE_PRECONTRACTUAL, self::F09, $tipo));
            }
        }

        if ($conOfertas && $this->tieneOfertas($proceso)) {
            $items->push($this->opcion('ofertas', 'Ofertas recibidas', self::FASE_PRECONTRACTUAL, self::F09, 'OFERTAS'));
        }

        // los documentos fijos son solo para Compras (sin usuario se listan todos): van en la raiz de la Fase Preparatoria
        $fijos = $usuario === null || $completo || $this->fijos->puedeVer($proceso, $usuario) ? $this->fijos->disponibles($proceso) : collect();
        foreach ($fijos as $fijo) {
            $items->push($this->opcion("fijo_{$fijo->id}", $fijo->nombre.($fijo->es_plantilla ? ' (se completa con los datos del proceso)' : ''), self::FASE_PREPARATORIA, null, 'FIJO'));
        }

        // reporte de entregas (con la visita in situ de cada establecimiento): va con la orden de distribucion y las entregas
        // (solo cuando el proceso ya esta en la ejecucion contractual o termino)
        if (in_array($proceso->estadoMacro?->codigo, ['EJECUCION_CONTRACTUAL', 'FINALIZADO'], true)
            && ($usuario === null || $completo || $this->fijos->puedeVer($proceso, $usuario))
            && DB::table('distribucion_parciales')->where('proceso_id', $proceso->id)->exists()) {
            $items->push($this->opcion('reporte_entregas', 'Reporte de entregas y visitas in situ (Excel, generado con los datos actuales)', self::FASE_CONTRACTUAL, self::C03, 'REPORTE'));
        }

        // Carpetas con varios tipos: el nombre del archivo lleva el tipo para identificarlo
        $tiposPorCarpeta = $items->groupBy(fn ($o) => $o['fase'].'/'.($o['carpeta'] ?? ''))->map(fn ($g) => $g->pluck('_tipo')->unique()->count());
        $orden = $items->map(function ($o, $i) use ($tiposPorCarpeta) {
            $o['tipo_en_nombre'] = $o['carpeta'] === null || ($tiposPorCarpeta[$o['fase'].'/'.$o['carpeta']] ?? 1) > 1;

            return [$o, $i];
        })->sortBy(fn ($par) => [
            self::ORDEN_FASES[$par[0]['fase']] ?? 9,
            $par[0]['carpeta'] === null ? 'zy' : ($par[0]['carpeta'] === self::OTROS ? 'zz' : $par[0]['carpeta']),
            $par[0]['_tipo'] === 'FIJO' ? 1 : 0,
            self::posicionTipo($par[0]['_tipo']),
            $par[1],
        ], SORT_REGULAR);

        return $orden->mapWithKeys(function ($par) {
            $o = $par[0];
            unset($o['_tipo']);

            return [$o['clave'] => $o];
        });
    }

    /** @return array{clave: string, etiqueta: string, marcado: bool, fase: string, carpeta: ?string, _tipo: string} */
    private function opcion(string $clave, string $etiqueta, string $fase, ?string $carpeta, string $tipo): array
    {
        return ['clave' => $clave, 'etiqueta' => $etiqueta, 'marcado' => true, 'fase' => $fase, 'carpeta' => $carpeta, '_tipo' => $tipo];
    }

    private function etiquetaDocumento(Documento $doc): string
    {
        $nombreTipo = $doc->tipoDocumento->nombre;

        return ($doc->titulo && $doc->titulo !== $nombreTipo && $doc->titulo !== $doc->tipoDocumento->codigo)
            ? "{$nombreTipo}: {$doc->titulo}" : $nombreTipo;
    }

    private function tieneOfertas(Proceso $proceso): bool
    {
        return $proceso->publicaciones()->whereNotNull('ofertas_registradas_en')->exists();
    }

    /** [fase, carpeta] del documento: segun su tipo; "Otros documentos" y los tipos sin carpeta propia van a "Otros documentos" de su fase. */
    private function ubicar(Documento $doc, ?string $momentoPrecontractual, ?string $momentoContractual = null): array
    {
        $tipo = $doc->tipoDocumento;
        if (isset(self::UBICACION[$tipo->codigo])) {
            return self::UBICACION[$tipo->codigo];
        }

        // tipos de la fase contractual / ejecucion sin carpeta propia, u «Otros documentos» cargados desde la fase contractual
        $contractual = in_array($tipo->fase?->codigo, self::FASES_CONTRACTUALES, true)
            || ($tipo->codigo === ServicioDocumento::TIPO_OTROS && $momentoContractual !== null && $doc->created_at !== null
                && $doc->created_at->gt(Carbon::parse($momentoContractual)));
        if ($contractual) {
            return [self::FASE_CONTRACTUAL, self::OTROS];
        }

        if ($tipo->codigo === ServicioDocumento::TIPO_OTROS) {
            // Los de la Comision Tecnica, o cargados despues de iniciada la fase Precontractual, son de esa fase
            $precontractual = User::find($doc->creado_por)?->tieneRol('COMISION_TECNICA')
                || ($momentoPrecontractual !== null && $doc->created_at !== null && $doc->created_at->gt(Carbon::parse($momentoPrecontractual)));
        } else {
            $precontractual = $tipo->fase?->codigo !== 'PREPARATORIA';
        }

        return [$precontractual ? self::FASE_PRECONTRACTUAL : self::FASE_PREPARATORIA, self::OTROS];
    }

    private function primeraEntradaMacro(Proceso $proceso, string $macro): ?string
    {
        $momento = DB::table('historial_estados_proceso as h')
            ->join('estados_macro as m', 'm.id', '=', 'h.estado_macro_id')
            ->where('h.proceso_id', $proceso->id)->where('m.codigo', $macro)
            ->min('h.created_at');

        return $momento ? (string) $momento : null;
    }

    /**
     * Estructura para el formulario: por fase, sus carpetas (en orden) con las opciones de cada una. Las carpetas "sin carpeta"
     * (raiz de la fase) se muestran como "Documentos de la fase".
     *
     * @return array<int, array{fase: string, carpetas: array<int, array{campo: string, titulo: string, opciones: array<string, string>}>}>
     */
    public function estructura(Proceso $proceso, ?User $usuario = null): array
    {
        return $this->agrupar($this->opciones($proceso, $usuario));
    }

    /** @param Collection<string, array<string, mixed>> $opciones */
    private function agrupar(Collection $opciones): array
    {
        $fases = [];
        $n = 0;
        foreach ($opciones->groupBy('fase') as $fase => $deFase) {
            $carpetas = [];
            foreach ($deFase->groupBy(fn ($o) => $o['carpeta'] ?? '') as $carpeta => $deCarpeta) {
                $carpetas[] = [
                    'campo' => 'carpeta_'.$n++,
                    'titulo' => $carpeta === '' ? 'Documentos de la fase' : $carpeta,
                    'opciones' => $deCarpeta->pluck('etiqueta', 'clave')->all(),
                ];
            }
            $fases[] = ['fase' => $fase, 'carpetas' => $carpetas];
        }

        return $fases;
    }

    /** @return array<int, string> claves marcadas por defecto */
    public function marcadasPorDefecto(Proceso $proceso, ?User $usuario = null): array
    {
        return $this->opciones($proceso, $usuario)->where('marcado', true)->keys()->all();
    }

    /**
     * Arma el zip con los elementos elegidos.
     *
     * @param  array<int, string>  $claves
     * @return array{0: string, 1: string} [ruta del zip temporal, nombre de descarga]
     */
    public function generar(Proceso $proceso, User $usuario, array $claves): array
    {
        if (! $this->puedeGenerar($proceso, $usuario)) {
            throw new DomainException('No puede generar el expediente de publicación en este momento.');
        }

        $disponibles = $this->opciones($proceso, $usuario);
        $claves = array_values(array_filter($claves, fn ($c) => $disponibles->has($c)));
        if ($claves === []) {
            throw new DomainException('Seleccione al menos un documento para el expediente.');
        }

        return $this->construirZip($proceso, $usuario, $disponibles, $claves, 'expediente.publicacion_generado', 'Expediente_Publicacion_');
    }

    /** @return array{0: string, 1: string} */
    private function construirZip(Proceso $proceso, User $usuario, Collection $disponibles, array $claves, string $evento, string $prefijo): array
    {
        $ruta = tempnam(sys_get_temp_dir(), 'expediente_');
        $zip = new ZipArchive;
        if ($zip->open($ruta, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new DomainException('No se pudo crear el archivo zip.');
        }

        $temporales = [];
        $usados = [];
        try {
            foreach ($disponibles->keys()->intersect($claves) as $clave) {
                $opcion = $disponibles[$clave];
                $directorio = $opcion['fase'].($opcion['carpeta'] ? '/'.$opcion['carpeta'] : '');

                if ($clave === 'ofertas') {
                    // mismas carpetas que "Descargar ofertas (ZIP)", dentro de la carpeta 09
                    $this->ofertas->agregarOfertasAlZip($zip, $proceso, $directorio.'/Ofertas', $temporales, $usados);

                    continue;
                }

                if ($clave === 'reporte_entregas') {
                    $local = $this->reporteEntregas->generar((int) $proceso->id);
                    $temporales[] = $local;
                    $nombreZip = $this->nombreUnico($directorio.'/Reporte_de_entregas_y_visitas_in_situ.xlsx', $usados);
                    $usados[] = $nombreZip;
                    $zip->addFile($local, $nombreZip);

                    continue;
                }

                [$contenido, $nombre, $temporal] = match (true) {
                    str_starts_with($clave, 'fijo_') => $this->documentoFijo((int) substr($clave, 5), $proceso),
                    default => $this->documentoDelProceso((int) substr($clave, 4), $proceso, (bool) $opcion['tipo_en_nombre']),
                };
                if ($temporal) {
                    $temporales[] = $contenido;
                }

                $nombreZip = $this->nombreUnico($directorio.'/'.$nombre, $usados);
                $usados[] = $nombreZip;
                $zip->addFile($contenido, $nombreZip);
            }
            $zip->close();
        } catch (\Throwable $e) {
            @$zip->close();
            @unlink($ruta);
            throw $e;
        } finally {
            // addFile lee el archivo al cerrar el zip: los temporales se borran despues.
            foreach ($temporales as $t) {
                @unlink($t);
            }
        }

        DB::table('auditoria')->insert([
            'user_id' => $usuario->id,
            'evento' => $evento,
            'entidad' => 'procesos',
            'entidad_id' => $proceso->id,
            'valores_nuevos' => json_encode(['elementos' => $claves]),
            'ip' => request()->ip(),
        ]);

        $codigo = $proceso->codigo ? preg_replace('/[^A-Za-z0-9_-]/', '', $proceso->codigo) : 'proceso_'.$proceso->id;

        return [$ruta, "{$prefijo}{$codigo}.zip"];
    }

    /** @return array{0: string, 1: string, 2: bool} [ruta local, nombre, temporal] */
    private function documentoDelProceso(int $id, Proceso $proceso, bool $tipoEnNombre): array
    {
        $doc = Documento::query()->where('proceso_id', $proceso->id)->with(['tipoDocumento', 'estadoDocumento', 'versionActual.archivo'])->findOrFail($id);

        $archivo = $doc->estadoDocumento->codigo === 'LEGALIZADO' ? $doc->legalizacionVigente()?->archivo : null;
        $archivo ??= $doc->versionActual->archivo;

        $disco = Storage::disk($archivo->disco);
        if (! $disco->exists($archivo->ruta)) {
            throw new DomainException("El archivo de \"{$doc->tipoDocumento->nombre}\" ya no está disponible.");
        }

        $local = tempnam(sys_get_temp_dir(), 'exp_');
        file_put_contents($local, $disco->get($archivo->ruta));

        $conTitulo = $doc->titulo && $doc->titulo !== $doc->tipoDocumento->nombre && $doc->titulo !== $doc->tipoDocumento->codigo;
        // En una carpeta de un solo tipo basta el nombre del archivo cargado; si mezcla tipos (o va suelto), se antepone el tipo.
        $base = Str::slug(! $tipoEnNombre && $conTitulo ? $doc->titulo : $doc->tipoDocumento->nombre.($conTitulo ? '_'.$doc->titulo : ''), '_');
        $base = $base !== '' ? $base : Str::slug($doc->tipoDocumento->nombre, '_');

        return [$local, Str::limit($base, 120, '').'.'.$archivo->extension, true];
    }

    /** @return array{0: string, 1: string, 2: bool} [ruta local, nombre, temporal] */
    private function documentoFijo(int $id, Proceso $proceso): array
    {
        $fijo = \App\Models\DocumentoFijo::query()->where('tipo_proceso_id', $proceso->tipo_proceso_id)->with('archivo')->findOrFail($id);
        [$ruta, $nombre] = $this->fijos->archivoParaProceso($fijo, $proceso);

        // La copia local es siempre un temporal propio de este zip.
        return [$ruta, $nombre, true];
    }

    /** Nombre unico dentro del zip conservando la carpeta (los repetidos reciben un sufijo _2, _3...). */
    private function nombreUnico(string $nombre, array $usados): string
    {
        if (! in_array($nombre, $usados, true)) {
            return $nombre;
        }
        $info = pathinfo($nombre);
        $carpeta = ($info['dirname'] ?? '.') === '.' ? '' : $info['dirname'].'/';
        $extension = isset($info['extension']) ? '.'.$info['extension'] : '';

        for ($n = 2; ; $n++) {
            $candidato = $carpeta.$info['filename'].'_'.$n.$extension;
            if (! in_array($candidato, $usados, true)) {
                return $candidato;
            }
        }
    }
}
