<?php

namespace Tests\Feature;

use App\Models\Proceso;
use App\Models\User;
use App\Services\ServicioDocumento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Comando prueba:distribuciones: carga distribuciones de prueba (o un Distributivo real) por los servicios de la aplicacion. */
class DistribucionesPruebaTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private User $analista;

    private Proceso $proceso;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ServicioDocumento::DISCO);
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $this->proceso = $this->proceso($this->analista, 'Contrato para distribuir');
        DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
        DB::table('procesos')->where('id', $this->proceso->id)->update([
            'estado_proceso_id' => DB::table('estados_proceso')->where('codigo', 'ADMINISTRACION_CONTRATO')->value('id'),
            'estado_macro_id' => DB::table('estados_macro')->where('codigo', 'EJECUCION_CONTRACTUAL')->value('id'),
        ]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");
        $this->proceso = $this->proceso->fresh();
        $this->establecimientosPrueba();
        $this->itemDelProceso($this->proceso, 'CUM-X', 101);
    }

    public function test_genera_la_distribucion_de_los_procesos_en_administracion_de_contrato(): void
    {
        $this->artisan('prueba:distribuciones', ['--establecimientos' => 2])->assertSuccessful();

        $d = DB::table('distribuciones')->where('proceso_id', $this->proceso->id)->first();
        $this->assertNotNull($d);
        $this->assertSame(101, (int) $d->total_cantidad);
        $this->assertSame(2, (int) $d->total_establecimientos);
        $this->assertSame(2, (int) $d->numero_entregas);
        $this->assertSame(4, DB::table('distribucion_parciales')->where('proceso_id', $this->proceso->id)->where('estado', 'POR_RECIBIR')->count());
        $this->assertSame(1, DB::table('documentos')->where('proceso_id', $this->proceso->id)->where('titulo', 'like', 'Distributivo CUM-X%')->count());
    }

    public function test_no_repite_un_item_que_ya_tiene_distribucion(): void
    {
        $this->artisan('prueba:distribuciones', ['--establecimientos' => 2])->assertSuccessful();
        $this->artisan('prueba:distribuciones', ['--establecimientos' => 2])->assertSuccessful();
        $this->assertSame(1, DB::table('distribuciones')->count());
    }

    public function test_ignora_procesos_que_no_estan_en_administracion_de_contrato(): void
    {
        DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
        DB::table('procesos')->where('id', $this->proceso->id)->update(['estado_proceso_id' => DB::table('estados_proceso')->where('codigo', 'INICIO')->value('id')]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");
        $this->artisan('prueba:distribuciones', ['--establecimientos' => 2])->assertSuccessful();
        $this->assertSame(0, DB::table('distribuciones')->count());
    }

    public function test_carga_un_excel_real_en_un_proceso(): void
    {
        $local = tempnam(sys_get_temp_dir(), 'real').'.xlsx';
        $w = new \OpenSpout\Writer\XLSX\Writer;
        $w->openToFile($local);
        $w->addRow(\OpenSpout\Common\Entity\Row::fromValues(['CUM/CUDIM', 'DESCRIPCIÓN', 'MED/DM', 'UNICODIGO', 'ESTABLECIMIENTO', 'CANTIDAD REQUERIDA', 'PARCIAL 1', 'PARCIAL 2']));
        $w->addRow(\OpenSpout\Common\Entity\Row::fromValues(['CUM-X', 'Item', 'MED', 'T0001', 'A', 60, 24, 36]));
        $w->addRow(\OpenSpout\Common\Entity\Row::fromValues(['CUM-X', 'Item', 'MED', 'T0002', 'B', 41, 16, 25]));
        $w->addRow(\OpenSpout\Common\Entity\Row::fromValues(['TOTAL', '', '', '', '', 101, 40, 61]));
        $w->close();

        $this->artisan('prueba:distribuciones', ['--proceso' => $this->proceso->id, '--archivo' => $local])->assertSuccessful();
        @unlink($local);

        $this->assertSame(['T0001' => 60, 'T0002' => 41], DB::table('distribucion_lineas as l')->join('establecimientos as e', 'e.id', '=', 'l.establecimiento_id')
            ->pluck('l.cantidad_requerida', 'e.codigo')->map(fn ($v) => (int) $v)->all());
    }

    public function test_un_excel_que_no_cuadra_no_deja_nada(): void
    {
        $local = tempnam(sys_get_temp_dir(), 'real').'.xlsx';
        $w = new \OpenSpout\Writer\XLSX\Writer;
        $w->openToFile($local);
        $w->addRow(\OpenSpout\Common\Entity\Row::fromValues(['CUM/CUDIM', 'UNICODIGO', 'CANTIDAD REQUERIDA']));
        $w->addRow(\OpenSpout\Common\Entity\Row::fromValues(['CUM-OTRO', 'T0001', 101]));
        $w->close();

        $this->artisan('prueba:distribuciones', ['--proceso' => $this->proceso->id, '--archivo' => $local])->assertSuccessful();
        @unlink($local);
        $this->assertSame(0, DB::table('distribuciones')->count());
        $this->assertSame(0, DB::table('documentos')->where('proceso_id', $this->proceso->id)->count());
    }

    public function test_con_archivo_exige_proceso(): void
    {
        $this->artisan('prueba:distribuciones', ['--archivo' => 'x.xlsx'])->assertFailed();
    }
}
