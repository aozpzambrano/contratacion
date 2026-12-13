<?php

namespace Tests\Feature\Concerns;

use App\Models\AsignacionProceso;
use App\Models\EstadoMacro;
use App\Models\EstadoProceso;
use App\Models\Fase;
use App\Models\Proceso;
use App\Models\Rol;
use App\Models\Ronda;
use App\Models\TipoProceso;
use App\Models\User;
use App\Services\ServicioDocumento;
use App\Services\ServicioLegalizacion;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Ayudas para armar procesos, asignaciones y documentos en las pruebas. */
trait CreaProcesos
{
    private function proceso(User $creador, string $descripcion = 'Medicamentos de prueba'): Proceso
    {
        $p = new Proceso(['tipo_proceso_id' => TipoProceso::value('id'), 'objeto_contratacion' => $descripcion, 'ronda_id' => $this->rondaPorDefecto()->id]);
        $p->forceFill([
            'creado_por' => $creador->id,
            'estado_macro_id' => EstadoMacro::where('codigo', 'PREPARATORIA')->value('id'),
            'estado_proceso_id' => EstadoProceso::where('codigo', 'INICIO')->value('id'),
        ])->save();

        return $p;
    }

    /** Todo proceso pertenece a una ronda: las pruebas usan esta, salvo que indiquen otra. */
    private function rondaPorDefecto(): Ronda
    {
        return Ronda::firstOrCreate(['anio' => 2026, 'nombre' => 'Ronda de pruebas']);
    }

    private function asignar(Proceso $p, User $usuario, string $rol, User $por): void
    {
        AsignacionProceso::create([
            'proceso_id' => $p->id,
            'user_id' => $usuario->id,
            'rol_id' => Rol::where('codigo', $rol)->value('id'),
            'fase_id' => Fase::where('codigo', 'PREPARATORIA')->value('id'),
            'asignado_por' => $por->id,
        ]);
    }

    /** Deja una oferta seleccionada (favorable) en el proceso, como la deja la Comision Tecnica. Devuelve [oferta_id, proveedor_id]. */
    private function ofertaSeleccionada(Proceso $p): array
    {
        $proveedor = DB::table('proveedores')->insertGetId(['razon_social' => 'Proveedor adjudicado '.$p->id]);
        $publicacion = DB::table('publicaciones')->insertGetId([
            'proceso_id' => $p->id, 'ciclo' => $p->ciclo, 'secuencia' => 1, 'codigo_nc' => 'NC-PRUEBA-'.$p->id,
            'fecha_publicacion' => now(), 'fecha_limite' => now()->addDay(),
        ]);
        $oferta = DB::table('ofertas')->insertGetId([
            'proceso_id' => $p->id, 'publicacion_id' => $publicacion, 'proveedor_id' => $proveedor,
            'estado_oferta_id' => DB::table('estados_oferta')->where('codigo', 'RECIBIDA')->value('id'),
            'creado_por' => $p->creado_por,
        ]);
        // el estado de la oferta solo cambia por transicion: se habilita el cambio solo aqui
        DB::select("select set_config('app.transicion_en_curso', 'ofertas', false)");
        DB::table('ofertas')->where('id', $oferta)->update([
            'estado_oferta_id' => DB::table('estados_oferta')->where('codigo', 'SELECCIONADA')->value('id'),
        ]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");

        return [(int) $oferta, (int) $proveedor];
    }

    /** Carga un documento con una version (archivo) para cumplir los requisitos de la transicion. */
    private function cargarDocumento(Proceso $p, string $tipo, User $usuario): void
    {
        $documento = DB::table('documentos')->insertGetId([
            'proceso_id' => $p->id,
            'tipo_documento_id' => DB::table('tipos_documento')->where('codigo', $tipo)->value('id'),
            'estado_documento_id' => DB::table('estados_documento')->where('codigo', 'BORRADOR')->value('id'),
            'titulo' => $tipo,
            'creado_por' => $usuario->id,
        ]);
        $archivo = DB::table('archivos')->insertGetId([
            'disco' => 'documentos',
            'ruta' => 'pruebas/'.$documento.'.pdf',
            'nombre_original' => $tipo.'.pdf',
            'nombre_interno' => Str::uuid().'.pdf',
            'extension' => 'pdf',
            'mime' => 'application/pdf',
            'tamano_bytes' => 10,
            'hash_sha256' => str_repeat('a', 64),
            'user_id' => $usuario->id,
        ]);
        DB::table('documento_versiones')->insert([
            'documento_id' => $documento, 'numero_version' => 0, 'archivo_id' => $archivo, 'user_id' => $usuario->id,
        ]);
    }

    /** Deja un PDF temporal en el disco (falso) y devuelve [ruta, nombre original], como lo hace la pantalla. */
    private function pdfTemporal(string $nombre, string $contenido = "%PDF-1.4\ncontenido"): array
    {
        $ruta = 'temporal/'.Str::uuid().'.tmp';
        Storage::disk(ServicioDocumento::DISCO)->put($ruta, $contenido);

        return [$ruta, $nombre];
    }

    /** Excel (.xlsx real) con las filas dadas, en el disco temporal: devuelve [ruta, nombre original]. */
    private function xlsxTemporal(array $filas, string $nombre = 'distributivo.xlsx'): array
    {
        $local = tempnam(sys_get_temp_dir(), 'xl').'.xlsx';
        $escritor = new \OpenSpout\Writer\XLSX\Writer;
        $escritor->openToFile($local);
        foreach ($filas as $fila) {
            $escritor->addRow(\OpenSpout\Common\Entity\Row::fromValues($fila));
        }
        $escritor->close();
        $ruta = 'temporal/'.Str::uuid().'.tmp';
        Storage::disk(ServicioDocumento::DISCO)->put($ruta, (string) file_get_contents($local));
        @unlink($local);

        return [$ruta, $nombre];
    }

    /** Dos establecimientos del catalogo para las pruebas (codigos T0001 y T0002). */
    private function establecimientosPrueba(): void
    {
        foreach ([['T0001', 'HOSPITAL DE PRUEBA UNO'], ['T0002', 'CENTRO DE SALUD DE PRUEBA DOS']] as [$codigo, $entidad]) {
            DB::table('establecimientos')->insertOrIgnore([
                'codigo' => $codigo, 'entidad' => $entidad, 'nivel' => 1, 'tipologia' => 'CENTRO DE SALUD',
                'provincia' => 'PICHINCHA', 'canton' => 'QUITO', 'parroquia' => 'CENTRO',
            ]);
        }
    }

    /** Item del proceso con ese CUM (o el primero); si no existe lo crea. */
    private function itemDelProceso(Proceso $p, ?string $cum = null, int $cantidad = 100): object
    {
        $consulta = DB::table('proceso_items')->where('proceso_id', $p->id);
        $item = $cum === null ? (clone $consulta)->orderBy('numero_linea')->first() : (clone $consulta)->where('cum', $cum)->first();
        if ($item) {
            return $item;
        }
        $cum ??= 'CUM-DIS-1';
        $id = DB::table('proceso_items')->insertGetId([
            'proceso_id' => $p->id, 'numero_linea' => (int) DB::table('proceso_items')->where('proceso_id', $p->id)->max('numero_linea') + 1,
            'cum' => $cum, 'descripcion' => 'Item de prueba '.$cum, 'cantidad' => $cantidad,
        ]);

        return DB::table('proceso_items')->find($id);
    }

    /** Distributivo valido del item (Excel real: la cantidad repartida entre dos establecimientos y en dos parciales). */
    private function distributivoTemporal(Proceso $p, ?string $cum = null, string $nombre = 'distributivo.xlsx'): array
    {
        $this->establecimientosPrueba();
        $item = $this->itemDelProceso($p, $cum);
        $cantidad = (int) $item->cantidad;
        $reparto = $cantidad >= 2 ? ['T0001' => intdiv($cantidad, 2), 'T0002' => $cantidad - intdiv($cantidad, 2)] : ['T0001' => $cantidad];
        $filas = [['CUM/CUDIM', 'DESCRIPCIÓN', 'MED/DM', 'UNICODIGO', 'ESTABLECIMIENTO', 'CANTIDAD REQUERIDA', 'PARCIAL 1', 'PARCIAL 2']];
        foreach ($reparto as $codigo => $x) {
            $p1 = (int) round($x * 0.4);
            $filas[] = [$item->cum, $item->descripcion, 'MED', $codigo, 'ESTABLECIMIENTO', $x, $p1, $x - $p1];
        }

        return $this->xlsxTemporal($filas, $nombre);
    }

    /**
     * La unidad requirente remite los documentos legalizados (PARA_LEGALIZAR): PDF firmados de lo que falta
     * legalizar, memorando y datos de la solicitud (o sin ellos con $sinMemorando: los registra el Jefe de Compras por ronda). Requiere Storage::fake del disco "documentos".
     */
    private function remitirLegalizados(Proceso $p, User $unidad, array $horas = [24, 48], string $numero = 'AIL-GER-2026-001-M', array $distributivos = [], array $personal = [], bool $sinMemorando = false): void
    {
        $legalizados = [];
        foreach (app(ServicioDocumento::class)->documentosPorLegalizar($p) as $documento) {
            $legalizados[$documento->id] = $this->pdfTemporal(Str::slug($documento->titulo, '_').'_firmado.pdf');
        }

        // fichas tecnicas, certificados, etc. que aun no tiene el proceso (dos archivos de fichas tecnicas)
        $adicionales = [];
        foreach (app(ServicioLegalizacion::class)->tiposAdicionalesPendientes($p) as $tipo) {
            if ($tipo->codigo === 'DISTRIBUTIVO' && $distributivos !== []) {
                continue; // el Distributivo se entrega por su propio campo
            }
            // el Distributivo es un Excel real (genera la distribucion por establecimiento); los demas tipos, PDF
            $adicionales[$tipo->id] = [$tipo->codigo === 'DISTRIBUTIVO' ? $this->distributivoTemporal($p, null, 'DISTRIBUTIVO_1.xlsx') : $this->pdfTemporal($tipo->codigo.'_1.pdf')];
            if ($tipo->codigo === 'FICHAS_TECNICAS') {
                $adicionales[$tipo->id][] = $this->pdfTemporal($tipo->codigo.'_2.pdf');
            }
        }

        app(ServicioLegalizacion::class)->remitir($p->fresh(), $unidad, $legalizados, $sinMemorando ? ['', ''] : $this->pdfTemporal('memorando.pdf'), $sinMemorando ? '' : $numero, $sinMemorando ? [] : $horas, $adicionales, $distributivos, $personal ?: $this->pdfTemporal('personal_designacion.pdf'));
    }
}
