<?php

namespace App\Console\Commands;

use App\Services\ServicioImportarUsuarios;
use DomainException;
use Illuminate\Console\Command;

class ImportarUsuarios extends Command
{
    protected $signature = 'usuarios:importar {archivo : Ruta del .xlsx (fuera del repositorio)} {--ejecutar : Guarda los usuarios; sin esta opcion solo revisa el archivo}';

    protected $description = 'Crea o actualiza usuarios desde un Excel; clave inicial = parte del correo antes del dominio (deben cambiarla al ingresar)';

    public function handle(ServicioImportarUsuarios $servicio): int
    {
        $ruta = (string) $this->argument('archivo');
        if (! is_file($ruta)) {
            $this->error("No existe el archivo: {$ruta}");

            return self::FAILURE;
        }

        try {
            if (! $this->option('ejecutar')) {
                $a = $servicio->analizar($ruta);
                $nuevos = collect($a['filas'])->whereNull('existente_id')->count();
                $this->info(count($a['filas']).' usuarios en el archivo: '.$nuevos.' nuevos, '.(count($a['filas']) - $nuevos).' ya existen (se actualizan sin tocar su clave).');
                foreach ($a['errores'] as $e) {
                    $this->error($e);
                }
                $this->line($a['errores'] === [] ? 'Revisión sin errores. Ejecute de nuevo con --ejecutar para guardar.' : 'Corrija los errores: no se guardó nada.');

                return $a['errores'] === [] ? self::SUCCESS : self::FAILURE;
            }
            $r = $servicio->importar($ruta);
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Usuarios creados: {$r['creados']}; actualizados: {$r['actualizados']}.");

        return self::SUCCESS;
    }
}
