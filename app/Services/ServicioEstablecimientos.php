<?php

namespace App\Services;

use App\Models\Establecimiento;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Reader\CSV\Options as OpcionesCsv;
use OpenSpout\Reader\CSV\Reader as LectorCsv;
use OpenSpout\Reader\XLSX\Reader as LectorXlsx;

/**
 * Catalogo de establecimientos: alta y correccion desde el panel e importacion masiva (.xlsx, .csv o .tsv).
 *
 * La importacion es "todo o nada": si alguna fila tiene errores no se guarda nada y se informan todas las filas
 * con problemas para corregir el archivo. Si el codigo ya existe se actualizan sus datos; si no, se crea.
 * Los establecimientos que no vienen en el archivo no se tocan (ni se desactivan) y tampoco cambia "activo".
 */
class ServicioEstablecimientos
{
    public const MAX_ERRORES_MOSTRADOS = 20;

    /** Campo => nombres de columna aceptados (sin tildes y en mayusculas). */
    private const COLUMNAS = [
        'codigo' => ['UNICODIGO', 'CODIGO'],
        'entidad' => ['ENTIDAD', 'ESTABLECIMIENTO', 'NOMBRE'],
        'nivel' => ['NIVEL'],
        'tipologia' => ['TIPOLOGIA', 'TIPO_ENTIDAD', '+TIPO_ENTIDAD'],
        'provincia' => ['PROVINCIA'],
        'canton' => ['CANTON'],
        'parroquia' => ['PARROQUIA'],
    ];

    /** Columnas que pueden faltar en el archivo (si no vienen, no se toca ese dato). */
    private const OPCIONALES = [
        'ubicacion' => ['UBICACION', 'DIRECCION'],
    ];

    private const LONGITUDES = ['codigo' => 20, 'entidad' => 250, 'tipologia' => 120, 'provincia' => 80, 'canton' => 120, 'parroquia' => 150, 'ubicacion' => 500];

    /** @return array{total: int, creados: int, actualizados: int, sin_cambios: int} */
    public function importar(string $ruta, string $extension, ?User $usuario = null): array
    {
        $filas = $this->validarFilas($this->leer($ruta, $extension));

        return DB::transaction(function () use ($filas, $usuario) {
            $existentes = DB::table('establecimientos')->get()->keyBy('codigo');
            $nuevos = [];
            $actualizados = 0;
            $sinCambios = 0;
            $ahora = now();

            foreach ($filas as $codigo => $datos) {
                $actual = $existentes->get($codigo);
                if ($actual === null) {
                    $nuevos[] = $datos + ['activo' => true, 'created_at' => $ahora, 'updated_at' => $ahora];
                    continue;
                }
                // una ubicacion en blanco no borra la que ya tiene el establecimiento
                if (array_key_exists('ubicacion', $datos) && $datos['ubicacion'] === null) {
                    unset($datos['ubicacion']);
                }
                $cambio = false;
                foreach ($datos as $campo => $valor) {
                    if ((string) $actual->{$campo} !== (string) $valor) {
                        $cambio = true;
                        break;
                    }
                }
                if ($cambio) {
                    DB::table('establecimientos')->where('id', $actual->id)->update($datos + ['updated_at' => $ahora]);
                    $actualizados++;
                } else {
                    $sinCambios++;
                }
            }
            foreach (array_chunk($nuevos, 500) as $lote) {
                DB::table('establecimientos')->insert($lote);
            }

            $resultado = ['total' => count($filas), 'creados' => count($nuevos), 'actualizados' => $actualizados, 'sin_cambios' => $sinCambios];
            $this->auditar($usuario, 'establecimientos.importado', null, null, $resultado);

            return $resultado;
        });
    }

    /** Alta desde el panel. */
    public function crear(array $datos, ?User $usuario): Establecimiento
    {
        $datos = $this->normalizar($datos);
        if (Establecimiento::where('codigo', $datos['codigo'])->exists()) {
            throw new DomainException("Ya existe un establecimiento con el código {$datos['codigo']}.");
        }

        return DB::transaction(function () use ($datos, $usuario) {
            $registro = Establecimiento::create($datos + ['activo' => true]);
            $this->auditar($usuario, 'establecimientos.creado', $registro->id, null, $registro->only(array_keys($datos)));

            return $registro;
        });
    }

    /** Correccion desde el panel (incluye activar o desactivar). */
    public function actualizar(Establecimiento $registro, array $datos, ?User $usuario): Establecimiento
    {
        $activo = array_key_exists('activo', $datos) ? (bool) $datos['activo'] : $registro->activo;
        $datos = $this->normalizar($datos);
        if (Establecimiento::where('codigo', $datos['codigo'])->whereKeyNot($registro->id)->exists()) {
            throw new DomainException("Ya existe otro establecimiento con el código {$datos['codigo']}.");
        }

        return DB::transaction(function () use ($registro, $datos, $activo, $usuario) {
            $antes = $registro->only([...array_keys($datos), 'activo']);
            $registro->update($datos + ['activo' => $activo]);
            $this->auditar($usuario, 'establecimientos.actualizado', $registro->id, $antes, $registro->only([...array_keys($datos), 'activo']));

            return $registro;
        });
    }

    /** @return array{codigo: string, entidad: string, nivel: int, tipologia: string, provincia: string, canton: string, parroquia: string} */
    private function normalizar(array $datos): array
    {
        $limpio = [];
        foreach (array_keys(self::COLUMNAS) as $campo) {
            $limpio[$campo] = $this->limpiar($datos[$campo] ?? '');
        }
        $limpio['nivel'] = (int) $limpio['nivel'];
        if (array_key_exists('ubicacion', $datos)) {
            $limpio['ubicacion'] = $this->limpiar($datos['ubicacion']) ?: null;
        }

        return $limpio;
    }

    private function limpiar(mixed $valor): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', (string) $valor));
    }

    /**
     * Lee el archivo y devuelve las filas con datos: [numero de fila en el archivo => [campo => valor]].
     *
     * @return array<int, array<string, mixed>>
     */
    private function leer(string $ruta, string $extension): array
    {
        $extension = strtolower(ltrim($extension, '.'));
        if ($extension === 'xlsx') {
            $lector = new LectorXlsx;
        } elseif (in_array($extension, ['csv', 'tsv', 'txt'], true)) {
            $opciones = new OpcionesCsv;
            $opciones->FIELD_DELIMITER = $this->delimitador($ruta, $extension);
            if ($opciones->FIELD_DELIMITER === "\t") {
                // en los archivos con tabuladores las comillas son parte del nombre (ej. LA "T"), no delimitan campos
                $opciones->FIELD_ENCLOSURE = "\x01";
            }
            $lector = new LectorCsv($opciones);
        } else {
            throw new DomainException('Formato no admitido. Use un archivo .xlsx, .csv o .tsv.');
        }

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
                        if ($this->filaVacia($celdas)) {
                            continue;
                        }
                        $mapa = $this->mapaColumnas($celdas);
                        continue;
                    }
                    if ($this->filaVacia($celdas)) {
                        continue;
                    }
                    $datos = [];
                    foreach ($mapa as $campo => $indice) {
                        $valor = $celdas[$indice] ?? null;
                        // un codigo numerico de Excel pierde los ceros a la izquierda: se completa a 6 digitos (ej. 101 => 000101)
                        if ($campo === 'codigo' && (is_int($valor) || (is_float($valor) && floor($valor) == $valor))) {
                            $valor = sprintf('%06d', (int) $valor);
                        }
                        $datos[$campo] = is_float($valor) && floor($valor) == $valor ? (string) (int) $valor : $valor;
                    }
                    $filas[$numero] = $datos;
                }
                break; // solo la primera hoja
            }
        } finally {
            $lector->close();
        }
        if ($mapa === null) {
            throw new DomainException('El archivo está vacío.');
        }

        return $filas;
    }

    /** @return array<string, int> campo => indice de columna */
    private function mapaColumnas(array $encabezado): array
    {
        $normalizados = [];
        foreach ($encabezado as $indice => $texto) {
            $normalizados[$indice] = strtoupper(Str::ascii($this->limpiar($texto)));
        }
        $mapa = [];
        $faltan = [];
        foreach (self::COLUMNAS as $campo => $nombres) {
            $indice = null;
            foreach ($nombres as $nombre) {
                $encontrado = array_search($nombre, $normalizados, true);
                if ($encontrado !== false) {
                    $indice = $encontrado;
                    break;
                }
            }
            if ($indice === null) {
                $faltan[] = $nombres[0];
            } else {
                $mapa[$campo] = $indice;
            }
        }
        foreach (self::OPCIONALES as $campo => $nombres) {
            foreach ($nombres as $nombre) {
                $encontrado = array_search($nombre, $normalizados, true);
                if ($encontrado !== false) {
                    $mapa[$campo] = $encontrado;
                    break;
                }
            }
        }
        if ($faltan !== []) {
            throw new DomainException('Faltan columnas en el encabezado: '.implode(', ', $faltan).'. Se esperan: UNICODIGO, ENTIDAD, PROVINCIA, CANTÓN, PARROQUIA, NIVEL y TIPOLOGIA (y, opcional, UBICACION).');
        }

        return $mapa;
    }

    private function filaVacia(array $celdas): bool
    {
        foreach ($celdas as $celda) {
            if (trim((string) $celda) !== '') {
                return false;
            }
        }

        return true;
    }

    private function delimitador(string $ruta, string $extension): string
    {
        if ($extension === 'tsv') {
            return "\t";
        }
        $flujo = fopen($ruta, 'rb');
        $linea = $flujo ? (string) fgets($flujo) : '';
        if ($flujo) {
            fclose($flujo);
        }
        foreach (["\t", ';'] as $candidato) {
            if (str_contains($linea, $candidato)) {
                return $candidato;
            }
        }

        return ',';
    }

    /**
     * Valida todas las filas; si alguna falla informa todas (hasta MAX_ERRORES_MOSTRADOS) y no se guarda nada.
     *
     * @param  array<int, array<string, mixed>>  $filas
     * @return array<string, array<string, mixed>> codigo => datos limpios
     */
    private function validarFilas(array $filas): array
    {
        $errores = [];
        $validas = [];
        $vistos = [];
        foreach ($filas as $numero => $fila) {
            $datos = $this->normalizar($fila);
            $problemas = [];
            foreach (self::COLUMNAS as $campo => $nombres) {
                if ($campo !== 'nivel' && $datos[$campo] === '') {
                    $problemas[] = 'falta '.$nombres[0];
                }
            }
            if ($datos['codigo'] !== '' && ! preg_match('/^[A-Za-z0-9-]+$/', $datos['codigo'])) {
                $problemas[] = 'el código solo admite letras, números y guion';
            }
            $nivel = $this->limpiar($fila['nivel'] ?? '');
            if ($nivel === '') {
                $problemas[] = 'falta NIVEL';
            } elseif (! preg_match('/^[1-9][0-9]?$/', $nivel)) {
                $problemas[] = 'NIVEL debe ser un número entero positivo';
            }
            foreach (self::LONGITUDES as $campo => $maximo) {
                if (mb_strlen((string) ($datos[$campo] ?? '')) > $maximo) {
                    $problemas[] = strtoupper($campo)." supera {$maximo} caracteres";
                }
            }
            if ($datos['codigo'] !== '') {
                if (isset($vistos[$datos['codigo']])) {
                    $problemas[] = "el código {$datos['codigo']} está repetido (primera vez en la fila {$vistos[$datos['codigo']]})";
                } else {
                    $vistos[$datos['codigo']] = $numero;
                }
            }
            if ($problemas !== []) {
                $errores[] = "Fila {$numero}: ".implode('; ', $problemas).'.';
                continue;
            }
            $validas[$datos['codigo']] = $datos;
        }
        if ($errores !== []) {
            $total = count($errores);
            $mostrar = array_slice($errores, 0, self::MAX_ERRORES_MOSTRADOS);
            if ($total > count($mostrar)) {
                $mostrar[] = 'y '.($total - count($mostrar)).' filas más con errores.';
            }
            throw new DomainException("El archivo tiene {$total} fila(s) con errores y no se importó nada. Corríjalo y vuelva a subirlo.\n".implode("\n", $mostrar));
        }
        if ($validas === []) {
            throw new DomainException('El archivo no tiene filas con datos.');
        }

        return $validas;
    }

    private function auditar(?User $usuario, string $evento, ?int $id, ?array $antes, array $despues): void
    {
        DB::table('auditoria')->insert([
            'user_id' => $usuario?->id,
            'evento' => $evento,
            'entidad' => 'establecimientos',
            'entidad_id' => $id,
            'valores_anteriores' => $antes === null ? null : json_encode($antes),
            'valores_nuevos' => json_encode($despues),
            'ip' => request()->ip(),
        ]);
    }
}
