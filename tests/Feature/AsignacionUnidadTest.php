<?php

namespace Tests\Feature;

use App\Filament\Resources\Procesos\Pages\ListProcesos;
use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Models\Proceso;
use App\Models\Rol;
use App\Models\User;
use App\Services\ServicioAsignacionUnidad;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Asignar la unidad requirente a procesos existentes (los de la carga inicial nacen sin unidad). */
class AsignacionUnidadTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private User $datos;

    private User $admin;

    private User $unidad;

    private User $otraUnidad;

    private ServicioAsignacionUnidad $servicio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->datos = User::factory()->conRoles('CARGA_DATOS')->create();
        $this->admin = User::factory()->conRoles('ADMIN')->create();
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->otraUnidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->servicio = app(ServicioAsignacionUnidad::class);
    }

    private function ve(User $usuario, Proceso $p): bool
    {
        return Proceso::query()->visiblesPara($usuario)->whereKey($p->id)->exists();
    }

    public function test_solo_el_administrador_de_datos_y_el_del_sistema_pueden_asignar(): void
    {
        $this->assertTrue($this->servicio->puedeAsignar($this->datos));
        $this->assertTrue($this->servicio->puedeAsignar($this->admin));
        foreach (['UNIDAD_REQUIRENTE', 'COMPRAS_JEFE', 'COMPRAS_ANALISTA', 'CONSULTA'] as $rol) {
            $this->assertFalse($this->servicio->puedeAsignar(User::factory()->conRoles($rol)->create()), $rol);
        }

        $p = $this->proceso($this->datos);
        $this->expectException(DomainException::class);
        $this->servicio->asignar([$p->id], $this->unidad, $this->unidad);
    }

    public function test_el_proceso_de_la_carga_no_lo_ve_la_unidad_hasta_que_se_le_asigna(): void
    {
        $p = $this->proceso($this->datos);
        $this->assertFalse($this->ve($this->unidad, $p));

        $r = $this->servicio->asignar([$p->id], $this->unidad, $this->datos);

        $this->assertSame(['asignados' => 1, 'ya_asignados' => 0], $r);
        $this->assertTrue($this->ve($this->unidad, $p));
        $this->assertFalse($this->ve($this->otraUnidad, $p));
        $this->assertSame([$this->unidad->name], $this->servicio->asignadas($p)->all());
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'proceso.unidad_asignada')->where('entidad_id', $p->id)->where('user_id', $this->datos->id)->count());
    }

    public function test_un_usuario_puede_tener_varios_procesos_y_no_se_duplica(): void
    {
        $a = $this->proceso($this->datos, 'Uno');
        $b = $this->proceso($this->datos, 'Dos');

        $this->assertSame(['asignados' => 2, 'ya_asignados' => 0], $this->servicio->asignar([$a->id, $b->id], $this->unidad, $this->admin));
        $this->assertSame(['asignados' => 0, 'ya_asignados' => 2], $this->servicio->asignar([$a->id, $b->id], $this->unidad, $this->admin));
        $this->assertSame(2, DB::table('asignaciones_proceso')->where('user_id', $this->unidad->id)->where('activo', true)->count());
        $this->assertTrue($this->ve($this->unidad, $a) && $this->ve($this->unidad, $b));
    }

    public function test_sin_reemplazar_se_suma_y_con_reemplazar_se_cierra_la_anterior(): void
    {
        $p = $this->proceso($this->datos);
        $this->servicio->asignar([$p->id], $this->unidad, $this->datos);

        $this->servicio->asignar([$p->id], $this->otraUnidad, $this->datos);
        $this->assertTrue($this->ve($this->unidad, $p) && $this->ve($this->otraUnidad, $p));
        $this->assertCount(2, $this->servicio->asignadas($p));

        $tercera = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->servicio->asignar([$p->id], $tercera, $this->datos, true);
        $this->assertSame([$tercera->name], $this->servicio->asignadas($p)->all());
        $this->assertFalse($this->ve($this->unidad, $p));
        $this->assertTrue($this->ve($tercera, $p));
        // la anterior queda en el historial, cerrada
        $this->assertSame(2, DB::table('asignaciones_proceso')->where('proceso_id', $p->id)->where('user_id', '!=', $tercera->id)->where('activo', false)->whereNotNull('fecha_fin')->count());
    }

    public function test_rechaza_usuarios_que_no_son_de_la_unidad_inactivos_y_listas_vacias(): void
    {
        $p = $this->proceso($this->datos);
        $analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $inactivo = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create(['activo' => false]);

        foreach ([[[$p->id], $analista], [[$p->id], $inactivo], [[], $this->unidad]] as [$ids, $usuario]) {
            try {
                $this->servicio->asignar($ids, $usuario, $this->datos);
                $this->fail('Debio rechazar la asignacion');
            } catch (DomainException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(0, DB::table('asignaciones_proceso')->where('proceso_id', $p->id)->count());
        $this->assertArrayHasKey($this->unidad->id, $this->servicio->unidades());
        $this->assertArrayNotHasKey($inactivo->id, $this->servicio->unidades());
        $this->assertArrayNotHasKey($analista->id, $this->servicio->unidades());
    }

    public function test_todo_o_nada_si_un_proceso_no_existe(): void
    {
        $p = $this->proceso($this->datos);
        try {
            $this->servicio->asignar([$p->id, 999999], $this->unidad, $this->datos);
            $this->fail('Debio rechazar el proceso inexistente');
        } catch (DomainException) {
            $this->assertSame(0, DB::table('asignaciones_proceso')->where('proceso_id', $p->id)->count());
        }
    }

    public function test_la_accion_masiva_de_la_lista_asigna_a_varios_procesos(): void
    {
        $a = $this->proceso($this->datos, 'Uno');
        $b = $this->proceso($this->datos, 'Dos');
        $this->actingAs($this->datos);

        Livewire::test(ListProcesos::class)
            ->callTableBulkAction('asignar_unidad_requirente', [$a, $b], data: ['unidad_id' => $this->unidad->id, 'reemplazar' => false])
            ->assertNotified();

        $this->assertTrue($this->ve($this->unidad, $a) && $this->ve($this->unidad, $b));

        // la unidad no ve la accion
        $this->actingAs($this->unidad);
        Livewire::test(ListProcesos::class)->assertTableBulkActionHidden('asignar_unidad_requirente');
    }

    public function test_la_accion_individual_esta_en_la_vista_del_proceso_solo_para_quien_tiene_el_permiso(): void
    {
        $p = $this->proceso($this->datos);

        $this->actingAs($this->admin);
        Livewire::test(ViewProceso::class, ['record' => $p->getRouteKey()])
            ->callAction('asignar_unidad_requirente', ['unidad_id' => $this->unidad->id, 'reemplazar' => false])
            ->assertNotified();
        $this->assertTrue($this->ve($this->unidad, $p));

        $this->actingAs($this->unidad);
        Livewire::test(ViewProceso::class, ['record' => $p->getRouteKey()])->assertActionDoesNotExist('asignar_unidad_requirente');
    }
}
