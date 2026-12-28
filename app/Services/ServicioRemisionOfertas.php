<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\Rol;
use App\Models\TipoDocumento;
use App\Models\TransicionProceso;
use App\Models\User;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Antes de remitir a la comision el analista asignado hace dos pasos:
 *  1. "Solicitar designacion de comision" (Publicado -> En designacion de comision): registra el Memorando de solicitud
 *     de la designacion de la comision (PDF legalizado).
 *  2. "Remitir ofertas" (En designacion de comision -> En comision tecnica): registra el Memorando de designacion de la
 *     comision (PDF legalizado; varios solo si la designacion sugerida es Comision + Financiero + Juridico) y el Acta de
 *     Constancia de Recepcion de Proformas (PDF legalizado, obligatoria).
 * La Necesidad de Contratacion Finalizada ya se cargo por publicacion al registrar las ofertas (ServicioOferta).
 * La BD exige los documentos legalizados y que la decision del flujo sea "remitir".
 *
 * Tambien calcula que designacion corresponde (Servidor Afin, Comision Tecnica o Comision + Financiero + Juridico)
 * segun el mayor monto total entre las ofertas recibidas, para mostrarla como aviso informativo a Compras.
 */
class ServicioRemisionOfertas
{
    public const TIPO_NECESIDAD = 'NECESIDAD_CONTRATACION_FINALIZADA';

    public const TIPO_MEMO_SOLICITUD = 'MEMORANDO_SOLICITUD_DESIGNACION_COMISION';

    public const TIPO_MEMO_DESIGNACION = 'MEMORANDO_DESIGNACION_COMISION';

    /** Acta de Constancia de Recepcion de Proformas (PDF legalizado; se descarga generada desde ServicioActaProformas). */
    public const TIPO_ACTA_PROFORMAS = 'ACTA_RECEPCION_PROFORMAS';

    /** Texto informativo por tipo de designacion (codigo de tipos_designacion). */
    public const MENSAJES_DESIGNACION = [
        'DELEGADO' => 'Servidor Afín',
        'COMISION' => 'Comisión Técnica',
        'COMISION_FINANCIERO_JURIDICO' => 'Comisión Técnica + Financiero + Jurídico',
    ];

    public const TRANSICION = 'remitir_ofertas';

    public const TRANSICION_SOLICITUD = 'solicitar_designacion_comision';

    /** Dominio de los usuarios que se crean para la Comision Tecnica de cada proceso. */
    public const DOMINIO_COMISION = '@ailep.com';

    public function __construct(
        private readonly ServicioProceso $procesos,
        private readonly ServicioDocumento $documentos,
        private readonly ServicioOferta $ofertas,
    ) {}

    /** Paso 1: el analista asignado registra el Memorando de solicitud de la designacion de la comision (Publicado -> En designacion de comision). */
    public function puedeSolicitarDesignacion(Proceso $proceso, User $usuario): bool
    {
        return $this->transicion($proceso, $usuario, self::TRANSICION_SOLICITUD) !== null
            && $usuario->tienePermiso('documentos.registrar_legalizado')
            && $this->procesos->estaAsignado($proceso, $usuario)
            && $this->ofertas->puedeRemitir($proceso);
    }

    /** Paso 2: con la designacion solicitada, el analista asignado remite las ofertas a la comision. */
    public function puedeRemitir(Proceso $proceso, User $usuario): bool
    {
        return $this->transicion($proceso, $usuario) !== null
            && $usuario->tienePermiso('documentos.registrar_legalizado')
            && $this->procesos->estaAsignado($proceso, $usuario)
            && $this->ofertas->puedeRemitir($proceso);
    }

    /** Solo cuando la designacion sugerida incluye Financiero y Juridico se admiten varios memorandos de designacion. */
    public function admiteVariosMemorandosDesignacion(Proceso $proceso): bool
    {
        return ($this->designacionSugerida($proceso)['codigo'] ?? null) === 'COMISION_FINANCIERO_JURIDICO';
    }

    private function transicion(Proceso $proceso, User $usuario, string $codigo = self::TRANSICION): ?TransicionProceso
    {
        return $this->procesos->transicionesDisponibles($proceso, $usuario)->firstWhere('codigo', $codigo);
    }

    /**
     * Designacion que corresponde segun el mayor monto total entre las ofertas recibidas del ciclo actual.
     *
     * @return array{monto: float, codigo: string, nombre: string}|null null si aun no hay ofertas
     */
    public function designacionSugerida(Proceso $proceso): ?array
    {
        $monto = DB::table('v_ofertas_totales as t')
            ->join('publicaciones as pu', 'pu.id', '=', 't.publicacion_id')
            ->where('t.proceso_id', $proceso->id)
            ->where('pu.ciclo', $proceso->ciclo)
            ->max('t.total');

        if ($monto === null) {
            return null;
        }

        $tipo = DB::selectOne('SELECT td.codigo FROM tipos_designacion td WHERE td.id = tipo_designacion_sugerido(?)', [$monto]);
        if (! $tipo || ! isset(self::MENSAJES_DESIGNACION[$tipo->codigo])) {
            return null;
        }

        return ['monto' => (float) $monto, 'codigo' => $tipo->codigo, 'nombre' => self::MENSAJES_DESIGNACION[$tipo->codigo]];
    }

    /**
     * El aviso "Designacion sugerida" se muestra solo cuando corresponde "Solicitar designacion de comision":
     * proceso Publicado, ofertas registradas y decision "remitir". No antes (faltan ofertas o publicaciones) ni despues.
     */
    public function puedeVerAviso(Proceso $proceso, User $usuario): bool
    {
        return $proceso->estadoProceso?->codigo === 'PUBLICADO'
            && ! $proceso->esInfimaCuantia()
            && ($usuario->tieneRol('COMPRAS_JEFE') || $usuario->tieneRol('COMPRAS_ANALISTA'))
            && $this->ofertas->ofertasRegistradas($proceso)
            && $this->ofertas->puedeRemitir($proceso);
    }

    /**
     * Paso 1: registra el Memorando de solicitud de la designacion de la comision y pasa a "En designacion de comision".
     *
     * @param  array{0: string, 1: string}  $memoSolicitud  [ruta temporal, nombre original]
     */
    public function solicitarDesignacion(Proceso $proceso, User $usuario, array $memoSolicitud): void
    {
        $temporales = [$memoSolicitud[0] ?? ''];

        try {
            if ($proceso->esInfimaCuantia()) {
                throw new DomainException('En ínfima cuantía no hay comisión: remita el proceso a estudio de mercado.');
            }
            if (! $this->puedeSolicitarDesignacion($proceso, $usuario)) {
                throw new DomainException('No puede solicitar la designación de la comisión en este momento.');
            }
            if (empty($memoSolicitud[0])) {
                throw new DomainException('Cargue el Memorando de Solicitud de la Designación de la Comisión (PDF).');
            }

            $transicion = $this->transicion($proceso, $usuario, self::TRANSICION_SOLICITUD);
            $tipo = $this->tipo(self::TIPO_MEMO_SOLICITUD);

            DB::transaction(function () use ($proceso, $usuario, $transicion, $tipo, $memoSolicitud) {
                $this->documentos->registrarLegalizadoDirecto($proceso, $tipo, null, $memoSolicitud[0], $memoSolicitud[1] ?? basename($memoSolicitud[0]), $usuario, 'registrar_legalizado');

                DB::table('auditoria')->insert([
                    'user_id' => $usuario->id,
                    'evento' => 'proceso.designacion_comision_solicitada',
                    'entidad' => 'procesos',
                    'entidad_id' => $proceso->id,
                    'valores_nuevos' => json_encode(['documentos' => [self::TIPO_MEMO_SOLICITUD]]),
                ]);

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

    /**
     * Infima cuantia (sin comision): el analista asignado registra el Acta de Constancia de Recepcion de Proformas legalizada
     * y el proceso pasa a «En estudio de mercado» (Publicado -> En estudio de mercado). La Necesidad finalizada ya esta cargada.
     *
     * @param  array{0?: string, 1?: string}  $acta  [ruta temporal, nombre original]
     */
    public function remitirAEstudioMercado(Proceso $proceso, User $usuario, array $acta): void
    {
        $temporales = [$acta[0] ?? ''];

        try {
            if (! $proceso->esInfimaCuantia() || ! $this->puedeSolicitarDesignacion($proceso, $usuario)) {
                throw new DomainException('No puede remitir el proceso a estudio de mercado en este momento.');
            }
            if (empty($acta[0])) {
                throw new DomainException('Cargue el Acta de Constancia de Recepción de Proformas (PDF legalizado).');
            }

            $transicion = $this->transicion($proceso, $usuario, self::TRANSICION_SOLICITUD);
            $tipoActa = $this->tipo(self::TIPO_ACTA_PROFORMAS);

            DB::transaction(function () use ($proceso, $usuario, $transicion, $tipoActa, $acta) {
                $this->documentos->registrarLegalizadoDirecto($proceso, $tipoActa, null, $acta[0], $acta[1] ?? basename($acta[0]), $usuario, 'registrar_legalizado');

                DB::table('auditoria')->insert([
                    'user_id' => $usuario->id,
                    'evento' => 'proceso.remitido_estudio_mercado',
                    'entidad' => 'procesos',
                    'entidad_id' => $proceso->id,
                    'valores_nuevos' => json_encode(['documentos' => [self::TIPO_ACTA_PROFORMAS]]),
                ]);

                // La BD comprueba la decision del flujo y que la Necesidad finalizada y el acta esten legalizadas.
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

    /**
     * Paso 2: registra el Memorando de designacion de la comision y remite las ofertas a la Comision Tecnica.
     *
     * @param  array  $memoDesignacion  un par [ruta temporal, nombre original] o, solo si la designacion sugerida es
     *                                  Comision + Financiero + Juridico, una lista de pares
     * @return array{usuario: string, nombre: string, clave: string} credenciales de la Comision Tecnica (la clave se muestra una sola vez)
     */
    /**
     * @param  array{0?: string, 1?: string}  $acta  Acta de Constancia de Recepcion de Proformas: [ruta temporal, nombre original]
     */
    public function remitir(Proceso $proceso, User $usuario, array $memoDesignacion, array $acta = []): array
    {
        $memorandos = isset($memoDesignacion[0]) && is_string($memoDesignacion[0])
            ? [$memoDesignacion]
            : array_values(array_filter($memoDesignacion, fn ($m) => ! empty($m[0])));
        $temporales = array_merge(array_column($memorandos, 0), [$acta[0] ?? '']);

        try {
            if (! $this->puedeRemitir($proceso, $usuario)) {
                throw new DomainException('No puede remitir las ofertas en este momento.');
            }
            if ($memorandos === []) {
                throw new DomainException('Cargue el Memorando de Designación de la Comisión (PDF).');
            }
            if (count($memorandos) > 1 && ! $this->admiteVariosMemorandosDesignacion($proceso)) {
                throw new DomainException('Solo se admiten varios Memorandos de Designación cuando la designación es Comisión Técnica + Financiero + Jurídico.');
            }
            if (empty($acta[0])) {
                throw new DomainException('Cargue el Acta de Constancia de Recepción de Proformas (PDF legalizado).');
            }

            $transicion = $this->transicion($proceso, $usuario);
            $tipo = $this->tipo(self::TIPO_MEMO_DESIGNACION);
            $tipoActa = $this->tipo(self::TIPO_ACTA_PROFORMAS);

            $credenciales = null;
            DB::transaction(function () use ($proceso, $usuario, $transicion, $tipo, $tipoActa, $memorandos, $acta, &$credenciales) {
                foreach ($memorandos as $archivo) {
                    $this->documentos->registrarLegalizadoDirecto($proceso, $tipo, null, $archivo[0], $archivo[1] ?? basename($archivo[0]), $usuario, 'registrar_legalizado');
                }

                $this->documentos->registrarLegalizadoDirecto($proceso, $tipoActa, null, $acta[0], $acta[1] ?? basename($acta[0]), $usuario, 'registrar_legalizado');

                DB::table('auditoria')->insert([
                    'user_id' => $usuario->id,
                    'evento' => 'proceso.ofertas_remitidas',
                    'entidad' => 'procesos',
                    'entidad_id' => $proceso->id,
                    'valores_nuevos' => json_encode(['documentos' => [self::TIPO_MEMO_DESIGNACION, self::TIPO_ACTA_PROFORMAS], 'memorandos' => count($memorandos)]),
                ]);

                // La BD comprueba la decision del flujo y que los documentos esten legalizados.
                $this->procesos->aplicarTransicion($proceso, $transicion, $usuario);

                $credenciales = $this->crearUsuarioComision($proceso, $usuario);
            });

            return $credenciales;
        } catch (QueryException $e) {
            $this->limpiar($temporales);
            throw new DomainException($this->mensajeDeBase($e), 0, $e);
        } catch (Throwable $e) {
            $this->limpiar($temporales);
            throw $e;
        }
    }

    /**
     * Crea (o reactiva, si el proceso vuelve a remitirse tras una devolucion) el usuario de la Comision Tecnica
     * del proceso, con la clave generada (no se le obliga a cambiarla), y lo asigna al proceso. La clave solo se devuelve aqui.
     */
    private function crearUsuarioComision(Proceso $proceso, User $analista): array
    {
        $referencia = $proceso->codigo ?: 'proceso-'.$proceso->id;
        $correo = $this->correoComision($proceso, $referencia);
        $clave = Str::before($correo, '@'); // la clave generada es el mismo usuario (p. ej. comision.001)
        $nombre = 'Comisión Técnica '.$referencia;

        $comision = User::where('email', $correo)->first() ?? new User(['email' => $correo]);
        $comision->fill(['name' => $nombre, 'activo' => true, 'debe_cambiar_clave' => false]);
        $comision->password = $clave; // el modelo lo cifra
        $comision->save();

        $rol = Rol::where('codigo', 'COMISION_TECNICA')->firstOrFail();
        DB::table('usuario_rol')->updateOrInsert(['user_id' => $comision->id, 'rol_id' => $rol->id], []);
        $comision->olvidarPermisos();

        DB::table('asignaciones_proceso')->where('proceso_id', $proceso->id)->where('user_id', $comision->id)->where('activo', true)
            ->update(['activo' => false, 'fecha_fin' => now(), 'updated_at' => now()]);
        DB::table('asignaciones_proceso')->insert([
            'proceso_id' => $proceso->id,
            'user_id' => $comision->id,
            'rol_id' => $rol->id,
            'fase_id' => DB::table('fases')->where('codigo', 'PRECONTRACTUAL')->value('id'),
            'etapa_id' => DB::table('etapas')->where('codigo', 'EVALUACION')->value('id'),
            'asignado_por' => $analista->id,
        ]);

        DB::table('auditoria')->insert([
            'user_id' => $analista->id,
            'evento' => 'proceso.usuario_comision_creado',
            'entidad' => 'procesos',
            'entidad_id' => $proceso->id,
            'valores_nuevos' => json_encode(['usuario' => $correo]),
        ]);

        return ['usuario' => $correo, 'nombre' => $nombre, 'clave' => $clave];
    }

    /**
     * comision.<anio>.<numero del proceso>@ailep.com (p. ej. PE-AILEP-2026-001 -> comision.2026.001@ailep.com). Si ese correo ya es de
     * la comision de otro proceso (mismo anio y numero con otro tipo de proceso) se usa el codigo completo.
     */
    private function correoComision(Proceso $proceso, string $referencia): string
    {
        $partes = explode('-', $referencia);
        $numero = Str::slug((string) end($partes));
        $anio = count($partes) >= 2 ? Str::slug($partes[count($partes) - 2]) : '';

        $candidatos = $anio !== '' ? ['comision.'.$anio.'.'.$numero] : [];
        $candidatos[] = 'comision.'.Str::slug($referencia);

        foreach ($candidatos as $local) {
            $correo = $local.self::DOMINIO_COMISION;
            $existente = User::where('email', $correo)->first();
            $deOtroProceso = $existente && DB::table('asignaciones_proceso')->where('user_id', $existente->id)->where('proceso_id', '<>', $proceso->id)->exists();
            if (! $deOtroProceso) {
                return $correo;
            }
        }

        return 'comision.'.Str::slug($referencia).'.'.$proceso->id.self::DOMINIO_COMISION;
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
