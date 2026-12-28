<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Models\User;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * "Remitir Informe": el usuario de la Comision Tecnica del proceso elige el tipo de informe y carga un PDF por
 * cada documento. La BD exige los documentos legalizados segun la transicion:
 *  - Devolucion de expediente (-> Para reapertura): memorando de remision + informe de devolucion + validacion de firmas.
 *  - Seleccion de proveedor (-> Aprobado): memorando de remision + informe + validacion de firmas.
 * Al terminar, el usuario de la comision sigue activo y asignado solo para consultar (ver ServicioDocumento).
 */
class ServicioInformeComision
{
    public const DEVOLUCION = 'devolucion';

    public const SELECCION = 'seleccion';

    /** Documentos de cada informe: campo del formulario => [codigo de tipo, etiqueta]. */
    public const DOCUMENTOS = [
        self::DEVOLUCION => [
            'memorando' => ['MEMORANDO_REMISION_INFORME', 'Memorando de remisión de informe'],
            'informe' => ['INFORME_RECOMENDACION_DEVOLUCION', 'Informe de Recomendación de Devolución de Expediente'],
            'firmas' => ['VALIDACION_FIRMAS_INFORME', 'Validación de firmas'],
        ],
        self::SELECCION => [
            'memorando' => ['MEMORANDO_REMISION_INFORME', 'Memorando de remisión de informe'],
            'informe' => ['INFORME_SELECCION_PROVEEDOR', 'Informe de Recomendación de Selección de Proveedor'],
            'firmas' => ['VALIDACION_FIRMAS_INFORME', 'Validación de firmas'],
        ],
    ];

    /** Infima cuantia: el analista remite el estudio de mercado con su memorando de remision (en devolucion y en seleccion). */
    public const DOCUMENTOS_INFIMA = [
        self::DEVOLUCION => [
            'memorando' => ['MEMORANDO_REMISION_INFORME', 'Memorando de remisión de informe'],
            'informe' => ['INFORME_RECOMENDACION_DEVOLUCION', 'Estudio de mercado (informe de devolución de expediente)'],
            'firmas' => ['VALIDACION_FIRMAS_INFORME', 'Validación de firmas'],
        ],
        self::SELECCION => [
            'memorando' => ['MEMORANDO_REMISION_INFORME', 'Memorando de remisión de informe'],
            'informe' => ['ESTUDIO_MERCADO_SELECCION', 'Estudio de mercado (informe de selección de proveedor)'],
            'firmas' => ['VALIDACION_FIRMAS_INFORME', 'Validación de firmas'],
        ],
    ];

    /** @return array<string, array{0: string, 1: string}> documentos del informe segun el tipo de proceso */
    public function documentosDe(Proceso $proceso, string $tipoInforme): array
    {
        $tabla = $proceso->esInfimaCuantia() ? self::DOCUMENTOS_INFIMA : self::DOCUMENTOS;

        return $tabla[$tipoInforme] ?? [];
    }

    public const TRANSICIONES = [
        self::DEVOLUCION => 'remitir_informe_devolucion',
        self::SELECCION => 'remitir_informe_seleccion',
    ];

    public function __construct(
        private readonly ServicioProceso $procesos,
        private readonly ServicioDocumento $documentos,
    ) {}

    public function puedeRemitir(Proceso $proceso, User $usuario): bool
    {
        // Infima cuantia: lo remite el analista de Compras asignado, desde «En estudio de mercado»
        if ($proceso->esInfimaCuantia()) {
            return $usuario->activo
                && $proceso->estadoProceso?->codigo === 'ESTUDIO_MERCADO'
                && $usuario->tienePermiso('procesos.remitir_estudio_mercado')
                && $usuario->tienePermiso('documentos.registrar_legalizado')
                && $this->procesos->estaAsignado($proceso, $usuario);
        }

        return $usuario->activo
            && $proceso->estadoProceso?->codigo === 'EN_COMISION'
            && $usuario->tienePermiso('procesos.remitir_informe')
            && $usuario->tienePermiso('documentos.registrar_legalizado')
            && $this->procesos->estaAsignado($proceso, $usuario);
    }

    /**
     * @param  array<string, array{0: string, 1: string}>  $archivos  campo => [ruta temporal, nombre original]
     * @param  array<int, array{0: string, 1: string}>  $otros  "Otros documentos" opcionales: lista de [ruta temporal, nombre original]
     * @param  int|null  $ofertaGanadoraId  obligatoria en el informe de seleccion: oferta de este ciclo elegida como ganadora
     * @param  string|null  $razonDevolucion  obligatoria en el informe de devolucion: detalle de por que se devuelve el expediente
     */
    public function remitir(Proceso $proceso, User $usuario, string $tipoInforme, array $archivos, array $otros = [], ?int $ofertaGanadoraId = null, ?string $razonDevolucion = null): void
    {
        $otros = array_values(array_filter($otros, fn ($a) => ! empty($a[0])));
        $temporales = collect($archivos)->map(fn ($a) => $a[0] ?? '')->merge(array_column($otros, 0))->filter()->values()->all();

        try {
            if (! $this->puedeRemitir($proceso, $usuario)) {
                throw new DomainException('No puede remitir el informe en este momento.');
            }
            $definicion = $this->documentosDe($proceso, $tipoInforme) ?: throw new DomainException('Seleccione el tipo de informe.');
            foreach ($definicion as $campo => [$codigo, $etiqueta]) {
                if (empty($archivos[$campo][0])) {
                    throw new DomainException("Cargue el documento: {$etiqueta} (PDF).");
                }
            }
            $razon = trim((string) $razonDevolucion);
            if ($tipoInforme === self::DEVOLUCION && $razon === '') {
                throw new DomainException('Detalle la razón por la que se devuelve el expediente.');
            }
            $tipos = [];
            foreach ($definicion as $campo => [$codigo]) {
                $tipos[$campo] = TipoDocumento::where('codigo', $codigo)->where('activo', true)->first()
                    ?? throw new DomainException("El tipo de documento {$codigo} no está disponible.");
            }

            $ofertas = collect();
            if ($tipoInforme === self::SELECCION) {
                $ofertas = $proceso->ofertas()->get();
                if (! $ofertaGanadoraId) {
                    throw new DomainException('Elija la oferta seleccionada.');
                }
                if (! $ofertas->contains('id', $ofertaGanadoraId)) {
                    throw new DomainException('La oferta seleccionada no pertenece a las ofertas de este proceso.');
                }
            }

            $tipoOtros = $otros === [] ? null : (TipoDocumento::where('codigo', 'OTROS')->where('activo', true)->first()
                ?? throw new DomainException('El tipo de documento Otros no está disponible.'));

            DB::transaction(function () use ($proceso, $usuario, $tipoInforme, $definicion, $archivos, $tipos, $otros, $tipoOtros, $ofertas, $ofertaGanadoraId, $razon) {
                $registrados = [];
                foreach ($definicion as $campo => [$codigo]) {
                    $registrados[$campo] = $this->documentos->registrarLegalizadoDirecto(
                        $proceso, $tipos[$campo], null, $archivos[$campo][0], $archivos[$campo][1] ?? basename($archivos[$campo][0]), $usuario, 'registrar_legalizado'
                    );
                }

                foreach ($otros as [$ruta, $nombre]) {
                    $nombre = $nombre ?: basename($ruta);
                    $this->documentos->registrarLegalizadoDirecto(
                        $proceso, $tipoOtros, pathinfo($nombre, PATHINFO_FILENAME), $ruta, $nombre, $usuario, 'registrar_legalizado'
                    );
                }

                $motivo = null;
                if ($tipoInforme === self::DEVOLUCION) {
                    $motivo = $razon;   // razón que detalla la Comisión Técnica (se muestra como motivo de la devolución)
                    DB::table('devoluciones')->insert([
                        'proceso_id' => $proceso->id,
                        'documento_id' => $registrados['informe']->id,
                        'motivo' => $motivo,
                        'reapertura_permitida' => true,
                        'user_id' => $usuario->id,
                    ]);
                }

                // la ganadora queda SELECCIONADA y las demas NO_SELECCIONABLE (con historial); luego no se puede cambiar
                foreach ($ofertas as $oferta) {
                    $gana = (int) $oferta->id === $ofertaGanadoraId;
                    DB::select('select aplicar_transicion_oferta(?, ?, ?, ?)', [
                        $oferta->id, $gana ? 'seleccionar_ganadora' : 'no_seleccionada', $usuario->id,
                        $gana ? ($proceso->esInfimaCuantia() ? 'Oferta seleccionada según el estudio de mercado' : 'Oferta seleccionada según el informe de la Comisión Técnica') : null,
                    ]);
                }

                DB::table('auditoria')->insert([
                    'user_id' => $usuario->id,
                    'evento' => 'proceso.informe_comision_remitido',
                    'entidad' => 'procesos',
                    'entidad_id' => $proceso->id,
                    'valores_nuevos' => json_encode(['tipo' => $tipoInforme, 'documentos' => array_column($definicion, 0), 'otros' => count($otros), 'oferta_ganadora_id' => $ofertaGanadoraId, 'razon_devolucion' => $tipoInforme === self::DEVOLUCION ? $razon : null]),
                ]);

                DB::select('select aplicar_transicion_proceso(?, ?, ?, ?)', [$proceso->id, self::TRANSICIONES[$tipoInforme], $usuario->id, $motivo]);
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
     * Opciones del combo: todas las ofertas del ciclo actual como "Publicación N — Razón social — RUC — $ total".
     *
     * @return array<int, string>
     */
    public function opcionesOfertaGanadora(Proceso $proceso): array
    {
        return app(ServicioOferta::class)->resumen($proceso)
            ->sortBy([['publicacion', 'asc'], ['razon_social', 'asc']])
            ->mapWithKeys(fn ($o) => [$o['id'] => $this->textoOferta($o)])
            ->all();
    }

    /** "Publicación N.° N | Razón social — RUC | Total: $ total" */
    public function textoOferta(array $o): string
    {
        return 'Publicación N.° '.$o['publicacion'].' | '.$o['razon_social'].' — '.$o['identificacion']
            .' | Total: $ '.number_format($o['total'], 2, '.', ',');
    }

    /** La oferta seleccionada solo la ven Compras y la comision (no la unidad requirente). */
    public function ofertaGanadora(Proceso $proceso): ?array
    {
        $id = DB::table('ofertas as o')->join('estados_oferta as e', 'e.id', '=', 'o.estado_oferta_id')
            ->where('o.proceso_id', $proceso->id)->whereNull('o.deleted_at')->where('e.resultado', 'favorable')->value('o.id');

        return $id ? (app(ServicioOferta::class)->resumen($proceso)->firstWhere('id', $id)) : null;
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
