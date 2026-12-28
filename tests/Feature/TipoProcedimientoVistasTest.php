<?php

namespace Tests\Feature;

use App\Filament\Resources\Procesos\Pages\ListProcesos;
use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Filament\Resources\Rondas\Pages\ListRondas;
use App\Models\Proceso;
use App\Models\TipoProceso;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** El tipo de procedimiento (Abastecimiento Centralizado, Ínfima Cuantía...) se ve y se filtra en las listas y en el proceso. */
class TipoProcedimientoVistasTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private User $datos;

    private Proceso $abastecimiento;

    private Proceso $infima;

    protected function setUp(): void
    {
        parent::setUp();
        $this->datos = User::factory()->conRoles('CARGA_DATOS')->create();
        $this->abastecimiento = $this->proceso($this->datos, 'Medicamentos A');
        $this->infima = $this->proceso($this->datos, 'Insumos B');
        \Illuminate\Support\Facades\DB::table('procesos')->where('id', $this->infima->id)
            ->update(['tipo_proceso_id' => TipoProceso::where('codigo', 'INFIMA_CUANTIA')->value('id')]);
        $this->infima = $this->infima->fresh();
        $this->actingAs($this->datos);
    }

    public function test_la_lista_de_procesos_muestra_y_filtra_por_tipo_de_procedimiento(): void
    {
        $tipoInfima = TipoProceso::where('codigo', 'INFIMA_CUANTIA')->value('id');

        Livewire::test(ListProcesos::class)
            ->assertTableColumnExists('tipoProceso.nombre')
            ->assertCanSeeTableRecords([$this->abastecimiento, $this->infima])
            ->filterTable('tipo_proceso_id', $tipoInfima)
            ->assertCanSeeTableRecords([$this->infima])
            ->assertCanNotSeeTableRecords([$this->abastecimiento]);
    }

    public function test_la_lista_de_rondas_muestra_los_procesos_por_tipo(): void
    {
        $nombreAbastecimiento = $this->abastecimiento->tipoProceso->nombre;

        Livewire::test(ListRondas::class)
            ->assertTableColumnExists('procesos_por_tipo')
            ->assertSee($nombreAbastecimiento.': 1')
            ->assertSee('Ínfima Cuantía: 1');
    }

    public function test_el_proceso_muestra_su_tipo_bajo_el_titulo(): void
    {
        Livewire::test(ViewProceso::class, ['record' => $this->infima->getRouteKey()])->assertSee('Ínfima Cuantía');
        Livewire::test(ViewProceso::class, ['record' => $this->abastecimiento->getRouteKey()])->assertSee($this->abastecimiento->tipoProceso->nombre);
    }
}
