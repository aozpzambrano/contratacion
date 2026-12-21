<?php

namespace Tests\Feature;

use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Models\User;
use App\Services\ServicioDistribucion;
use App\Services\ServicioDocumento;
use App\Services\ServicioEntregas;
use App\Services\ServicioEjecucion;
use App\Services\ServicioExpedientePublicacion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;
use ZipArchive;

/** Entrega 24: «Generar Expediente» lleva la Fase Contractual (orden de compra, designacion del administrador, ejecucion). */
class ExpedienteContractualTest extends TestCase
{

    use CreaProcesos;
    use RefreshDatabase;

    private ServicioEjecucion $ejecucion;

    private User $unidad;

    private User $jefeAdmin;

    private User $administrador;

    private User $otroAdministrador;

    private User $analista;

    private Proceso $proceso;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ServicioDocumento::DISCO);
        $this->ejecucion = app(ServicioEjecucion::class);
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->jefeAdmin = User::factory()->conRoles('JEFE_ADMIN_CONTRATO')->create();
        $this->administrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $this->otroAdministrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();

        // proceso en Administracion de Contrato (fase Ejecucion Contractual) con su administrador asignado
        $this->proceso = $this->proceso($this->unidad, 'Contrato en ejecucion');
        DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
        DB::table('procesos')->where('id', $this->proceso->id)->update([
            'estado_proceso_id' => DB::table('estados_proceso')->where('codigo', 'ADMINISTRACION_CONTRATO')->value('id'),
            'estado_macro_id' => DB::table('estados_macro')->where('codigo', 'EJECUCION_CONTRACTUAL')->value('id'),
        ]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");
        $this->proceso = $this->proceso->fresh();
        $this->asignar($this->proceso, $this->administrador, 'ADMIN_CONTRATO', $this->jefeAdmin);

        // orden de compra y plan de entregas (una entrega al 100 %): sin el plan no se habilita la gestion del contrato
        [$oferta, $proveedor] = $this->ofertaSeleccionada($this->proceso);
        DB::table('ordenes_compra')->insert([
            'proceso_id' => $this->proceso->id, 'oferta_id' => $oferta, 'proveedor_id' => $proveedor,
            'numero' => 'OC-PRUEBA-001', 'fecha_orden' => '2026-12-01',
        ]);
        app(ServicioEntregas::class)->guardarPlan($this->proceso, $this->administrador, [
            ['porcentaje' => 80, 'fecha_maxima' => '2026-12-12'], ['porcentaje' => 20, 'fecha_maxima' => '2026-12-29'],
        ]);
    }

    /** Genera la distribucion del item como lo hace la remision de documentos legalizados. */
    private function generarDistribucion(): void
    {
        $servicio = app(ServicioDistribucion::class);
        $tipo = TipoDocumento::where('codigo', 'DISTRIBUTIVO')->firstOrFail();
        [$ruta, $nombre] = $this->distributivoTemporal($this->proceso, 'CUM-X');
        $analisis = $servicio->analizar($this->proceso, [[$ruta, $nombre]], $tipo)[0];
        DB::transaction(function () use ($servicio, $tipo, $ruta, $nombre, $analisis) {
            $doc = app(ServicioDocumento::class)->guardarInterno($this->proceso, $tipo, 'Distributivo CUM-X', $ruta, $nombre, null, $this->administrador);
            DB::select('select aplicar_transicion_documento(?, ?, ?, ?)', [$doc->id, 'registrar_sin_revision', $this->administrador->id, null]);
            $servicio->registrar($this->proceso, $doc, $analisis, $this->administrador);
        });
    }

    private function tipoId(string $codigo): int
    {
        return (int) TipoDocumento::where('codigo', $codigo)->value('id');
    }

    /** Registra un documento interno (como los que cargan Compras o el administrador) y lo deja vigente. */
    private function documento(string $codigo, string $titulo): void
    {
        [$ruta, $nombre] = $this->pdfTemporal($titulo.'.pdf');
        app(ServicioDocumento::class)->guardarInterno($this->proceso, TipoDocumento::where('codigo', $codigo)->firstOrFail(), $titulo, $ruta, $nombre, null, $this->administrador);
    }

    private function opciones(): \Illuminate\Support\Collection
    {
        return app(ServicioExpedientePublicacion::class)->opciones($this->proceso->fresh(), $this->administrador->fresh());
    }

    private function carpetaDe(string $etiquetaParcial): ?array
    {
        $o = $this->opciones()->first(fn ($x) => str_contains($x['etiqueta'], $etiquetaParcial));

        return $o ? [$o['fase'], $o['carpeta']] : null;
    }

    public function test_los_documentos_contractuales_y_de_ejecucion_van_a_la_fase_contractual(): void
    {
        $this->documento('ORDEN_COMPRA', 'OC firmada');
        $this->documento('DESIGNACION_ADMINISTRADOR', 'Designacion firmada');
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('FACTURA'), 'Factura 001', [$this->pdfTemporal('f.pdf')]);
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('SOLICITUD_PAGO'), null, [$this->pdfTemporal('p.pdf')]);
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('ORDEN_DISTRIBUCION'), null, [$this->pdfTemporal('d.pdf')]);
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('ACTA_ENTREGA_RECEPCION_PROVISIONAL'), null, [$this->pdfTemporal('a.pdf')]);
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('INFORME_ADMINISTRACION'), null, [$this->pdfTemporal('i.pdf')]);
        $this->ejecucion->registrar($this->proceso, $this->administrador, null, null, [$this->pdfTemporal('libre.pdf')]);

        $C = ServicioExpedientePublicacion::FASE_CONTRACTUAL;
        $this->assertSame([$C, '01. Orden de compra'], $this->carpetaDe('Orden de compra'));
        $this->assertSame([$C, '02. Designación del Administrador de Contrato'], $this->carpetaDe('Designacion del administrador'));
        $this->assertSame([$C, '04. Facturas y solicitudes de pago'], $this->carpetaDe('Factura'));
        $this->assertSame([$C, '04. Facturas y solicitudes de pago'], $this->carpetaDe('Documentos de solicitud de pago'));
        $this->assertSame([$C, '03. Orden de distribución y entregas'], $this->carpetaDe('Orden de distribucion'));
        $this->assertSame([$C, '05. Actas de entrega-recepción'], $this->carpetaDe('Acta entrega - recepcion provisional'));
        $this->assertSame([$C, '06. Informes de administración del contrato'], $this->carpetaDe('Informe de administracion'));
        $this->assertSame([$C, ServicioExpedientePublicacion::OTROS], $this->carpetaDe('Otros documentos de la gestion'));
    }

    public function test_la_fase_contractual_va_despues_de_la_precontractual_en_el_formulario(): void
    {
        $this->documento('INFORME_NECESIDAD', 'Informe');
        $this->documento('CHECKLIST', 'Checklist');
        $this->documento('ORDEN_COMPRA', 'OC firmada');
        $fases = array_column(app(ServicioExpedientePublicacion::class)->estructura($this->proceso->fresh(), $this->administrador->fresh()), 'fase');
        $this->assertSame(['Fase Preparatoria', 'Fase Precontractual', 'Fase Contractual'], $fases);
    }

    public function test_el_zip_trae_la_fase_contractual_y_el_reporte_de_entregas(): void
    {
        $this->documento('ORDEN_COMPRA', 'OC firmada');
        $this->documento('DESIGNACION_ADMINISTRADOR', 'Designacion firmada');
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('FACTURA'), 'Factura 001', [$this->pdfTemporal('f.pdf')]);

        $servicio = app(ServicioExpedientePublicacion::class);
        $p = $this->proceso->fresh();
        $u = $this->administrador->fresh();
        $this->assertFalse($this->opciones()->has('reporte_entregas'), 'sin distribucion no hay reporte de entregas');

        [$ruta] = $servicio->generar($p, $u, $servicio->marcadasPorDefecto($p, $u));
        $zip = new ZipArchive;
        $zip->open($ruta);
        $nombres = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nombres[] = $zip->getNameIndex($i);
        }
        $zip->close();
        @unlink($ruta);

        $this->assertNotEmpty(preg_grep('#^Fase Contractual/01\. Orden de compra/#', $nombres));
        $this->assertNotEmpty(preg_grep('#^Fase Contractual/02\. Designaci.n del Administrador de Contrato/#u', $nombres));
        $this->assertNotEmpty(preg_grep('#^Fase Contractual/04\. Facturas y solicitudes de pago/#', $nombres));
        $this->assertEmpty(preg_grep('#^Fase Precontractual/.*(Orden|Factura)#i', $nombres), 'nada contractual en la Fase Precontractual');
    }

    public function test_el_rol_contractual_puede_generar_el_expediente_completo(): void
    {
        $this->documento('ORDEN_COMPRA', 'OC firmada');
        $contractual = User::factory()->conRoles('CONTRACTUAL')->create();
        $servicio = app(ServicioExpedientePublicacion::class);

        $this->assertTrue($servicio->puedeGenerar($this->proceso->fresh(), $contractual));
        $this->assertTrue($servicio->opciones($this->proceso->fresh(), $contractual)->isNotEmpty());
    }

    public function test_con_distribucion_el_expediente_ofrece_el_reporte_de_entregas(): void
    {
        $this->establecimientosPrueba();
        $item = $this->itemDelProceso($this->proceso, 'CUM-X', 100);
        $this->generarDistribucion();
        $this->assertTrue($this->opciones()->has('reporte_entregas'));
        $opcion = $this->opciones()['reporte_entregas'];
        $this->assertSame(['Fase Contractual', '03. Orden de distribución y entregas'], [$opcion['fase'], $opcion['carpeta']]);

        $servicio = app(ServicioExpedientePublicacion::class);
        [$ruta] = $servicio->generar($this->proceso->fresh(), $this->administrador->fresh(), ['reporte_entregas']);
        $zip = new ZipArchive;
        $zip->open($ruta);
        $this->assertNotFalse($zip->locateName('Fase Contractual/03. Orden de distribución y entregas/Reporte_de_entregas_y_visitas_in_situ.xlsx'));
        $zip->close();
        @unlink($ruta);
    }

    public function test_solo_quien_puede_generar_ve_la_fase_contractual(): void
    {
        $this->documento('ORDEN_COMPRA', 'OC firmada');
        $servicio = app(ServicioExpedientePublicacion::class);
        $p = $this->proceso->fresh();
        $this->assertTrue($servicio->puedeGenerar($p, $this->administrador->fresh()));
        $this->assertFalse($servicio->puedeGenerar($p, $this->otroAdministrador->fresh()));
        $this->assertFalse($servicio->puedeGenerar($p, $this->unidad->fresh()), 'la unidad solo genera cuando el proceso esta Legalizado');
    }
}
