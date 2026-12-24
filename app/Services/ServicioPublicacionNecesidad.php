<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\Ronda;
use App\Models\SolicitudPublicacionRonda;
use App\Models\User;
use Carbon\Carbon;
use DomainException;
use Dompdf\Dompdf;
use Dompdf\Options;
use Illuminate\Support\Facades\DB;

/**
 * "Publicación de Necesidad de Bienes Estratégicos": PDF con los procesos de un memorando de solicitud de publicación de la ronda
 * (Proceso, Descripción, NC de publicación, Link, Fecha de inicio y Fecha límite) para UNA de las publicaciones solicitadas.
 * Si algún proceso del memorando aún no tiene registrada esa publicación (o le falta el código NC o el enlace) no se genera el
 * documento y se avisa de qué procesos faltan.
 */
class ServicioPublicacionNecesidad
{
    public function puedeDescargar(Ronda $ronda, User $usuario): bool
    {
        return $usuario->tienePermiso(ServicioRonda::PERMISO) && $ronda->solicitudes()->exists();
    }

    /** Memorandos de la ronda (id => "tipo — número"). */
    public function memorandos(Ronda $ronda): array
    {
        return $ronda->solicitudes()->with('tipoProceso:id,nombre')->orderBy('id')->get()
            ->mapWithKeys(fn (SolicitudPublicacionRonda $s) => [$s->id => $s->tipoProceso->nombre.' — '.$s->numero_memorando])->all();
    }

    /** Publicaciones pedidas en el memorando (numero => "1.ª: 48 h (2 días)"). */
    public function publicaciones(SolicitudPublicacionRonda $solicitud): array
    {
        return $solicitud->detalle->mapWithKeys(fn ($d) => [(int) $d->numero_publicacion => "Publicación {$d->numero_publicacion} (".\App\Models\SolicitudPublicacion::textoHoras((int) $d->horas).($d->solo_si_sin_ofertas ? ', solo si no se reciben ofertas' : '').')'])->all();
    }

    public function nombreArchivo(SolicitudPublicacionRonda $solicitud, int $numero): string
    {
        return preg_replace('/[^A-Za-z0-9._-]+/', '_', $solicitud->numero_memorando).'_PUBLICACION_'.$numero.'.pdf';
    }

    /**
     * Filas del documento y procesos a los que les falta información.
     *
     * @return array{filas: array<int, array<string, string>>, faltantes: array<int, string>}
     */
    public function datos(SolicitudPublicacionRonda $solicitud, int $numero): array
    {
        $zona = config('app.zona_usuario');
        $formato = fn ($fecha) => $fecha ? Carbon::parse($fecha)->setTimezone($zona)->format('d/m/Y H:i') : '';

        $procesos = $solicitud->procesos()->orderBy('procesos.codigo')->orderBy('procesos.id')->get();
        $publicaciones = DB::table('publicaciones')->whereIn('proceso_id', $procesos->pluck('id'))->where('secuencia', $numero)
            ->get()->groupBy('proceso_id')
            ->map(fn ($filas, $id) => $filas->firstWhere('ciclo', $procesos->firstWhere('id', $id)?->ciclo));

        $filas = [];
        $faltantes = [];
        foreach ($procesos as $p) {
            /** @var Proceso $p */
            $pub = $publicaciones->get($p->id);
            $nombre = $p->codigo ?: 'N.° '.$p->id;
            if ($pub === null) {
                $faltantes[] = $nombre.' (sin la publicación '.$numero.')';

                continue;
            }
            $falta = collect([blank($pub->codigo_nc) ? 'NC de publicación' : null, blank($pub->enlace) ? 'enlace' : null])->filter()->implode(' y ');
            if ($falta !== '') {
                $faltantes[] = $nombre.' (falta '.$falta.')';

                continue;
            }
            $filas[] = [
                'proceso' => $nombre,
                'descripcion' => (string) $p->objeto_contratacion,
                'nc' => (string) $pub->codigo_nc,
                'enlace' => (string) $pub->enlace,
                'inicio' => $formato($pub->fecha_publicacion),
                'limite' => $formato($pub->fecha_limite),
            ];
        }

        return ['filas' => $filas, 'faltantes' => $faltantes];
    }

    /** Genera el PDF (contenido binario). Lanza DomainException con los procesos pendientes si falta información. */
    public function generar(SolicitudPublicacionRonda $solicitud, int $numero, User $usuario): string
    {
        if (! $usuario->tienePermiso(ServicioRonda::PERMISO)) {
            throw new DomainException('No tiene permiso para descargar este documento.');
        }
        if (! in_array($numero, array_keys($this->publicaciones($solicitud)), true)) {
            throw new DomainException('El memorando no solicitó esa publicación.');
        }
        $d = $this->datos($solicitud, $numero);
        if ($d['faltantes'] !== []) {
            throw new DomainException('Aún no está registrada la información de la publicación '.$numero.' de estos procesos: '.implode('; ', $d['faltantes']).'.');
        }
        if ($d['filas'] === []) {
            throw new DomainException('El memorando no tiene procesos.');
        }

        $directorio = storage_path('framework/cache/dompdf');
        if (! is_dir($directorio)) {
            @mkdir($directorio, 0775, true);
        }
        $opciones = new Options;
        $opciones->set('defaultFont', 'Helvetica');
        $opciones->set('isRemoteEnabled', false);
        $opciones->set('tempDir', $directorio);
        $opciones->set('fontDir', $directorio);
        $opciones->set('fontCache', $directorio);

        $pdf = new Dompdf($opciones);
        $pdf->loadHtml(view('pdf.publicacion_necesidad', [
            'filas' => $d['filas'],
            'fondo' => 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents(resource_path('pdf/membrete_pagina.jpg'))),
        ])->render(), 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();

        DB::table('auditoria')->insert([
            'user_id' => $usuario->id,
            'evento' => 'ronda.publicacion_necesidad_descargada',
            'entidad' => 'solicitudes_publicacion_ronda',
            'entidad_id' => $solicitud->id,
            'valores_nuevos' => json_encode(['publicacion' => $numero, 'procesos' => count($d['filas'])]),
        ]);

        return $pdf->output();
    }
}
