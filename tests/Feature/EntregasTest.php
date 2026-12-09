<?php

namespace Tests\Feature;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Models\User;
use App\Services\ServicioDocumento;
use App\Services\ServicioEjecucion;
use App\Services\ServicioEntregas;
use App\Services\ServicioProceso;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Plan de entregas del contrato: el Administrador de Contrato lo registra antes de gestionar, finalizar o terminar. */
class EntregasTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private ServicioEntregas $entregas;

    private ServicioEjecucion $ejecucion;

    private User $unidad;

    private User $jefeAdmin;

    private User $administrador;

    private User $otroAdministrador;

    private User $analista;

    private Proceso $proceso;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ServicioDocumento::DISCO);
        $this->entregas = app(ServicioEntregas::class);
        $this->ejecucion = app(ServicioEjecucion::class);
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->jefeAdmin = User::factory()->conRoles('JEFE_ADMIN_CONTRATO')->create();
        $this->administrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $this->otroAdministrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();

        // proceso en Administracion de Contrato con su administrador y su orden de compra, todavia sin entregas
        $this->proceso = $this->proceso($this->unidad, 'Contrato sin entregas');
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
    }

    private function filas(array ...$entregas): array
    {
        return array_map(fn (array $e) => ['porcentaje' => $e[0], 'fecha_maxima' => $e[1]], $entregas);
    }

    private function botones(User $u): array
    {
        return app(ServicioProceso::class)->transicionesDisponibles($this->proceso->fresh(), $u->fresh())->pluck('codigo')->all();
    }

    private function tipoId(string $codigo): int
    {
        return (int) TipoDocumento::where('codigo', $codigo)->value('id');
    }

    private function conPlanDe80y20(): void
    {
        $this->entregas->guardarPlan($this->proceso, $this->administrador, $this->filas([80, '2026-12-12'], [20, '2026-12-29']));
    }

    public function test_sin_entregas_no_se_habilita_la_gestion_del_contrato(): void
    {
        $this->assertTrue($this->entregas->puedeRegistrarPlan($this->proceso, $this->administrador));
        $this->assertFalse($this->entregas->tienePlan($this->proceso));
        $this->assertFalse($this->ejecucion->puedeRegistrar($this->proceso, $this->administrador));
        $this->assertFalse($this->ejecucion->puedeFinalizar($this->proceso, $this->administrador));
        $this->assertFalse($this->ejecucion->puedeTerminar($this->proceso, $this->administrador));

        $this->actingAs($this->administrador);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertActionVisible('registrar_entregas')
            ->assertActionDoesNotExist('registrar_documento_ejecucion')
            ->assertActionDoesNotExist('transicion_finalizar_acta_definitiva')
            ->assertActionDoesNotExist('transicion_terminar_contrato')
            ->assertActionDoesNotExist('registrar_fecha_entrega')
            ->assertSee('aún no registra las entregas');
    }

    public function test_sin_entregas_el_servicio_tampoco_deja_registrar_ni_finalizar(): void
    {
        $llamadas = [
            fn () => $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('SOLICITUD_PAGO'), null, [$this->pdfTemporal('pago.pdf')]),
            fn () => $this->ejecucion->finalizarConActaDefinitiva($this->proceso, $this->administrador, $this->pdfTemporal('definitiva.pdf')),
            fn () => $this->ejecucion->terminar($this->proceso, $this->administrador, 'Mutuo acuerdo', $this->pdfTemporal('terminacion.pdf')),
        ];
        foreach ($llamadas as $llamada) {
            try {
                $llamada();
                $this->fail('debio exigir las entregas');
            } catch (DomainException $e) {
                $this->assertStringContainsString('entregas', $e->getMessage());
            }
        }
        $this->assertSame('ADMINISTRACION_CONTRATO', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(0, $this->proceso->documentos()->count());
    }

    public function test_una_sola_entrega_es_el_cien_por_ciento_y_habilita_la_gestion(): void
    {
        $this->entregas->guardarPlan($this->proceso, $this->administrador, $this->filas([100, '2026-12-31']));

        $this->assertTrue($this->entregas->tienePlan($this->proceso));
        $this->assertTrue($this->ejecucion->puedeRegistrar($this->proceso, $this->administrador));
        $this->assertContains('finalizar_acta_definitiva', $this->botones($this->administrador));

        $this->actingAs($this->administrador);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertActionVisible('registrar_documento_ejecucion')
            ->assertActionVisible('transicion_finalizar_acta_definitiva')
            ->assertActionVisible('transicion_terminar_contrato')
            ->assertActionVisible('registrar_fecha_entrega')
            ->assertActionVisible('registrar_entregas'); // «Modificar entregas», mientras no haya documentos de entrega
    }

    public function test_varias_entregas_con_su_porcentaje_y_fecha_maxima(): void
    {
        $this->conPlanDe80y20();

        $plan = $this->entregas->plan($this->proceso);
        $this->assertCount(2, $plan);
        $this->assertSame([1, 2], $plan->pluck('numero_entrega')->all());
        $this->assertSame(['80.00', '20.00'], $plan->pluck('porcentaje')->all());
        $this->assertSame(['2026-12-12', '2026-12-29'], $plan->map(fn ($e) => $e->fecha_maxima->toDateString())->all());
        $this->assertSame([null, null], $plan->map(fn ($e) => $e->fecha_entrega)->all(), 'la fecha real queda vacia hasta que se cumple');
        $this->assertSame($this->administrador->id, (int) $plan[0]->responsable_id);
        $this->assertTrue(DB::table('auditoria')->where('evento', 'ejecucion.plan_entregas')->where('entidad_id', $this->proceso->id)->exists());
    }

    public function test_los_porcentajes_deben_sumar_cien(): void
    {
        $casos = [
            'suman 90' => $this->filas([80, '2026-12-12'], [10, '2026-12-29']),
            'suman 200' => $this->filas([100, '2026-12-12'], [100, '2026-12-29']),
            'una sola entrega distinta de 100' => $this->filas([50, '2026-12-12']),
        ];
        foreach ($casos as $caso => $filas) {
            try {
                $this->entregas->guardarPlan($this->proceso, $this->administrador, $filas);
                $this->fail("debio rechazar: {$caso}");
            } catch (DomainException $e) {
                $this->assertStringContainsString('deben sumar 100', $e->getMessage(), $caso);
            }
            $this->assertSame(0, DB::table('entregas')->where('proceso_id', $this->proceso->id)->count(), $caso);
        }
    }

    public function test_valida_cada_porcentaje_y_cada_fecha(): void
    {
        $casos = [
            'porcentaje cero' => [$this->filas([0, '2026-12-12'], [100, '2026-12-29']), 'entre 0 y 100'],
            'porcentaje mayor a 100' => [$this->filas([101, '2026-12-12']), 'entre 0 y 100'],
            'porcentaje no numerico' => [$this->filas(['abc', '2026-12-12']), 'porcentaje de la entrega 1'],
            'porcentaje vacio' => [$this->filas([null, '2026-12-12']), 'porcentaje de la entrega 1'],
            'sin fecha' => [$this->filas([100, null]), 'fecha máxima de la entrega 1'],
            'fecha invalida' => [$this->filas([100, '2026-02-30']), 'no es válida'],
            'sin entregas' => [[], 'entre 1 y'],
            'demasiadas entregas' => [array_fill(0, 11, ['porcentaje' => 9, 'fecha_maxima' => '2026-12-12']), 'entre 1 y'],
        ];
        foreach ($casos as $caso => [$filas, $fragmento]) {
            try {
                $this->entregas->guardarPlan($this->proceso, $this->administrador, $filas);
                $this->fail("debio rechazar: {$caso}");
            } catch (DomainException $e) {
                $this->assertStringContainsString($fragmento, $e->getMessage(), $caso);
            }
            $this->assertFalse($this->entregas->tienePlan($this->proceso), $caso);
        }
    }

    public function test_acepta_decimales_con_coma_y_tres_entregas(): void
    {
        $this->entregas->guardarPlan($this->proceso, $this->administrador, $this->filas(['33,33', '2026-12-10'], ['33,33', '2026-12-20'], ['33,34', '2026-12-30']));

        $this->assertTrue($this->entregas->tienePlan($this->proceso));
        $this->assertSame(3, $this->entregas->plan($this->proceso)->count());
    }

    public function test_solo_el_administrador_asignado_registra_las_entregas(): void
    {
        foreach ([$this->otroAdministrador, $this->jefeAdmin, $this->analista, $this->unidad] as $otro) {
            $this->assertFalse($this->entregas->puedeRegistrarPlan($this->proceso, $otro));
            try {
                $this->entregas->guardarPlan($this->proceso, $otro, $this->filas([100, '2026-12-31']));
                $this->fail('debio rechazar');
            } catch (DomainException $e) {
                $this->assertStringContainsString('Administrador de Contrato asignado', $e->getMessage());
            }
        }
        $this->assertSame(0, DB::table('entregas')->count());
    }

    public function test_el_plan_se_corrige_mientras_no_haya_documentos_de_entrega_ni_actas(): void
    {
        $this->conPlanDe80y20();

        // se reemplaza el plan completo
        $this->entregas->guardarPlan($this->proceso, $this->administrador, $this->filas([50, '2026-12-15'], [30, '2026-12-20'], [20, '2026-12-31']));
        $this->assertSame(['50.00', '30.00', '20.00'], $this->entregas->plan($this->proceso)->pluck('porcentaje')->all());

        // una solicitud de pago no cierra el plan
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('SOLICITUD_PAGO'), null, [$this->pdfTemporal('pago.pdf')]);
        $this->assertFalse($this->entregas->bloqueado($this->proceso));

        // un documento de entrega (o un acta) si
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('DOCUMENTO_ENTREGA'), null, [$this->pdfTemporal('entrega.pdf')]);
        $this->assertTrue($this->entregas->bloqueado($this->proceso));
        $this->assertFalse($this->entregas->puedeRegistrarPlan($this->proceso, $this->administrador));
        try {
            $this->entregas->guardarPlan($this->proceso, $this->administrador, $this->filas([100, '2026-12-31']));
            $this->fail('debio rechazar la correccion');
        } catch (DomainException $e) {
            $this->assertStringContainsString('ya no se puede modificar', $e->getMessage());
        }
        $this->assertCount(3, $this->entregas->plan($this->proceso));

        $this->actingAs($this->administrador);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])->assertActionDoesNotExist('registrar_entregas');
    }

    public function test_un_acta_provisional_tambien_cierra_el_plan(): void
    {
        $this->conPlanDe80y20();
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('ACTA_ENTREGA_RECEPCION_PROVISIONAL'), null, [$this->pdfTemporal('acta.pdf')]);

        $this->assertTrue($this->entregas->bloqueado($this->proceso));
    }

    public function test_se_registra_la_fecha_real_de_cada_entrega(): void
    {
        $this->conPlanDe80y20();
        $primera = $this->entregas->plan($this->proceso)[0];
        $hoy = now(config('app.zona_usuario'))->toDateString();

        $this->entregas->registrarFechaReal($this->proceso, $this->administrador, $primera->id, $hoy);

        $plan = $this->entregas->plan($this->proceso);
        $this->assertSame($hoy, $plan[0]->fecha_entrega->toDateString());
        $this->assertNull($plan[1]->fecha_entrega);
        $this->assertTrue($this->entregas->bloqueado($this->proceso), 'con una entrega cumplida el plan ya no se corrige');
        $this->assertStringContainsString('cumplida', $this->entregas->opcionesEntregas($this->proceso)[$primera->id]);
    }

    public function test_la_fecha_real_es_obligatoria_valida_no_futura_y_de_este_proceso(): void
    {
        $this->conPlanDe80y20();
        $entrega = $this->entregas->plan($this->proceso)[0];
        $manana = now(config('app.zona_usuario'))->addDay()->toDateString();

        foreach ([null, '', 'ayer', '2026-02-30', $manana] as $fecha) {
            try {
                $this->entregas->registrarFechaReal($this->proceso, $this->administrador, $entrega->id, $fecha);
                $this->fail('debio rechazar la fecha: '.var_export($fecha, true));
            } catch (DomainException $e) {
                $this->assertStringContainsString('fecha', $e->getMessage());
            }
        }
        try {
            $this->entregas->registrarFechaReal($this->proceso, $this->administrador, 999999, now()->toDateString());
            $this->fail('debio rechazar la entrega');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Seleccione la entrega', $e->getMessage());
        }
        $this->assertNull($this->entregas->plan($this->proceso)[0]->fecha_entrega);
    }

    public function test_el_administrador_registra_las_entregas_desde_la_pantalla(): void
    {
        $this->actingAs($this->administrador);
        $ver = fn () => Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()]);

        // los porcentajes no suman 100: avisa y no guarda
        $ver()->callAction('registrar_entregas', ['cantidad' => 2, 'entregas' => $this->filas([80, '2026-12-12'], [10, '2026-12-29'])])
            ->assertNotified('No se pudo completar la acción');
        $this->assertFalse($this->entregas->tienePlan($this->proceso));

        $ver()->callAction('registrar_entregas', ['cantidad' => 2, 'entregas' => $this->filas([80, '2026-12-12'], [20, '2026-12-29'])])
            ->assertHasNoActionErrors()
            ->assertNotified('Entregas registradas');
        $this->assertTrue($this->entregas->tienePlan($this->proceso));

        $ver()->assertSee('Entregas del contrato')
            ->assertSee('Pendiente')
            ->assertSee('12/12/2026')
            ->assertActionVisible('registrar_documento_ejecucion');

        $entrega = $this->entregas->plan($this->proceso)[1];
        $ver()->callAction('registrar_fecha_entrega', ['entrega_id' => $entrega->id, 'fecha_entrega' => now(config('app.zona_usuario'))->toDateString()])
            ->assertHasNoActionErrors()
            ->assertNotified('Fecha de entrega registrada');
        $this->assertNotNull($this->entregas->plan($this->proceso)[1]->fecha_entrega);
    }

    public function test_la_base_de_datos_exige_los_cien_por_ciento_y_el_plan_para_finalizar(): void
    {
        $orden = (int) DB::table('ordenes_compra')->where('proceso_id', $this->proceso->id)->value('id');
        $regla = fn () => DB::selectOne('select fn_validar_proceso(?, ?::jsonb) as e', [$this->proceso->id, '{"requiere_plan_entregas": true}'])->e;
        $entrega = fn (int $n, float $p) => DB::table('entregas')->insert([
            'proceso_id' => $this->proceso->id, 'orden_compra_id' => $orden, 'numero_entrega' => $n, 'porcentaje' => $p, 'fecha_maxima' => '2026-12-31',
        ]);

        $this->assertStringContainsString('Debe registrar las entregas', $regla());

        $entrega(1, 60);
        $this->assertStringContainsString('deben sumar 100', $regla());

        // el disparador rechaza al cerrar la operacion un plan que no suma 100
        try {
            DB::transaction(function () {
                DB::statement('SET CONSTRAINTS trg_plan_entregas IMMEDIATE');
            });
            $this->fail('debio rechazar el plan de 60 %');
        } catch (QueryException $e) {
            $this->assertStringContainsString('deben sumar 100', $e->getMessage());
        } finally {
            DB::statement('SET CONSTRAINTS trg_plan_entregas DEFERRED');
        }

        $entrega(2, 40);
        $this->assertNull($regla());
        DB::statement('SET CONSTRAINTS trg_plan_entregas IMMEDIATE');
        DB::statement('SET CONSTRAINTS trg_plan_entregas DEFERRED');
    }

    public function test_el_porcentaje_de_la_base_debe_estar_entre_cero_y_cien(): void
    {
        $orden = (int) DB::table('ordenes_compra')->where('proceso_id', $this->proceso->id)->value('id');

        foreach ([0, -5, 100.5] as $porcentaje) {
            try {
                DB::transaction(fn () => DB::table('entregas')->insert([
                    'proceso_id' => $this->proceso->id, 'orden_compra_id' => $orden, 'numero_entrega' => 1, 'porcentaje' => $porcentaje, 'fecha_maxima' => '2026-12-31',
                ]));
                $this->fail('debio rechazar el porcentaje '.$porcentaje);
            } catch (QueryException $e) {
                $this->assertStringContainsString('entregas_porcentaje_check', $e->getMessage());
            }
        }
    }
}
