<?php

namespace Tests\Feature;

use App\Filament\Pages\CambiarClave;
use App\Filament\Resources\Procesos\Pages\ListProcesos;
use App\Filament\Widgets\BienvenidaWidget;
use App\Filament\Widgets\EmbudoProcesosWidget;
use App\Filament\Widgets\ProcesosSinAnalistaWidget;
use App\Models\Proceso;
use App\Models\User;
use App\Services\ServicioEscritorio;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

class EscritorioTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private User $jefe;

    private User $analista;

    private User $unidad;

    protected function setUp(): void
    {
        parent::setUp();
        $this->jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
    }

    private function enEstado(string $descripcion, string $estado): Proceso
    {
        $p = $this->proceso($this->unidad, $descripcion);
        DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
        DB::table('procesos')->where('id', $p->id)->update([
            'estado_proceso_id' => DB::table('estados_proceso')->where('codigo', $estado)->value('id'),
        ]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");

        return $p->fresh();
    }

    public function test_los_recuadros_cuentan_solo_los_procesos_sin_analista_en_cada_estado(): void
    {
        $this->enEstado('Revision A', 'EN_REVISION');
        $this->enEstado('Revision B', 'EN_REVISION');
        $conAnalista = $this->enEstado('Revision con analista', 'EN_REVISION');
        $this->asignar($conAnalista, $this->analista, 'COMPRAS_ANALISTA', $this->jefe);
        $this->enEstado('Legalizado A', 'LEGALIZADO');
        $this->enEstado('Inicio', 'INICIO');

        $servicio = app(ServicioEscritorio::class);
        $this->assertSame(2, $servicio->contarSinAnalista($this->jefe, 'EN_REVISION'));
        $this->assertSame(1, $servicio->contarSinAnalista($this->jefe, 'LEGALIZADO'));

        // Inicio no cuenta: la unidad requirente aun no envia la documentacion
        $this->assertSame(2, $servicio->contarSinAnalista($this->jefe, ServicioEscritorio::PENDIENTES_ANALISTA['revision_sin_analista'][1]));
        $this->assertSame(1, $servicio->contarSinAnalista($this->jefe, ServicioEscritorio::PENDIENTES_ANALISTA['legalizados_sin_analista'][1]));
    }

    public function test_una_asignacion_cerrada_no_cuenta_como_analista(): void
    {
        $p = $this->enEstado('Reasignable', 'EN_REVISION');
        $this->asignar($p, $this->analista, 'COMPRAS_ANALISTA', $this->jefe);
        $this->assertSame(0, app(ServicioEscritorio::class)->contarSinAnalista($this->jefe, 'EN_REVISION'));

        $p->asignaciones()->update(['activo' => false, 'fecha_fin' => DB::raw('GREATEST(now(), fecha_inicio)')]);
        $this->assertSame(1, app(ServicioEscritorio::class)->contarSinAnalista($this->jefe, 'EN_REVISION'));
    }

    public function test_el_widget_solo_lo_ve_quien_asigna_analistas(): void
    {
        $this->actingAs($this->jefe);
        $this->assertTrue(ProcesosSinAnalistaWidget::canView());

        foreach ([$this->analista, $this->unidad, User::factory()->conRoles('CONSULTA')->create()] as $otro) {
            $this->actingAs($otro);
            $this->assertFalse(ProcesosSinAnalistaWidget::canView(), 'No debe verlo '.$otro->roles()->pluck('roles.codigo')->join(','));
        }
    }

    public function test_el_widget_se_muestra_en_el_escritorio_del_jefe(): void
    {
        $this->enEstado('Revision A', 'EN_REVISION');
        $this->actingAs($this->jefe);

        Livewire::test(ProcesosSinAnalistaWidget::class)
            ->assertSee('En revisión sin analista')
            ->assertSee('Legalizados sin analista');

        $this->get('/admin')->assertOk()->assertSee('En revisión sin analista');
    }

    public function test_la_lista_filtra_por_las_pestanas_y_el_enlace_del_recuadro_abre_la_pestana(): void
    {
        $revision = $this->enEstado('Revision sin analista', 'EN_REVISION');
        $conAnalista = $this->enEstado('Revision con analista', 'EN_REVISION');
        $this->asignar($conAnalista, $this->analista, 'COMPRAS_ANALISTA', $this->jefe);
        $legalizado = $this->enEstado('Legalizado sin analista', 'LEGALIZADO');
        $inicio = $this->enEstado('Inicio sin analista', 'INICIO');
        $this->actingAs($this->jefe);

        Livewire::test(ListProcesos::class)
            ->assertCanSeeTableRecords([$revision, $conAnalista, $legalizado, $inicio]);

        // los procesos en Inicio no entran en «En revisión sin analista»
        Livewire::test(ListProcesos::class)
            ->set('activeTab', 'revision_sin_analista')
            ->assertCanSeeTableRecords([$revision])
            ->assertCanNotSeeTableRecords([$conAnalista, $legalizado, $inicio]);

        // el enlace del recuadro (parametro tab en la URL) abre directamente esa pestana
        Livewire::withQueryParams(['tab' => 'legalizados_sin_analista'])->test(ListProcesos::class)
            ->assertCanSeeTableRecords([$legalizado])
            ->assertCanNotSeeTableRecords([$revision, $conAnalista, $inicio]);
    }

    public function test_las_pestanas_dependen_del_rol(): void
    {
        $this->actingAs(User::factory()->conRoles('CONSULTA')->create());
        $this->assertSame([], Livewire::test(ListProcesos::class)->instance()->getTabs());

        $this->actingAs($this->jefe);
        $this->assertSame(['todos', 'revision_sin_analista', 'legalizados_sin_analista'], array_keys(Livewire::test(ListProcesos::class)->instance()->getTabs()));
    }

    public function test_la_lista_no_ofrece_asignar_analista(): void
    {
        $p = $this->enEstado('Revision a asignar', 'EN_REVISION');

        // la asignacion se hace desde la pantalla del proceso, no desde la lista
        foreach ([$this->jefe, $this->analista] as $usuario) {
            $this->actingAs($usuario);
            Livewire::test(ListProcesos::class)->assertTableActionDoesNotExist('asignar_analista');
        }
        $this->assertSame(1, app(ServicioEscritorio::class)->contarSinAnalista($this->jefe, 'EN_REVISION'));
    }

    public function test_el_escritorio_da_la_bienvenida_con_clave_y_salir_y_sin_los_enlaces_de_filament(): void
    {
        foreach ([$this->jefe, $this->analista, $this->unidad] as $usuario) {
            $this->actingAs($usuario);
            $this->get('/admin')->assertOk()
                ->assertSee('Bienvenida/o')
                ->assertSee($usuario->name)
                ->assertSee('Actualizar contraseña')
                ->assertSee('Salir')
                ->assertDontSee('GitHub')
                ->assertDontSee('Documentation')
                ->assertDontSee('Documentación');
        }
    }

    public function test_el_boton_salir_cierra_la_sesion(): void
    {
        $this->actingAs($this->jefe);

        Livewire::test(BienvenidaWidget::class)
            ->assertSee('Actualizar contraseña')
            ->call('salir')
            ->assertRedirect(Filament::getLoginUrl());

        $this->assertGuest(Filament::getAuthGuard());
    }

    public function test_el_pendiente_de_analista_solo_aparece_en_el_escritorio_de_quien_asigna(): void
    {
        $this->actingAs($this->analista);
        $this->get('/admin')->assertOk()->assertDontSee('En revisión sin analista');
    }

    public function test_actualizar_contrasena_es_voluntario_cuando_no_es_la_clave_inicial(): void
    {
        $this->actingAs($this->jefe);

        $this->get(CambiarClave::getUrl())->assertOk()
            ->assertSee('Actualizar contraseña')
            ->assertSee('Volver al Escritorio')
            ->assertDontSee('debe cambiar la clave inicial');
    }

    public function test_el_embudo_agrupa_los_procesos_por_etapa_y_no_cuenta_inicio(): void
    {
        $this->enEstado('A', 'EN_REVISION');
        $this->enEstado('B', 'EN_CORRECCION');
        $this->enEstado('C', 'PUBLICADO');
        $this->enEstado('D', 'EN_COMISION');
        $this->enEstado('E', 'ADMINISTRACION_CONTRATO');
        $this->enEstado('F', 'TERMINADO');
        $this->enEstado('G', 'INICIO');

        // los tipos activos sin procesos (p. ej. Infima Cuantia) aparecen con ceros: aqui solo importa el que tiene procesos
        $embudo = array_values(array_filter(app(ServicioEscritorio::class)->embudo($this->jefe), fn ($tipo) => $tipo['total'] > 0));

        $this->assertCount(1, $embudo);
        $this->assertSame('Abastecimiento Centralizado', $embudo[0]['nombre']);
        $this->assertSame(2, $embudo[0]['etapas']['Revisión']);
        $this->assertSame(1, $embudo[0]['etapas']['Publicación']);
        $this->assertSame(1, $embudo[0]['etapas']['Comisión']);
        $this->assertSame(1, $embudo[0]['etapas']['Ejecución']);
        $this->assertSame(1, $embudo[0]['etapas']['Finalizados']);
        $this->assertSame(0, $embudo[0]['etapas']['Certificaciones']);
        $this->assertSame(6, $embudo[0]['total']);
    }

    public function test_en_infima_cuantia_la_etapa_de_comision_se_llama_estudio_de_mercado(): void
    {
        $ic = $this->enEstado('IC', 'ESTUDIO_MERCADO');
        DB::table('procesos')->where('id', $ic->id)
            ->update(['tipo_proceso_id' => \App\Models\TipoProceso::where('codigo', 'INFIMA_CUANTIA')->value('id')]);

        $embudo = collect(app(ServicioEscritorio::class)->embudo($this->jefe))->firstWhere('nombre', 'Ínfima Cuantía');

        $this->assertSame(1, $embudo['etapas']['Estudio de mercado']);
        $this->assertArrayNotHasKey('Comisión', $embudo['etapas']);
        // los demas tipos siguen con Comision
        $otro = collect(app(ServicioEscritorio::class)->embudo($this->jefe))->firstWhere('nombre', 'Abastecimiento Centralizado');
        $this->assertArrayHasKey('Comisión', $otro['etapas']);
        $this->assertArrayNotHasKey('Estudio de mercado', $otro['etapas']);
    }

    public function test_el_embudo_respeta_la_visibilidad_de_cada_rol(): void
    {
        $this->enEstado('A', 'EN_REVISION');
        $servicio = app(ServicioEscritorio::class);

        $this->assertTrue($servicio->veeEmbudo($this->jefe));
        $this->assertTrue($servicio->veeEmbudo(User::factory()->conRoles('CONSULTA')->create()));
        $this->assertFalse($servicio->veeEmbudo($this->analista));
        $this->assertFalse($servicio->veeEmbudo($this->unidad));

        // Una unidad solo contaria sus propios procesos
        $otra = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $total = array_sum(array_column($servicio->embudo($otra), 'total'));
        $this->assertSame(0, $total);
    }

    public function test_el_embudo_se_muestra_en_el_escritorio_del_jefe(): void
    {
        $this->enEstado('A', 'EN_REVISION');
        $this->actingAs($this->jefe);

        $this->get('/admin')->assertOk()->assertSee('Procesos por tipo y etapa')->assertSee('Abastecimiento Centralizado');
        Livewire::test(EmbudoProcesosWidget::class)->assertOk()->assertSee('Revisión');

        $this->actingAs($this->analista);
        $this->get('/admin')->assertOk()->assertDontSee('Procesos por tipo y etapa');
    }
}
