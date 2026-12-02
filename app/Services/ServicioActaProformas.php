<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\User;
use Carbon\Carbon;
use Dompdf\Dompdf;
use Dompdf\Options;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * "Acta de Constancia de Recepcion de Proformas": PDF que el analista de Compras descarga antes de "Remitir ofertas",
 * firma y vuelve a cargar legalizado en ese mismo formulario.
 *
 * Reune, por cada publicacion del ciclo actual, el codigo de la necesidad, las fechas y las ofertas recibidas
 * (proveedor, RUC/cedula, fecha de entrega y numero de archivos). El responsable que firma es el usuario que descarga,
 * por lo que debe tener registrados su cargo y su No. SERCOP.
 */
class ServicioActaProformas
{
    public const TIPO = 'ACTA_RECEPCION_PROFORMAS';

    private const MESES = [1 => 'enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    public function __construct(
        private readonly ServicioRemisionOfertas $remision,
        private readonly ServicioOferta $ofertas,
    ) {}

    /**
     * Se descarga primero (Publicado, con las ofertas ya registradas), antes de solicitar la designacion de la comision,
     * y puede volver a descargarse mientras se remiten las ofertas.
     */
    public function puedeDescargar(Proceso $proceso, User $usuario): bool
    {
        return $this->remision->puedeSolicitarDesignacion($proceso, $usuario)
            || $this->remision->puedeRemitir($proceso, $usuario);
    }

    /**
     * El analista ya descargo el acta con las ofertas vigentes: despues de la ultima publicacion (entrada a "Publicado")
     * y del ultimo cambio en las ofertas. Mientras no la descargue no puede solicitar la designacion de la comision.
     */
    public function descargadaEnCiclo(Proceso $proceso): bool
    {
        $publicado = DB::table('historial_estados_proceso as h')
            ->join('estados_proceso as e', 'e.id', '=', 'h.estado_destino_id')
            ->where('h.proceso_id', $proceso->id)
            ->where('e.codigo', 'PUBLICADO')
            ->max('h.created_at');
        $ofertas = DB::table('ofertas')->where('proceso_id', $proceso->id)
            ->selectRaw('max(greatest(updated_at, coalesce(deleted_at, updated_at))) as ultimo')->value('ultimo');
        $inicio = collect([$publicado, $ofertas])->filter()->max();

        return DB::table('auditoria')
            ->where('evento', 'proceso.acta_proformas_descargada')
            ->where('entidad', 'procesos')
            ->where('entidad_id', $proceso->id)
            ->when($inicio, fn ($q) => $q->where('created_at', '>=', $inicio))
            ->exists();
    }

    public function nombreArchivo(Proceso $proceso): string
    {
        $codigo = preg_replace('/[^A-Za-z0-9._-]+/', '_', (string) ($proceso->codigo ?: 'proceso-'.$proceso->id));

        return 'Acta_constancia_recepcion_proformas_'.$codigo.'.pdf';
    }

    /**
     * Datos del acta. Bloquea si el usuario no tiene cargo o No. SERCOP (los registra el administrador).
     *
     * @return array<string, mixed>
     */
    public function datos(Proceso $proceso, User $usuario): array
    {
        if (! $this->puedeDescargar($proceso, $usuario)) {
            throw new DomainException('No puede descargar el acta en este momento.');
        }
        if (blank($usuario->cargo) || blank($usuario->no_sercop)) {
            throw new DomainException('Para descargar el acta debe tener registrados su cargo y su No. SERCOP. Comuníquese con el administrador del sistema para actualizar su información.');
        }

        $zona = config('app.zona_usuario');
        $formato = fn ($fecha) => $fecha ? Carbon::parse($fecha)->setTimezone($zona)->format('d/m/Y H:i') : '';
        $porPublicacion = $this->ofertas->resumen($proceso)->groupBy('publicacion');

        $publicaciones = $proceso->publicaciones()->get()->map(function ($p) use ($porPublicacion, $formato) {
            $ofertas = ($porPublicacion[(int) $p->secuencia] ?? collect())->sortBy('id')->values()->map(fn ($o, $i) => [
                'numero' => $i + 1,
                'razon_social' => $o['razon_social'],
                'identificacion' => $o['identificacion'],
                'fecha_entrega' => $formato($o['fecha_entrega']),
                'archivos' => count($o['archivos']),
            ])->all();

            return [
                'numero' => (int) $p->secuencia,
                'codigo_nc' => $p->codigo_nc,
                'fecha_publicacion' => $formato($p->fecha_publicacion),
                'fecha_limite' => $formato($p->fecha_limite),
                'ofertas' => $ofertas,
            ];
        })->all();

        $hoy = Carbon::now($zona);

        return [
            'codigo' => $proceso->codigo,
            'objeto' => $proceso->objeto_contratacion,
            'publicaciones' => $publicaciones,
            'fecha' => 'Quito, '.$hoy->format('d').' de '.self::MESES[(int) $hoy->format('n')].' de '.$hoy->format('Y'),
            'nombre' => $usuario->name,
            'cargo' => $usuario->cargo,
            'no_sercop' => $usuario->no_sercop,
            'encabezado' => $this->imagen('acta_encabezado.jpg'),
            'pie' => $this->imagen('acta_pie.jpg'),
        ];
    }

    /** Genera el PDF (contenido binario) y deja constancia en la auditoria. */
    public function generar(Proceso $proceso, User $usuario): string
    {
        $datos = $this->datos($proceso, $usuario);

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
        $pdf->loadHtml(view('pdf.acta_recepcion_proformas', $datos)->render(), 'UTF-8');
        $pdf->setPaper('A4', 'portrait');
        $pdf->render();

        DB::table('auditoria')->insert([
            'user_id' => $usuario->id,
            'evento' => 'proceso.acta_proformas_descargada',
            'entidad' => 'procesos',
            'entidad_id' => $proceso->id,
            'valores_nuevos' => json_encode(['publicaciones' => count($datos['publicaciones'])]),
        ]);

        return $pdf->output();
    }

    /** Imagen del encabezado o pie como data URI (JPEG: dompdf la incrusta sin necesitar la extension GD). */
    private function imagen(string $archivo): string
    {
        return 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents(resource_path('pdf/'.$archivo)));
    }
}
