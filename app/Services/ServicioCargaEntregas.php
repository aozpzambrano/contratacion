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
 *   orden de distribucion: Por recibir -> En transito (lote, fecha de entrega y fecha de vencimiento del lote).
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
        ],
    ];

    /** Columnas fijas (clave => titulos aceptados, ya normalizados) que todo Excel debe traer. */
    private const FIJAS = [
        'cum' => ['CUM/CUDIM', 'CUM / CUDIM', 'CUM', 'CUDIM'],
        'descripcion' => ['DESCRIPCION'],
        'med' => ['MED/DM', 'MED / DM'],
        'codigo' => ['UNICODIGO'],
        'establecimiento' => ['ESTABLECIMIENTO'],
        'provincia' => ['PROVINCIA'],
        'canton' => ['CANTON'],
        'parroquia' => ['PARROQUIA'],
        'nivel' => ['NIVEL'],
        'tipo_entidad' => ['TIPO ENTIDAD'],
        'requerida' => ['CANTIDAD REQUERIDA', 'CANTIDAD'],
    ];

    private const TITULOS_FIJAS = [
        'cum' => 'CUM/CUDIM', 'descripcion' => 'DESCRIPCIÓN', 'med' => 'MED/DM', 'codigo' => 'UNICODIGO', 'establecimiento' => 'ESTABLECIMIENTO',
        'provincia' => 'PROVINCIA', 'canton' => 'CANTON', 'parroquia' => 'PARROQUIA', 'nivel' => 'NIVEL', 'tipo_entidad' => 'TIPO_ENTIDAD',
        'requerida' => 'CANTIDAD REQUERIDA',
    ];

    private const OPCIONALES = [
        'parcial' => ['PARCIAL', 'NUMERO PARCIAL', 'NUMERO DE PARCIAL', 'NRO PARCIAL', 'NRO. PARCIAL', 'NO. PARCIAL'],
        'lote' => ['LOTE', 'NUMERO DE LOTE', 'NUMERO LOTE'],
        'fecha_entrega' => ['FECHA ENTREGA', 'FECHA DE ENTREGA'],
        'fecha_vencimiento_lote' => ['FECHA VENCIMIENTO', 'FECHA DE VENCIMIENTO', 'FECHA VENCIMIENTO LOTE', 'FECHA DE VENCIMIENTO DEL LOTE', 'FECHA VENCIMIENTO DEL LOTE'],
    ];

    public function __construct(
        private readonly ServicioEjecucion $ejecucion,
        private readonly ServicioDistribucion $distribucion,
    ) {}

    public function etapa(string $etapa): array
    {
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
        $escritor->addRow(Row::fromValues([...array_values(self::TITULOS_FIJAS), 'PARCIAL', ...array_values($cfg['campos'])]));

        $filas = DB::table('distribucion_parciales as p')
            ->join('distribucion_lineas as l', 'l.id', '=', 'p.linea_id')
            ->join('distribuciones as d', 'd.id', '=', 'l.distribucion_id')
            ->join('proceso_items as i', 'i.id', '=', 'd.proceso_item_id')
            ->join('establecimientos as e', 'e.id', '=', 'l.establecimiento_id')
            ->where('p.proceso_id', $proceso->id)->where('p.estado', $cfg['desde'])
            ->orderBy('i.numero_linea')->orderBy('e.codigo')->orderBy('p.numero_parcial')
            ->select('i.cum', 'i.descripcion', 'e.codigo', 'e.entidad', 'e.provincia', 'e.canton', 'e.parroquia', 'e.nivel', 'e.tipologia', 'l.cantidad_requerida', 'p.numero_parcial')
            ->cursor();
        foreach ($filas as $f) {
            $escritor->addRow(Row::fromValues([
                $f->cum, $f->descripcion, '', $f->codigo, $f->entidad, $f->provincia, $f->canton, $f->parroquia, (int) $f->nivel, $f->tipologia,
                (int) $f->cantidad_requerida, (int) $f->numero_parcial, ...array_fill(0, count($cfg['campos']), ''),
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

        foreach ($filas as $numero => $c) {
            $cum = $this->distribucion->normalizarCum((string) ($c[$mapa['cum']] ?? ''));
            $codigo = $this->distribucion->normalizarCodigo($c[$mapa['codigo']] ?? null);
            if ($cum === '' && $codigo === '') {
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

            // parcial
            $numeroParcial = null;
            $celdaParcial = isset($mapa['parcial']) ? trim((string) ($c[$mapa['parcial']] ?? '')) : '';
            if ($celdaParcial !== '') {
                if (! preg_match('/(\d+)\s*$/', $celdaParcial, $m)) {
                    $errores[] = "fila {$numero}: PARCIAL «{$celdaParcial}» no es válido";

                    continue;
                }
                $numeroParcial = (int) $m[1];
            } elseif (count($linea['parciales']) === 1) {
                $numeroParcial = (int) array_key_first($linea['parciales']);
            } else {
                $errores[] = "fila {$numero}: el CUM {$cum} en {$codigo} tiene ".count($linea['parciales']).' entregas parciales: indique el PARCIAL';

                continue;
            }
            $parcial = $linea['parciales'][$numeroParcial] ?? null;
            if ($parcial === null) {
                $errores[] = "fila {$numero}: el CUM {$cum} en {$codigo} no tiene el parcial {$numeroParcial}";

                continue;
            }
            $clave = $parcial['id'];
            if (isset($vistas[$clave])) {
                $errores[] = "fila {$numero}: repite el CUM {$cum}, UNICODIGO {$codigo}, parcial {$numeroParcial} (ya está en la fila {$vistas[$clave]})";

                continue;
            }
            $vistas[$clave] = $numero;

            // advertencias de datos descriptivos
            foreach ($this->diferencias($c, $mapa, $linea) as $d) {
                $advertencias[] = "fila {$numero}: {$d}";
            }

            // datos de la etapa
            $datos = [];
            $vacios = 0;
            $erroresFila = [];
            foreach ($cfg['campos'] as $campo => $titulo) {
                $valor = $c[$mapa[$campo]] ?? null;
                if (trim((string) ($valor instanceof DateTimeInterface ? 'x' : $valor)) === '') {
                    $vacios++;

                    continue;
                }
                if ($campo === 'lote') {
                    $t = $this->texto($valor);
                    if (mb_strlen($t) > 100) {
                        $erroresFila[] = 'el LOTE supera 100 caracteres';
                    } else {
                        $datos[$campo] = $t;
                    }
                } else {
                    $fecha = $this->fecha($valor);
                    if ($fecha === null) {
                        $erroresFila[] = "{$titulo} «{$this->texto($valor)}» no es una fecha válida (use día/mes/año)";
                    } else {
                        $datos[$campo] = $fecha;
                    }
                }
            }
            if ($vacios === count($cfg['campos'])) {
                $omitidas[] = "fila {$numero} (CUM {$cum}, {$codigo}, parcial {$numeroParcial}): sin datos para actualizar; se conserva el estado";

                continue;
            }
            if ($vacios > 0 || $erroresFila !== []) {
                $errores[] = "fila {$numero}: ".($erroresFila !== [] ? implode('; ', $erroresFila) : 'faltan datos: complete '.implode(', ', array_values($cfg['campos'])).' o deje los tres vacíos');

                continue;
            }
            if (isset($datos['fecha_entrega'], $datos['fecha_vencimiento_lote']) && $datos['fecha_vencimiento_lote'] <= $datos['fecha_entrega']) {
                $errores[] = "fila {$numero}: la FECHA DE VENCIMIENTO DEL LOTE debe ser posterior a la FECHA DE ENTREGA";

                continue;
            }
            if ($parcial['estado'] !== $cfg['desde']) {
                $omitidas[] = "fila {$numero} (CUM {$cum}, {$codigo}, parcial {$numeroParcial}): está «".(ServicioEstadosEntrega::ESTADOS[$parcial['estado']] ?? $parcial['estado']).'», no «'.ServicioEstadosEntrega::ESTADOS[$cfg['desde']].'»; se conserva su estado';

                continue;
            }
            $actualizar[] = ['parcial_id' => $parcial['id'], 'fila' => $numero, 'datos' => $datos, 'anterior' => $parcial['datos']];
        }

        if ($errores !== []) {
            $mas = count($errores) - self::MAX_ERRORES;
            throw new DomainException(
                'El archivo tiene '.count($errores).' novedad(es) y no se actualizó nada:'."\n".
                implode("\n", array_slice($errores, 0, self::MAX_ERRORES)).($mas > 0 ? "\ny {$mas} más." : '')
            );
        }
        if ($actualizar === []) {
            throw new DomainException('El archivo no actualiza ninguna entrega: no trae datos de la etapa o las entregas ya no están en «'.ServicioEstadosEntrega::ESTADOS[$cfg['desde']].'».'
                .($omitidas !== [] ? "\n".implode("\n", array_slice($omitidas, 0, self::MAX_MENSAJES)) : ''));
        }

        $idsActualizar = array_column($actualizar, 'parcial_id');
        $pendientes = DB::table('distribucion_parciales')->where('proceso_id', $proceso->id)->where('estado', $cfg['desde'])
            ->whereNotIn('id', $idsActualizar)->count();

        return ['actualizar' => $actualizar, 'omitidas' => $omitidas, 'advertencias' => $advertencias, 'pendientes' => $pendientes];
    }

    /**
     * Valida el Excel, registra el PDF legalizado en el expediente y actualiza las entregas. Todo o nada.
     *
     * @param  array{0: string, 1: string}  $excel  [ruta temporal, nombre original]
     * @param  array{0: string, 1: string}  $pdf  [ruta temporal, nombre original]
     * @return array{actualizadas: int, omitidas: array<int,string>, advertencias: array<int,string>, pendientes: int}
     */
    public function cargar(Proceso $proceso, User $usuario, string $etapa, array $excel, array $pdf): array
    {
        $temporales = [$excel[0] ?? '', $pdf[0] ?? ''];
        try {
            if (! $this->puedeCargar($proceso, $usuario)) {
                throw new DomainException('Solo el Administrador de Contrato asignado puede cargar la información de las entregas.');
            }
            $cfg = $this->etapa($etapa);
            $tipo = TipoDocumento::where('codigo', $cfg['tipo'])->where('activo', true)->first()
                ?? throw new DomainException("El tipo de documento «{$cfg['nombre']}» no está disponible.");

            $analisis = $this->analizar($proceso, (string) ($excel[0] ?? ''), (string) ($excel[1] ?? ''), $etapa);

            $hacia = $cfg['hacia'];
            DB::transaction(function () use ($proceso, $usuario, $cfg, $tipo, $pdf, $excel, $analisis, $hacia, $etapa) {
                $doc = $this->ejecucion->registrarPdf($proceso, $usuario, $tipo, $cfg['nombre'].' - '.pathinfo((string) ($excel[1] ?? ''), PATHINFO_FILENAME), $pdf);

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
                    $historial[] = [
                        'proceso_id' => $proceso->id,
                        'parcial_id' => $fila->id,
                        'estado_anterior' => $fila->estado,
                        'estado_nuevo' => $hacia,
                        'observacion' => $cfg['nombre'].' (carga masiva, fila '.$a['fila'].')',
                        'datos' => json_encode(['origen' => $etapa, 'documento_id' => $doc->id, 'anterior' => $a['anterior'], 'nuevo' => $a['datos']]),
                        'user_id' => $usuario->id,
                    ];
                }
                foreach (array_chunk($historial, 500) as $lote) {
                    DB::table('distribucion_estados_historial')->insert($lote);
                }
                DB::table('auditoria')->insert([
                    'user_id' => $usuario->id,
                    'evento' => 'distribucion.carga_masiva',
                    'entidad' => 'procesos',
                    'entidad_id' => $proceso->id,
                    'valores_nuevos' => json_encode([
                        'etapa' => $etapa, 'archivo' => $excel[1] ?? null, 'documento_id' => $doc->id,
                        'actualizadas' => count($ids), 'omitidas' => count($analisis['omitidas']), 'estado' => $hacia,
                    ]),
                ]);
            });

            return [
                'actualizadas' => count($analisis['actualizar']),
                'omitidas' => $analisis['omitidas'],
                'advertencias' => $analisis['advertencias'],
                'pendientes' => $analisis['pendientes'],
            ];
        } catch (QueryException $e) {
            $this->ejecucion->limpiar([$temporales[1]]);
            $mensaje = ($e->getPrevious() ?? $e)->getMessage();
            throw new DomainException(preg_match('/ERROR:\s+(.+?)(?:\R|$)/s', $mensaje, $m) ? trim($m[1]) : 'No se pudo cargar la información.', 0, $e);
        } catch (Throwable $e) {
            $this->ejecucion->limpiar([$temporales[1]]);
            throw $e;
        } finally {
            Storage::disk(ServicioDocumento::DISCO)->delete(array_filter([$temporales[0]]));
        }
    }

    // ---------------------------------------------------------------- lectura y apoyo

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
            ->select('p.id', 'p.estado', 'p.numero_parcial', 'p.lote', 'p.fecha_entrega', 'p.fecha_vencimiento_lote', 'p.fecha_entrega_real',
                'l.cantidad_requerida', 'i.cum', 'i.descripcion', 'e.codigo', 'e.entidad', 'e.provincia', 'e.canton', 'e.parroquia', 'e.nivel', 'e.tipologia')
            ->cursor();
        foreach ($filas as $f) {
            $clave = $this->distribucion->normalizarCum((string) $f->cum).'|'.$this->distribucion->normalizarCodigo($f->codigo);
            $indice[$clave] ??= [
                'requerida' => (int) $f->cantidad_requerida, 'item' => $f->cum, 'descripcion' => $f->descripcion,
                'establecimiento' => (object) ['entidad' => $f->entidad, 'provincia' => $f->provincia, 'canton' => $f->canton, 'parroquia' => $f->parroquia, 'nivel' => $f->nivel, 'tipologia' => $f->tipologia],
                'parciales' => [],
            ];
            $indice[$clave]['parciales'][(int) $f->numero_parcial] = [
                'id' => (int) $f->id, 'estado' => $f->estado,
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
