<?php

namespace Tests\Feature;

use App\Filament\Pages\TableroGerenteGeneral;
use App\Models\Proceso;
use App\Models\User;
use App\Services\ServicioTablero;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Tablero Gerente General: items agrupados en En contratacion / Certificacion / Devuelto / Comprado. */
class TableroGerenteGeneralTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private User $gerente;

    private User $unidad;

    private User $jefe;

    private User $analista;

    protected function setUp(): void
    {
        parent::setUp();
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create(['name' => 'Ana Analista']);
        $this->gerente = User::factory()->conRoles('CONSULTA')->create();
    }

    /** Proceso en el estado indicado con $items items. */
    private function conItems(string $descripcion, string $estado, int $items = 1): Proceso
    {
        $p = $this->proceso($this->unidad, $descripcion);
        for ($i = 1; $i <= $items; $i++) {
            DB::table('proceso_items')->insert([
                'proceso_id' => $p->id, 'numero_linea' => $i, 'cum' => "CUM-{$p->id}-{$i}",
                'descripcion' => "Adquisición de {$descripcion} Sólido oral 500 mg Caja x blíster", 'cantidad' => 10,
            ]);
        }
        DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
        DB::table('procesos')->where('id', $p->id)->update([
            'estado_proceso_id' => DB::table('estados_proceso')->where('codigo', $estado)->value('id'),
        ]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");

        return $p->fresh();
    }

    public function test_cada_estado_cae_en_su_columna(): void
    {
        $this->conItems('A', 'EN_REVISION', 2);
        $this->conItems('B', 'EN_COMISION');
        $this->conItems('C', 'GENERACION_EXPEDIENTE');
        $this->conItems('D', 'PARA_CERTIFICACIONES', 3);
        $this->conItems('E', 'PARA_REAPERTURA');
        $this->conItems('F', 'ADMINISTRACION_CONTRATO', 2);
        $this->conItems('G', 'TERMINADO');
        $this->conItems('H', 'INICIO', 4);   // no entra en el tablero

        $t = app(ServicioTablero::class)->tablero($this->gerente);

        $this->assertSame(4, $t['columnas']['contratacion']['total']);   // 2 + 1 + 1
        $this->assertSame(3, $t['columnas']['certificacion']['total']);
        $this->assertSame(1, $t['columnas']['devuelto']['total']);
        $this->assertSame(3, $t['columnas']['comprado']['total']);       // 2 + 1
        $this->assertSame(11, $t['total']);
        $this->assertSame(3, $t['comprados']);
        $this->assertSame(7, $t['en_tramite']);
        $this->assertSame(4, $t['sin_iniciar']);
        $this->assertSame(27, $t['columnas']['comprado']['porcentaje']);
    }

    public function test_todos_los_estados_salvo_inicio_pertenecen_a_una_columna(): void
    {
        $mapa = ServicioTablero::columnaPorEstado();

        foreach (DB::table('estados_proceso')->where('codigo', '<>', 'INICIO')->pluck('codigo') as $codigo) {
            $this->assertArrayHasKey($codigo, $mapa, "El estado {$codigo} no está asignado a ninguna columna del tablero");
        }
        $this->assertArrayNotHasKey('INICIO', $mapa);
    }

    public function test_filtros_por_texto_responsable_y_ronda(): void
    {
        $a = $this->conItems('Paracetamol', 'PUBLICADO');
        $this->conItems('Aciclovir', 'PUBLICADO');
        $this->asignar($a, $this->analista, 'COMPRAS_ANALISTA', $this->jefe);
        $s = app(ServicioTablero::class);

        $this->assertSame(1, $s->tablero($this->gerente, ['texto' => 'paracetamol'])['total']);
        $this->assertSame(1, $s->tablero($this->gerente, ['texto' => 'Ana Analista'])['total']);
        $this->assertSame(1, $s->tablero($this->gerente, ['responsable' => $this->analista->id])['total']);
        $this->assertSame(1, $s->tablero($this->gerente, ['responsable' => 'sin'])['total']);
        $this->assertSame(2, $s->tablero($this->gerente, ['ronda' => $a->ronda_id])['total']);
        $this->assertSame(0, $s->tablero($this->gerente, ['ronda' => 999999])['total']);
        $this->assertSame(0, $s->tablero($this->gerente, ['texto' => 'no existe'])['total']);
    }

    public function test_alertas_por_dias_sin_movimiento(): void
    {
        $p = $this->conItems('Devuelto con motivo', 'PARA_REAPERTURA');
        DB::table('devoluciones')->insert(['proceso_id' => $p->id, 'motivo' => 'Sin ofertas en la publicación', 'reapertura_permitida' => true, 'user_id' => $this->analista->id]);
        $this->conItems('Uno', 'PUBLICADO');
        $this->conItems('Dos', 'PUBLICADO');
        $this->conItems('Comprado', 'TERMINADO');
        $s = app(ServicioTablero::class);

        $t = $s->tablero($this->gerente);   // umbral normal: todo es reciente
        $this->assertSame(0, $t['alertas']);
        $this->assertSame('Sin ofertas en la publicación', $t['columnas']['devuelto']['tarjetas'][0]['motivo']);
        $this->assertSame(0, $s->tablero($this->gerente, ['solo_alertas' => true])['columnas']['contratacion']['visibles']);

        // Con umbral 0 todo lo que espera una accion esta «detenido»; lo comprado nunca se marca
        $t = $s->tablero($this->gerente, [], 0);
        $this->assertSame(3, $t['alertas']);
        $this->assertNull($t['columnas']['comprado']['tarjetas'][0]['alerta']);
        $this->assertSame(2, $s->tablero($this->gerente, ['solo_alertas' => true], 0)['columnas']['contratacion']['visibles']);
        $this->assertSame(4, $t['total']);
    }

    public function test_el_orden_por_nombre(): void
    {
        $this->conItems('Zinc', 'PUBLICADO');
        $this->conItems('Amoxicilina', 'PUBLICADO');

        $t = app(ServicioTablero::class)->tablero($this->gerente, ['orden' => 'nombre']);

        $this->assertSame('Amoxicilina', $t['columnas']['contratacion']['tarjetas'][0]['nombre']);
        $this->assertSame('Sólido oral 500 mg Caja x blíster', $t['columnas']['contratacion']['tarjetas'][0]['detalle']);
    }

    public function test_separa_el_nombre_del_detalle(): void
    {
        $this->assertSame(['Paracetamol', 'Sólido oral 500 mg'], ServicioTablero::separarNombre('Adquisición de Paracetamol Sólido oral 500 mg'));
        $this->assertSame(['Guantes de látex, talla mediano', ''], ServicioTablero::separarNombre('Adquisición de Guantes de látex, talla mediano'));
    }

    public function test_solo_lo_ve_quien_ve_todos_los_procesos(): void
    {
        $this->conItems('Paracetamol', 'PUBLICADO');

        $this->actingAs($this->gerente);
        $this->get(TableroGerenteGeneral::getUrl())->assertOk()->assertSee('Seguimiento de adquisiciones');
        Livewire::test(TableroGerenteGeneral::class)->assertOk()->assertSee('Paracetamol')->assertSee('En contratación')->assertSee('Comprado');

        $this->actingAs($this->analista);
        $this->get(TableroGerenteGeneral::getUrl())->assertForbidden();
    }

    public function test_exporta_una_fila_por_item(): void
    {
        $this->conItems('Paracetamol', 'PUBLICADO', 2);

        $this->assertCount(3, app(ServicioTablero::class)->filasExportacion($this->gerente));   // encabezado + 2 items
        $this->actingAs($this->gerente);
        Livewire::test(TableroGerenteGeneral::class)->callAction('exportar')->assertFileDownloaded();
    }

    public function test_filtra_por_categoria_medicamentos_o_dispositivos(): void
    {
        $a = $this->conItems('Medicamento A', 'EN_REVISION', 2);
        $b = $this->conItems('Dispositivo B', 'EN_COMISION', 1);
        DB::table('procesos')->where('id', $a->id)->update(['categoria_producto' => 'MEDICAMENTO']);
        DB::table('procesos')->where('id', $b->id)->update(['categoria_producto' => 'BES']);

        $servicio = app(ServicioTablero::class);
        $this->assertSame(3, $servicio->tablero($this->gerente)['total']);
        $this->assertSame(2, $servicio->tablero($this->gerente, ['categoria' => 'MEDICAMENTO'])['total']);
        $this->assertSame(1, $servicio->tablero($this->gerente, ['categoria' => 'BES'])['total']);
        $this->assertSame(['MEDICAMENTO', 'BES'], array_keys($servicio->opciones($this->gerente)['categorias']));

        $this->actingAs($this->gerente);
        Livewire::test(TableroGerenteGeneral::class)
            ->set('categoria', 'BES')
            ->assertSee('Dispositivo')
            ->assertDontSee('Medicamento A');
    }

    public function test_la_tarjeta_de_comprado_trae_el_administrador_de_contrato(): void
    {
        $p = $this->conItems('Comprado A', 'ADMINISTRACION_CONTRATO');
        $sinOrden = $this->conItems('Comprado B', 'GENERACION_ORDEN_COMPRA');
        $item = DB::table('proceso_items')->where('proceso_id', $p->id)->value('id');
        [$oferta, $proveedor] = $this->ofertaSeleccionada($p);
        DB::table('oferta_items')->insert(['proceso_id' => $p->id, 'oferta_id' => $oferta, 'proceso_item_id' => $item, 'precio_unitario' => 1]);
        DB::table('ordenes_compra')->insert([
            'proceso_id' => $p->id, 'oferta_id' => $oferta, 'proveedor_id' => $proveedor, 'numero' => 'OC-1',
            'fecha_orden' => now()->toDateString(), 'administrador_nombre' => 'Carlos Administrador',
        ]);

        $tarjetas = collect(app(ServicioTablero::class)->tablero($this->gerente)['columnas']['comprado']['tarjetas']);

        $this->assertSame('Carlos Administrador', $tarjetas->firstWhere('proceso_id', $p->id)['administrador']);
        $this->assertNull($tarjetas->firstWhere('proceso_id', $sinOrden->id)['administrador']);

        $this->actingAs($this->gerente);
        Livewire::test(TableroGerenteGeneral::class)->assertSee('Administrador de contrato')->assertSee('Carlos Administrador');
    }

    public function test_las_tarjetas_muestran_ronda_y_categoria_pero_no_el_estado_y_se_paginan_por_columna(): void
    {
        $p = $this->conItems('Muchos items', 'EN_REVISION', 12);
        DB::table('procesos')->where('id', $p->id)->update(['categoria_producto' => 'BES']);
        $this->actingAs($this->gerente);

        $pagina = Livewire::test(TableroGerenteGeneral::class)
            ->assertSee('Dispositivo')
            ->assertDontSee('En revisión</span>', false)
            ->assertSee('#10')->assertDontSee('#11')
            ->assertDontSee('Orden: ranking');
        $pagina->set('porPagina', 25)->assertSee('#12');
        $pagina->set('porPagina', 10)->call('gotoPage', 2, 'pagina_contratacion')->assertSee('#11');
    }
}
