<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Models\User;
use DateTimeInterface;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Reader as LectorXlsx;
use OpenSpout\Writer\XLSX\Writer as EscritorXlsx;
use Throwable;

/**
 * Carga masiva que actualiza el estado y los datos de las entregas (establecimiento + parcial) de la distribucion, tomando
 * como base el distributivo inicial. Cada etapa tiene su Excel y su PDF legalizado (el Excel actualiza los registros; el PDF
 * queda como respaldo documental en el expediente):
 *   orden de distribucion: Por recibir -> En transito (lote, fecha de entrega y fecha de vencimiento del lote; PDF legalizado obligatorio).
 *   (En transito -> Entregado ya no se carga: lo hace solo el sistema el dia de la fecha de entrega, a las 12:00.)
 *   acta de liberacion: Entregado -> Liberado (las filas listadas son las liberadas; una o varias actas PDF legalizadas obligatorias).
 *
 * Reglas: el archivo se valida COMPLETO antes de guardar nada. Columnas fijas obligatorias: CUM/CUDIM, DESCRIPCION, MED/DM,
 * UNICODIGO, ESTABLECIMIENTO, PROVINCIA, CANTON, PARROQUIA, NIVEL, TIPO_ENTIDAD y CANTIDAD REQUERIDA (mas PARCIAL, que puede
 * faltar si el establecimiento tiene una sola entrega). CUM, UNICODIGO y CANTIDAD REQUERIDA deben coincidir exactamente con
 * el distributivo (si no, se rechaza todo); las demas columnas descriptivas solo generan advertencias. Las filas sin datos de
 * la etapa o cuya entrega no esta en el estado anterior se saltan sin error y conservan su estado (se avisa de los pendientes).
 */
class ServicioCargaEntregas
{
    public const ETAPA_ORDEN = 'orden';

    public const ETAPA_LIBERACION = 'liberacion';

    public const MAX_ERRORES = 20;

    public const MAX_MENSAJES = 10;

    private const FILAS_BUSQUEDA_ENCABEZADO = 15;

    private const ETAPAS = [
        self::ETAPA_ORDEN => [
            'nombre' => 'Orden de distribución',
            'desde' => 'POR_RECIBIR',
            'hacia' => 'EN_TRANSITO',
            'tipo' => 'ORDEN_DISTRIBUCION',
            'campos' => ['lote' => 'LOTE', 'fecha_entrega' => 'FECHA DE ENTREGA', 'fecha_vencimiento_lote' => 'FECHA DE VENCIMIENTO DEL LOTE'],
            'estado_desde' => 'Por recibir',
            'estado_hacia' => 'En tránsito',
            'pdf_obligatorio' => true,
            'pdf_etiqueta' => 'Orden de distribución legalizada (PDF)',
            'descripcion' => 'El Excel actualiza lote(s), fecha de entrega y fecha de vencimiento/expiración, y deja las entregas «En tránsito». Admite el formato de la orden de distribución: sin columna PARCIAL, la CANTIDAD A ENTREGAR identifica el parcial; varios lotes en una celda (uno por línea, con sus fechas de elaboración y expiración); y, si vienen, bultos, valores, fecha de despacho y hora de entrega. El PDF legalizado queda como respaldo en el expediente. Opcionalmente trae FECHA VISITA IN SITU (puede ser programada, futura) y OBSERVACION VISITA IN SITU por establecimiento: registra la visita in situ aunque la fila no tenga datos de la orden. Se valida completo; si algo no cuadra no cambia nada. Cada fila indica el PARCIAL (PARCIAL 1, 2… o TOTAL para todas las entregas del establecimiento; sin columna PARCIAL se toma la entrega total). Las filas sin datos o que no estén «Por recibir» se saltan y conservan su estado.',
            'visitas' => true,
            'resultado' => 'en tránsito',
            'archivo_plantilla' => 'orden_distribucion_plantilla.xlsx',
        ],
        self::ETAPA_LIBERACION => [
            'nombre' => 'Acta de entrega-recepción en establecimiento',
            'desde' => 'ENTREGADO',
            'hacia' => 'LIBERADO',
            'tipo' => 'ACTA_LIBERACION',
            'campos' => [],
            'solo_estado' => 'LIBERADO',
            'estado_desde' => 'Entregado',
            'estado_hacia' => 'Liberado',
            'pdf_obligatorio' => true,
            'pdf_etiqueta' => 'Acta(s) de entrega-recepción legalizada(s) (PDF) — Acta de Liberación',
            'descripcion' => 'Acta de Liberación. Las entregas del Excel pasan de «Entregado» a «Liberado»; las actas PDF legalizadas (una o varias) quedan en el expediente. Cada fila indica el PARCIAL (o TOTAL). Si el Excel trae la columna ESTADO, solo se liberan las filas que digan «Liberado»; las demás conservan su estado. Las entregas que no estén «Entregado» se saltan. Se valida completo; si algo no cuadra no cambia nada.',
            'resultado' => 'liberadas',
            'archivo_plantilla' => 'liberacion_plantilla.xlsx',
        ],
    ];

    /** Columnas fijas (clave => titulos aceptados, ya normalizados) que todo Excel debe traer. */
    private const FIJAS = [
        'cum' => ['CUM/CUDIM', 'CUM / CUDIM', 'CUM', 'CUDIM'],
        'descripcion' => ['DESCRIPCION'],
        'med' => ['MED/DM', 'MED / DM'],
        'codigo' => ['UNICODIGO'],
        'establecimiento' => ['ESTABLECIMIENTO', 'ENTIDAD'],
        'provincia' => ['PROVINCIA'],
        'canton' => ['CANTON'],
        'parroquia' => ['PARROQUIA'],
        'nivel' => ['NIVEL'],
        'tipo_entidad' => ['TIPO ENTIDAD', 'TIPOLOGIA'],
        'requerida' => ['CANTIDAD REQUERIDA', 'CANTIDAD'],
    ];

    private const TITULOS_FIJAS = [
        'cum' => 'CUM/CUDIM', 'descripcion' => 'DESCRIPCIÓN', 'med' => 'MED/DM', 'codigo' => 'UNICODIGO', 'establecimiento' => 'ESTABLECIMIENTO',
        'provincia' => 'PROVINCIA', 'canton' => 'CANTON', 'parroquia' => 'PARROQUIA', 'nivel' => 'NIVEL', 'tipo_entidad' => 'TIPO_ENTIDAD',
        'requerida' => 'CANTIDAD REQUERIDA',
    ];

    private const OPCIONALES = [
        'cantidad_parcial' => ['CANTIDAD DEL PARCIAL', 'CANTIDAD PARCIAL', 'CANTIDAD A ENTREGAR', 'CANTIDAD A ENTREGAR (UNIDADES)', 'CANTIDAD A ENTREGAR UNIDADES'],
        'fecha_elaboracion' => ['FECHA ELABORACION', 'FECHA DE ELABORACION'],
        'bultos' => ['BULTOS/CAJAS', 'BULTOS CAJAS', 'BULTOS', 'CAJAS'],
        'valor_unitario' => ['VALOR UNITARIO'],
        'valor_total' => ['VALOR TOTAL'],
        'fecha_despacho' => ['FECHA DESPACHO', 'FECHA DE DESPACHO'],
        'hora_entrega' => ['HORA DE ENTREGA', 'HORA ENTREGA'],
        'estado' => ['ESTADO', 'ESTADO DE LA ENTREGA', 'ESTADO ENTREGA'],
        'parcial' => ['PARCIAL', 'NUMERO PARCIAL', 'NUMERO DE PARCIAL', 'NRO PARCIAL', 'NRO. PARCIAL', 'NO. PARCIAL'],
        'lote' => ['LOTE', 'NUMERO DE LOTE', 'NUMERO LOTE'],
        'fecha_entrega' => ['FECHA ENTREGA', 'FECHA DE ENTREGA'],
        'fecha_visita' => ['FECHA VISITA IN SITU', 'FECHA DE VISITA IN SITU', 'FECHA VISITA', 'FECHA DE VISITA'],
        'observacion_visita' => ['OBSERVACION VISITA IN SITU', 'OBSERVACION DE LA VISITA IN SITU', 'OBSERVACION VISITA'],
        'fecha_entrega_real' => ['FECHA REAL DE ENTREGA', 'FECHA REAL ENTREGA', 'FECHA ENTREGA REAL', 'FECHA DE ENTREGA REAL'],
        'fecha_vencimiento_lote' => ['FECHA VENCIMIENTO', 'FECHA DE VENCIMIENTO', 'FECHA VENCIMIENTO LOTE', 'FECHA DE VENCIMIENTO DEL LOTE', 'FECHA VENCIMIENTO DEL LOTE', 'FECHA EXPIRACION', 'FECHA DE EXPIRACION'],
    ];

    public function __construct(
        private readonly ServicioEjecucion $ejecucion,
        private readonly ServicioDistribucion $distribucion,
        private readonly ServicioVisitasInSitu $visitas,
    ) {}

    public function etapa(string $etapa): array
    {
        if ($etapa === self::ETAPA_LIBERACION && ! ServicioEstadosEntrega::liberacionHabilitada()) {
            throw new DomainException('La carga del acta de liberación no está habilitada por el momento.');
        }

        return self::ETAPAS[$etapa] ?? throw new DomainException('Etapa de carga no válida.');
    }

    public function puedeCargar(Proceso $proceso, User $usuario): bool
    {
        return $this->ejecucion->puedeRegistrar($proceso, $usuario)
            && DB::table('distribucion_parciales')->where('proceso_id', $proceso->id)->exists();
    }

    /**
     * Plantilla del Excel de la etapa con las entregas que estan en el estado anterior (para llenar lote y fechas).
     * Devuelve la ruta de un archivo temporal local.
     */
    public function plantilla(Proceso $proceso, string $etapa): string
    {
        $cfg = $this->etapa($etapa);
        $local = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';
        $escritor = new EscritorXlsx;
        $escritor->openToFile($local);
        $escritor->addRow(Row::fromValues([...array_values(self::TITULOS_FIJAS), 'PARCIAL', 'CANTIDAD DEL PARCIAL', ...array_values($cfg['campos']), ...(isset($cfg['solo_estado']) ? ['ESTADO'] : []), ...(! empty($cfg['visitas']) ? ['FECHA VISITA IN SITU', 'OBSERVACION VISITA IN SITU'] : [])]));
        $visitas = ! empty($cfg['visitas']) ? $this->visitas->establecimientos($proceso->id) : [];

        $filas = DB::table('distribucion_parciales as p')
            ->join('distribucion_lineas as l', 'l.id', '=', 'p.linea_id')
            ->join('distribuciones as d', 'd.id', '=', 'l.distribucion_id')
            ->join('proceso_items as i', 'i.id', '=', 'd.proceso_item_id')
            ->join('establecimientos as e', 'e.id', '=', 'l.establecimiento_id')
            ->where('p.proceso_id', $proceso->id)->where('p.estado', $cfg['desde'])
            ->orderBy('i.numero_linea')->orderBy('e.codigo')->orderBy('p.numero_parcial')
            ->select('e.id as establecimiento_id', 'p.lote', 'p.fecha_entrega', 'p.fecha_vencimiento_lote', 'p.fecha_entrega_real', 'i.cum', 'i.descripcion', 'e.codigo', 'e.entidad', 'e.provincia', 'e.canton', 'e.parroquia', 'e.nivel', 'e.tipologia', 'l.cantidad_requerida', 'p.numero_parcial', 'p.cantidad as cantidad_parcial')
            ->cursor();
        foreach ($filas as $f) {
            $escritor->addRow(Row::fromValues([
                $f->cum, $f->descripcion, '', $f->codigo, $f->entidad, $f->provincia, $f->canton, $f->parroquia, (int) $f->nivel, $f->tipologia,
                (int) $f->cantidad_requerida, 'PARCIAL '.(int) $f->numero_parcial, (int) $f->cantidad_parcial,
                ...array_map(fn () => '', array_keys($cfg['campos'])),
                // en la liberacion se escribe «Liberado» en las filas que corresponda; las demas conservan su estado
                ...(isset($cfg['solo_estado']) ? [ServicioEstadosEntrega::ESTADOS[$cfg['desde']]] : []),
                ...(! empty($cfg['visitas']) ? [
                    ($visitas[(int) $f->establecimiento_id]['fecha'] ?? null) ? date('d/m/Y', strtotime((string) $visitas[(int) $f->establecimiento_id]['fecha'])) : '',
                    $visitas[(int) $f->establecimiento_id]['observacion'] ?? '',
                ] : []),
            ]));
        }
        $escritor->close();

        return $local;
    }

    /**
     * Valida el Excel completo y calcula que se actualizara. No guarda nada.
     *
     * @return array{actualizar: array<int, array<string, mixed>>, omitidas: array<int, string>, advertencias: array<int, string>, pendientes: int}
     */
    public function analizar(Proceso $proceso, string $ruta, string $nombre, string $etapa): array
    {
        $cfg = $this->etapa($etapa);
        if (strtolower(pathinfo($nombre, PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new DomainException('El archivo de datos debe ser un Excel .xlsx.');
        }
        $disco = Storage::disk(ServicioDocumento::DISCO);
        if ($ruta === '' || ! $disco->exists($ruta)) {
            throw new DomainException('Cargue el Excel con los datos.');
        }

        // El lector necesita un archivo local
        $local = tempnam(sys_get_temp_dir(), 'carga').'.xlsx';
        file_put_contents($local, $disco->get($ruta));
        try {
            [$mapa, $filas] = $this->leer($local, $cfg);
        } catch (DomainException $e) {
            throw $e;
        } catch (Throwable) {
            throw new DomainException('No se pudo leer el archivo: verifique que sea un Excel .xlsx válido y no esté dañado.');
        } finally {
            @unlink($local);
        }

        $indice = $this->indiceDistribucion($proceso);
        $errores = [];
        $advertencias = [];
        $actualizar = [];
        $omitidas = [];
        $vistas = [];
        $visitas = [];

        foreach ($filas as $numero => $c) {
            $cum = $this->distribucion->normalizarCum((string) ($c[$mapa['cum']] ?? ''));
            $codigo = $this->distribucion->normalizarCodigo($c[$mapa['codigo']] ?? null);
            if (($cum === '' && $codigo === '') || ($codigo === '' && str_starts_with($this->normalizar($cum), 'TOTAL'))) {
                continue; // fila de totales u otra sin datos
            }
            if ($cum === '' || $codigo === '') {
                $errores[] = "fila {$numero}: falta ".($cum === '' ? 'el CUM/CUDIM' : 'el UNICODIGO');

                continue;
            }
            $linea = $indice[$cum.'|'.$codigo] ?? null;
            if ($linea === null) {
                $errores[] = "fila {$numero}: el CUM {$cum} con UNICODIGO {$codigo} no está en la distribución del proceso";

                continue;
            }

            $requerida = $this->entero($c[$mapa['requerida']] ?? null);
            if ($requerida !== (int) $linea['requerida']) {
                $errores[] = "fila {$numero}: la CANTIDAD REQUERIDA ({$this->texto($c[$mapa['requerida']] ?? null)}) no coincide con el distributivo ({$linea['requerida']}) del CUM {$cum} en {$codigo}";

                continue;
            }

            // visita in situ del establecimiento (solo en la orden de distribucion); se registra aunque la fila no traiga datos de la orden
            if (! empty($cfg['visitas']) && ! $this->leerVisita($c, $mapa, (int) $linea['establecimiento']->id, $codigo, $numero, $visitas, $errores)) {
                continue;
            }

            // entrega(s) a la que se refiere la fila: un parcial, o la entrega total (todos los parciales del establecimiento)
            $celdaParcial = isset($mapa['parcial']) ? trim((string) ($c[$mapa['parcial']] ?? '')) : '';
            $total = false;
            $numeroParcial = null;
            unset($porCantidad);
            if ($celdaParcial !== '') {
                if (in_array($this->normalizar($celdaParcial), ['TOTAL', 'ENTREGA TOTAL', 'ENTREGA UNICA', 'UNICA'], true)) {
                    $total = true;
                } elseif (preg_match('/(\d+)\s*$/', $celdaParcial, $m)) {
                    $numeroParcial = (int) $m[1];
                } else {
                    $errores[] = "fila {$numero}: PARCIAL «{$celdaParcial}» no es válido (use PARCIAL 1, 2… o TOTAL)";

                    continue;
                }
            } elseif (! isset($mapa['parcial']) && isset($mapa['cantidad_parcial']) && trim((string) ($c[$mapa['cantidad_parcial']] ?? '')) !== '') {
                // sin columna PARCIAL pero con CANTIDAD A ENTREGAR: el parcial se identifica por su cantidad
                $cantidadFila = $this->entero($c[$mapa['cantidad_parcial']]);
                $candidatos = [];
                foreach ($linea['parciales'] as $n => $o) {
                    if ($cantidadFila !== false && $cantidadFila !== null && $o['cantidad'] === $cantidadFila && ! isset($vistas[$o['id']])) {
                        $candidatos[$n] = $o;
                    }
                }
                if ($candidatos === []) {
                    $existentes = implode(', ', array_map(fn ($o) => number_format($o['cantidad'], 0, ',', '.'), $linea['parciales']));
                    $errores[] = "fila {$numero}: no hay un parcial de {$this->texto($c[$mapa['cantidad_parcial']])} unidades para el CUM {$cum} en {$codigo} (sus parciales son: {$existentes}). Si la entrega es otra, divida antes la distribución en parciales o indique el PARCIAL";

                    continue;
                }
                $enEstado = array_filter($candidatos, fn ($o) => $o['estado'] === $cfg['desde']);
                $numeroParcial = (int) array_key_first($enEstado !== [] ? $enEstado : $candidatos);
                $porCantidad = true;
            } elseif (! isset($mapa['parcial'])) {
                $total = true; // archivo sin columna PARCIAL ni cantidad: entrega total
            } elseif (count($linea['parciales']) === 1) {
                $numeroParcial = (int) array_key_first($linea['parciales']);
            } else {
                $errores[] = "fila {$numero}: el CUM {$cum} en {$codigo} tiene ".count($linea['parciales']).' entregas parciales: indique el PARCIAL (o TOTAL para todas)';

                continue;
            }
            if ($total) {
                $objetivos = $linea['parciales'];
                $etiqueta = count($objetivos) > 1 ? 'entrega total' : 'parcial '.array_key_first($objetivos);
            } else {
                $parcial = $linea['parciales'][$numeroParcial] ?? null;
                if ($parcial === null) {
                    $errores[] = "fila {$numero}: el CUM {$cum} en {$codigo} no tiene el parcial {$numeroParcial}";

                    continue;
                }
                $objetivos = [$numeroParcial => $parcial];
                $etiqueta = "parcial {$numeroParcial}";
            }

            // cantidad del parcial (opcional en el archivo; si viene debe coincidir)
            if (! isset($porCantidad) && isset($mapa['cantidad_parcial']) && trim((string) ($c[$mapa['cantidad_parcial']] ?? '')) !== '') {
                $esperada = $total ? (int) $linea['requerida'] : (int) $objetivos[array_key_first($objetivos)]['cantidad'];
                if ($this->entero($c[$mapa['cantidad_parcial']]) !== $esperada) {
                    $errores[] = "fila {$numero}: la CANTIDAD DEL PARCIAL ({$this->texto($c[$mapa['cantidad_parcial']])}) no coincide con el distributivo ({$esperada}) para {$etiqueta}";

                    continue;
                }
            }

            $repetida = false;
            foreach ($objetivos as $nParcial => $objetivo) {
                if (isset($vistas[$objetivo['id']])) {
                    $errores[] = "fila {$numero}: repite el CUM {$cum}, UNICODIGO {$codigo}, parcial {$nParcial} (ya está en la fila {$vistas[$objetivo['id']]})";
                    $repetida = true;

                    break;
                }
            }
            if ($repetida) {
                continue;
            }
            foreach ($objetivos as $objetivo) {
                $vistas[$objetivo['id']] = $numero;
            }

            // advertencias de datos descriptivos
            foreach ($this->diferencias($c, $mapa, $linea) as $d) {
                $advertencias[] = "fila {$numero}: {$d}";
            }

            // datos de la etapa
            $datos = [];
            $vacios = 0;
            $erroresFila = [];
            $crudos = [];
            $lotes = [];
            foreach ($cfg['campos'] as $campo => $titulo) {
                $valor = $c[$mapa[$campo]] ?? null;
                if (trim((string) ($valor instanceof DateTimeInterface ? 'x' : $valor)) === '') {
                    $vacios++;

                    continue;
                }
                if ($campo === 'lote' || $campo === 'fecha_vencimiento_lote') {
                    $crudos[$campo] = $valor; // pueden venir varios lotes en la misma celda: se interpretan juntos
                } else {
                    $fecha = $this->fecha($valor);
                    if ($fecha === null) {
                        $erroresFila[] = "{$titulo} «{$this->texto($valor)}» no es una fecha válida (use día/mes/año)";
                    } else {
                        $datos[$campo] = $fecha;
                    }
                }
            }
            if (isset($crudos['lote'], $crudos['fecha_vencimiento_lote'])) {
                $lotes = $this->lotes($crudos['lote'], $crudos['fecha_vencimiento_lote'], isset($mapa['fecha_elaboracion']) ? ($c[$mapa['fecha_elaboracion']] ?? null) : null, $erroresFila);
                if ($lotes !== []) {
                    $resumen = implode(' / ', array_column($lotes, 'lote'));
                    $datos['lote'] = mb_strlen($resumen) > 100 ? mb_substr($resumen, 0, 97).'...' : $resumen;
                    $datos['fecha_vencimiento_lote'] = min(array_column($lotes, 'fecha_vencimiento'));
                }
            }
            if ($cfg['campos'] !== []) {
                foreach ($this->extras($c, $mapa, $erroresFila) as $k => $v) {
                    $datos[$k] = $v;
                }
            }
            if (isset($cfg['solo_estado']) && isset($mapa['estado'])) {
                $e = $this->normalizar((string) ($c[$mapa['estado']] ?? ''));
                if (! in_array($e, [$cfg['solo_estado'], $cfg['solo_estado'].'S'], true)) {
                    $omitidas[] = "fila {$numero} (CUM {$cum}, {$codigo}, {$etiqueta}): ESTADO «".$this->texto($c[$mapa['estado']] ?? '').'» no es «'.ServicioEstadosEntrega::ESTADOS[$cfg['hacia']].'»; se conserva el estado';

                    continue;
                }
            }
            if ($cfg['campos'] !== [] && $vacios === count($cfg['campos'])) {
                $omitidas[] = "fila {$numero} (CUM {$cum}, {$codigo}, {$etiqueta}): sin datos para actualizar; se conserva el estado";

                continue;
            }
            if ($vacios > 0 || $erroresFila !== []) {
                $errores[] = "fila {$numero}: ".($erroresFila !== [] ? implode('; ', $erroresFila) : 'faltan datos: complete '.implode(', ', array_values($cfg['campos'])).' o deje los tres vacíos');

                continue;
            }
            $fechaEntrega = $datos['fecha_entrega'] ?? $datos['fecha_entrega_real'] ?? null;
            if ($fechaEntrega !== null && isset($datos['fecha_vencimiento_lote']) && $datos['fecha_vencimiento_lote'] <= $fechaEntrega) {
                $errores[] = 'fila '.$numero.': la FECHA DE VENCIMIENTO DEL LOTE debe ser posterior a la '.($datos['fecha_entrega'] ?? null ? 'FECHA DE ENTREGA' : 'FECHA REAL DE ENTREGA');

                continue;
            }
            foreach ($objetivos as $nParcial => $objetivo) {
                if ($objetivo['estado'] !== $cfg['desde']) {
                    $omitidas[] = "fila {$numero} (CUM {$cum}, {$codigo}, parcial {$nParcial}): está «".(ServicioEstadosEntrega::ESTADOS[$objetivo['estado']] ?? $objetivo['estado']).'», no «'.ServicioEstadosEntrega::ESTADOS[$cfg['desde']].'»; se conserva su estado';

                    continue;
                }
                $actualizar[] = ['parcial_id' => $objetivo['id'], 'fila' => $numero, 'datos' => $datos, 'lotes' => $lotes, 'anterior' => $objetivo['datos']];
            }
        }

        if ($errores !== []) {
            $mas = count($errores) - self::MAX_ERRORES;
            throw new DomainException(
                'El archivo tiene '.count($errores).' novedad(es) y no se actualizó nada:'."\n".
                implode("\n", array_slice($errores, 0, self::MAX_ERRORES)).($mas > 0 ? "\ny {$mas} más." : '')
            );
        }
        if ($actualizar === [] && $visitas === []) {
            throw new DomainException('El archivo no actualiza ninguna entrega: no trae datos de la etapa o las entregas ya no están en «'.ServicioEstadosEntrega::ESTADOS[$cfg['desde']].'».'
                .($omitidas !== [] ? "\n".implode("\n", array_slice($omitidas, 0, self::MAX_MENSAJES)) : ''));
        }

        $idsActualizar = array_column($actualizar, 'parcial_id');
        $pendientes = DB::table('distribucion_parciales')->where('proceso_id', $proceso->id)->where('estado', $cfg['desde'])
            ->whereNotIn('id', $idsActualizar)->count();

        return ['actualizar' => $actualizar, 'omitidas' => $omitidas, 'advertencias' => $advertencias, 'pendientes' => $pendientes, 'visitas' => array_values($visitas)];
    }

    /**
     * Valida el Excel, registra el PDF legalizado en el expediente y actualiza las entregas. Todo o nada.
     *
     * @param  array{0: string, 1: string}  $excel  [ruta temporal, nombre original]
     * @param  array  $pdf  un PDF [ruta temporal, nombre original] o una lista de ellos; vacio si la etapa no lo exige y no se adjunta
     * @return array{actualizadas: int, omitidas: array<int,string>, advertencias: array<int,string>, pendientes: int}
     */
    public function cargar(Proceso $proceso, User $usuario, string $etapa, array $excel, array $pdf): array
    {
        $pdfs = isset($pdf[0]) && is_array($pdf[0]) ? $pdf : ($pdf === [] ? [] : [$pdf]);
        $pdfs = array_values(array_filter($pdfs, fn ($p) => trim((string) ($p[0] ?? '')) !== ''));
        $temporales = [$excel[0] ?? '', ...array_map(fn ($p) => (string) $p[0], $pdfs)];
        $conPdf = $pdfs !== [];
        try {
            if (! $this->puedeCargar($proceso, $usuario)) {
                throw new DomainException('Solo el Administrador de Contrato asignado puede cargar la información de las entregas.');
            }
            $cfg = $this->etapa($etapa);
            $tipo = TipoDocumento::where('codigo', $cfg['tipo'])->where('activo', true)->first()
                ?? throw new DomainException("El tipo de documento «{$cfg['nombre']}» no está disponible.");

            $analisis = $this->analizar($proceso, (string) ($excel[0] ?? ''), (string) ($excel[1] ?? ''), $etapa);
            // el PDF legalizado se exige cuando el archivo actualiza entregas; un archivo que solo trae visitas in situ no lo necesita
            if (! $conPdf && ($cfg['pdf_obligatorio'] ?? true) && $analisis['actualizar'] !== []) {
                throw new DomainException("Cargue «{$cfg['nombre']}» legalizada (PDF).");
            }

            $hacia = $cfg['hacia'];
            DB::transaction(function () use ($proceso, $usuario, $cfg, $tipo, $pdfs, $excel, $analisis, $hacia, $etapa) {
                $documentos = [];
                foreach ($pdfs as $i => $pdf) {
                    $titulo = $cfg['nombre'].' - '.pathinfo((string) ($pdf[1] ?? ''), PATHINFO_FILENAME);
                    $documentos[] = $this->ejecucion->registrarPdf($proceso, $usuario, $tipo, $titulo, [(string) $pdf[0], (string) ($pdf[1] ?? '')])->id;
                }
                $documentoId = $documentos[0] ?? null;

                $ids = array_column($analisis['actualizar'], 'parcial_id');
                $filas = DB::table('distribucion_parciales')->whereIn('id', $ids)->where('proceso_id', $proceso->id)->lockForUpdate()->get()->keyBy('id');
                if ($filas->count() !== count($ids)) {
                    throw new DomainException('Hay entregas que no pertenecen a este proceso.');
                }
                $historial = [];
                foreach ($analisis['actualizar'] as $a) {
                    $fila = $filas[$a['parcial_id']];
                    if ($fila->estado !== $cfg['desde']) {
                        throw new DomainException('Una entrega cambió de estado mientras se cargaba el archivo. Vuelva a intentarlo.');
                    }
                    DB::table('distribucion_parciales')->where('id', $fila->id)->update($a['datos'] + ['estado' => $hacia, 'estado_actualizado_at' => now()]);
                    if ($a['lotes'] !== []) {
                        DB::table('distribucion_parcial_lotes')->where('parcial_id', $fila->id)->delete();
                        DB::table('distribucion_parcial_lotes')->insert(array_map(fn ($l, $i) => [
                            'parcial_id' => $fila->id, 'orden' => $i + 1, 'lote' => $l['lote'],
                            'fecha_elaboracion' => $l['fecha_elaboracion'], 'fecha_vencimiento' => $l['fecha_vencimiento'],
                        ], $a['lotes'], array_keys($a['lotes'])));
                    }
                    $historial[] = [
                        'proceso_id' => $proceso->id,
                        'parcial_id' => $fila->id,
                        'estado_anterior' => $fila->estado,
                        'estado_nuevo' => $hacia,
                        'observacion' => $cfg['nombre'].' (carga masiva, fila '.$a['fila'].')',
                        'datos' => json_encode(['origen' => $etapa, 'documento_id' => $documentoId, 'documento_ids' => $documentos, 'anterior' => $a['anterior'], 'nuevo' => $a['datos'] + ($a['lotes'] !== [] ? ['lotes' => $a['lotes']] : [])]),
                        'user_id' => $usuario->id,
                    ];
                }
                foreach (array_chunk($historial, 500) as $lote) {
                    DB::table('distribucion_estados_historial')->insert($lote);
                }
                if ($analisis['visitas'] !== []) {
                    $this->visitas->guardarVarias($proceso, $usuario, $analisis['visitas']);
                }
                DB::table('auditoria')->insert([
                    'user_id' => $usuario->id,
                    'evento' => 'distribucion.carga_masiva',
                    'entidad' => 'procesos',
                    'entidad_id' => $proceso->id,
                    'valores_nuevos' => json_encode([
                        'etapa' => $etapa, 'archivo' => $excel[1] ?? null, 'documento_ids' => $documentos,
                        'actualizadas' => count($ids), 'omitidas' => count($analisis['omitidas']), 'estado' => $hacia, 'visitas' => count($analisis['visitas']),
                    ]),
                ]);
            });

            return [
                'actualizadas' => count($analisis['actualizar']),
                'omitidas' => $analisis['omitidas'],
                'advertencias' => $analisis['advertencias'],
                'pendientes' => $analisis['pendientes'],
                'visitas' => count($analisis['visitas']),
            ];
        } catch (QueryException $e) {
            $this->ejecucion->limpiar(array_slice($temporales, 1));
            $mensaje = ($e->getPrevious() ?? $e)->getMessage();
            throw new DomainException(preg_match('/ERROR:\s+(.+?)(?:\R|$)/s', $mensaje, $m) ? trim($m[1]) : 'No se pudo cargar la información.', 0, $e);
        } catch (Throwable $e) {
            $this->ejecucion->limpiar(array_slice($temporales, 1));
            throw $e;
        } finally {
            Storage::disk(ServicioDocumento::DISCO)->delete(array_filter([$temporales[0]]));
        }
    }

    // ---------------------------------------------------------------- lectura y apoyo

    /**
     * Lee la visita in situ de una fila (por establecimiento). Todas las filas del mismo establecimiento deben traer lo mismo.
     * La fecha puede ser futura (visita programada). Devuelve false si la fila tiene un error (ya anotado).
     *
     * @param  array<string, array{establecimiento_id: int, fecha: string, observacion: ?string, fila: int}>  $visitas
     */
    private function leerVisita(array $c, array $mapa, int $establecimientoId, string $codigo, int $numero, array &$visitas, array &$errores): bool
    {
        $vacia = fn ($v) => trim((string) ($v instanceof DateTimeInterface ? 'x' : $v)) === '';
        $crudaFecha = isset($mapa['fecha_visita']) ? ($c[$mapa['fecha_visita']] ?? null) : null;
        $crudaObs = isset($mapa['observacion_visita']) ? trim((string) ($c[$mapa['observacion_visita']] ?? '')) : '';
        if ($vacia($crudaFecha)) {
            if ($crudaObs !== '') {
                $errores[] = "fila {$numero}: {$codigo} trae OBSERVACION VISITA IN SITU pero no la FECHA VISITA IN SITU";

                return false;
            }

            return true;
        }
        $fecha = $this->visitas->fecha($crudaFecha);
        if ($fecha === null) {
            $errores[] = "fila {$numero}: FECHA VISITA IN SITU «{$this->texto($crudaFecha)}» no es una fecha válida (use día/mes/año)";

            return false;
        }
        try {
            $obs = $this->visitas->observacionValida($crudaObs);
        } catch (DomainException $e) {
            $errores[] = "fila {$numero}: {$e->getMessage()}";

            return false;
        }
        $previa = $visitas[$codigo] ?? null;
        if ($previa !== null && ($previa['fecha'] !== $fecha || $previa['observacion'] !== $obs)) {
            $errores[] = "fila {$numero}: la visita in situ de {$codigo} no coincide con la de la fila {$previa['fila']}; use los mismos datos en todas las filas del establecimiento";

            return false;
        }
        $visitas[$codigo] ??= ['establecimiento_id' => $establecimientoId, 'fecha' => $fecha, 'observacion' => $obs, 'fila' => $numero];

        return true;
    }

    /** @return array<string, array{requerida: int, item: string, descripcion: string, establecimiento: object, parciales: array<int, array{id: int, estado: string, datos: array<string, mixed>}>}> */
    private function indiceDistribucion(Proceso $proceso): array
    {
        $indice = [];
        $filas = DB::table('distribucion_parciales as p')
            ->join('distribucion_lineas as l', 'l.id', '=', 'p.linea_id')
            ->join('distribuciones as d', 'd.id', '=', 'l.distribucion_id')
            ->join('proceso_items as i', 'i.id', '=', 'd.proceso_item_id')
            ->join('establecimientos as e', 'e.id', '=', 'l.establecimiento_id')
            ->where('p.proceso_id', $proceso->id)
            ->select('e.id as establecimiento_id', 'p.id', 'p.estado', 'p.numero_parcial', 'p.cantidad', 'p.lote', 'p.fecha_entrega', 'p.fecha_vencimiento_lote', 'p.fecha_entrega_real',
                'l.cantidad_requerida', 'i.cum', 'i.descripcion', 'e.codigo', 'e.entidad', 'e.provincia', 'e.canton', 'e.parroquia', 'e.nivel', 'e.tipologia')
            ->cursor();
        foreach ($filas as $f) {
            $clave = $this->distribucion->normalizarCum((string) $f->cum).'|'.$this->distribucion->normalizarCodigo($f->codigo);
            $indice[$clave] ??= [
                'requerida' => (int) $f->cantidad_requerida, 'item' => $f->cum, 'descripcion' => $f->descripcion,
                'establecimiento' => (object) ['id' => (int) $f->establecimiento_id, 'entidad' => $f->entidad, 'provincia' => $f->provincia, 'canton' => $f->canton, 'parroquia' => $f->parroquia, 'nivel' => $f->nivel, 'tipologia' => $f->tipologia],
                'parciales' => [],
            ];
            $indice[$clave]['parciales'][(int) $f->numero_parcial] = [
                'id' => (int) $f->id, 'estado' => $f->estado, 'cantidad' => (int) $f->cantidad,
                'datos' => ['lote' => $f->lote, 'fecha_entrega' => $f->fecha_entrega, 'fecha_vencimiento_lote' => $f->fecha_vencimiento_lote, 'fecha_entrega_real' => $f->fecha_entrega_real],
            ];
        }

        return $indice;
    }

    /** @return array<int, string> diferencias entre las columnas descriptivas del Excel y el distributivo / catalogo */
    private function diferencias(array $c, array $mapa, array $linea): array
    {
        $e = $linea['establecimiento'];
        $pares = [
            'descripcion' => ['DESCRIPCIÓN', $linea['descripcion']],
            'establecimiento' => ['ESTABLECIMIENTO', $e->entidad],
            'provincia' => ['PROVINCIA', $e->provincia],
            'canton' => ['CANTON', $e->canton],
            'parroquia' => ['PARROQUIA', $e->parroquia],
            'nivel' => ['NIVEL', (string) $e->nivel],
            'tipo_entidad' => ['TIPO_ENTIDAD', $e->tipologia],
        ];
        $res = [];
        foreach ($pares as $clave => [$titulo, $esperado]) {
            $valor = $c[$mapa[$clave]] ?? null;
            if (is_float($valor) && floor($valor) == $valor) {
                $valor = (int) $valor;
            }
            $v = $this->normalizar((string) $valor);
            if ($v !== '' && $v !== $this->normalizar((string) $esperado)) {
                $res[] = "{$titulo} «{$this->texto($valor)}» difiere del registrado («{$esperado}»)";
            }
        }

        return $res;
    }

    private function normalizar(string $t): string
    {
        return strtoupper(preg_replace('/\s+/', ' ', trim(Str::ascii($t))));
    }

    /** @return array{0: array<string,int>, 1: array<int, array<int, mixed>>} */
    private function leer(string $local, array $cfg): array
    {
        $lector = new LectorXlsx;
        $lector->open($local);
        $mapa = null;
        $filas = [];
        $faltantes = null;
        try {
            foreach ($lector->getSheetIterator() as $hoja) {
                $numero = 0;
                foreach ($hoja->getRowIterator() as $fila) {
                    $numero++;
                    $celdas = $fila->toArray();
                    if ($mapa === null) {
                        [$m, $falta] = $this->mapaColumnas($celdas, $cfg);
                        if ($m !== null) {
                            $mapa = $m;
                        } else {
                            // el encabezado es la fila con mas columnas reconocidas
                            if ($faltantes === null || count($falta) < count($faltantes)) {
                                $faltantes = $falta;
                            }
                            if ($numero >= self::FILAS_BUSQUEDA_ENCABEZADO) {
                                break;
                            }
                        }

                        continue;
                    }
                    foreach ($celdas as $celda) {
                        if (trim((string) ($celda instanceof DateTimeInterface ? 'x' : $celda)) !== '') {
                            $filas[$numero] = $celdas;
                            break;
                        }
                    }
                }
                break; // solo la primera hoja
            }
        } finally {
            $lector->close();
        }

        if ($mapa === null) {
            throw new DomainException('No se encontró el encabezado con todas las columnas obligatorias. Faltan: '.implode(', ', $faltantes ?? array_values(self::TITULOS_FIJAS)).'.');
        }

        return [$mapa, $filas];
    }

    /** @return array{0: array<string,int>|null, 1: array<int,string>} mapa (o null) y titulos que faltan */
    private function mapaColumnas(array $celdas, array $cfg): array
    {
        $mapa = [];
        foreach ($celdas as $indice => $texto) {
            $n = $this->normalizar(str_replace(['_', '+'], [' ', ''], (string) $texto));
            if ($n === '') {
                continue;
            }
            foreach (self::FIJAS + self::OPCIONALES as $clave => $titulos) {
                if (in_array($n, $titulos, true)) {
                    $mapa[$clave] ??= $indice;
                }
            }
        }
        $faltan = [];
        foreach (self::TITULOS_FIJAS as $clave => $titulo) {
            if ($clave === 'med') {
                continue; // MED/DM es informativa: no se valida, no se exige
            }
            if (! isset($mapa[$clave])) {
                $faltan[] = $titulo;
            }
        }
        foreach ($cfg['campos'] as $clave => $titulo) {
            if (! isset($mapa[$clave])) {
                $faltan[] = $titulo;
            }
        }

        return [$faltan === [] ? $mapa : null, $faltan];
    }

    /** Valores de una celda que puede traer varios (uno por linea o separados por «;»). @return array<int, mixed> */
    private function partir(mixed $valor): array
    {
        if (is_string($valor)) {
            $trozos = preg_split('/[\r\n;]+/', $valor) ?: [];

            return array_values(array_filter(array_map('trim', $trozos), fn ($t) => $t !== ''));
        }

        return [$valor];
    }

    /**
     * Lotes de una entrega: celdas con uno o varios lotes (uno por linea), con su fecha de expiracion y, si viene, de elaboracion.
     * Si hay varios lotes, cada fecha debe venir tantas veces como lotes.
     *
     * @return array<int, array{lote: string, fecha_elaboracion: ?string, fecha_vencimiento: string}>
     */
    private function lotes(mixed $lote, mixed $vence, mixed $elabora, array &$errores): array
    {
        $nombres = array_map(fn ($t) => $this->texto($t), $this->partir($lote));
        $vencimientos = $this->partir($vence);
        $elaboraciones = $elabora === null || trim((string) ($elabora instanceof DateTimeInterface ? 'x' : $elabora)) === '' ? [] : $this->partir($elabora);
        $n = count($nombres);
        if ($n === 0) {
            return [];
        }
        $antes = count($errores);
        if (count(array_unique($nombres)) !== $n) {
            $errores[] = 'hay lotes repetidos en la misma celda';
        }
        foreach ($nombres as $nombre) {
            if (mb_strlen($nombre) > 100) {
                $errores[] = 'un LOTE supera 100 caracteres';
            }
        }
        if (count($vencimientos) !== $n) {
            $errores[] = "hay {$n} lote(s) y ".count($vencimientos).' fecha(s) de expiración/vencimiento (debe haber una por lote)';
        }
        if ($elaboraciones !== [] && count($elaboraciones) !== $n) {
            $errores[] = "hay {$n} lote(s) y ".count($elaboraciones).' fecha(s) de elaboración (debe haber una por lote)';
        }
        if (count($errores) > $antes) {
            return [];
        }
        $res = [];
        foreach ($nombres as $i => $nombre) {
            $v = $this->fecha($vencimientos[$i]);
            $e = $elaboraciones === [] ? null : $this->fecha($elaboraciones[$i]);
            if ($v === null) {
                $errores[] = "FECHA DE VENCIMIENTO/EXPIRACIÓN «{$this->texto($vencimientos[$i])}» del lote {$nombre} no es una fecha válida (use día/mes/año)";
            }
            if ($elaboraciones !== [] && $e === null) {
                $errores[] = "FECHA DE ELABORACIÓN «{$this->texto($elaboraciones[$i])}» del lote {$nombre} no es una fecha válida (use día/mes/año)";
            }
            if ($v !== null && $e !== null && $e >= $v) {
                $errores[] = "la elaboración del lote {$nombre} debe ser anterior a su vencimiento";
            }
            $res[] = ['lote' => $nombre, 'fecha_elaboracion' => $e, 'fecha_vencimiento' => (string) $v];
        }

        return count($errores) > $antes ? [] : $res;
    }

    /** Datos opcionales de la orden (solo si el Excel trae la columna y la celda tiene valor). @return array<string, mixed> */
    private function extras(array $c, array $mapa, array &$errores): array
    {
        $res = [];
        $vacia = fn ($v) => trim((string) ($v instanceof DateTimeInterface ? 'x' : $v)) === '';
        if (isset($mapa['bultos']) && ! $vacia($c[$mapa['bultos']] ?? null)) {
            $b = $this->entero($c[$mapa['bultos']]);
            $b === false || $b === null ? $errores[] = "BULTOS/CAJAS «{$this->texto($c[$mapa['bultos']])}» no es un número entero" : $res['bultos'] = $b;
        }
        foreach (['valor_unitario' => 'VALOR UNITARIO', 'valor_total' => 'VALOR TOTAL'] as $k => $titulo) {
            if (isset($mapa[$k]) && ! $vacia($c[$mapa[$k]] ?? null)) {
                $d = $this->decimal($c[$mapa[$k]]);
                $d === null ? $errores[] = "{$titulo} «{$this->texto($c[$mapa[$k]])}» no es un valor válido" : $res[$k] = $d;
            }
        }
        if (isset($mapa['fecha_despacho']) && ! $vacia($c[$mapa['fecha_despacho']] ?? null)) {
            $f = $this->fecha($c[$mapa['fecha_despacho']]);
            $f === null ? $errores[] = "FECHA DESPACHO «{$this->texto($c[$mapa['fecha_despacho']])}» no es una fecha válida (use día/mes/año)" : $res['fecha_despacho'] = $f;
        }
        if (isset($mapa['hora_entrega']) && ! $vacia($c[$mapa['hora_entrega']] ?? null)) {
            $h = $this->hora($c[$mapa['hora_entrega']]);
            $h === null ? $errores[] = "HORA DE ENTREGA «{$this->texto($c[$mapa['hora_entrega']])}» no es una hora válida (use HH:MM)" : $res['hora_entrega'] = $h;
        }

        return $res;
    }

    private function decimal(mixed $valor): ?float
    {
        if (is_int($valor) || is_float($valor)) {
            return $valor >= 0 ? (float) $valor : null;
        }
        $t = str_replace([' ', '$'], '', trim((string) $valor));
        if (preg_match('/^\d+,\d{1,4}$/', $t)) {
            $t = str_replace(',', '.', $t);
        }

        return preg_match('/^\d+(\.\d+)?$/', $t) ? (float) $t : null;
    }

    /** Hora del Excel (hora, fraccion del dia o texto «14:00» / «14.00») como «HH:MM»; null si no es valida. */
    private function hora(mixed $valor): ?string
    {
        if ($valor instanceof DateTimeInterface) {
            return $valor->format('H:i');
        }
        if ($valor instanceof \DateInterval) {
            return sprintf('%02d:%02d', $valor->h + $valor->d * 24, $valor->i);
        }
        if (is_float($valor) && $valor >= 0 && $valor < 1) {
            $min = (int) round($valor * 1440);

            return sprintf('%02d:%02d', intdiv($min, 60) % 24, $min % 60);
        }
        if (preg_match('/^(\d{1,2})\s*[:.hH]\s*(\d{2})(?:[:.]\d{2})?$/', trim((string) $valor), $m) && (int) $m[1] < 24 && (int) $m[2] < 60) {
            return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }

        return null;
    }

    private function texto(mixed $valor): string
    {
        if ($valor instanceof DateTimeInterface) {
            return $valor->format('d/m/Y');
        }

        return trim((string) preg_replace('/\s+/u', ' ', (string) $valor));
    }

    private function entero(mixed $valor): int|false|null
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }
        if (is_int($valor)) {
            return $valor;
        }
        if (is_float($valor)) {
            return floor($valor) == $valor ? (int) $valor : false;
        }

        return preg_match('/^\d+$/', trim((string) $valor)) ? (int) trim((string) $valor) : false;
    }

    /** Fecha del Excel (fecha, numero de serie o texto dd/mm/aaaa, aaaa-mm-dd, dd-mm-aaaa) como «Y-m-d»; null si no es valida. */
    private function fecha(mixed $valor): ?string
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
