<?php

namespace App\Console\Commands;

use App\Services\ServicioEstablecimientos;
use DomainException;
use Illuminate\Console\Command;

class ImportarEstablecimientos extends Command
{
    protected $signature = 'establecimientos:importar {archivo? : Ruta del .xlsx, .csv o .tsv (por omision, el listado inicial de database/datos)}';

    protected $description = 'Importa o actualiza el catalogo de establecimientos (por codigo); si el archivo tiene errores no importa nada';

    public function handle(ServicioEstablecimientos $servicio): int
    {
        $ruta = $this->argument('archivo') ?: database_path('datos/establecimientos_iniciales.tsv');
        if (! is_file($ruta)) {
            $this->error("No existe el archivo: {$ruta}");

            return self::FAILURE;
        }

        try {
            $r = $servicio->importar($ruta, pathinfo($ruta, PATHINFO_EXTENSION));
        } catch (DomainException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Establecimientos: {$r['total']} en el archivo; {$r['creados']} creados, {$r['actualizados']} actualizados, {$r['sin_cambios']} sin cambios.");

        return self::SUCCESS;
    }
}
