<?php

namespace Tests\Feature;

use App\Filament\Pages\TableroContractual;
use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Models\User;
use App\Services\ServicioDistribucion;
use App\Services\ServicioDocumento;
use App\Services\ServicioEntregas;
use App\Services\ServicioEstadosEntrega;
use App\Services\ServicioTableroFase;
use App\Services\ServicioVisitasInSitu;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Entrega 25: matriz de seguimiento con entregas, visitas in situ y detalle por establecimiento. */
class MatrizSeguimientoTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private User $unidad;

    private User $jefeAdmin;

    private User $administrador;

    private User $gerente;

    private User $analista;

    private Proceso $proceso;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ServicioDocumento::DISCO);
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->jefeAdmin = User::factory()->conRoles('JEFE_ADMIN_CONTRATO')->create();
        $this->administrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $this->gerente = User::factory()->conRoles('CONSULTA')->create();
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();

        $this->proceso = $this->proceso($this->unidad, 'Contrato con distribucion');
        DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
        DB::table('procesos')->where('id', $this->proceso->id)->update([
            'estado_proceso_id' => DB::table('estados_proceso')->where('codigo', 'ADMINISTRACION_CONTRATO')->value('id'),
            'estado_macro_id' => DB::table('estados_macro')->where('codigo', 'EJECUCION_CONTRACTUAL')->value('id'),
        ]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");
        $this->proceso = $this->proceso->fresh();
        $this->asignar($this->proceso, $this->administrador, 'ADMIN_CONTRATO', $this->jefeAdmin);
        [$oferta, $proveedor] = $this->ofertaSeleccionada($this->proceso);
        DB::table('ordenes_compra')->insert([
            'proceso_id' => $this->proceso->id, 'oferta_id' => $oferta, 'proveedor_id' => $proveedor,
            'numero' => 'OC-MATRIZ-001', 'fecha_orden' => '2026-12-01',
        ]);
        app(ServicioEntregas::class)->guardarPlan($this->proceso, $this->administrador, [
            ['porcentaje' => 80, 'fecha_maxima' => '2026-12-12'], ['porcentaje' => 20, 'fecha_maxima' => '2026-12-29'],
        ]);
        $this->establecimientosPrueba();
        $item = $this->itemDelProceso($this->proceso, 'CUM-X', 100);
        DB::table('oferta_items')->insert(['proceso_id' => $this->proceso->id, 'oferta_id' => $oferta, 'proceso_item_id' => $item->id, 'precio_unitario' => '2.5000']);
        $this->generarDistribucion();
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

    private function fila(): object
    {
        return app(ServicioTableroFase::class)->procesos($this->gerente, 'contractual', ['modo' => 'matriz'])->first();
    }

    private function parciales(): array
    {
        return DB::table('distribucion_parciales')->where('proceso_id', $this->proceso->id)->orderBy('id')->pluck('id')->all();
    }

    public function test_sin_movimientos_todas_las_entregas_estan_por_recibir(): void
    {
        $f = $this->fila();
        $total = count($this->parciales());
        $this->assertGreaterThan(0, $total);
        $this->assertSame($total, (int) $f->entregas_total);
        $this->assertSame($total, (int) $f->entregas_por_recibir);
        $this->assertSame(0, (int) $f->entregas_realizadas);
        $this->assertSame(0, (int) $f->avance);
        $this->assertSame('OC-MATRIZ-001', $f->numero_orden);
        $this->assertSame('CUM-X', $f->cums);
    }

    public function test_los_estados_de_las_entregas_se_cuentan_por_separado(): void
    {
        $ids = $this->parciales();
        app(ServicioEstadosEntrega::class)->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], 'EN_TRANSITO', null);
        $f = $this->fila();
        $this->assertSame(1, (int) $f->entregas_en_transito);
        $this->assertSame(count($ids) - 1, (int) $f->entregas_por_recibir);
        $this->assertSame(0, (int) $f->entregas_realizadas);
    }

    public function test_las_visitas_se_cuentan_contra_los_establecimientos_de_la_distribucion(): void
    {
        $f = $this->fila();
        $this->assertSame(0, (int) $f->visitados);
        $this->assertGreaterThan(0, (int) $f->establecimientos);

        $est = (int) DB::table('establecimientos')->where('codigo', 'T0001')->value('id');
        app(ServicioVisitasInSitu::class)->registrar($this->proceso, $this->administrador, $est, now()->addDay()->toDateString(), 'Programada');
        $f = $this->fila();
        $this->assertSame(1, (int) $f->visitados);
    }

    public function test_el_detalle_por_establecimiento_incluye_la_visita_y_respeta_la_visibilidad(): void
    {
        $est = (int) DB::table('establecimientos')->where('codigo', 'T0001')->value('id');
        app(ServicioVisitasInSitu::class)->registrar($this->proceso, $this->administrador, $est, now()->toDateString(), 'Conforme');
        $servicio = app(ServicioTableroFase::class);

        $detalle = collect($servicio->detalleEstablecimientos($this->gerente, $this->proceso->id));
        $this->assertGreaterThan(0, $detalle->count());
        $t1 = $detalle->firstWhere('codigo', 'T0001');
        $this->assertSame('Conforme', $t1->observacion_visita);
        $this->assertNotNull($t1->fecha_visita);
        $this->assertGreaterThan(0, (int) $t1->entregas);

        $this->assertSame([], $servicio->detalleEstablecimientos($this->analista, $this->proceso->id));
    }

    public function test_la_pantalla_abre_y_cierra_el_detalle_del_contrato(): void
    {
        $this->actingAs($this->gerente);
        Livewire::test(TableroContractual::class)->call('cambiarModo', 'matriz')
            ->assertSee('OC-MATRIZ-001')->assertDontSee('Observación de la visita')
            ->call('alternar', $this->proceso->id)->assertSee('Observación de la visita')->assertSee('T0001')
            ->call('alternar', $this->proceso->id)->assertSet('abiertos', []);
    }

    public function test_el_excel_de_la_matriz_trae_las_dos_hojas_y_el_contrato(): void
    {
        $ruta = app(ServicioTableroFase::class)->generarExcelMatriz($this->gerente, ['modo' => 'matriz']);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($ruta));
        $libro = (string) $zip->getFromName('xl/workbook.xml');
        $this->assertStringContainsString('Matriz de seguimiento', $libro);
        $this->assertStringContainsString('Por establecimiento', $libro);
        $compartidas = (string) $zip->getFromName('xl/sharedStrings.xml').(string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $this->assertStringContainsString('OC-MATRIZ-001', $compartidas);
        $zip->close();
        @unlink($ruta);
    }

    public function test_las_columnas_del_jefe_traen_plazo_fechas_grupo_abogado_y_ronda(): void
    {
        $abogado = User::factory()->conRoles('ABOGADO')->create(['name' => 'Abogada Matriz']);
        $ronda = DB::table('rondas_contratacion')->insertGetId(['nombre' => 'Ronda 2026-1', 'anio' => 2026]);
        DB::table('procesos')->where('id', $this->proceso->id)->update(['ronda_id' => $ronda]);
        DB::table('ordenes_compra')->where('proceso_id', $this->proceso->id)->update([
            'grupo' => 8, 'abogado_id' => $abogado->id, 'compromiso_presupuestario' => true, 'administrador_nombre' => 'Jaime Tello',
        ]);
        $f = $this->fila();

        // sin plazo registrado: dias entre la orden (01/12) y la ultima entrega del plan (29/12)
        $this->assertSame(28, $f->plazo);
        $this->assertSame('2026-12-12', $f->entrega_parcial);
        $this->assertSame('2026-12-29', $f->entrega_definitiva);
        $this->assertSame(8, (int) $f->grupo);
        $this->assertSame('Abogada Matriz', $f->abogado);
        $this->assertSame('Sí', $f->compromiso);
        $this->assertSame('Ronda 2026-1', $f->ronda);
        $this->assertSame('', $f->observacion);

        // con plazo registrado manda el registrado
        DB::table('ordenes_compra')->where('proceso_id', $this->proceso->id)->update(['plazo_dias' => 45]);
        $this->assertSame(45, $this->fila()->plazo);
    }

    public function test_la_observacion_resume_multas_suspension_y_pago_si_ya_se_registraron(): void
    {
        DB::table('ordenes_compra')->where('proceso_id', $this->proceso->id)->update([
            'multas_estado' => 'APLICADA', 'multas_observacion' => 'Multa 1 de dic.', 'tramite_pago_estado' => 'EN_TRAMITE', 'tramite_pago_observacion' => 'Memorando enviado',
        ]);
        $obs = $this->fila()->observacion;
        $this->assertStringContainsString('Multas: aplicada — Multa 1 de dic.', $obs);
        $this->assertStringContainsString('Trámite de pago: en trámite', $obs);
        $this->assertStringNotContainsString('Suspensión', $obs);
    }

    public function test_el_excel_trae_las_columnas_del_jefe_en_su_orden(): void
    {
        $filas = app(ServicioTableroFase::class)->filasExportacion($this->gerente, 'contractual', ['modo' => 'matriz']);
        $this->assertSame(['#', 'NRO. CONTRATO/OC', 'DESCRIPCIÓN', 'PLAZO', 'ENTREGA PARCIAL', 'ENTREGA DEFINITIVA', 'CANTIDAD TOTAL', 'VALOR TOTAL ADJUDICADO',
            'ADMINISTRADOR DEL CONTRATO', 'CONTRATISTA', 'GRUPO', 'ABOGADO', 'OBSERVACION', 'COMPROMISO PRESUPUESTARIO', 'CONVENIOS (RONDA)'], array_slice($filas[0], 0, 15));
        $this->assertSame(1, $filas[1][0]);
        $this->assertSame('OC-MATRIZ-001', $filas[1][1]);
        $this->assertSame('12/12/2026', $filas[1][4]);
        $this->assertSame('29/12/2026', $filas[1][5]);
    }
}
