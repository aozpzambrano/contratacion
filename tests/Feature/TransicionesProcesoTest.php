<?php

namespace Tests\Feature;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Models\Proceso;
use App\Models\TransicionProceso;
use App\Models\User;
use App\Services\ServicioDocumento;
use App\Services\ServicioProceso;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

class TransicionesProcesoTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private ServicioProceso $servicio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->servicio = app(ServicioProceso::class);
    }

    private function transicion(string $codigo): TransicionProceso
    {
        return TransicionProceso::where('codigo', $codigo)->firstOrFail();
    }

    /** Proceso en INICIO, con la unidad requirente asignada y los dos documentos requeridos cargados. */
    private function procesoListoParaEnviar(User $unidad): Proceso
    {
        $p = $this->proceso($unidad);
        $this->asignar($p, $unidad, 'UNIDAD_REQUIRENTE', $unidad);
        $this->cargarDocumento($p, 'INFORME_NECESIDAD', $unidad);
        $this->cargarDocumento($p, 'ESPECIFICACIONES_TECNICAS', $unidad);

        return $p;
    }

    public function test_cada_rol_ve_solo_las_transiciones_que_le_corresponden(): void
    {
        $unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $p = $this->procesoListoParaEnviar($unidad);
        $this->asignar($p, $analista, 'COMPRAS_ANALISTA', $unidad);

        $this->assertSame(['enviar_a_revision'], $this->servicio->transicionesDisponibles($p, $unidad)->pluck('codigo')->all());
        $this->assertSame([], $this->servicio->transicionesDisponibles($p, $analista)->pluck('codigo')->all());
    }

    public function test_el_flujo_se_parametriza_por_tipo_de_proceso(): void
    {
        $unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $p = $this->procesoListoParaEnviar($unidad);
        // solo Infima Cuantia (entrega 29b) define transiciones propias; las demas aplican a todos los tipos
        $this->assertSame(0, DB::table('transiciones_proceso')->whereNotNull('tipo_proceso_id')
            ->where('tipo_proceso_id', '<>', DB::table('tipos_proceso')->where('codigo', 'INFIMA_CUANTIA')->value('id'))->count(), 'las transiciones existentes aplican a todos los tipos');

        $tipoB = DB::table('tipos_proceso')->insertGetId(['codigo' => 'TIPO_PRUEBA_B', 'nombre' => 'Tipo de prueba B', 'prefijo' => 'PB']);
        $permiso = DB::table('permisos')->where('codigo', 'procesos.enviar_a_revision')->value('id');
        $inicio = DB::table('estados_proceso')->where('codigo', 'INICIO')->value('id');
        $revision = DB::table('estados_proceso')->where('codigo', 'EN_REVISION')->value('id');
        $correccion = DB::table('estados_proceso')->where('codigo', 'EN_CORRECCION')->value('id');
        $base = ['estado_origen_id' => $inicio, 'permiso_id' => $permiso, 'activo' => true];
        DB::table('transiciones_proceso')->insert([
            $base + ['codigo' => 'zz_prueba', 'nombre' => 'Generica', 'estado_destino_id' => $revision, 'tipo_proceso_id' => null],
            $base + ['codigo' => 'zz_prueba', 'nombre' => 'Tipo B', 'estado_destino_id' => $correccion, 'tipo_proceso_id' => $tipoB],
            $base + ['codigo' => 'zz_solo_b', 'nombre' => 'Solo B', 'estado_destino_id' => $correccion, 'tipo_proceso_id' => $tipoB],
        ]);

        // tipo del proceso: la generica; no ve la exclusiva del tipo B
        $a = $this->servicio->transicionesDisponibles($p->fresh(), $unidad);
        $this->assertSame(['enviar_a_revision', 'zz_prueba'], $a->pluck('codigo')->all());
        $this->assertSame('EN_REVISION', $a->firstWhere('codigo', 'zz_prueba')->estadoDestino->codigo);

        // tipo B: prevalece la suya con el mismo codigo, sin duplicados, y ve la exclusiva
        DB::table('procesos')->where('id', $p->id)->update(['tipo_proceso_id' => $tipoB]);
        $b = $this->servicio->transicionesDisponibles($p->fresh(), $unidad);
        $this->assertSame(['enviar_a_revision', 'zz_prueba', 'zz_solo_b'], $b->pluck('codigo')->all());
        $this->assertSame('EN_CORRECCION', $b->firstWhere('codigo', 'zz_prueba')->estadoDestino->codigo);

        $this->servicio->aplicarTransicion($p->fresh(), $b->firstWhere('codigo', 'zz_prueba'), $unidad);
        $this->assertSame('EN_CORRECCION', $p->fresh()->estadoProceso->codigo);
    }

    public function test_la_unidad_requirente_envia_a_revision_desde_la_pantalla(): void
    {
        $unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $p = $this->procesoListoParaEnviar($unidad);
        $this->actingAs($unidad);

        Livewire::test(ViewProceso::class, ['record' => $p->getRouteKey()])
            ->callAction('transicion_enviar_a_revision');

        $this->assertSame('EN_REVISION', $p->fresh()->estadoProceso->codigo);
        $this->assertSame(2, $p->historial()->count());
    }

    public function test_sin_documentos_el_servicio_devuelve_el_mensaje_de_la_base(): void
    {
        $unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $p = $this->proceso($unidad);
        $this->asignar($p, $unidad, 'UNIDAD_REQUIRENTE', $unidad);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Faltan documentos requeridos');
        $this->servicio->aplicarTransicion($p, $this->transicion('enviar_a_revision'), $unidad);
    }

    public function test_remitir_observaciones_tiene_comentario_opcional(): void
    {
        $unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $p = $this->procesoListoParaEnviar($unidad);
        $this->asignar($p, $analista, 'COMPRAS_ANALISTA', $unidad);
        $this->servicio->aplicarTransicion($p, $this->transicion('enviar_a_revision'), $unidad);

        $p = $p->fresh();
        $solicitar = $this->transicion('solicitar_correcciones');

        $this->assertSame('Remitir observaciones', $solicitar->nombre);

        // sin comentario tambien se puede remitir
        $this->servicio->aplicarTransicion($p, $solicitar, $analista);
        $p = $p->fresh();
        $this->assertSame('EN_CORRECCION', $p->estadoProceso->codigo);
        $this->assertTrue($p->esEditable());
    }

    public function test_el_jefe_asigna_y_reemplaza_al_analista(): void
    {
        $jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $ana1 = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $ana2 = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $p = $this->procesoListoParaEnviar($unidad);
        $this->servicio->aplicarTransicion($p, $this->transicion('enviar_a_revision'), $unidad);
        $p = $p->fresh();

        $this->assertSame(0, Proceso::visiblesPara($ana1)->count());

        $this->servicio->asignarAnalista($p, $ana1, $jefe);
        $this->assertSame(1, Proceso::visiblesPara($ana1)->count());

        $this->servicio->asignarAnalista($p, $ana2, $jefe);
        $this->assertSame(0, Proceso::visiblesPara($ana1)->count());
        $this->assertSame(1, Proceso::visiblesPara($ana2)->count());

        // un solo analista: volver a asignar al primero deja sin acceso al segundo
        $this->servicio->asignarAnalista($p, $ana1, $jefe);
        $this->assertSame(1, Proceso::visiblesPara($ana1)->count());
        $this->assertSame(0, Proceso::visiblesPara($ana2)->count());
    }

    public function test_al_asignar_se_muestra_la_carga_de_cada_analista(): void
    {
        $jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $ana1 = User::factory()->conRoles('COMPRAS_ANALISTA')->create(['name' => 'Ana Uno']);
        $ana2 = User::factory()->conRoles('COMPRAS_ANALISTA')->create(['name' => 'Beto Dos']);

        $esperado = fn (int $revision, int $publicar) => [
            $ana1->id => 'Ana Uno - ('.$revision.' '.($revision === 1 ? 'proceso' : 'procesos').' "En revisión") - ('.$publicar.' procesos "Para publicar") - (0 procesos "Comisión")',
            $ana2->id => 'Beto Dos - (0 procesos "En revisión") - (0 procesos "Para publicar") - (0 procesos "Comisión")',
        ];

        $this->assertSame($esperado(0, 0), $this->servicio->analistasConCarga()->only([$ana1->id, $ana2->id])->all());

        $p = $this->procesoListoParaEnviar($unidad);
        $this->servicio->aplicarTransicion($p, $this->transicion('enviar_a_revision'), $unidad);
        $this->servicio->asignarAnalista($p->fresh(), $ana1, $jefe);

        $this->assertSame($esperado(1, 0), $this->servicio->analistasConCarga()->only([$ana1->id, $ana2->id])->all());
    }

    public function test_asignar_analista_solo_despues_de_enviar_a_revision(): void
    {
        $jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $p = $this->procesoListoParaEnviar($unidad);

        $this->assertFalse($this->servicio->puedeAsignarAnalista($p, $jefe));
        $this->actingAs($jefe);
        Livewire::test(ViewProceso::class, ['record' => $p->getRouteKey()])->assertActionDoesNotExist('asignar_analista');

        try {
            $this->servicio->asignarAnalista($p, $analista, $jefe);
            $this->fail('No debe asignar antes de enviar a revision');
        } catch (DomainException $e) {
            $this->assertStringContainsString('despues de que la unidad requirente envie', $e->getMessage());
        }

        $this->servicio->aplicarTransicion($p, $this->transicion('enviar_a_revision'), $unidad);
        $this->assertTrue($this->servicio->puedeAsignarAnalista($p->fresh(), $jefe));
        Livewire::test(ViewProceso::class, ['record' => $p->getRouteKey()])->assertActionVisible('asignar_analista');
    }

    public function test_solo_el_jefe_asigna_y_solo_a_analistas(): void
    {
        $jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $p = $this->procesoListoParaEnviar($unidad);
        $this->servicio->aplicarTransicion($p, $this->transicion('enviar_a_revision'), $unidad);
        $p = $p->fresh();

        try {
            $this->servicio->asignarAnalista($p, $analista, $analista);
            $this->fail('Un analista no debe poder asignar');
        } catch (DomainException $e) {
            $this->assertStringContainsString('No tiene permiso', $e->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->servicio->asignarAnalista($p, $unidad, $jefe);
    }

    public function test_el_codigo_se_genera_al_asignar_el_analista_tras_remitir(): void
    {
        $jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $p = $this->procesoListoParaEnviar($unidad);
        $this->asignar($p, $analista, 'COMPRAS_ANALISTA', $jefe);
        $this->asignar($p, $jefe, 'COMPRAS_JEFE', $jefe);

        $this->assertFalse($this->servicio->puedeGenerarCodigo($p->fresh(), $analista));

        $this->servicio->aplicarTransicion($p, $this->transicion('enviar_a_revision'), $unidad);
        $this->servicio->aplicarTransicion($p->fresh(), $this->transicion('validar_documentacion'), $analista);
        // no se autoriza sin que la unidad remita los documentos legalizados
        Storage::fake(ServicioDocumento::DISCO);
        $this->assertSame([], $this->servicio->transicionesDisponibles($p->fresh(), $analista)->pluck('codigo')->all());
        $this->remitirLegalizados($p->fresh(), $unidad);
        // y el analista que valido no autoriza hasta que el Jefe lo asigne de nuevo en esta etapa
        $this->assertSame([], $this->servicio->transicionesDisponibles($p->fresh(), $analista)->pluck('codigo')->all());
        // al asignar el analista, el proceso pasa solo a "Para publicar" y se genera el numero
        $this->assertNull($p->fresh()->codigo);
        $this->servicio->asignarAnalista($p->fresh(), $analista, $jefe);

        $p = $p->fresh();
        $this->assertSame('PARA_PUBLICAR', $p->estadoProceso->codigo);
        $this->assertMatchesRegularExpression('/^PE-AILEP-\d{4}-001$/', $p->codigo);
        $this->assertFalse($this->servicio->puedeGenerarCodigo($p, $analista));
        $this->assertFalse($this->servicio->puedeGenerarCodigo($p, $unidad));
        $codigo = $p->codigo;

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('ya tiene codigo');
        $this->servicio->generarCodigo($p->fresh(), $analista);
    }

    public function test_la_carga_del_analista_agrupa_revision_para_publicar_y_comision(): void
    {
        $jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $ana = User::factory()->conRoles('COMPRAS_ANALISTA')->create(['name' => 'Ana Carga']);

        foreach (['EN_REVISION', 'EN_CORRECCION', 'PARA_PUBLICAR', 'EN_COMISION', 'EN_COMISION', 'PUBLICADO'] as $estado) {
            $p = $this->proceso($unidad, 'Proceso '.$estado);
            $this->asignar($p, $ana, 'COMPRAS_ANALISTA', $jefe);
            DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
            DB::table('procesos')->where('id', $p->id)->update(['estado_proceso_id' => DB::table('estados_proceso')->where('codigo', $estado)->value('id')]);
            DB::select("select set_config('app.transicion_en_curso', '', false)");
        }

        $this->assertSame(
            'Ana Carga - (2 procesos "En revisión") - (1 proceso "Para publicar") - (2 procesos "Comisión")',
            $this->servicio->analistasConCarga()->get($ana->id)
        );
        $this->assertStringContainsString('Comisión = En designacion de comision + En comision tecnica', $this->servicio->descripcionGruposCarga());
    }
}
