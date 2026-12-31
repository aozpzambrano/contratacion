<?php

namespace Tests\Feature;

use App\Filament\Resources\Rondas\RondaResource;
use App\Models\Proceso;
use App\Models\User;
use App\Services\ServicioCorreccionDatos;
use App\Services\ServicioDistribucion;
use App\Services\ServicioDocumento;
use App\Services\ServicioRonda;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Rol CARGA_DOCUMENTOS (entrega 32b): carga como el Administrador de datos, pero solo en los procesos asignados y sin Rondas. */
class CargaDocumentosAsignadosTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private User $unidad;

    private User $jefe;

    private User $analista;

    private User $otro;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ServicioDocumento::DISCO);
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        // analista con el rol temporal sumado al suyo
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA', 'CARGA_DOCUMENTOS')->create();
        $this->otro = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
    }

    private function enEstado(Proceso $p, string $estado, string $macro): Proceso
    {
        DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
        DB::table('procesos')->where('id', $p->id)->update([
            'estado_proceso_id' => DB::table('estados_proceso')->where('codigo', $estado)->value('id'),
            'estado_macro_id' => DB::table('estados_macro')->where('codigo', $macro)->value('id'),
        ]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");

        return $p->fresh();
    }

    public function test_el_rol_no_tiene_rondas_proveedores_ni_establecimientos(): void
    {
        $this->assertSame(4, DB::table('rol_fase as rf')->join('roles as r', 'r.id', '=', 'rf.rol_id')->where('r.codigo', 'CARGA_DOCUMENTOS')->count());

        $soloRol = User::factory()->conRoles('CARGA_DOCUMENTOS')->create();
        foreach (['documentos.subir', 'documentos.anular', 'documentos.legalizar_datos', 'ordenes_compra.editar', 'publicaciones.editar', 'ofertas.editar', 'procesos.ver'] as $permiso) {
            $this->assertTrue($soloRol->tienePermiso($permiso), $permiso);
        }
        foreach (['rondas.ver', 'rondas.crear', 'rondas.registrar_memorando', 'proveedores.ver', 'proveedores.crear', 'establecimientos.ver', 'establecimientos.crear', 'usuarios.ver', 'procesos.asignar_unidad_requirente'] as $permiso) {
            $this->assertFalse($soloRol->tienePermiso($permiso), $permiso);
        }
    }

    public function test_ve_solo_los_procesos_que_tiene_asignados(): void
    {
        $mio = $this->proceso($this->unidad, 'Mio');
        $ajeno = $this->proceso($this->unidad, 'Ajeno');
        $this->asignar($mio, $this->analista, 'COMPRAS_ANALISTA', $this->jefe);

        $ids = Proceso::visiblesPara($this->analista)->pluck('procesos.id')->all();
        $this->assertSame([$mio->id], $ids);
        $this->assertNotContains($ajeno->id, $ids);
        $this->assertNotContains('CARGA_DOCUMENTOS', Proceso::ROLES_VEN_TODOS);
    }

    public function test_sube_documentos_en_cualquier_estado_de_su_proceso_pero_no_en_los_ajenos(): void
    {
        $servicio = app(ServicioDocumento::class);
        foreach ([['PUBLICADO', 'PRECONTRACTUAL'], ['ADMINISTRACION_CONTRATO', 'EJECUCION_CONTRACTUAL'], ['CERRADO_SOCE', 'FINALIZADO']] as [$estado, $macro]) {
            $p = $this->enEstado($this->proceso($this->unidad, $estado), $estado, $macro);
            $this->asignar($p, $this->analista, 'COMPRAS_ANALISTA', $this->jefe);
            $this->assertTrue($servicio->puedeSubir($p, $this->analista), $estado);
            // otro analista, no asignado, no ve el proceso y por tanto no sube
            $this->assertFalse($servicio->puedeSubir($p, $this->otro), $estado);
        }

        $ajeno = $this->enEstado($this->proceso($this->unidad, 'Ajeno'), 'PUBLICADO', 'PRECONTRACTUAL');
        $this->assertFalse($servicio->puedeSubir($ajeno, $this->analista));
    }

    public function test_corrige_datos_de_su_proceso_con_los_permisos_del_rol(): void
    {
        $this->assertTrue(app(ServicioCorreccionDatos::class)->puede($this->analista));
        $this->assertFalse(app(ServicioCorreccionDatos::class)->puede($this->otro));
        $this->assertTrue(app(ServicioDistribucion::class)->puedeCargarDatos($this->analista));
        $this->assertFalse(app(ServicioDistribucion::class)->puedeCargarDatos($this->otro));

        $p = $this->enEstado($this->proceso($this->unidad), 'ADMINISTRACION_CONTRATO', 'EJECUCION_CONTRACTUAL');
        $this->assertFalse($this->analista->can('update', $p), 'sin estar asignado no edita el proceso');
        $this->asignar($p, $this->analista, 'COMPRAS_ANALISTA', $this->jefe);
        $this->assertTrue($this->analista->can('update', $p));
        $this->assertFalse($this->otro->can('update', $p));
    }

    public function test_no_tiene_rondas_ni_registra_memorandos(): void
    {
        $this->actingAs($this->analista);
        $this->assertFalse(RondaResource::canViewAny());
        $this->assertFalse(app(ServicioRonda::class)->esCargaDatos($this->analista));
    }

    public function test_quitar_el_rol_devuelve_al_analista_a_su_alcance_normal(): void
    {
        $p = $this->enEstado($this->proceso($this->unidad), 'CERRADO_SOCE', 'FINALIZADO');
        $this->asignar($p, $this->analista, 'COMPRAS_ANALISTA', $this->jefe);
        $servicio = app(ServicioDocumento::class);
        $this->assertTrue($servicio->puedeSubir($p, $this->analista));

        $this->analista->roles()->detach(\App\Models\Rol::where('codigo', 'CARGA_DOCUMENTOS')->value('id'));
        $this->analista->olvidarPermisos();
        $this->assertFalse($servicio->puedeSubir($p, $this->analista->fresh()));
    }

    public function test_no_corrige_datos_ni_carga_distributivos_en_procesos_ajenos(): void
    {
        $this->establecimientosPrueba();
        $ajeno = $this->enEstado($this->proceso($this->unidad, 'Ajeno'), 'PUBLICADO', 'PRECONTRACTUAL');
        $this->itemDelProceso($ajeno, 'CUM-A', 10);
        $datos = ['necesidad' => 'NIC-001', 'enlace' => 'https://example.com/p', 'fecha_publicacion' => '2026-05-04 09:00:00', 'fecha_limite' => '2026-05-06 17:00:00'];

        try {
            app(ServicioCorreccionDatos::class)->guardarPublicacion($ajeno, $this->analista, null, $datos);
            $this->fail('debió rechazarse');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('acceso', $e->getMessage());
        }

        $excel = $this->xlsxTemporal([['CUM/CUDIM', 'DESCRIPCIÓN', 'MED/DM', 'UNICODIGO', 'ESTABLECIMIENTO', 'CANTIDAD REQUERIDA', 'PARCIAL 1', 'PARCIAL 2'], ['CUM-A', 'Item', 'MED', 'T0001', 'EST', 10, 10, 0]], 'CUM-A.xlsx');
        try {
            app(ServicioDistribucion::class)->cargarVariosDatos($ajeno, [$excel], $this->analista);
            $this->fail('debió rechazarse');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('No puede', $e->getMessage());
        }
        $this->assertSame(0, DB::table('distribuciones')->count());

        // asignado: lo hace
        $this->asignar($ajeno, $this->analista, 'COMPRAS_ANALISTA', $this->jefe);
        $this->assertSame(1, (int) app(ServicioCorreccionDatos::class)->guardarPublicacion($ajeno->fresh(), $this->analista, null, $datos)->secuencia);
        $excel = $this->xlsxTemporal([['CUM/CUDIM', 'DESCRIPCIÓN', 'MED/DM', 'UNICODIGO', 'ESTABLECIMIENTO', 'CANTIDAD REQUERIDA', 'PARCIAL 1', 'PARCIAL 2'], ['CUM-A', 'Item', 'MED', 'T0001', 'EST', 10, 10, 0]], 'CUM-A.xlsx');
        $this->assertCount(1, app(ServicioDistribucion::class)->cargarVariosDatos($ajeno->fresh(), [$excel], $this->analista));
    }

    public function test_el_distributivo_excel_se_ofrece_como_tipo_y_los_tipos_con_varios_documentos_siguen_ofreciendose(): void
    {
        $p = $this->enEstado($this->proceso($this->unidad), 'PUBLICADO', 'PRECONTRACTUAL');
        $this->asignar($p, $this->analista, 'COMPRAS_ANALISTA', $this->jefe);
        $id = fn (string $codigo) => (int) \App\Models\TipoDocumento::where('codigo', $codigo)->value('id');

        $tipos = app(ServicioDocumento::class)->tiposDisponibles($p, $this->analista);
        $this->assertTrue($tipos->has($id('DISTRIBUTIVO')));
        $this->assertTrue($tipos->has($id('DISTRIBUTIVO_LEGALIZADO')));

        // un tipo que admite varios documentos se ofrece aunque ya tenga uno cargado
        $this->cargarDocumento($p, 'DISTRIBUTIVO_LEGALIZADO', $this->analista);
        $this->assertTrue(app(ServicioDocumento::class)->tiposDisponibles($p->fresh(), $this->analista)->has($id('DISTRIBUTIVO_LEGALIZADO')));
    }
}
