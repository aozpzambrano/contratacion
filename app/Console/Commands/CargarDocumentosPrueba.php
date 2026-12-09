<?php

namespace App\Console\Commands;

use App\Support\CargaDocumentosPrueba;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class CargarDocumentosPrueba extends Command
{
    protected $signature = 'prueba:documentos {--limpiar : Elimina los documentos y PDF de prueba en vez de crearlos}';

    protected $description = 'Genera documentos, PDF y memorandos de ronda de prueba para los procesos de la carga MED/BES (observacion «CARGA PRUEBA»)';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Este comando es solo para pruebas; no se ejecuta en produccion.');

            return self::FAILURE;
        }

        $raiz = Storage::disk('documentos')->path('');
        $carga = new CargaDocumentosPrueba(DB::connection()->getPdo(), $raiz);

        if ($this->option('limpiar')) {
            $r = $carga->limpiar();
            $this->info("Eliminados {$r['documentos']} documentos y {$r['archivos']} archivos.");

            return self::SUCCESS;
        }

        $r = $carga->ejecutar(fn (string $m) => $this->line($m));
        $this->info("Procesos con documentos: {$r['procesos']} (omitidos por tener ya documentos: {$r['omitidos']}).");
        $this->info("Documentos creados: {$r['documentos']}; archivos PDF: {$r['archivos']}.");
        $this->info("Memorandos de ronda: {$r['memorandos_ronda']} (solicitudes de ronda nuevas: {$r['solicitudes_ronda']}).");

        return self::SUCCESS;
    }
}
