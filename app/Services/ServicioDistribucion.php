<?php

namespace App\Services;

use App\Models\Distribucion;
use App\Models\Documento;
use App\Models\Proceso;
use App\Models\ProcesoItem;
use App\Models\TipoDocumento;
use App\Models\User;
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
 * Distribucion por establecimiento a partir del Distributivo (un Excel .xlsx por item/CUM).
 *
 * El archivo se valida COMPLETO antes de guardar nada: si algo no cuadra se rechaza todo con la lista de novedades
 * por fila para que la unidad lo corrija y vuelva a cargarlo.
 *
 * Columnas (el orden no importa): CUM/CUDIM, UNICODIGO, CANTIDAD REQUERIDA y, para repartirla en entregas, PARCIAL 1, PARCIAL 2...
 * (o ENTREGA TOTAL; sin ninguna de ellas se toma una sola entrega con la cantidad requerida). Opcionales: MODELO DE COMPRA,
 * MODELO LOGISTICO y OBSERVACIONES (CPL). Los datos del establecimiento salen del catalogo (por UNICODIGO), no del archivo.
 */
class ServicioDistribucion
{
    public const MAX_ERRORES = 20;

    private const FILAS_BUSQUEDA_ENCABEZADO = 15;

    /**
     * Valida los archivos del Distributivo de un proceso y devuelve, en el mismo orden, lo que se guardara de cada uno.
     *
     * @param  array<int, array{0: string, 1: string}>  $archivos  [ruta temporal en el disco "documentos", nombre original]
     * @param  array<int, int>  $reemplazables  ids de items cuya distribucion ya existe y se permite volver a cargar (reemplazo)
     * @param  int|null  $itemEsperado  en un reemplazo, el item al que debe corresponder el archivo
     * @return array<int, array<string, mixed>>
     */
    public function analizar(Proceso $proceso, array $archivos, TipoDocumento $tipo, array $reemplazables = [], ?int $itemEsperado = null): array
    {
        $items = DB::table('proceso_items')->where('proceso_id', $proceso->id)->get()
            ->keyBy(fn ($i) => $this->normalizarCum((string) $i->cum));
        // items cuya distribucion se esta reemplazando: el archivo puede traer su CUM aunque ya tenga distribucion
        $yaDistribuidos = array_values(array_diff(
            array_map('intval', DB::table('distribuciones')->where('proceso_id', $proceso->id)->pluck('proceso_item_id')->all()),
            array_map('intval', $reemplazables),
        ));

        $resultados = [];
        $mensajes = [];
        $cumPorArchivo = [];
        foreach (array_values($archivos) as $i => [$ruta, $nombre]) {
            $extension = strtolower(pathinfo($nombre, PATHINFO_EXTENSION));
            $permitidas = $tipo->extensiones();
            if ($extension === '' || ! in_array($extension, $permitidas, true)) {
                throw new DomainException('Tipo de archivo no permitido. Formatos aceptados: '.strtoupper(implode(', ', $permitidas)).'.');
            }

            $errores = [];
            $analisis = $this->analizarArchivo(Storage::disk(ServicioDocumento::DISCO)->path($ruta), $nombre, $items, $yaDistribuidos, $errores, $itemEsperado);
            if ($analisis !== null && isset($cumPorArchivo[$analisis['cum']])) {
                $errores[] = "el CUM {$analisis['cum']} ya viene en el archivo «{$cumPorArchivo[$analisis['cum']]}»: cargue un solo distributivo por ítem";
            } elseif ($analisis !== null) {
                $cumPorArchivo[$analisis['cum']] = $nombre;
            }

            if ($errores !== []) {
                $total = count($errores);
                $mostrar = array_slice($errores, 0, self::MAX_ERRORES);
                if ($total > count($mostrar)) {
                    $mostrar[] = 'y '.($total - count($mostrar)).' novedades más.';
                }
                $mensajes[] = "Distributivo «{$nombre}» ({$total} novedad".($total === 1 ? '' : 'es')."):\n- ".implode("\n- ", $mostrar);
            }
            $resultados[$i] = $analisis;
        }

        if ($mensajes !== []) {
            throw new DomainException("No se cargó el distributivo: se rechazó el archivo completo. Corrija las novedades y vuelva a cargarlo.\n".implode("\n", $mensajes));
        }

        return $resultados;
    }

    /**
     * El Analista de compras del proceso (el ultimo asignado, aunque su asignacion ya se haya cerrado al cambiar de etapa)
     * puede reemplazar el distributivo de un item mientras el proceso no este finalizado.
     * (Una vez que alguna entrega del item cambia de estado, el reemplazo se bloquea: ver reemplazar().)
     */
    public function puedeReemplazar(Proceso $proceso, User $usuario): bool
    {
        $proceso->loadMissing('estadoProceso');

        // Administrador de datos: reemplaza el distributivo en cualquier estado
        if ($usuario->activo && $usuario->esCargaDatos() && $usuario->tienePermiso('distribucion.reemplazar')) {
            return app(ServicioDocumento::class)->puedeVerProceso($proceso, $usuario);
        }

        return $usuario->activo
            && $usuario->tienePermiso('distribucion.reemplazar')
            && $proceso->estadoProceso !== null
            && ! $proceso->estadoProceso->es_final
            && $this->esAnalistaDelProceso($proceso, $usuario);
    }

    /** El Administrador de datos carga el distributivo de un item en cualquier estado del proceso (como la remision, pero sin el flujo). */
    public function puedeCargarDatos(User $usuario): bool
    {
        return $usuario->activo && $usuario->esCargaDatos() && $usuario->tienePermiso('distribucion.reemplazar');
    }

    /**
     * Administrador de datos: carga el Excel del distributivo de un item que aun no tiene distribucion. Se valida completo como
     * en la remision (si algo no cuadra no se guarda nada) y genera la distribucion por establecimiento.
     */
    public function cargarDatos(Proceso $proceso, ProcesoItem $item, User $usuario, string $ruta, string $nombre): Distribucion
    {
        $documentos = app(ServicioDocumento::class);
        try {
            if (! $this->puedeCargarDatos($usuario) || ! $documentos->puedeVerProceso($proceso, $usuario)) {
                throw new DomainException('No puede cargar el distributivo de este proceso.');
            }
            if ((int) $item->proceso_id !== (int) $proceso->id) {
                throw new DomainException('El ítem no pertenece al proceso.');
            }
            if (Distribucion::where('proceso_item_id', $item->id)->exists()) {
                throw new DomainException('El ítem ya tiene distribución: use «Reemplazar distribución».');
            }
            $tipo = TipoDocumento::where('codigo', 'DISTRIBUTIVO')->where('activo', true)->first()
                ?? throw new DomainException('El tipo de documento "Distributivo" no está disponible.');

            $analisis = $this->analizar($proceso, [[$ruta, $nombre]], $tipo, [], (int) $item->id)[0];

            return DB::transaction(function () use ($proceso, $item, $usuario, $ruta, $nombre, $analisis, $tipo, $documentos) {
                // lo que sube el Administrador de datos ya nace legalizado
                $doc = $documentos->guardarInterno($proceso, $tipo, "Distributivo {$analisis['cum']}", $ruta, $nombre ?: basename($ruta), null, $usuario);
                if ($doc->estadoDocumento?->codigo !== 'LEGALIZADO') {
                    DB::select('select aplicar_transicion_documento(?, ?, ?, ?)', [$doc->id, 'registrar_sin_revision', $usuario->id, null]);
                }

                return $this->registrar($proceso, $doc, $analisis, $usuario);
            });
        } catch (QueryException $e) {
            $this->descartar($ruta, $documentos);
            throw new DomainException(trim(strtok(($e->getPrevious() ?? $e)->getMessage(), "\n")), 0, $e);
        } catch (Throwable $e) {
            $this->descartar($ruta, $documentos);
            throw $e;
        }
    }

    /**
     * Rol de carga: carga de una vez varios Excel de distributivo; cada archivo se asocia al item por su CUM. Se valida todo
     * antes de guardar (si un archivo no cuadra no se guarda ninguno) y cada Excel queda como documento legalizado del item.
     *
     * @param  array<int, array{0: string, 1: string}>  $archivos  [ruta temporal, nombre original]
     * @return array<int, Distribucion>
     */
    public function cargarVariosDatos(Proceso $proceso, array $archivos, User $usuario): array
    {
        $documentos = app(ServicioDocumento::class);
        try {
            if (! $this->puedeCargarDatos($usuario) || ! $documentos->puedeVerProceso($proceso, $usuario)) {
                throw new DomainException('No puede cargar el distributivo de este proceso.');
            }
            if ($archivos === []) {
                throw new DomainException('Seleccione al menos un archivo.');
            }
            $tipo = TipoDocumento::where('codigo', 'DISTRIBUTIVO')->where('activo', true)->first()
                ?? throw new DomainException('El tipo de documento "Distributivo" no está disponible.');

            $analisis = $this->analizar($proceso, $archivos, $tipo);

            return DB::transaction(function () use ($proceso, $usuario, $archivos, $analisis, $tipo, $documentos) {
                $resultado = [];
                foreach (array_values($archivos) as $i => [$ruta, $nombre]) {
                    // lo que sube el rol de carga ya nace legalizado
                    $doc = $documentos->guardarInterno($proceso, $tipo, "Distributivo {$analisis[$i]['cum']}", $ruta, $nombre ?: basename($ruta), null, $usuario);
                    if ($doc->estadoDocumento?->codigo !== 'LEGALIZADO') {
                        DB::select('select aplicar_transicion_documento(?, ?, ?, ?)', [$doc->id, 'registrar_sin_revision', $usuario->id, null]);
                    }
                    $resultado[] = $this->registrar($proceso, $doc, $analisis[$i], $usuario);
                }

                return $resultado;
            });
        } catch (QueryException $e) {
            foreach ($archivos as [$ruta]) {
                $this->descartar($ruta, $documentos);
            }
            throw new DomainException(trim(strtok(($e->getPrevious() ?? $e)->getMessage(), "\n")), 0, $e);
        } catch (Throwable $e) {
            foreach ($archivos as [$ruta]) {
                $this->descartar($ruta, $documentos);
            }
            throw $e;
        }
    }

    /** Ultimo analista de Compras asignado al proceso (vigente o de una etapa anterior). */
    private function esAnalistaDelProceso(Proceso $proceso, User $usuario): bool
    {
        $rolId = DB::table('roles')->where('codigo', 'COMPRAS_ANALISTA')->value('id');
        $ultimo = $proceso->asignaciones()->where('rol_id', $rolId)->orderByDesc('id')->value('user_id');

        return $ultimo !== null && (int) $ultimo === (int) $usuario->id;
    }

    /** Historial de reemplazos de un item, del mas reciente al mas antiguo. */
    public function reemplazos(int $itemId): \Illuminate\Support\Collection
    {
        return DB::table('distribucion_reemplazos as r')
            ->join('users as u', 'u.id', '=', 'r.user_id')
            ->where('r.proceso_item_id', $itemId)
            ->orderByDesc('r.id')
            ->select('r.*', 'u.name as usuario')
            ->get();
    }

    /**
     * Reemplaza la distribucion de un item por la de un Excel nuevo. Exige una novedad (queda en el historial) y valida
     * el archivo completo como en la carga inicial; si algo falla no cambia nada. El documento anterior se conserva.
     */
    public function reemplazar(Proceso $proceso, ProcesoItem $item, User $usuario, string $ruta, string $nombre, string $novedad): void
    {
        $documentos = app(ServicioDocumento::class);
        try {
            if (! $this->puedeReemplazar($proceso, $usuario)) {
                throw new DomainException('No puede reemplazar el distributivo de este proceso.');
            }
            if ((int) $item->proceso_id !== (int) $proceso->id) {
                throw new DomainException('El ítem no pertenece al proceso.');
            }
            $novedad = trim((string) preg_replace('/\s+/u', ' ', $novedad));
            if (mb_strlen($novedad) < 10) {
                throw new DomainException('Registre la novedad del reemplazo (al menos 10 caracteres): qué se corrige y por qué.');
            }
            if (app(ServicioEstadosEntrega::class)->itemConAvance((int) $item->id)) {
                throw new DomainException('Ya hay avance de entregas registrado en este ítem: no se puede reemplazar la distribución.');
            }
            $anterior = Distribucion::where('proceso_item_id', $item->id)->first()
                ?? throw new DomainException('El ítem no tiene distribución cargada: se genera al remitir los documentos legalizados.');
            $tipo = TipoDocumento::where('codigo', 'DISTRIBUTIVO')->where('activo', true)->first()
                ?? throw new DomainException('El tipo de documento "Distributivo" no está disponible.');

            $analisis = $this->analizar($proceso, [[$ruta, $nombre]], $tipo, [(int) $item->id], (int) $item->id)[0];
            if ((int) $analisis['item_id'] !== (int) $item->id) {
                throw new DomainException("El archivo corresponde al CUM {$analisis['cum']}, no al ítem {$item->cum}. Cárguelo en el ítem que corresponde.");
            }

            DB::transaction(function () use ($proceso, $item, $usuario, $ruta, $nombre, $novedad, $anterior, $analisis, $tipo, $documentos) {
                $numero = DB::table('distribucion_reemplazos')->where('proceso_item_id', $item->id)->count() + 1;
                $doc = $documentos->guardarInterno($proceso, $tipo, "Distributivo {$analisis['cum']} (reemplazo {$numero})", $ruta, $nombre ?: basename($ruta), null, $usuario);
                if ($doc->estadoDocumento?->codigo !== 'LEGALIZADO') { // el Administrador de datos sube documentos ya legalizados
                    DB::select('select aplicar_transicion_documento(?, ?, ?, ?)', [$doc->id, 'registrar_sin_revision', $usuario->id, null]);
                }

                // se quita la distribucion anterior (la BD vuelve a comprobar los totales al confirmar)
                DB::table('distribucion_parciales')
                    ->whereIn('linea_id', DB::table('distribucion_lineas')->where('distribucion_id', $anterior->id)->select('id'))->delete();
                DB::table('distribucion_lineas')->where('distribucion_id', $anterior->id)->delete();
                DB::table('distribuciones')->where('id', $anterior->id)->delete();

                $nueva = $this->registrar($proceso, $doc, $analisis, $usuario);

                DB::table('distribucion_reemplazos')->insert([
                    'proceso_id' => $proceso->id,
                    'proceso_item_id' => $item->id,
                    'documento_anterior_id' => $anterior->documento_id,
                    'documento_nuevo_id' => $doc->id,
                    'novedad' => $novedad,
                    'establecimientos_anterior' => $anterior->total_establecimientos,
                    'cantidad_anterior' => $anterior->total_cantidad,
                    'entregas_anterior' => $anterior->numero_entregas,
                    'establecimientos_nuevo' => $nueva->total_establecimientos,
                    'cantidad_nueva' => $nueva->total_cantidad,
                    'entregas_nueva' => $nueva->numero_entregas,
                    'user_id' => $usuario->id,
                ]);
                DB::table('auditoria')->insert([
                    'user_id' => $usuario->id,
                    'evento' => 'distribucion.reemplazada',
                    'entidad' => 'distribuciones',
                    'entidad_id' => $nueva->id,
                    'valores_anteriores' => json_encode(['distribucion_id' => $anterior->id, 'documento_id' => $anterior->documento_id, 'establecimientos' => $anterior->total_establecimientos]),
                    'valores_nuevos' => json_encode(['proceso_id' => $proceso->id, 'cum' => $analisis['cum'], 'documento_id' => $doc->id, 'establecimientos' => $nueva->total_establecimientos, 'novedad' => $novedad]),
                ]);
            });
        } catch (QueryException $e) {
            $this->descartar($ruta, $documentos);
            throw new DomainException(trim(strtok(($e->getPrevious() ?? $e)->getMessage(), "\n")), 0, $e);
        } catch (Throwable $e) {
            $this->descartar($ruta, $documentos);
            throw $e;
        }
    }

    private function descartar(string $ruta, ServicioDocumento $documentos): void
    {
        Storage::disk(ServicioDocumento::DISCO)->delete($ruta);
        $documentos->descartarRutasNuevas();
    }

    /** Guarda la distribucion ya validada (dentro de la transaccion de la remision). */
    public function registrar(Proceso $proceso, Documento $documento, array $analisis, User $usuario): Distribucion
    {
        $id = DB::table('distribuciones')->insertGetId([
            'proceso_id' => $proceso->id,
            'proceso_item_id' => $analisis['item_id'],
            'documento_id' => $documento->id,
            'numero_entregas' => $analisis['numero_entregas'],
            'total_cantidad' => $analisis['total'],
            'total_establecimientos' => count($analisis['lineas']),
            'creado_por' => $usuario->id,
        ]);

        foreach (array_chunk($analisis['lineas'], 500) as $lote) {
            DB::table('distribucion_lineas')->insert(array_map(fn ($l) => [
                'distribucion_id' => $id,
                'establecimiento_id' => $l['establecimiento_id'],
                'cantidad_requerida' => $l['requerida'],
                'modelo_compra' => $l['modelo_compra'],
                'modelo_logistico' => $l['modelo_logistico'],
                'observaciones' => $l['observaciones'],
            ], $lote));

            $ids = DB::table('distribucion_lineas')->where('distribucion_id', $id)
                ->whereIn('establecimiento_id', array_column($lote, 'establecimiento_id'))->pluck('id', 'establecimiento_id');
            $parciales = [];
            foreach ($lote as $l) {
                foreach ($l['parciales'] as $numero => $cantidad) {
                    if ($cantidad > 0) {
                        $parciales[] = ['linea_id' => $ids[$l['establecimiento_id']], 'numero_parcial' => $numero, 'cantidad' => $cantidad];
                    }
                }
            }
            foreach (array_chunk($parciales, 1000) as $grupo) {
                DB::table('distribucion_parciales')->insert($grupo);
            }
        }

        DB::table('auditoria')->insert([
            'user_id' => $usuario->id,
            'evento' => 'distribucion.generada',
            'entidad' => 'distribuciones',
            'entidad_id' => $id,
            'valores_nuevos' => json_encode([
                'proceso_id' => $proceso->id,
                'cum' => $analisis['cum'],
                'documento_id' => $documento->id,
                'establecimientos' => count($analisis['lineas']),
                'cantidad' => $analisis['total'],
                'entregas' => $analisis['numero_entregas'],
            ]),
        ]);

        return Distribucion::findOrFail($id);
    }

    /** Excel con la distribucion completa (para comparar con el archivo cargado). Devuelve la ruta del archivo temporal. */
    public function exportar(Distribucion $distribucion): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'dis').'.xlsx';
        $escritor = new EscritorXlsx;
        $escritor->openToFile($ruta);
        $escritor->getCurrentSheet()->setName('DISTRIBUCION');

        $n = (int) $distribucion->numero_entregas;
        $item = DB::table('proceso_items')->where('id', $distribucion->proceso_item_id)->first();
        $encabezado = ['CUM', 'DESCRIPCIÓN', 'UNICODIGO', 'ENTIDAD', 'PROVINCIA', 'CANTÓN', 'PARROQUIA', 'UBICACIÓN', 'NIVEL', 'TIPOLOGÍA', 'CANTIDAD REQUERIDA'];
        for ($p = 1; $p <= $n; $p++) {
            $encabezado[] = "PARCIAL {$p}";
        }
        $encabezado = [...$encabezado, 'MODELO DE COMPRA', 'MODELO LOGÍSTICO', 'OBSERVACIONES'];
        $escritor->addRow(Row::fromValues($encabezado));

        $consulta = DB::table('distribucion_lineas as l')->join('establecimientos as e', 'e.id', '=', 'l.establecimiento_id')
            ->where('l.distribucion_id', $distribucion->id)->orderBy('e.codigo')
            ->select('l.id', 'l.cantidad_requerida', 'l.modelo_compra', 'l.modelo_logistico', 'l.observaciones', 'e.codigo', 'e.entidad', 'e.provincia', 'e.canton', 'e.parroquia', 'e.ubicacion', 'e.nivel', 'e.tipologia');
        foreach ($consulta->get()->chunk(500) as $lote) {
            $parciales = DB::table('distribucion_parciales')->whereIn('linea_id', $lote->pluck('id'))->get()->groupBy('linea_id');
            foreach ($lote as $l) {
                $porNumero = ($parciales[$l->id] ?? collect())->pluck('cantidad', 'numero_parcial');
                $fila = [$item->cum ?? '', $item->descripcion ?? '', $l->codigo, $l->entidad, $l->provincia, $l->canton, $l->parroquia, $l->ubicacion ?? '', (int) $l->nivel, $l->tipologia, (int) $l->cantidad_requerida];
                for ($p = 1; $p <= $n; $p++) {
                    $fila[] = (int) ($porNumero[$p] ?? 0);
                }
                $escritor->addRow(Row::fromValues([...$fila, $l->modelo_compra ?? '', $l->modelo_logistico ?? '', $l->observaciones ?? '']));
            }
        }
        $escritor->close();

        return $ruta;
    }

    // ---------------------------------------------------------------- lectura y validacion

    /**
     * @param  \Illuminate\Support\Collection<string, object>  $items  items del proceso por CUM normalizado
     * @param  array<int, int>  $yaDistribuidos  ids de items que ya tienen distribucion
     * @param  array<int, string>  $errores  (por referencia) novedades encontradas
     * @return array<string, mixed>|null
     */
    private function analizarArchivo(string $ruta, string $nombre, $items, array $yaDistribuidos, array &$errores, ?int $itemEsperado = null): ?array
    {
        try {
            [$mapa, $filas] = $this->leer($ruta);
        } catch (DomainException $e) {
            $errores[] = $e->getMessage();

            return null;
        } catch (Throwable) {
            $errores[] = 'no se pudo leer el archivo: verifique que sea un Excel .xlsx válido y no esté dañado';

            return null;
        }

        $datos = [];
        $cums = [];
        $codigos = [];
        foreach ($filas as $numero => $celdas) {
            $cum = $this->normalizarCum((string) ($celdas[$mapa['cum']] ?? ''));
            $codigo = $this->normalizarCodigo($celdas[$mapa['codigo']] ?? null);
            if ($cum === '' && $codigo === '') {
                continue; // fila de totales u otra sin datos de distribucion
            }
            if ($codigo === '' && $this->esFilaDeTotales($celdas, $mapa)) {
                continue; // fila de TOTAL (aunque repita el CUM o tenga sumas): no es un establecimiento
            }
            $problemas = [];
            if ($cum === '') {
                $problemas[] = 'falta el CUM';
            }
            if ($codigo === '') {
                $problemas[] = 'falta el UNICODIGO';
            }

            $requerida = $this->entero($celdas[$mapa['requerida']] ?? null);
            if ($requerida === false || $requerida === null) {
                $problemas[] = 'la CANTIDAD REQUERIDA debe ser un número entero';
                $requerida = 0;
            }
            $parciales = [];
            foreach ($mapa['parciales'] as $numeroParcial => $columna) {
                $valor = $this->entero($celdas[$columna] ?? null);
                if ($valor === false) {
                    $problemas[] = "PARCIAL {$numeroParcial} debe ser un número entero";
                    $valor = 0;
                }
                $parciales[$numeroParcial] = $valor ?? 0;
            }
            if ($mapa['parciales'] === []) {
                $parciales = [1 => $requerida];
            } elseif ($problemas === [] && array_sum($parciales) !== $requerida) {
                $problemas[] = 'los parciales ('.implode(' + ', $parciales).' = '.array_sum($parciales).") no suman la cantidad requerida ({$requerida})";
            }

            if ($problemas === [] && $requerida === 0) {
                continue; // establecimiento sin cantidad: no recibe este item
            }
            if ($codigo !== '' && isset($codigos[$codigo])) {
                $problemas[] = "el UNICODIGO {$codigo} está repetido (primera vez en la fila {$codigos[$codigo]})";
            } elseif ($codigo !== '') {
                $codigos[$codigo] = $numero;
            }
            if ($problemas !== []) {
                $errores[] = "Fila {$numero}: ".implode('; ', $problemas).'.';
                continue;
            }

            $cums[$cum] = true;
            $datos[] = [
                'fila' => $numero, 'codigo' => $codigo, 'requerida' => $requerida, 'parciales' => $parciales,
                'modelo_compra' => $this->texto($celdas[$mapa['modelo_compra'] ?? -1] ?? null, 150),
                'modelo_logistico' => $this->texto($celdas[$mapa['modelo_logistico'] ?? -1] ?? null, 150),
                'observaciones' => $this->texto($celdas[$mapa['observaciones'] ?? -1] ?? null, 2000),
            ];
        }

        if ($errores !== []) {
            return null;
        }
        if ($datos === []) {
            $errores[] = 'el archivo no tiene establecimientos con cantidad';

            return null;
        }
        if (count($cums) > 1) {
            $errores[] = 'el archivo debe tener un solo CUM (un distributivo por ítem); trae: '.implode(', ', array_slice(array_keys($cums), 0, 5));

            return null;
        }

        $cum = array_key_first($cums);
        $item = $items->get($cum);
        if ($item === null) {
            $errores[] = "el CUM {$cum} no corresponde a ningún ítem del proceso (CUM del proceso: ".$items->keys()->take(5)->implode(', ').($items->count() > 5 ? '…' : '').')';

            return null;
        }
        if ($itemEsperado !== null && (int) $item->id !== $itemEsperado) {
            $esperado = $items->first(fn ($i) => (int) $i->id === $itemEsperado);
            $errores[] = "el archivo corresponde al CUM {$cum}, no al ítem {$esperado?->cum} que se está reemplazando. Cárguelo en el ítem que corresponde";

            return null;
        }
        if (in_array((int) $item->id, $yaDistribuidos, true)) {
            $errores[] = "el ítem {$cum} ya tiene su distribución cargada";

            return null;
        }

        // establecimientos del catalogo
        $existentes = [];
        foreach (array_chunk(array_keys($codigos), 1000) as $lote) {
            foreach (DB::table('establecimientos')->whereIn('codigo', $lote)->get(['id', 'codigo', 'activo']) as $e) {
                $existentes[$e->codigo] = $e;
            }
        }
        $desconocidos = array_values(array_diff(array_keys($codigos), array_keys($existentes)));
        $inactivos = array_values(array_filter(array_keys($existentes), fn ($c) => ! $existentes[$c]->activo));
        if ($desconocidos !== []) {
            $errores[] = count($desconocidos).' UNICODIGO no existe(n) en el catálogo de establecimientos: '.implode(', ', array_slice($desconocidos, 0, 10)).(count($desconocidos) > 10 ? '…' : '');
        }
        if ($inactivos !== []) {
            $errores[] = count($inactivos).' establecimiento(s) está(n) inactivo(s): '.implode(', ', array_slice($inactivos, 0, 10)).(count($inactivos) > 10 ? '…' : '');
        }

        $total = array_sum(array_column($datos, 'requerida'));
        if ($total !== (int) $item->cantidad) {
            $errores[] = 'la suma de las cantidades requeridas ('.number_format($total, 0, ',', '.').') no coincide con la cantidad del ítem '.$cum.' en el proceso ('.number_format((int) $item->cantidad, 0, ',', '.').')';
        }
        if ($errores !== []) {
            return null;
        }

        $entregas = 1;
        foreach ($datos as $d) {
            foreach ($d['parciales'] as $numeroParcial => $cantidad) {
                if ($cantidad > 0) {
                    $entregas = max($entregas, $numeroParcial);
                }
            }
        }

        return [
            'cum' => $cum,
            'item_id' => (int) $item->id,
            'total' => $total,
            'numero_entregas' => $entregas,
            'lineas' => array_map(fn ($d) => [
                'establecimiento_id' => (int) $existentes[$d['codigo']]->id,
                'requerida' => $d['requerida'],
                'parciales' => $d['parciales'],
                'modelo_compra' => $d['modelo_compra'],
                'modelo_logistico' => $d['modelo_logistico'],
                'observaciones' => $d['observaciones'],
            ], $datos),
        ];
    }

    /**
     * Lee la primera hoja: devuelve [mapa de columnas, filas con datos [numero de fila => celdas]].
     *
     * @return array{0: array<string, mixed>, 1: array<int, array<int, mixed>>}
     */
    private function leer(string $ruta): array
    {
        $lector = new LectorXlsx;
        $lector->open($ruta);
        $mapa = null;
        $filas = [];
        try {
            foreach ($lector->getSheetIterator() as $hoja) {
                $numero = 0;
                foreach ($hoja->getRowIterator() as $fila) {
                    $numero++;
                    $celdas = $fila->toArray();
                    if ($mapa === null) {
                        $mapa = $this->mapaColumnas($celdas);
                        if ($mapa === null && $numero >= self::FILAS_BUSQUEDA_ENCABEZADO) {
                            break;
                        }
                        continue;
                    }
                    $vacia = true;
                    foreach ($celdas as $c) {
                        if (trim((string) $c) !== '') {
                            $vacia = false;
                            break;
                        }
                    }
                    if (! $vacia) {
                        $filas[$numero] = $celdas;
                    }
                }
                break; // solo la primera hoja
            }
        } finally {
            $lector->close();
        }

        if ($mapa === null) {
            throw new DomainException('no se encontró el encabezado: se esperan las columnas CUM/CUDIM, UNICODIGO y CANTIDAD REQUERIDA (más PARCIAL 1, PARCIAL 2… o ENTREGA TOTAL)');
        }

        return [$mapa, $filas];
    }

    /** @return array<string, mixed>|null null si la fila no es el encabezado */
    private function mapaColumnas(array $celdas): ?array
    {
        $mapa = ['parciales' => []];
        $total = null;
        foreach ($celdas as $indice => $texto) {
            $n = strtoupper(preg_replace('/\s+/', ' ', trim(Str::ascii((string) $texto))));
            if ($n === '') {
                continue;
            }
            if (in_array($n, ['CUM/CUDIM', 'CUM / CUDIM', 'CUM', 'CUDIM'], true)) {
                $mapa['cum'] ??= $indice;
            } elseif (in_array($n, ['ESTABLECIMIENTO', 'ESTABLECIMIENTO DE SALUD'], true)) {
                $mapa['establecimiento'] ??= $indice;
            } elseif ($n === 'UNICODIGO') {
                $mapa['codigo'] ??= $indice;
            } elseif (in_array($n, ['CANTIDAD REQUERIDA', 'CANTIDAD'], true)) {
                $mapa['requerida'] ??= $indice;
            } elseif (preg_match('/^PARCIAL[ _]?(\d+)$/', $n, $m)) {
                $mapa['parciales'][(int) $m[1]] = $indice;
            } elseif (in_array($n, ['ENTREGA TOTAL', 'ENTREGA UNICA', 'ENTREGA'], true)) {
                $total ??= $indice;
            } elseif ($n === 'MODELO DE COMPRA') {
                $mapa['modelo_compra'] ??= $indice;
            } elseif ($n === 'MODELO LOGISTICO') {
                $mapa['modelo_logistico'] ??= $indice;
            } elseif (str_starts_with($n, 'OBSERVACIONES')) {
                $mapa['observaciones'] ??= $indice;
            }
        }
        if (! isset($mapa['cum'], $mapa['codigo'], $mapa['requerida'])) {
            return null;
        }
        ksort($mapa['parciales']);
        if ($mapa['parciales'] === [] && $total !== null) {
            $mapa['parciales'] = [1 => $total];
        }

        return $mapa;
    }

    /** Sin UNICODIGO y (con la palabra TOTAL en alguna celda, o sin nombre de establecimiento) = fila de totales. */
    private function esFilaDeTotales(array $celdas, array $mapa): bool
    {
        foreach ($celdas as $celda) {
            if (is_string($celda) && preg_match('/^\s*(sub\s*)?total(es)?\b/iu', $celda)) {
                return true;
            }
        }
        if (isset($mapa['establecimiento'])) {
            return trim((string) ($celdas[$mapa['establecimiento']] ?? '')) === '';
        }

        return false;
    }

    public function normalizarCum(string $cum): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim($cum)));
    }

    /** UNICODIGO: texto sin espacios; un numero de Excel (101) se completa a 6 digitos (000101). */
    public function normalizarCodigo(mixed $valor): string
    {
        if (is_int($valor) || (is_float($valor) && floor($valor) == $valor)) {
            return sprintf('%06d', (int) $valor);
        }

        return trim((string) $valor);
    }

    /** Entero >= 0; null si esta vacio; false si no es un entero valido. */
    private function entero(mixed $valor): int|false|null
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }
        if (is_int($valor)) {
            return $valor >= 0 ? $valor : false;
        }
        if (is_float($valor)) {
            return ($valor >= 0 && floor($valor) == $valor) ? (int) $valor : false;
        }
        $texto = trim((string) $valor);

        return preg_match('/^\d+$/', $texto) ? (int) $texto : false;
    }

    private function texto(mixed $valor, int $max): ?string
    {
        $t = trim((string) preg_replace('/\s+/u', ' ', (string) $valor));

        return $t === '' ? null : mb_substr($t, 0, $max);
    }
}
