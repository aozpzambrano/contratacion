<?php

namespace Tests\Feature;

use App\Filament\Resources\Establecimientos\EstablecimientoResource;
use App\Filament\Resources\Procesos\Pages\CreateProceso;
use App\Filament\Resources\Rondas\RondaResource;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Menu: la Unidad Requirente no ve Rondas ni Establecimientos; el resto de roles que los usan, si. */
class MenuUnidadRequirenteTest extends TestCase
{
    use RefreshDatabase;

    public function test_la_unidad_requirente_no_ve_rondas_ni_establecimientos_en_el_menu(): void
    {
        $this->actingAs(User::factory()->conRoles('UNIDAD_REQUIRENTE')->create());

        $this->assertFalse(RondaResource::shouldRegisterNavigation());
        $this->assertFalse(EstablecimientoResource::shouldRegisterNavigation());
    }

    public function test_la_unidad_requirente_tampoco_entra_por_la_direccion(): void
    {
        $this->actingAs(User::factory()->conRoles('UNIDAD_REQUIRENTE')->create());

        $this->get(RondaResource::getUrl('index'))->assertForbidden();
        $this->get(EstablecimientoResource::getUrl('index'))->assertForbidden();
    }

    public function test_el_analista_de_compras_tampoco_ve_ni_entra_a_rondas_y_establecimientos(): void
    {
        $this->actingAs(User::factory()->conRoles('COMPRAS_ANALISTA')->create());

        $this->assertFalse(RondaResource::shouldRegisterNavigation());
        $this->assertFalse(EstablecimientoResource::shouldRegisterNavigation());
        $this->get(RondaResource::getUrl('index'))->assertForbidden();
        $this->get(EstablecimientoResource::getUrl('index'))->assertForbidden();
    }

    public function test_los_demas_roles_siguen_viendo_sus_modulos(): void
    {
        $this->actingAs(User::factory()->conRoles('ADMIN')->create());
        $this->assertTrue(RondaResource::shouldRegisterNavigation());
        $this->assertTrue(EstablecimientoResource::shouldRegisterNavigation());

        $this->actingAs(User::factory()->conRoles('COMPRAS_JEFE')->create());
        $this->assertTrue(RondaResource::shouldRegisterNavigation());
        $this->get(RondaResource::getUrl('index'))->assertOk();
    }

    public function test_la_unidad_sigue_pudiendo_elegir_la_ronda_al_crear_el_proceso(): void
    {
        $this->actingAs(User::factory()->conRoles('UNIDAD_REQUIRENTE')->create());

        $this->get(CreateProceso::getUrl())->assertOk()->assertSee('Ronda');
    }
}
