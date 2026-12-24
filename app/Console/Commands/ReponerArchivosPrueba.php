<?php

namespace App\Console\Commands;

use App\Support\PdfSimple;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Repone los PDF que estan registrados en la base pero no existen en el disco de documentos (p. ej. al clonar el proyecto en
 * otro equipo: la base trae los registros, pero no la carpeta de archivos). Cada PDF repuesto es un PDF en blanco de prueba con
 * el nombre del proceso y del documento. Solo para pruebas: no se ejecuta en produccion.
 */
class ReponerArchivosPrueba extends Command
{
    protected $signature = 'prueba:reponer-archivos {--simular : Solo lista lo que falta, sin crear nada}';

    protected $description = 'Crea PDF en blanco de prueba para los archivos registrados que no existen en el disco (solo pruebas)';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Este comando es solo para pruebas; no se ejecuta en produccion.');

            return self::FAILURE;
        }
        $simular = (bool) $this->option('simular');

        $faltan = [];
        foreach (DB::table('archivos')->orderBy('id')->cursor() as $a) {
            if (! Storage::disk($a->disco)->exists($a->ruta)) {
                $faltan[] = $a;
            }
        }

        $pdf = 0;
        $otros = [];
        $reposiciones = [];
        foreach ($faltan as $a) {
            if (strtolower((string) $a->extension) !== 'pdf') {
                $otros[] = "{$a->ruta} ({$a->nombre_original})";

                continue;
            }
            $pdf++;
            $reposiciones[] = $a;
        }

        // memorandos de ronda: su PDF esta en solicitudes_publicacion_ronda (no en «archivos»)
        $memorandos = [];
        foreach (DB::table('solicitudes_publicacion_ronda')->select('id', 'archivo_ruta', 'archivo_nombre')->orderBy('id')->cursor() as $m) {
            if ($m->archivo_ruta !== null && ! Storage::disk('documentos')->exists($m->archivo_ruta)) { // los de la carga inicial no tienen PDF
                $memorandos[] = $m;
            }
        }

        $this->info("Archivos registrados sin archivo en disco: ".count($faltan)." (PDF: {$pdf}; otros: ".count($otros).'); memorandos de ronda sin PDF: '.count($memorandos).'.');
        if ($simular) {
            return self::SUCCESS;
        }

        $creados = 0;
        DB::transaction(function () use ($reposiciones, &$creados) {
            DB::statement('ALTER TABLE archivos DISABLE TRIGGER USER');
            try {
                foreach ($reposiciones as $a) {
                    $contexto = $this->contexto((int) $a->id);
                    $bytes = PdfSimple::generar($contexto['titulo'], [
                        'Proceso: '.$contexto['proceso'],
                        'Documento: '.$contexto['documento'],
                        'Archivo original: '.$a->nombre_original,
                        '',
                        'PDF en blanco generado para reponer un archivo que no existe en este equipo.',
                    ]);
                    Storage::disk($a->disco)->put($a->ruta, $bytes);
                    DB::table('archivos')->where('id', $a->id)->update(['tamano_bytes' => strlen($bytes), 'hash_sha256' => hash('sha256', $bytes), 'mime' => 'application/pdf']);
                    $creados++;
                }
            } finally {
                DB::statement('ALTER TABLE archivos ENABLE TRIGGER USER');
            }
        });

        foreach ($memorandos as $m) {
            Storage::disk('documentos')->put($m->archivo_ruta, PdfSimple::generar('Memorando de solicitud de publicacion (en blanco)', [
                'Archivo original: '.$m->archivo_nombre, '', 'PDF en blanco generado para reponer un archivo que no existe en este equipo.',
            ]));
        }

        $this->info("PDF repuestos: {$creados}; memorandos de ronda repuestos: ".count($memorandos).'.');
        if ($otros !== []) {
            $this->warn(count($otros).' archivo(s) que no son PDF siguen sin existir (vuelva a cargarlos desde la pantalla, p. ej. distributivos Excel o fijos con el seeder):');
            foreach (array_slice($otros, 0, 15) as $o) {
                $this->line("  - {$o}");
            }
        }

        return self::SUCCESS;
    }

    /** @return array{titulo: string, proceso: string, documento: string} */
    private function contexto(int $archivoId): array
    {
        $f = DB::table('documento_versiones as v')
            ->join('documentos as d', 'd.id', '=', 'v.documento_id')
            ->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->join('procesos as p', 'p.id', '=', 'd.proceso_id')
            ->where('v.archivo_id', $archivoId)
            ->select('t.nombre as tipo', 'd.titulo', 'p.codigo', 'p.id as proceso_id')->first();
        if ($f === null) {
            $f = DB::table('legalizaciones as l')
                ->join('documento_versiones as v', 'v.id', '=', 'l.documento_version_id')
                ->join('documentos as d', 'd.id', '=', 'v.documento_id')
                ->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
                ->join('procesos as p', 'p.id', '=', 'd.proceso_id')
                ->where('l.archivo_id', $archivoId)
                ->select('t.nombre as tipo', 'd.titulo', 'p.codigo', 'p.id as proceso_id')->first();
        }
        if ($f === null) {
            return ['titulo' => 'Documento de prueba (en blanco)', 'proceso' => '-', 'documento' => '-'];
        }

        return [
            'titulo' => $f->tipo.' (en blanco)',
            'proceso' => $f->codigo ?: 'proceso '.$f->proceso_id,
            'documento' => (string) $f->titulo,
        ];
    }
}
