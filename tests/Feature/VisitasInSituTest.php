<?php

namespace Tests\Feature;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Filament\Resources\Procesos\RelationManagers\DistribucionRelationManager;
use App\Filament\Resources\Procesos\RelationManagers\EstadosEntregaRelationManager;
use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Models\User;
use App\Services\ServicioDistribucion;
use App\Services\ServicioDocumento;
use App\Services\ServicioEjecucion;
use App\Services\ServicioEntregas;
use App\Services\ServicioCargaEntregas;
use App\Services\ServicioEstadosEntrega;
use App\Services\ServicioVisitasInSitu;
use App\Services\ServicioReporteEntregas;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Estado de cada entrega (establecimiento + parcial), historial, observaciones y liberacion de items. */
/** Entrega 22: visita in situ por establecimiento (fecha + observacion, una sola por proceso y establecimiento). La carga por Excel se prueba en CargaEntregasTest. */
class VisitasInSituTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private ServicioVisitasInSitu $visitas;

    private User $unidad;

    private User $jefeAdmin;

    private User $administrador;

    private User $otroAdministrador;

    private User $analista;

    private Proceso $proceso;

    private object $item;

    protected function setUp(): void
    {
        parent::setUp();
        $this->visitas = app(ServicioVisitasInSitu::class);
        Storage::fake(ServicioDocumento::DISCO);
        $this->estados = app(ServicioEstadosEntrega::class);
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->jefeAdmin = User::factory()->conRoles('JEFE_ADMIN_CONTRATO')->create();
        $this->administrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $this->otroAdministrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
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
            'numero' => 'OC-PRUEBA-001', 'fecha_orden' => '2026-12-01',
        ]);
        app(ServicioEntregas::class)->guardarPlan($this->proceso, $this->administrador, [
            ['porcentaje' => 80, 'fecha_maxima' => '2026-12-12'], ['porcentaje' => 20, 'fecha_maxima' => '2026-12-29'],
        ]);

        $this->establecimientosPrueba();
        $this->item = $this->itemDelProceso($this->proceso, 'CUM-X', 100);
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

    private function estId(string $codigo): int
    {
        return (int) DB::table('establecimientos')->where('codigo', $codigo)->value('id');
    }

    private function ayer(): string
    {
        return now(ServicioEstadosEntrega::ZONA_HORARIA)->subDay()->toDateString();
    }

    public function test_registra_una_visita_con_fecha_y_observacion_y_queda_auditada(): void
    {
        $corregida = $this->visitas->registrar($this->proceso, $this->administrador, $this->estId('T0001'), $this->ayer(), '  Todo   conforme ');
        $this->assertFalse($corregida);
        $v = DB::table('visitas_in_situ')->where('proceso_id', $this->proceso->id)->first();
        $this->assertSame($this->ayer(), $v->fecha_visita);
        $this->assertSame('Todo conforme', $v->observacion);
        $this->assertSame($this->administrador->id, (int) $v->registrado_por);
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'ejecucion.visita_in_situ_registrada')->count());
    }

    public function test_la_observacion_es_opcional(): void
    {
        $this->visitas->registrar($this->proceso, $this->administrador, $this->estId('T0001'), $this->ayer(), null);
        $this->assertNull(DB::table('visitas_in_situ')->value('observacion'));
    }

    public function test_solo_una_visita_por_establecimiento_y_se_puede_corregir(): void
    {
        $this->visitas->registrar($this->proceso, $this->administrador, $this->estId('T0001'), $this->ayer(), 'primera');
        $corregida = $this->visitas->registrar($this->proceso, $this->administrador, $this->estId('T0001'), now(ServicioEstadosEntrega::ZONA_HORARIA)->toDateString(), 'corregida');
        $this->assertTrue($corregida);
        $this->assertSame(1, DB::table('visitas_in_situ')->count());
        $this->assertSame('corregida', DB::table('visitas_in_situ')->value('observacion'));
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'ejecucion.visita_in_situ_corregida')->count());
    }

    public function test_la_base_impide_duplicar_la_visita(): void
    {
        $fila = ['proceso_id' => $this->proceso->id, 'establecimiento_id' => $this->estId('T0001'), 'fecha_visita' => $this->ayer()];
        DB::table('visitas_in_situ')->insert($fila);
        $this->expectException(QueryException::class);
        DB::table('visitas_in_situ')->insert($fila);
    }

    public function test_exige_fecha_valida_pero_admite_fecha_futura_programada(): void
    {
        foreach ([[null, 'Ingrese la fecha'], ['', 'Ingrese la fecha'], ['no-es-fecha', 'no es válida']] as [$fecha, $texto]) {
            try {
                $this->visitas->registrar($this->proceso, $this->administrador, $this->estId('T0001'), $fecha, null);
                $this->fail('Debia rechazar la fecha');
            } catch (DomainException $e) {
                $this->assertStringContainsString($texto, $e->getMessage());
            }
        }
        $this->assertSame(0, DB::table('visitas_in_situ')->count());
        $futura = now(ServicioEstadosEntrega::ZONA_HORARIA)->addDays(20)->toDateString();
        $this->visitas->registrar($this->proceso, $this->administrador, $this->estId('T0001'), $futura, 'Programada');
        $this->assertSame($futura, DB::table('visitas_in_situ')->value('fecha_visita'));
    }

    public function test_solo_el_administrador_de_contrato_asignado_puede_registrar(): void
    {
        foreach ([$this->otroAdministrador, $this->analista, $this->unidad, $this->jefeAdmin] as $u) {
            $this->assertFalse($this->visitas->puedeRegistrar($this->proceso, $u));
            try {
                $this->visitas->registrar($this->proceso, $u, $this->estId('T0001'), $this->ayer(), null);
                $this->fail('Debia rechazar');
            } catch (DomainException) {
                $this->assertTrue(true);
            }
        }
        $this->assertTrue($this->visitas->puedeRegistrar($this->proceso, $this->administrador));
        $this->assertSame(0, DB::table('visitas_in_situ')->count());
    }

    public function test_rechaza_un_establecimiento_que_no_es_del_proceso(): void
    {
        DB::table('establecimientos')->insert(['codigo' => 'T9999', 'entidad' => 'OTRO', 'nivel' => 1, 'tipologia' => 'CENTRO DE SALUD', 'provincia' => 'PICHINCHA', 'canton' => 'QUITO', 'parroquia' => 'CENTRO']);
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('no pertenece');
        $this->visitas->registrar($this->proceso, $this->administrador, $this->estId('T9999'), $this->ayer(), null);
    }

    public function test_resumen_de_visitados_y_pendientes(): void
    {
        $this->assertSame(['establecimientos' => 2, 'visitados' => 0, 'pendientes' => 2], $this->visitas->resumen($this->proceso->id));
        $this->visitas->registrar($this->proceso, $this->administrador, $this->estId('T0002'), $this->ayer(), null);
        $this->assertSame(['establecimientos' => 2, 'visitados' => 1, 'pendientes' => 1], $this->visitas->resumen($this->proceso->id));
        $this->assertStringContainsString('1 de 2', $this->visitas->textoResumen($this->proceso->id));
    }

    // ---- reporte y pantalla

    public function test_el_reporte_incluye_la_visita_in_situ(): void
    {
        $this->visitas->registrar($this->proceso, $this->administrador, $this->estId('T0001'), '2026-12-10', 'conforme');
        $h = app(ServicioReporteEntregas::class)->hojas($this->proceso->id);
        $resumen = array_column($h['Resumen'], 1, 0);
        $this->assertSame(1, $resumen['Establecimientos con visita in situ']);
        $this->assertSame(1, $resumen['Establecimientos con visita in situ pendiente']);
        $enc = $h['Entregas'][0];
        $iFecha = array_search('Fecha de visita in situ', $enc, true);
        $iObs = array_search('Observación de la visita in situ', $enc, true);
        $this->assertNotFalse($iFecha);
        $conVisita = array_filter(array_slice($h['Entregas'], 1), fn ($f) => $f[5] === 'T0001');
        $this->assertNotEmpty($conVisita);
        foreach ($conVisita as $f) {
            $this->assertSame('2026-12-10', $f[$iFecha]);
            $this->assertSame('conforme', $f[$iObs]);
        }
        foreach (array_filter(array_slice($h['Entregas'], 1), fn ($f) => $f[5] === 'T0002') as $f) {
            $this->assertNull($f[$iFecha]);
        }
    }

    public function test_la_pantalla_registra_la_visita_solo_para_el_administrador_asignado(): void
    {
        $parcial = (int) DB::table('distribucion_parciales as p')->join('distribucion_lineas as l', 'l.id', '=', 'p.linea_id')
            ->where('l.establecimiento_id', $this->estId('T0001'))->orderBy('p.id')->value('p.id');

        $this->actingAs($this->otroAdministrador);
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso, 'pageClass' => ViewProceso::class])
            ->assertTableActionHidden('visita_in_situ', $parcial);

        $this->actingAs($this->administrador);
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso, 'pageClass' => ViewProceso::class])
            ->assertTableActionVisible('visita_in_situ', $parcial)->assertTableActionDoesNotExist('cargar_visitas')->assertTableActionDoesNotExist('plantilla_visitas')
            ->callTableAction('visita_in_situ', $parcial, ['fecha' => $this->ayer(), 'observacion' => 'Sin novedad'])
            ->assertHasNoTableActionErrors();
        $this->assertSame('Sin novedad', DB::table('visitas_in_situ')->where('establecimiento_id', $this->estId('T0001'))->value('observacion'));
    }
}
