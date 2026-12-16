<?php

namespace App\Services;

use App\Models\Rol;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use OpenSpout\Reader\XLSX\Reader as LectorXlsx;

/**
 * Crea o actualiza usuarios desde un Excel (cedula, nombre, correo, unidad, cargo y rol). Los usuarios nuevos reciben como clave
 * inicial la parte del correo anterior al dominio y deben cambiarla al ingresar. Si el archivo tiene errores no se guarda nada.
 * La clave nunca se escribe en el proyecto: se calcula al importar a partir del correo.
 */
class ServicioImportarUsuarios
{
    /** Nombre del rol en el Excel => codigo del rol. */
    public const ROLES = [
        'compras - jefe' => 'COMPRAS_JEFE',
        'compras - analista' => 'COMPRAS_ANALISTA',
    ];

    private const COLUMNAS = [
        'cedula' => ['NUMERO DE CEDULA', 'CEDULA'],
        'nombre' => ['APELLIDOS Y NOMBRES', 'NOMBRE', 'NOMBRES'],
        'correo' => ['CORREO ELECTRONICO', 'CORREO', 'EMAIL'],
        'unidad' => ['UNIDAD ADMINISTRATIVA', 'UNIDAD'],
        'cargo' => ['DENOMINACION DEL CARGO', 'CARGO'],
        'rol' => ['ROL'],
    ];

    /**
     * @return array{filas: array<int, array<string,mixed>>, errores: array<int,string>}
     */
    public function analizar(string $ruta): array
    {
        $filas = $this->leer($ruta);
        $errores = [];
        $vistos = ['cedula' => [], 'correo' => []];
        $roles = Rol::query()->whereIn('codigo', array_values(self::ROLES))->pluck('id', 'codigo');

        foreach ($filas as $n => &$f) {
            $dondeEsta = "Fila {$n}: ";
            if (! preg_match('/^\d{10}$/', $f['cedula'])) {
                $errores[] = $dondeEsta.'la cédula debe tener 10 dígitos.';
            }
            if ($f['nombre'] === '') {
                $errores[] = $dondeEsta.'falta el nombre.';
            }
            if (! filter_var($f['correo'], FILTER_VALIDATE_EMAIL)) {
                $errores[] = $dondeEsta."correo no válido ({$f['correo']}).";
            }
            foreach (['cargo' => 120, 'unidad' => 120, 'nombre' => 255] as $campo => $max) {
                if (mb_strlen($f[$campo]) > $max) {
                    $errores[] = $dondeEsta."{$campo} supera {$max} caracteres.";
                }
            }
            $codigo = self::ROLES[mb_strtolower($f['rol'])] ?? null;
            if ($codigo === null || ! isset($roles[$codigo])) {
                $errores[] = $dondeEsta."rol desconocido ({$f['rol']}).";
            }
            $f['rol_codigo'] = $codigo;
            foreach (['cedula', 'correo'] as $c) {
                $clave = mb_strtolower($f[$c]);
                if (isset($vistos[$c][$clave])) {
                    $errores[] = $dondeEsta."{$c} repetido (también en la fila {$vistos[$c][$clave]}).";
                }
                $vistos[$c][$clave] = $n;
            }
            $existente = User::query()->where('email', $f['correo'])->orWhere('cedula', $f['cedula'])->get();
            if ($existente->count() > 1) {
                $errores[] = $dondeEsta.'la cédula y el correo pertenecen a usuarios distintos.';
            }
            $f['existente_id'] = $existente->first()?->id;
        }
        unset($f);

        return ['filas' => $filas, 'errores' => $errores];
    }

    /** @return array{creados:int, actualizados:int} */
    public function importar(string $ruta): array
    {
        $a = $this->analizar($ruta);
        if ($a['errores'] !== []) {
            throw new DomainException("El archivo tiene errores y no se importó nada:\n- ".implode("\n- ", array_slice($a['errores'], 0, 30)));
        }

        $creados = $actualizados = 0;
        DB::transaction(function () use ($a, &$creados, &$actualizados) {
            foreach ($a['filas'] as $f) {
                $datos = ['name' => $f['nombre'], 'email' => $f['correo'], 'cedula' => $f['cedula'], 'cargo' => $f['cargo'], 'unidad' => $f['unidad'], 'activo' => true];
                if ($f['existente_id']) {
                    $u = User::findOrFail($f['existente_id']);
                    $u->fill($datos)->save();   // no toca la clave de quien ya existe
                    $actualizados++;
                } else {
                    $u = new User;
                    $u->fill($datos + ['password' => Hash::make(strstr($f['correo'], '@', true)), 'debe_cambiar_clave' => true])->save();
                    $creados++;
                }
                $u->roles()->syncWithoutDetaching([Rol::where('codigo', $f['rol_codigo'])->value('id')]);
            }
        });

        return ['creados' => $creados, 'actualizados' => $actualizados];
    }

    /** @return array<int, array<string,string>> numero de fila => datos */
    private function leer(string $ruta): array
    {
        if (strtolower(pathinfo($ruta, PATHINFO_EXTENSION)) !== 'xlsx') {
            throw new DomainException('Use un archivo .xlsx.');
        }
        $lector = new LectorXlsx;
        $lector->open($ruta);
        $mapa = null;
        $filas = [];
        try {
            foreach ($lector->getSheetIterator() as $hoja) {
                $numero = 0;
                foreach ($hoja->getRowIterator() as $fila) {
                    $numero++;
                    $celdas = array_map(fn ($c) => trim((string) $c), $fila->toArray());
                    if ($mapa === null) {
                        $mapa = $this->mapa($celdas);
                        continue;
                    }
                    if (implode('', $celdas) === '') {
                        continue;
                    }
                    $f = [];
                    foreach ($mapa as $campo => $indice) {
                        $f[$campo] = preg_replace('/\s+/u', ' ', $celdas[$indice] ?? '');
                    }
                    // Excel guarda como numero las cedulas que empiezan en 0 y las deja de 9 digitos
                    $f['cedula'] = (ctype_digit($f['cedula']) && strlen($f['cedula']) === 9) ? '0'.$f['cedula'] : $f['cedula'];
                    $f['correo'] = mb_strtolower($f['correo']);
                    $filas[$numero] = $f;
                }
                break;   // solo la primera hoja
            }
        } finally {
            $lector->close();
        }
        if ($filas === []) {
            throw new DomainException('El archivo no tiene usuarios.');
        }

        return $filas;
    }

    private function mapa(array $encabezado): array
    {
        $norm = fn (string $t) => strtoupper(strtr(trim($t), ['Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'á' => 'A', 'é' => 'E', 'í' => 'I', 'ó' => 'O', 'ú' => 'U', 'Ñ' => 'N', 'ñ' => 'N']));
        $mapa = [];
        foreach (self::COLUMNAS as $campo => $alias) {
            foreach ($encabezado as $i => $texto) {
                if (in_array($norm($texto), $alias, true)) {
                    $mapa[$campo] = $i;
                    break;
                }
            }
            if (! isset($mapa[$campo])) {
                throw new DomainException("Falta la columna «{$alias[0]}».");
            }
        }

        return $mapa;
    }
}
