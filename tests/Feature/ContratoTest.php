<?php

namespace Tests\Feature;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Models\Proceso;
use App\Models\User;
use App\Services\ServicioContrato;
use App\Services\ServicioDocumento;
use App\Services\ServicioProceso;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Fase Contractual: suscripcion y legalizacion (Contractual) y designacion del administrador (Jefe de Administradores). */
class ContratoTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private ServicioContrato $contratos;

    private User $unidad;

    private User $contractual;

    private User $jefeAdmin;

    private User $administrador;

    private User $otroAdministrador;

    private User $analista;

    private User $abogado;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ServicioDocumento::DISCO);
        $this->contratos = app(ServicioContrato::class);
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->contractual = User::factory()->conRoles('CONTRACTUAL')->create();
        $this->jefeAdmin = User::factory()->conRoles('JEFE_ADMIN_CONTRATO')->create();
        $this->administrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $this->otroAdministrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $this->abogado = User::factory()->conRoles('ABOGADO')->create();
    }

    /** Grupo, abogado y compromiso presupuestario que Contractual registra con la orden de compra. */
    private function datosOc(): array
    {
        return ['grupo' => 2, 'abogado_id' => $this->abogado->id, 'compromiso_presupuestario' => true];
    }

    /** Deja un proceso directamente en el estado indicado (el estado solo cambia por transicion: se habilita el cambio solo aqui). */
    private function procesoEn(string $estado, string $macro = 'CONTRACTUAL'): Proceso
    {
        $p = $this->proceso($this->unidad, 'Contrato de prueba');
        DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
        DB::table('procesos')->where('id', $p->id)->update([
            'estado_proceso_id' => DB::table('estados_proceso')->where('codigo', $estado)->value('id'),
            'estado_macro_id' => DB::table('estados_macro')->where('codigo', $macro)->value('id'),
        ]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");

        return $p->fresh();
    }

    private function botones(Proceso $p, User $u): array
    {
        return app(ServicioProceso::class)->transicionesDisponibles($p, $u->fresh())->pluck('codigo')->all();
    }

    public function test_solo_el_rol_contractual_suscribe_y_legaliza(): void
    {
        $p = $this->procesoEn('GENERACION_ORDEN_COMPRA');

        $this->assertContains('remitir_designacion_administrador', $this->botones($p, $this->contractual));
        $this->assertNotContains('remitir_designacion_administrador', $this->botones($p, $this->analista), 'Compras ya no legaliza');
        $this->assertNotContains('remitir_designacion_administrador', $this->botones($p, $this->jefeAdmin));
        $this->assertNotContains('remitir_designacion_administrador', $this->botones($p, $this->unidad));
    }

    public function test_legalizar_registra_el_contrato_y_remite_al_jefe_de_administradores(): void
    {
        $p = $this->procesoEn('GENERACION_ORDEN_COMPRA');
        $this->ofertaSeleccionada($p);

        $this->contratos->legalizar($p, $this->contractual, $this->pdfTemporal('contrato.pdf'), 'OC-AILEP-2026-001', '2026-12-01', $this->datosOc());

        $p = $p->fresh();
        $this->assertSame('ASIGNACION_ADMINISTRADOR', $p->estadoProceso->codigo);
        $this->assertSame('CONTRACTUAL', $p->estadoMacro->codigo);
        $documento = $p->documentos()->whereHas('tipoDocumento', fn ($q) => $q->where('codigo', ServicioContrato::TIPO_CONTRATO))->first();
        $this->assertNotNull($documento);
        $this->assertSame('LEGALIZADO', $documento->estadoDocumento->codigo);
        $this->assertNotNull($documento->version_actual_id);
    }

    public function test_legalizar_exige_un_pdf_y_no_cambia_el_estado(): void
    {
        $p = $this->procesoEn('GENERACION_ORDEN_COMPRA');

        foreach ([['', ''], $this->pdfTemporal('contrato.docx'), $this->pdfTemporal('contrato.pdf', 'no es un pdf')] as $archivo) {
            try {
                $this->contratos->legalizar($p, $this->contractual, $archivo, 'OC-001', '2026-12-01', $this->datosOc());
                $this->fail('debio rechazar el archivo');
            } catch (DomainException) {
                $this->assertSame('GENERACION_ORDEN_COMPRA', $p->fresh()->estadoProceso->codigo);
            }
        }

        $this->expectException(DomainException::class);
        $this->contratos->legalizar($p, $this->analista, $this->pdfTemporal('contrato.pdf'), 'OC-001', '2026-12-01', $this->datosOc());
    }

    public function test_solo_el_jefe_de_administradores_designa(): void
    {
        $p = $this->procesoEn('ASIGNACION_ADMINISTRADOR');

        $this->assertContains('asignar_administrador', $this->botones($p, $this->jefeAdmin));
        $this->assertNotContains('asignar_administrador', $this->botones($p, $this->contractual));
        $this->assertNotContains('asignar_administrador', $this->botones($p, $this->administrador));
    }

    public function test_designar_asigna_al_administrador_y_pasa_a_administracion_de_contrato(): void
    {
        $p = $this->procesoEn('ASIGNACION_ADMINISTRADOR');

        $this->contratos->designar($p, $this->administrador, $this->jefeAdmin, $this->pdfTemporal('designacion.pdf'));

        $p = $p->fresh();
        $this->assertSame('ADMINISTRACION_CONTRATO', $p->estadoProceso->codigo);
        $this->assertSame('EJECUCION_CONTRACTUAL', $p->estadoMacro->codigo, 'al designar al administrador el proceso pasa a la fase Ejecucion Contractual');
        $this->assertSame('Ejecucion Contractual', $p->estadoMacro->nombre);
        $asignaciones = $p->asignaciones()->where('activo', true)->whereHas('rol', fn ($q) => $q->where('codigo', 'ADMIN_CONTRATO'))->get();
        $this->assertCount(1, $asignaciones);
        $this->assertSame($this->administrador->id, $asignaciones[0]->user_id);
        $this->assertSame($this->jefeAdmin->id, $asignaciones[0]->asignado_por);
        $this->assertTrue($p->documentos()->whereHas('tipoDocumento', fn ($q) => $q->where('codigo', ServicioContrato::TIPO_DESIGNACION))->exists());
    }

    public function test_designar_rechaza_a_quien_no_es_administrador_de_contrato(): void
    {
        $p = $this->procesoEn('ASIGNACION_ADMINISTRADOR');

        try {
            $this->contratos->designar($p, $this->analista, $this->jefeAdmin, $this->pdfTemporal('designacion.pdf'));
            $this->fail('debio rechazar al usuario');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Administrador de Contrato', $e->getMessage());
        }
        $this->assertSame('ASIGNACION_ADMINISTRADOR', $p->fresh()->estadoProceso->codigo);
        $this->assertFalse($p->asignaciones()->where('user_id', $this->analista->id)->exists());
    }

    public function test_el_administrador_solo_ve_los_procesos_que_se_le_asignan(): void
    {
        $asignado = $this->procesoEn('ASIGNACION_ADMINISTRADOR');
        $ajeno = $this->procesoEn('ASIGNACION_ADMINISTRADOR');
        $this->contratos->designar($asignado, $this->administrador, $this->jefeAdmin, $this->pdfTemporal('designacion.pdf'));

        $ids = Proceso::query()->visiblesPara($this->administrador->fresh())->pluck('id')->all();

        $this->assertSame([$asignado->id], $ids);
        $this->assertNotContains($ajeno->id, $ids);
    }

    public function test_contractual_y_jefe_de_administradores_ven_todos_los_procesos_de_la_fase_contractual(): void
    {
        $oc = $this->procesoEn('GENERACION_ORDEN_COMPRA');
        $designacion = $this->procesoEn('ASIGNACION_ADMINISTRADOR');
        $ejecucion = $this->procesoEn('ADMINISTRACION_CONTRATO', 'EJECUCION_CONTRACTUAL');
        $antes = $this->procesoEn('INICIO', 'PREPARATORIA');

        foreach ([$this->contractual, $this->jefeAdmin] as $usuario) {
            $ids = Proceso::query()->visiblesPara($usuario->fresh())->pluck('id')->all();
            $this->assertEqualsCanonicalizing([$oc->id, $designacion->id, $ejecucion->id], $ids);
            $this->assertNotContains($antes->id, $ids);
        }
    }

    public function test_el_contractual_legaliza_desde_la_pantalla_del_proceso(): void
    {
        $p = $this->procesoEn('GENERACION_ORDEN_COMPRA');
        $this->ofertaSeleccionada($p);
        $archivo = $this->pdfTemporal('contrato.pdf');

        $this->actingAs($this->contractual);
        $ver = fn () => Livewire::test(ViewProceso::class, ['record' => $p->getRouteKey()]);

        $ver()->assertActionVisible('transicion_remitir_designacion_administrador')
            ->callAction('transicion_remitir_designacion_administrador', [])
            ->assertHasActionErrors(['numero_orden_compra' => 'required', 'fecha_orden_compra' => 'required', 'contrato' => 'required',
                'plazo_dias' => 'required']);
        $this->assertSame('GENERACION_ORDEN_COMPRA', $p->fresh()->estadoProceso->codigo);

        $ver()->callAction('transicion_remitir_designacion_administrador', [
            'numero_orden_compra' => 'OC-AILEP-2026-001', 'fecha_orden_compra' => '2026-12-01',
            'plazo_dias' => 45, 'grupo' => 3, 'abogado_id' => $this->abogado->id, 'compromiso_presupuestario' => 'NO',
            'contrato' => [$archivo[0]], 'nombre_contrato' => [$archivo[0] => $archivo[1]],
        ])->assertHasNoActionErrors();
        $this->assertSame('ASIGNACION_ADMINISTRADOR', $p->fresh()->estadoProceso->codigo);
        $orden = $p->fresh()->ordenCompra;
        $this->assertSame('OC-AILEP-2026-001', $orden->numero);
        $this->assertSame('2026-12-01', $orden->fecha_orden->toDateString());
        $this->assertSame(3, $orden->grupo);
        $this->assertSame(45, (int) $orden->plazo_dias);
        $this->assertSame($this->abogado->id, (int) $orden->abogado_id);
        $this->assertFalse($orden->compromiso_presupuestario);
    }

    public function test_el_jefe_de_administradores_designa_desde_la_pantalla_del_proceso(): void
    {
        $p = $this->procesoEn('ASIGNACION_ADMINISTRADOR');
        $archivo = $this->pdfTemporal('designacion.pdf');

        $this->actingAs($this->jefeAdmin);
        $ver = fn () => Livewire::test(ViewProceso::class, ['record' => $p->getRouteKey()]);

        $ver()->assertActionVisible('transicion_asignar_administrador')
            ->callAction('transicion_asignar_administrador', [])
            ->assertHasActionErrors(['administrador_id' => 'required', 'designacion' => 'required']);

        $ver()->callAction('transicion_asignar_administrador', [
            'administrador_id' => $this->administrador->id,
            'designacion' => [$archivo[0]], 'nombre_designacion' => [$archivo[0] => $archivo[1]],
        ])->assertHasNoActionErrors();

        $this->assertSame('ADMINISTRACION_CONTRATO', $p->fresh()->estadoProceso->codigo);
        $this->actingAs($this->contractual);
        Livewire::test(ViewProceso::class, ['record' => $p->getRouteKey()])->assertActionDoesNotExist('transicion_asignar_administrador');
    }

    public function test_las_opciones_de_administrador_muestran_su_carga(): void
    {
        $p = $this->procesoEn('ASIGNACION_ADMINISTRADOR');
        $this->contratos->designar($p, $this->administrador, $this->jefeAdmin, $this->pdfTemporal('designacion.pdf'));

        $opciones = $this->contratos->administradoresConCarga();

        $this->assertStringContainsString('(1 procesos asignados)', $opciones[$this->administrador->id]);
        $this->assertStringContainsString('(0 procesos asignados)', $opciones[$this->otroAdministrador->id]);
        $this->assertArrayNotHasKey($this->analista->id, $opciones->all());
    }

    public function test_legalizar_crea_la_orden_de_compra_con_la_oferta_seleccionada(): void
    {
        $p = $this->procesoEn('GENERACION_ORDEN_COMPRA');
        [$oferta, $proveedor] = $this->ofertaSeleccionada($p);

        $this->contratos->legalizar($p, $this->contractual, $this->pdfTemporal('contrato.pdf'), '  OC-2026-007  ', '2026-11-25', $this->datosOc());

        $orden = $p->fresh()->ordenCompra;
        $this->assertNotNull($orden);
        $this->assertSame('OC-2026-007', $orden->numero, 'el numero se guarda sin espacios sobrantes');
        $this->assertSame('2026-11-25', $orden->fecha_orden->toDateString());
        $this->assertSame($oferta, (int) $orden->oferta_id);
        $this->assertSame($proveedor, (int) $orden->proveedor_id);
        $this->assertSame(1, DB::table('ordenes_compra')->where('proceso_id', $p->id)->count());
        $this->assertSame('ASIGNACION_ADMINISTRADOR', $p->fresh()->estadoProceso->codigo);
    }

    public function test_al_designar_el_administrador_queda_en_la_orden_de_compra(): void
    {
        $p = $this->procesoEn('GENERACION_ORDEN_COMPRA');
        $this->ofertaSeleccionada($p);
        $this->contratos->legalizar($p, $this->contractual, $this->pdfTemporal('contrato.pdf'), 'OC-1', '2026-11-25', $this->datosOc());

        $this->contratos->designar($p->fresh(), $this->administrador, $this->jefeAdmin, $this->pdfTemporal('designacion.pdf'));

        $orden = $p->fresh()->ordenCompra;
        $this->assertSame($this->administrador->id, (int) $orden->administrador_user_id);
        $this->assertSame($this->administrador->name, $orden->administrador_nombre);
    }

    public function test_el_numero_de_la_orden_de_compra_es_obligatorio_y_acotado(): void
    {
        $p = $this->procesoEn('GENERACION_ORDEN_COMPRA');
        $this->ofertaSeleccionada($p);

        foreach ([null, '', '   ', str_repeat('A', 61)] as $numero) {
            try {
                $this->contratos->legalizar($p, $this->contractual, $this->pdfTemporal('contrato.pdf'), $numero, '2026-11-25', $this->datosOc());
                $this->fail('debio rechazar el numero: '.var_export($numero, true));
            } catch (DomainException $e) {
                $this->assertStringContainsString('número de la orden de compra', $e->getMessage());
            }
        }
        $this->assertNull($p->fresh()->ordenCompra);
        $this->assertSame('GENERACION_ORDEN_COMPRA', $p->fresh()->estadoProceso->codigo);
        $this->assertSame(0, $p->documentos()->count());
    }

    public function test_sin_oferta_seleccionada_no_se_registra_la_orden_de_compra(): void
    {
        $p = $this->procesoEn('GENERACION_ORDEN_COMPRA');

        try {
            $this->contratos->legalizar($p, $this->contractual, $this->pdfTemporal('contrato.pdf'), 'OC-1', '2026-11-25', $this->datosOc());
            $this->fail('debio exigir la oferta seleccionada');
        } catch (DomainException $e) {
            $this->assertStringContainsString('oferta seleccionada', $e->getMessage());
        }
        $this->assertSame('GENERACION_ORDEN_COMPRA', $p->fresh()->estadoProceso->codigo);
        $this->assertSame(0, DB::table('ordenes_compra')->count());
    }

    public function test_la_fecha_de_la_orden_de_compra_es_obligatoria_valida_y_no_futura(): void
    {
        $p = $this->procesoEn('GENERACION_ORDEN_COMPRA');
        $this->ofertaSeleccionada($p);
        $manana = now(config('app.zona_usuario'))->addDay()->toDateString();

        foreach ([null, '', 'ayer', '2026-02-30', $manana] as $fecha) {
            try {
                $this->contratos->legalizar($p, $this->contractual, $this->pdfTemporal('contrato.pdf'), 'OC-1', $fecha, $this->datosOc());
                $this->fail('debio rechazar la fecha: '.var_export($fecha, true));
            } catch (DomainException $e) {
                $this->assertStringContainsString('fecha', $e->getMessage());
            }
        }

        $p = $p->fresh();
        $this->assertNull($p->ordenCompra);
        $this->assertSame('GENERACION_ORDEN_COMPRA', $p->estadoProceso->codigo);
        $this->assertSame(0, $p->documentos()->count(), 'sin fecha valida no se registra el contrato');
    }

    public function test_la_base_exige_la_orden_de_compra_para_remitir(): void
    {
        $p = $this->procesoEn('GENERACION_ORDEN_COMPRA');
        $this->assertStringContainsString('orden de compra', (string) DB::selectOne('select fn_validar_proceso(?, ?::jsonb) as e', [$p->id, '{"requiere_orden_compra": true}'])->e);

        $this->ofertaSeleccionada($p);
        $this->contratos->legalizar($p, $this->contractual, $this->pdfTemporal('contrato.pdf'), 'OC-1', '2026-11-25', $this->datosOc());
        $this->assertNull(DB::selectOne('select fn_validar_proceso(?, ?::jsonb) as e', [$p->id, '{"requiere_orden_compra": true}'])->e);
    }
}
