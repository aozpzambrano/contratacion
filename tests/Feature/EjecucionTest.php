<?php

namespace Tests\Feature;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Models\DocumentoFijo;
use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Models\User;
use App\Services\ServicioDocumento;
use App\Services\ServicioDocumentoFijo;
use App\Filament\Resources\Procesos\RelationManagers\DocumentosRelationManager;
use App\Filament\Resources\Procesos\Schemas\ProcesoInfolist;
use App\Services\ServicioEjecucion;
use App\Services\ServicioExpedientePublicacion;
use App\Services\ServicioProceso;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Illuminate\Support\Str;
use ZipArchive;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Fase Ejecucion Contractual: documentos y actas del Administrador de Contrato, y finalizacion (acta definitiva o terminacion). */
class EjecucionTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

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
        $this->ejecucion = app(ServicioEjecucion::class);
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->jefeAdmin = User::factory()->conRoles('JEFE_ADMIN_CONTRATO')->create();
        $this->administrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $this->otroAdministrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();

        // proceso en Administracion de Contrato (fase Ejecucion Contractual) con su administrador asignado
        $this->proceso = $this->proceso($this->unidad, 'Contrato en ejecucion');
        DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
        DB::table('procesos')->where('id', $this->proceso->id)->update([
            'estado_proceso_id' => DB::table('estados_proceso')->where('codigo', 'ADMINISTRACION_CONTRATO')->value('id'),
            'estado_macro_id' => DB::table('estados_macro')->where('codigo', 'EJECUCION_CONTRACTUAL')->value('id'),
        ]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");
        $this->proceso = $this->proceso->fresh();
        $this->asignar($this->proceso, $this->administrador, 'ADMIN_CONTRATO', $this->jefeAdmin);

        // orden de compra y plan de entregas (una entrega al 100 %): sin el plan no se habilita la gestion del contrato
        [$oferta, $proveedor] = $this->ofertaSeleccionada($this->proceso);
        $orden = DB::table('ordenes_compra')->insertGetId([
            'proceso_id' => $this->proceso->id, 'oferta_id' => $oferta, 'proveedor_id' => $proveedor,
            'numero' => 'OC-PRUEBA-001', 'fecha_orden' => '2026-12-01',
        ]);
        DB::table('entregas')->insert([
            'proceso_id' => $this->proceso->id, 'orden_compra_id' => $orden, 'numero_entrega' => 1,
            'porcentaje' => 100, 'fecha_maxima' => '2026-12-31',
        ]);
    }

    private function tipoId(string $codigo): int
    {
        return (int) TipoDocumento::where('codigo', $codigo)->value('id');
    }

    private function botones(User $u): array
    {
        return app(ServicioProceso::class)->transicionesDisponibles($this->proceso->fresh(), $u->fresh())->pluck('codigo')->all();
    }

    private function documentosDe(string $codigo)
    {
        return $this->proceso->fresh()->documentos()->whereHas('tipoDocumento', fn ($q) => $q->where('codigo', $codigo))->get();
    }

    public function test_solo_el_administrador_asignado_gestiona_y_finaliza(): void
    {
        $this->assertTrue($this->ejecucion->puedeRegistrar($this->proceso, $this->administrador));
        $this->assertContains('finalizar_acta_definitiva', $this->botones($this->administrador));
        $this->assertContains('terminar_contrato', $this->botones($this->administrador));

        foreach ([$this->otroAdministrador, $this->jefeAdmin, $this->analista, $this->unidad] as $otro) {
            $this->assertFalse($this->ejecucion->puedeRegistrar($this->proceso, $otro));
            $this->assertNotContains('finalizar_acta_definitiva', $this->botones($otro));
            $this->assertNotContains('terminar_contrato', $this->botones($otro));
        }
    }

    public function test_el_administrador_registra_varias_actas_provisionales_legalizadas(): void
    {
        $n = $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('ACTA_ENTREGA_RECEPCION_PROVISIONAL'), 'Entrega parcial', [
            $this->pdfTemporal('acta1.pdf'), $this->pdfTemporal('acta2.pdf'),
        ]);
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('ACTA_ENTREGA_RECEPCION_PROVISIONAL'), null, [$this->pdfTemporal('acta3.pdf')]);

        $this->assertSame(2, $n);
        $actas = $this->documentosDe('ACTA_ENTREGA_RECEPCION_PROVISIONAL');
        $this->assertCount(3, $actas);
        $this->assertSame(['LEGALIZADO'], $actas->map(fn ($d) => $d->estadoDocumento->codigo)->unique()->values()->all());
        $this->assertSame('ADMINISTRACION_CONTRATO', $this->proceso->fresh()->estadoProceso->codigo, 'registrar actas no cambia el estado');
    }

    public function test_registrar_documentos_de_entrega_y_solicitudes_de_pago(): void
    {
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('DOCUMENTO_ENTREGA'), null, [$this->pdfTemporal('entrega.pdf')]);
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('SOLICITUD_PAGO'), null, [$this->pdfTemporal('pago1.pdf')]);
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('SOLICITUD_PAGO'), null, [$this->pdfTemporal('pago2.pdf')]);

        $this->assertCount(1, $this->documentosDe('DOCUMENTO_ENTREGA'));
        $this->assertCount(2, $this->documentosDe('SOLICITUD_PAGO'));
    }

    public function test_registrar_exige_asignacion_pdf_y_un_tipo_de_gestion(): void
    {
        $casos = [
            'no asignado' => [$this->otroAdministrador, 'ACTA_ENTREGA_RECEPCION_PROVISIONAL', fn () => $this->pdfTemporal('a.pdf')],
            'no es pdf' => [$this->administrador, 'DOCUMENTO_ENTREGA', fn () => $this->pdfTemporal('a.docx')],
            'pdf invalido' => [$this->administrador, 'DOCUMENTO_ENTREGA', fn () => $this->pdfTemporal('a.pdf', 'texto')],
            'sin archivo' => [$this->administrador, 'DOCUMENTO_ENTREGA', fn () => ['', '']],
            'el acta definitiva va con su boton' => [$this->administrador, 'ACTA_ENTREGA_RECEPCION_DEFINITIVA', fn () => $this->pdfTemporal('a.pdf')],
        ];
        foreach ($casos as $caso => [$usuario, $tipo, $archivo]) {
            try {
                $this->ejecucion->registrar($this->proceso, $usuario, $this->tipoId($tipo), null, [$archivo()]);
                $this->fail("debio rechazar: {$caso}");
            } catch (DomainException) {
                $this->assertSame(0, $this->proceso->fresh()->documentos()->count(), $caso);
            }
        }
    }

    public function test_finalizar_con_acta_definitiva_deja_el_proceso_finalizado_y_sin_edicion(): void
    {
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('ACTA_ENTREGA_RECEPCION_PROVISIONAL'), null, [$this->pdfTemporal('provisional.pdf')]);

        $this->ejecucion->finalizarConActaDefinitiva($this->proceso, $this->administrador, $this->pdfTemporal('definitiva.pdf'));

        $p = $this->proceso->fresh();
        $this->assertSame('FINALIZADO_ACTA_DEFINITIVA', $p->estadoProceso->codigo);
        $this->assertSame('Finalizado por Acta Entrega Recepcion Definitiva', $p->estadoProceso->nombre);
        $this->assertSame('FINALIZADO', $p->estadoMacro->codigo);
        $this->assertTrue((bool) $p->estadoProceso->es_final);
        $definitiva = $this->documentosDe('ACTA_ENTREGA_RECEPCION_DEFINITIVA');
        $this->assertCount(1, $definitiva);
        $this->assertSame('LEGALIZADO', $definitiva[0]->estadoDocumento->codigo);

        // ya no se edita ni se registra nada
        $this->assertFalse($this->ejecucion->puedeRegistrar($p, $this->administrador));
        $this->assertSame([], $this->botones($this->administrador));
        $this->assertFalse(app(ServicioDocumento::class)->puedeSubir($p, $this->administrador));
        $this->assertFalse($p->esEditable());
    }

    public function test_no_se_finaliza_sin_ser_el_administrador_asignado(): void
    {
        foreach ([$this->otroAdministrador, $this->jefeAdmin] as $otro) {
            try {
                $this->ejecucion->finalizarConActaDefinitiva($this->proceso, $otro, $this->pdfTemporal('definitiva.pdf'));
                $this->fail('debio rechazar');
            } catch (DomainException) {
                $this->assertSame('ADMINISTRACION_CONTRATO', $this->proceso->fresh()->estadoProceso->codigo);
            }
        }
    }

    public function test_terminar_el_contrato_exige_motivo_y_documento_y_queda_en_el_historial(): void
    {
        try {
            $this->ejecucion->terminar($this->proceso, $this->administrador, '   ', $this->pdfTemporal('terminacion.pdf'));
            $this->fail('debio exigir el motivo');
        } catch (DomainException $e) {
            $this->assertStringContainsString('motivo', $e->getMessage());
        }
        $this->assertSame('ADMINISTRACION_CONTRATO', $this->proceso->fresh()->estadoProceso->codigo);

        $this->ejecucion->terminar($this->proceso, $this->administrador, 'Incumplimiento de las entregas pactadas', $this->pdfTemporal('terminacion.pdf'));

        $p = $this->proceso->fresh();
        $this->assertSame('TERMINADO', $p->estadoProceso->codigo);
        $this->assertSame('FINALIZADO', $p->estadoMacro->codigo);
        $this->assertCount(1, $this->documentosDe('TERMINACION_CONTRATO'));
        $this->assertSame('Incumplimiento de las entregas pactadas', DB::table('historial_estados_proceso')
            ->where('proceso_id', $p->id)->where('estado_destino_id', $p->estado_proceso_id)->value('comentario'));
        $this->assertSame([], $this->botones($this->administrador));
    }

    public function test_finalizar_y_terminar_son_excluyentes(): void
    {
        $this->ejecucion->terminar($this->proceso, $this->administrador, 'Mutuo acuerdo', $this->pdfTemporal('terminacion.pdf'));

        $this->expectException(DomainException::class);
        $this->ejecucion->finalizarConActaDefinitiva($this->proceso->fresh(), $this->administrador, $this->pdfTemporal('definitiva.pdf'));
    }

    public function test_visibilidad_del_proceso_en_ejecucion_y_finalizado(): void
    {
        $this->ejecucion->finalizarConActaDefinitiva($this->proceso, $this->administrador, $this->pdfTemporal('definitiva.pdf'));
        $contractual = User::factory()->conRoles('CONTRACTUAL')->create();

        $ver = fn (User $u) => Proceso::query()->visiblesPara($u->fresh())->whereKey($this->proceso->id)->exists();

        $this->assertTrue($ver($this->administrador), 'el administrador asignado conserva el proceso finalizado');
        $this->assertTrue($ver($this->jefeAdmin));
        $this->assertTrue($ver($contractual));
        $this->assertFalse($ver($this->otroAdministrador), 'el administrador no asignado no lo ve');
    }

    public function test_el_administrador_gestiona_desde_la_pantalla_del_proceso(): void
    {
        $this->actingAs($this->administrador);
        $ver = fn () => Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()]);
        $pdf = $this->pdfTemporal('acta.pdf');

        $ver()->assertActionVisible('registrar_documento_ejecucion')
            ->assertActionVisible('transicion_cerrar_en_soce')
            ->assertActionDoesNotExist('transicion_finalizar_acta_definitiva')
            ->assertActionDoesNotExist('transicion_terminar_contrato')
            ->assertActionDoesNotExist('registrar_fecha_entrega')
            ->callAction('registrar_documento_ejecucion', [])
            ->assertHasActionErrors(['archivos' => 'required']);

        // carga libre: sin elegir tipo; queda como «Otros documentos de la gestión» con el nombre del archivo
        $ver()->callAction('registrar_documento_ejecucion', [
            'archivos' => [$pdf[0]], 'nombre_archivos' => [$pdf[0] => $pdf[1]],
        ])->assertHasNoActionErrors();
        $this->assertCount(1, $this->documentosDe('DOCUMENTO_GESTION_CONTRATO'));
        $this->assertStringContainsString('acta', $this->documentosDe('DOCUMENTO_GESTION_CONTRATO')->first()->titulo);
    }

    public function test_el_administrador_carga_documentos_libremente_sin_tipo(): void
    {
        $n = $this->ejecucion->registrar($this->proceso, $this->administrador, null, null, [$this->pdfTemporal('informe_mayo.pdf'), $this->pdfTemporal('oficio_12.pdf')]);
        $this->assertSame(2, $n);
        $docs = $this->documentosDe('DOCUMENTO_GESTION_CONTRATO');
        $this->assertCount(2, $docs);
        $this->assertStringContainsString('informe_mayo', $docs->pluck('titulo')->implode('|'));
        $this->assertStringContainsString('oficio_12', $docs->pluck('titulo')->implode('|'));
        $this->ejecucion->registrar($this->proceso, $this->administrador, null, 'Cartas', [$this->pdfTemporal('a.pdf')]);
        $this->assertCount(3, $this->documentosDe('DOCUMENTO_GESTION_CONTRATO'));
    }

    // ---- cierre en SOCE: Administrador de Contrato -> Pendiente cierre en SOCE -> analista -> Cerrado en SOCE ----

    private function estadoDelProceso(): string
    {
        return $this->proceso->fresh()->estadoProceso->codigo;
    }

    private function datosCierre(array $extra = []): array
    {
        return $extra + [
            'numero_acta_final' => 'AER-001', 'fecha_acta_final' => '2026-12-10', 'solicita_pago' => '1',
            'fecha_solicitud_pago' => '2026-12-12', 'numero_memorando_pago' => 'MEMO-123',
        ];
    }

    private function cerrarGestion(?string $comentario = null, ?array $datos = null): void
    {
        $servicio = app(ServicioProceso::class);
        $servicio->aplicarTransicion(
            $this->proceso->fresh(), $servicio->transicionesDisponibles($this->proceso->fresh(), $this->administrador)->firstWhere('codigo', 'cerrar_en_soce'),
            $this->administrador, $comentario, ['cierre' => $datos ?? $this->datosCierre()],
        );
    }

    public function test_el_cierre_exige_acta_final_y_datos_de_la_solicitud_de_pago(): void
    {
        $this->ejecucion->registrar($this->proceso, $this->administrador, null, null, [$this->pdfTemporal('informe.pdf')]);
        foreach ([
            ['numero_acta_final' => ''], ['fecha_acta_final' => null], ['fecha_acta_final' => '2099-01-01'], ['solicita_pago' => null],
            ['fecha_solicitud_pago' => null], ['numero_memorando_pago' => ''],
        ] as $mal) {
            try {
                $this->cerrarGestion(null, $this->datosCierre($mal));
                $this->fail('Debia rechazar '.json_encode($mal));
            } catch (DomainException) {
                $this->assertSame('ADMINISTRACION_CONTRATO', $this->estadoDelProceso());
            }
        }
        $this->assertSame(0, DB::table('cierres_contrato')->count());
    }

    public function test_sin_solicitud_de_pago_no_se_piden_fecha_ni_memorando_y_los_datos_quedan_guardados(): void
    {
        $this->ejecucion->registrar($this->proceso, $this->administrador, null, null, [$this->pdfTemporal('informe.pdf')]);
        $this->cerrarGestion(null, ['numero_acta_final' => 'AER-9', 'fecha_acta_final' => '2026-12-01', 'solicita_pago' => '0']);
        $c = DB::table('cierres_contrato')->where('proceso_id', $this->proceso->id)->first();
        $this->assertSame('AER-9', $c->numero_acta_final);
        $this->assertFalse((bool) $c->solicita_pago);
        $this->assertNull($c->numero_memorando_pago);
        $this->assertStringContainsString('AER-9', $this->ejecucion->textoDatosCierre($this->proceso));
    }

    public function test_el_cierre_sin_documento_no_guarda_los_datos(): void
    {
        try {
            $this->cerrarGestion();
            $this->fail('Debia rechazar');
        } catch (DomainException) {
        }
        $this->assertSame(0, DB::table('cierres_contrato')->count());
    }

    public function test_no_se_puede_cerrar_en_soce_sin_un_documento_de_la_gestion(): void
    {
        $this->assertContains('cerrar_en_soce', $this->botones($this->administrador));
        try {
            $this->cerrarGestion();
            $this->fail('Debia rechazar');
        } catch (\Throwable $e) {
            $this->assertStringContainsString('al menos un documento de la gestion', $e->getMessage());
        }
        $this->assertSame('ADMINISTRACION_CONTRATO', $this->estadoDelProceso());
    }

    public function test_el_administrador_cierra_su_gestion_y_se_bloquean_sus_botones(): void
    {
        $this->ejecucion->registrar($this->proceso, $this->administrador, null, null, [$this->pdfTemporal('informe.pdf')]);
        $this->cerrarGestion('Gestión concluida');

        $this->assertSame('PENDIENTE_CIERRE_SOCE', $this->estadoDelProceso());
        $this->assertSame('EJECUCION_CONTRACTUAL', $this->proceso->fresh()->estadoMacro->codigo);
        $this->assertFalse($this->ejecucion->puedeRegistrar($this->proceso->fresh(), $this->administrador));
        $this->assertSame([], $this->botones($this->administrador));

        $this->actingAs($this->administrador);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertActionDoesNotExist('registrar_documento_ejecucion')
            ->assertActionDoesNotExist('transicion_cerrar_en_soce')
            ->assertActionDoesNotExist('registrar_entregas');
        $this->expectException(DomainException::class);
        $this->ejecucion->registrar($this->proceso->fresh(), $this->administrador, null, null, [$this->pdfTemporal('otro.pdf')]);
    }

    public function test_el_analista_asignado_hace_el_cierre_con_observacion_y_finaliza_el_proceso(): void
    {
        $this->ejecucion->registrar($this->proceso, $this->administrador, null, null, [$this->pdfTemporal('informe.pdf')]);
        $this->cerrarGestion();
        $this->asignar($this->proceso->fresh(), $this->analista, 'COMPRAS_ANALISTA', $this->jefeAdmin);

        $this->assertContains('cierre_soce', $this->botones($this->analista));
        $this->assertNotContains('cierre_soce', $this->botones($this->administrador));
        $this->assertNotContains('cierre_soce', $this->botones(User::factory()->conRoles('COMPRAS_ANALISTA')->create()), 'un analista no asignado no cierra');

        $this->actingAs($this->analista);
        $ver = fn () => Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()]);
        $ver()->assertActionVisible('transicion_cierre_soce')
            ->mountAction('transicion_cierre_soce')
            ->assertSchemaStateSet(['comentario' => 'Cerrado en el sistema informático SOCE.']);
        $ver()->callAction('transicion_cierre_soce', ['comentario' => ''])->assertHasActionErrors(['comentario' => 'required']);
        $this->assertSame('PENDIENTE_CIERRE_SOCE', $this->estadoDelProceso());

        $ver()->callAction('transicion_cierre_soce', ['comentario' => 'Cerrado en el sistema informático SOCE. Oficio 45.'])->assertHasNoActionErrors();
        $this->assertSame('CERRADO_SOCE', $this->estadoDelProceso());
        $this->assertSame('FINALIZADO', $this->proceso->fresh()->estadoMacro->codigo);
        $this->assertSame('Cerrado en el sistema informático SOCE. Oficio 45.',
            DB::table('historial_estados_proceso')->where('proceso_id', $this->proceso->id)->orderByDesc('id')->value('comentario'));
        $this->assertSame([], $this->botones($this->analista));
    }

    public function test_quien_no_es_el_administrador_asignado_no_ve_los_botones(): void
    {
        // el Jefe de Administradores ve el proceso pero no gestiona (el administrador no asignado ni siquiera lo ve)
        foreach ([$this->jefeAdmin] as $otro) {
            $this->actingAs($otro);
            $componente = Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()]);
            $componente->assertActionDoesNotExist('registrar_documento_ejecucion')
                ->assertActionDoesNotExist('transicion_finalizar_acta_definitiva')
                ->assertActionDoesNotExist('transicion_terminar_contrato');
        }
    }

    public function test_el_administrador_de_contrato_no_ve_ofertas_pero_si_proceso_y_publicaciones(): void
    {
        $this->assertTrue(ProcesoInfolist::esAdministradorContrato($this->administrador));
        foreach ([$this->analista, $this->jefeAdmin, $this->unidad, User::factory()->conRoles('ADMIN')->create(), User::factory()->conRoles('COMISION_TECNICA')->create()] as $otro) {
            $this->assertFalse(ProcesoInfolist::esAdministradorContrato($otro));
        }
        $this->assertFalse(ProcesoInfolist::esAdministradorContrato(null));
    }

    public function test_el_administrador_asignado_genera_el_expediente_completo_en_zip_con_los_fijos_de_compras(): void
    {
        $this->ejecucion->registrar($this->proceso, $this->administrador, $this->tipoId('SOLICITUD_PAGO'), null, [$this->pdfTemporal('pago.pdf')]);
        $servicio = app(ServicioExpedientePublicacion::class);
        $p = $this->proceso->fresh();

        // documento fijo de Compras cargado: el expediente completo lo incluye tambien para el administrador
        $fijo = \App\Models\DocumentoFijo::where('tipo_proceso_id', \App\Models\TipoProceso::where('codigo', 'ABASTECIMIENTO_CENTRALIZADO')->value('id'))->where('codigo', 'REGLAMENTO_INTERNO')->firstOrFail();
        $temporal = 'temporal/'.Str::uuid().'.tmp';
        Storage::disk(ServicioDocumento::DISCO)->put($temporal, "%PDF-1.4\nreglamento");
        app(ServicioDocumentoFijo::class)->reemplazar($fijo, $temporal, 'Reglamento_Interno.pdf', User::factory()->conRoles('ADMIN')->create());

        $this->assertTrue($servicio->puedeGenerar($p, $this->administrador->fresh()));
        $this->assertFalse($servicio->puedeGenerar($p, $this->otroAdministrador->fresh()), 'solo el administrador asignado');

        $claves = $servicio->marcadasPorDefecto($p, $this->administrador->fresh());
        $this->assertNotEmpty($claves);
        $this->assertNotEmpty(preg_grep('/^fijo_/', $claves), 'el expediente es completo: incluye los documentos fijos');
        $this->assertSame($servicio->opciones($p, $this->administrador->fresh())->count(), count($claves));
        [$ruta] = $servicio->generar($p, $this->administrador->fresh(), $claves);
        $zip = new ZipArchive;
        $zip->open($ruta);
        $this->assertGreaterThan(0, $zip->numFiles);
        $zip->close();
        @unlink($ruta);

        $this->actingAs($this->administrador);
        Livewire::test(DocumentosRelationManager::class, ['ownerRecord' => $p, 'pageClass' => ViewProceso::class])
            ->assertSee('Generar Expediente');
    }

    public function test_el_administrador_sigue_generando_el_expediente_con_el_contrato_finalizado(): void
    {
        $this->ejecucion->finalizarConActaDefinitiva($this->proceso, $this->administrador, $this->pdfTemporal('definitiva.pdf'));

        $this->assertTrue(app(ServicioExpedientePublicacion::class)->puedeGenerar($this->proceso->fresh(), $this->administrador->fresh()));
    }

    private function ordenConPago(string $estado): void
    {
        DB::table('ordenes_compra')->where('proceso_id', $this->proceso->id)->update([
            'tramite_pago_estado' => $estado, 'tramite_pago_observacion' => $estado === 'PENDIENTE' ? null : 'En proceso de pago',
        ]);
    }

    public function test_al_cerrar_con_solicitud_de_pago_el_tramite_pasa_a_pagado(): void
    {
        foreach (['PENDIENTE', 'EN_TRAMITE'] as $inicial) {
            DB::table('cierres_contrato')->where('proceso_id', $this->proceso->id)->delete();
            $this->ordenConPago($inicial);
            $this->ejecucion->guardarDatosCierre($this->proceso, $this->administrador, $this->ejecucion->validarDatosCierre($this->datosCierre()));
            $o = DB::table('ordenes_compra')->where('proceso_id', $this->proceso->id)->first();
            $this->assertSame('PAGADO', $o->tramite_pago_estado, $inicial);
            $this->assertStringContainsString('MEMO-123', $o->tramite_pago_observacion);
            $this->assertStringContainsString('12/12/2026', $o->tramite_pago_observacion);
        }
        $this->assertSame(2, DB::table('auditoria')->where('evento', 'orden_compra.tramite_pago_pagado')->count());
    }

    public function test_al_cerrar_sin_solicitud_de_pago_el_tramite_queda_como_esta(): void
    {
        $this->ordenConPago('EN_TRAMITE');
        $datos = $this->ejecucion->validarDatosCierre(['numero_acta_final' => 'AER-9', 'fecha_acta_final' => '2026-12-01', 'solicita_pago' => '0']);
        $this->ejecucion->guardarDatosCierre($this->proceso, $this->administrador, $datos);
        $this->assertSame('EN_TRAMITE', DB::table('ordenes_compra')->where('proceso_id', $this->proceso->id)->value('tramite_pago_estado'));
        $this->assertSame(0, DB::table('auditoria')->where('evento', 'orden_compra.tramite_pago_pagado')->count());
    }

    public function test_un_tramite_ya_pagado_no_se_toca_al_cerrar(): void
    {
        $this->ordenConPago('PAGADO');
        $this->ejecucion->guardarDatosCierre($this->proceso, $this->administrador, $this->ejecucion->validarDatosCierre($this->datosCierre()));
        $this->assertSame('En proceso de pago', DB::table('ordenes_compra')->where('proceso_id', $this->proceso->id)->value('tramite_pago_observacion'));
    }
}
