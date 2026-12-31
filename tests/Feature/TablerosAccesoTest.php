<?php

namespace Tests\Feature;

use App\Filament\Pages\TableroContractual;
use App\Filament\Pages\TableroGerenteGeneral;
use App\Filament\Pages\TableroPrecontractual;
use App\Filament\Pages\VistaGerente;
use App\Filament\Resources\Procesos\ProcesoResource;
use App\Filament\Resources\Rondas\RondaResource;
use App\Models\Proceso;
use App\Models\User;
use App\Services\ServicioGerente;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Entrega 32a: quien ve cada tablero, los roles Compras Estrategicas y Gerente General, el boton Todos y el enlace al proceso. */
class TablerosAccesoTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private const PAGINAS = [
        'precontractual' => TableroPrecontractual::class,
        'contractual' => TableroContractual::class,
        'compras_estrategicas' => VistaGerente::class,
        'gerente_general' => TableroGerenteGeneral::class,
    ];

    private function enEstado(string $objeto, string $estado): Proceso
    {
        $p = $this->proceso(User::factory()->conRoles('UNIDAD_REQUIRENTE')->create(), $objeto);
        DB::table('proceso_items')->insert(['proceso_id' => $p->id, 'numero_linea' => 1, 'cum' => 'CUM-'.$p->id, 'descripcion' => 'Item '.$objeto, 'cantidad' => 5]);
        DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
        DB::table('procesos')->where('id', $p->id)->update(['estado_proceso_id' => DB::table('estados_proceso')->where('codigo', $estado)->value('id')]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");
        DB::table('publicaciones')->insert([
            ['proceso_id' => $p->id, 'ciclo' => 1, 'secuencia' => 1, 'codigo_nc' => 'NC-'.$p->id.'-1', 'fecha_publicacion' => now(), 'fecha_limite' => now()->addDay()],
            ['proceso_id' => $p->id, 'ciclo' => 1, 'secuencia' => 2, 'codigo_nc' => 'NC-'.$p->id.'-2', 'fecha_publicacion' => now(), 'fecha_limite' => now()->addDay()],
        ]);

        return $p->fresh();
    }

    public function test_cada_rol_ve_solo_sus_tableros(): void
    {
        $esperado = [
            'ADMIN' => [true, true, true, true],
            'CONSULTA' => [true, true, true, true],
            'COMPRAS_JEFE' => [true, false, false, false],
            'JEFE_ADMIN_CONTRATO' => [false, true, false, false],
            'COMPRAS_ESTRATEGICAS' => [false, false, true, false],
            'GERENTE_GENERAL' => [false, false, false, true],
            'CARGA_DATOS' => [false, false, false, false],
            'COMPRAS_ANALISTA' => [false, false, false, false],
            'UNIDAD_REQUIRENTE' => [false, false, false, false],
        ];

        foreach ($esperado as $rol => $ve) {
            $this->actingAs(User::factory()->conRoles($rol)->create());
            foreach (array_values(self::PAGINAS) as $i => $pagina) {
                $this->assertSame($ve[$i], $pagina::canAccess(), "{$rol} en {$pagina}");
            }
        }
    }

    public function test_el_administrador_de_datos_no_entra_a_ningun_tablero(): void
    {
        $this->actingAs(User::factory()->conRoles('CARGA_DATOS')->create());
        foreach (self::PAGINAS as $pagina) {
            $this->get($pagina::getUrl())->assertForbidden();
        }
    }

    public function test_compras_estrategicas_ve_procesos_y_rondas_y_el_gerente_general_no(): void
    {
        $this->actingAs(User::factory()->conRoles('COMPRAS_ESTRATEGICAS')->create());
        $this->assertTrue(ProcesoResource::canViewAny());
        $this->assertTrue(RondaResource::canViewAny());

        $this->actingAs(User::factory()->conRoles('GERENTE_GENERAL')->create());
        $this->assertFalse(ProcesoResource::canViewAny());
        $this->assertFalse(RondaResource::canViewAny());
    }

    public function test_compras_estrategicas_ve_todos_los_procesos_y_puede_abrirlos(): void
    {
        $p = $this->enEstado('Paracetamol', 'EN_COMISION');
        $ce = User::factory()->conRoles('COMPRAS_ESTRATEGICAS')->create();

        $this->assertTrue($ce->can('view', $p));
        $this->assertTrue(Proceso::query()->visiblesPara($ce)->whereKey($p->id)->exists());
        $this->assertFalse(User::factory()->conRoles('GERENTE_GENERAL')->create()->can('view', $p));
    }

    public function test_el_gerente_general_ve_todos_los_items_en_su_tablero_sin_enlace_al_proceso(): void
    {
        $this->enEstado('Paracetamol', 'PUBLICADO');
        $this->actingAs(User::factory()->conRoles('GERENTE_GENERAL')->create());

        $this->get(TableroGerenteGeneral::getUrl())->assertOk();
        Livewire::test(TableroGerenteGeneral::class)->assertSee('Paracetamol')->assertDontSee('Ver proceso completo');
    }

    public function test_todos_trae_los_procesos_con_y_sin_orden_menos_inicio_y_cuenta_publicaciones(): void
    {
        $this->enEstado('Uno en comision', 'EN_COMISION');
        $this->enEstado('Dos publicado', 'PUBLICADO');
        $this->enEstado('Tres devuelto', 'PARA_REAPERTURA');
        $this->enEstado('Cuatro en inicio', 'INICIO');
        $servicio = app(ServicioGerente::class);
        $ce = User::factory()->conRoles('COMPRAS_ESTRATEGICAS')->create();

        $pagina = $servicio->procesos($ce, ['modo' => 'todos']);

        $this->assertCount(3, $pagina);
        $this->assertSame(3, $servicio->cifras($ce, ['modo' => 'todos'])['procesos']);
        $this->assertSame([2, 2, 2], $pagina->pluck('publicaciones')->map(fn ($n) => (int) $n)->all());
        $this->assertContains('Publicaciones', $servicio->filasExportacion($ce, ['modo' => 'todos'])[0]);
        $this->assertNotContains('Cuatro en inicio', $pagina->pluck('objeto')->all());
    }

    public function test_los_tres_tableros_tienen_el_boton_todos_primero_y_enlazan_al_proceso(): void
    {
        $p = $this->enEstado('Paracetamol', 'PUBLICADO');
        $url = ProcesoResource::getUrl('view', ['record' => $p->id]);

        $this->assertSame('todos', array_key_first(\App\Services\ServicioTableroFase::modos('precontractual')));
        $this->assertSame('todos', array_key_first(\App\Services\ServicioTableroFase::modos('contractual')));

        $this->actingAs(User::factory()->conRoles('CONSULTA')->create());
        foreach (self::PAGINAS as $clave => $pagina) {
            if ($clave === 'gerente_general') {
                continue;
            }
            Livewire::test($pagina)->assertSee('Todos')->call('cambiarModo', 'todos')->assertSet('modo', 'todos')
                ->assertSee('Paracetamol')->assertSee('Publicaciones:')->assertSee('Ver proceso completo')->assertSee($url, false);
        }
    }

    public function test_el_enlace_al_proceso_solo_se_ofrece_a_quien_tiene_permiso_de_verlo(): void
    {
        $this->enEstado('Paracetamol', 'PUBLICADO');
        // Consulta tiene procesos.ver; se le quita el permiso para comprobar que el enlace desaparece pero la lista se mantiene
        $consulta = User::factory()->conRoles('CONSULTA')->create();
        $this->actingAs($consulta);
        Livewire::test(VistaGerente::class)->call('cambiarModo', 'todos')->assertSee('Ver proceso completo');

        DB::table('rol_permiso')->whereIn('permiso_id', DB::table('permisos')->where('codigo', 'procesos.ver')->pluck('id'))
            ->whereIn('rol_id', DB::table('roles')->where('codigo', 'CONSULTA')->pluck('id'))->delete();
        $otro = User::factory()->conRoles('CONSULTA')->create();
        $this->actingAs($otro);
        Livewire::test(VistaGerente::class)->call('cambiarModo', 'todos')->assertSee('Paracetamol')->assertDontSee('Ver proceso completo');
    }
}
