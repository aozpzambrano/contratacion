<?php

namespace Tests\Feature;

use App\Filament\Resources\Procesos\Pages\CreateProceso;
use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Filament\Resources\Rondas\Pages\CreateRonda;
use App\Filament\Resources\Rondas\Pages\ViewRonda;
use App\Filament\Resources\Rondas\RelationManagers\ProcesosRelationManager;
use App\Models\Documento;
use App\Models\Proceso;
use App\Models\Ronda;
use App\Models\TipoDocumento;
use App\Models\TipoProceso;
use App\Models\TransicionProceso;
use App\Models\User;
use App\Services\ServicioDocumento;
use App\Services\ServicioLegalizacion;
use App\Services\ServicioProceso;
use App\Services\ServicioRonda;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Rondas (antes "grupos") y memorando de solicitud de publicacion compartido por los procesos de un tipo. */
class RondasTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private ServicioRonda $rondas;

    private User $unidad;

    private User $analista;

    private User $jefe;

    private Ronda $ronda;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ServicioDocumento::DISCO);
        $this->rondas = app(ServicioRonda::class);
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $this->jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $this->ronda = Ronda::create(['nombre' => 'Ronda 1', 'anio' => 2026, 'descripcion' => 'Convenio de prueba', 'activa' => true]);
    }

    private function transicion(string $codigo): TransicionProceso
    {
        return TransicionProceso::where('codigo', $codigo)->firstOrFail();
    }

    /** Proceso de la unidad, validado por Compras y, con $remitir, ya remitido por la unidad sin memorando (LEGALIZADO). */
    private function procesoListo(?Ronda $ronda = null, string $objeto = 'Medicamentos de prueba', bool $remitir = true): Proceso
    {
        $p = $this->proceso($this->unidad, $objeto);
        if ($ronda !== null) {
            $p->forceFill(['ronda_id' => $ronda->id])->save();
        }
        $this->asignar($p, $this->unidad, 'UNIDAD_REQUIRENTE', $this->unidad);
        foreach (['INFORME_NECESIDAD', 'ESPECIFICACIONES_TECNICAS'] as $tipo) {
            [$ruta] = $this->pdfTemporal($tipo.'.pdf', "%PDF-1.4\n{$tipo}");
            app(ServicioDocumento::class)->crearDocumento($p, TipoDocumento::where('codigo', $tipo)->firstOrFail(), null, $ruta, $tipo.'.pdf', null, $this->unidad);
        }
        $procesos = app(ServicioProceso::class);
        $procesos->aplicarTransicion($p->fresh(), $this->transicion('enviar_a_revision'), $this->unidad);
        $procesos->asignarAnalista($p->fresh(), $this->analista, $this->jefe);
        $procesos->aplicarTransicion($p->fresh(), $this->transicion('validar_documentacion'), $this->analista);

        if ($remitir) {
            $this->remitirLegalizados($p->fresh(), $this->unidad, [], "", [], [], true);
        }

        return $p->fresh();
    }

    private function registrar(array $ids, ?User $usuario = null, array $horas = [24, 48], string $numero = 'AIL-RONDA-001-M', ?int $tipo = null): \App\Models\SolicitudPublicacionRonda
    {
        return $this->rondas->registrarSolicitud($this->ronda, $tipo ?? TipoProceso::value('id'), $usuario ?? $this->jefe, $ids, $this->pdfTemporal('memorando.pdf'), $numero, $horas);
    }

    public function test_elegibles_solo_para_legalizar_de_la_ronda_y_visibles(): void
    {
        $listo = $this->procesoListo($this->ronda);
        $this->procesoListo(null); // sin ronda
        $enInicio = $this->proceso($this->unidad);
        $enInicio->forceFill(['ronda_id' => $this->ronda->id])->save(); // en INICIO, no validado

        $ids = $this->rondas->elegibles($this->ronda, $this->unidad)->pluck('id')->all();
        $this->assertSame([$listo->id], $ids);

        $otraUnidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->assertTrue($this->rondas->elegibles($this->ronda, $otraUnidad)->isEmpty());
    }

    public function test_registrar_solicitud_guarda_filas_archivo_y_auditoria(): void
    {
        $a = $this->procesoListo($this->ronda);
        $b = $this->procesoListo($this->ronda);

        $solicitud = $this->registrar([$a->id, $b->id]);

        $this->assertSame('AIL-RONDA-001-M', $solicitud->numero_memorando);
        $this->assertSame(2, $solicitud->procesos()->count());
        $this->assertSame([24, 48], $solicitud->detalle->pluck('horas')->map(fn ($h) => (int) $h)->all());
        Storage::disk(ServicioDocumento::DISCO)->assertExists($solicitud->archivo_ruta);
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'ronda.solicitud_registrada')->count());
        $this->assertTrue($this->rondas->elegibles($this->ronda, $this->unidad)->isEmpty());
    }

    public function test_el_administrador_de_datos_registra_el_memorando_con_procesos_en_cualquier_estado(): void
    {
        $datos = User::factory()->conRoles('CARGA_DATOS')->create();
        $legalizado = $this->procesoListo($this->ronda, 'Legalizado');
        $enRevision = $this->procesoListo($this->ronda, 'Aun sin remitir', false);
        $this->assertSame('LEGALIZADO', $legalizado->estadoProceso->codigo);
        $this->assertNotSame('LEGALIZADO', $enRevision->estadoProceso->codigo);
        $tipo = TipoProceso::value('id');

        // el Jefe solo ve los legalizados; el Administrador de datos, todos los que no tienen memorando, sin aviso de pendientes
        $this->assertSame([$legalizado->id], $this->rondas->elegibles($this->ronda, $this->jefe, $tipo)->modelKeys());
        $this->assertEqualsCanonicalizing([$legalizado->id, $enRevision->id], $this->rondas->elegibles($this->ronda, $datos, $tipo)->modelKeys());
        $this->assertNull($this->rondas->mensajePendientes($this->ronda, $datos, $tipo, []));
        $this->assertTrue($this->rondas->puedeRegistrar($this->ronda, $datos));

        $solicitud = $this->registrar([$legalizado->id, $enRevision->id], $datos, [24, 48], 'AIL-DATOS-001-M');
        $this->assertTrue((bool) $solicitud->fresh()->carga_datos);
        $this->assertSame(2, DB::table('solicitud_ronda_procesos')->where('solicitud_id', $solicitud->id)->count());

        foreach ([$legalizado, $enRevision] as $p) {
            $propia = DB::table('solicitudes_publicacion')->where('proceso_id', $p->id)->where('estado', 'remitida')->first();
            $this->assertNotNull($propia, 'cada proceso queda con su solicitud de publicación');
            $this->assertSame('AIL-DATOS-001-M', $propia->numero_memorando);
            $doc = Documento::with('estadoDocumento')->findOrFail($propia->memorando_documento_id);
            $this->assertSame('LEGALIZADO', $doc->estadoDocumento->codigo);
            $this->assertSame([24, 48], DB::table('solicitud_publicacion_detalle')->where('solicitud_id', $propia->id)->orderBy('numero_publicacion')->pluck('horas')->map(fn ($h) => (int) $h)->all());
        }
        // el Administrador de datos no mueve el flujo: ningún proceso cambia de estado
        $this->assertSame('LEGALIZADO', $legalizado->fresh()->estadoProceso->codigo);
        $this->assertSame($enRevision->estadoProceso->codigo, $enRevision->fresh()->estadoProceso->codigo);
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'ronda.solicitud_registrada')->count());
    }

    public function test_el_administrador_de_datos_no_incluye_procesos_con_memorando_ni_de_otra_ronda(): void
    {
        $datos = User::factory()->conRoles('CARGA_DATOS')->create();
        $p = $this->procesoListo($this->ronda, 'Uno', false);
        $otraRonda = Ronda::create(['nombre' => 'Ronda 2', 'anio' => 2026, 'descripcion' => 'Otro convenio', 'activa' => true]);
        $deOtra = $this->procesoListo($otraRonda, 'De otra ronda', false);

        $this->registrar([$p->id], $datos);
        foreach ([[$p->id, 'no puede incluirse'], [$deOtra->id, 'no puede incluirse']] as [$id, $mensaje]) {
            try {
                $this->registrar([$id], $datos, [24], 'AIL-DATOS-002-M');
                $this->fail('debió rechazarse');
            } catch (DomainException $e) {
                $this->assertStringContainsString($mensaje, $e->getMessage());
            }
        }
    }

    public function test_validaciones_de_la_solicitud(): void
    {
        $a = $this->procesoListo($this->ronda);
        $sinRonda = $this->procesoListo(null);

        $casos = [
            'sin procesos' => fn () => $this->registrar([]),
            'proceso fuera de la ronda' => fn () => $this->registrar([$sinRonda->id]),
            'sin numero' => fn () => $this->registrar([$a->id], null, [24], ' '),
            'horas no multiplo de 24' => fn () => $this->registrar([$a->id], null, [30]),
            'sin permiso (analista)' => fn () => $this->registrar([$a->id], $this->analista),
            'sin permiso (unidad)' => fn () => $this->registrar([$a->id], $this->unidad),
        ];
        foreach ($casos as $nombre => $caso) {
            try {
                $caso();
                $this->fail("Debio fallar: {$nombre}");
            } catch (DomainException) {
                $this->assertTrue(true);
            }
        }
        $this->assertSame(0, DB::table('solicitudes_publicacion_ronda')->count());

        // archivo que no es PDF
        $this->expectException(DomainException::class);
        $this->rondas->registrarSolicitud($this->ronda, TipoProceso::value('id'), $this->jefe, [$a->id], $this->pdfTemporal('memorando.pdf', 'no es pdf'), 'N-1', [24]);
    }

    public function test_un_proceso_no_puede_estar_en_dos_solicitudes_y_se_limpia_el_archivo(): void
    {
        $a = $this->procesoListo($this->ronda);
        $this->registrar([$a->id]);

        $temporal = $this->pdfTemporal('memorando.pdf');
        try {
            $this->rondas->registrarSolicitud($this->ronda, TipoProceso::value('id'), $this->jefe, [$a->id], $temporal, 'N-2', [24]);
            $this->fail('Debio fallar');
        } catch (DomainException) {
            Storage::disk(ServicioDocumento::DISCO)->assertMissing($temporal[0]);
        }
        $this->assertSame(1, DB::table('solicitudes_publicacion_ronda')->count());
    }

    public function test_la_unidad_remite_sin_memorando_y_compras_lo_registra_por_ronda(): void
    {
        $a = $this->procesoListo($this->ronda);
        $b = $this->procesoListo($this->ronda);

        // la unidad ya remitio sus documentos legalizados: quedan Legalizado y sin solicitud de publicacion
        foreach ([$a, $b] as $p) {
            $this->assertSame('LEGALIZADO', $p->estadoProceso->codigo);
            $this->assertSame(0, DB::table('solicitudes_publicacion')->where('proceso_id', $p->id)->count());
            $this->assertFalse((bool) DB::selectOne('select proceso_tiene_solicitud_remitida(?) as v', [$p->id])->v);
        }

        $this->registrar([$a->id, $b->id], null, [24, 72], 'AIL-RONDA-009-M');

        foreach ([$a, $b] as $p) {
            $sol = DB::table('solicitudes_publicacion')->where('proceso_id', $p->id)->first();
            $this->assertSame('AIL-RONDA-009-M', $sol->numero_memorando);
            $this->assertSame('remitida', $sol->estado);
            $this->assertSame([24, 72], DB::table('solicitud_publicacion_detalle')->where('solicitud_id', $sol->id)->orderBy('numero_publicacion')->pluck('horas')->map(fn ($h) => (int) $h)->all());
            $this->assertTrue(Documento::where('proceso_id', $p->id)
                ->whereHas('tipoDocumento', fn ($q) => $q->where('codigo', ServicioLegalizacion::TIPO_MEMORANDO))->exists());
            $this->assertTrue((bool) DB::selectOne('select proceso_tiene_solicitud_remitida(?) as v', [$p->id])->v);
        }
    }

    public function test_asignar_analista_antes_del_memorando_no_publica_y_al_registrarlo_si(): void
    {
        $a = $this->procesoListo($this->ronda);
        $procesos = app(ServicioProceso::class);

        // el Jefe asigna al analista pero Compras aun no registra el memorando: sigue Legalizado y sin numero
        $procesos->asignarAnalista($a->fresh(), $this->analista, $this->jefe);
        $this->assertSame('LEGALIZADO', $a->fresh()->estadoProceso->codigo);
        $this->assertNull($a->fresh()->codigo);

        $solicitud = $this->registrar([$a->id]);

        $a = $a->fresh();
        $this->assertSame(1, $solicitud->publicados);
        $this->assertSame('PARA_PUBLICAR', $a->estadoProceso->codigo);
        $this->assertNotNull($a->codigo);
    }

    public function test_asignar_analista_despues_del_memorando_publica_y_genera_el_numero(): void
    {
        $a = $this->procesoListo($this->ronda);
        $solicitud = $this->registrar([$a->id]);
        $this->assertSame(0, $solicitud->publicados); // sin analista asignado todavia

        app(ServicioProceso::class)->asignarAnalista($a->fresh(), $this->analista, $this->jefe);

        $a = $a->fresh();
        $this->assertSame('PARA_PUBLICAR', $a->estadoProceso->codigo);
        $this->assertNotNull($a->codigo);
    }

    public function test_el_modal_de_remision_no_pide_memorando_a_la_unidad(): void
    {
        $p = $this->procesoListo($this->ronda, 'Medicamentos', false); // Para legalizar
        $this->actingAs($this->unidad);

        Livewire::test(ViewProceso::class, ['record' => $p->getRouteKey()])
            ->assertActionVisible('transicion_remitir_legalizados')
            ->assertActionEnabled('transicion_remitir_legalizados')
            ->mountAction('transicion_remitir_legalizados')
            ->assertDontSee('Número del memorando')
            ->assertDontSee('Número de publicaciones solicitadas')
            ->assertDontSee('Memorando de solicitud de publicación (PDF)');
    }

    public function test_el_memorando_se_registra_con_procesos_pendientes_solo_si_el_jefe_lo_confirma(): void
    {
        $listo = $this->procesoListo($this->ronda);
        $falta = $this->procesoListo($this->ronda, 'Aun sin remitir', false); // Para legalizar

        // Aviso: lista los procesos que quedan fuera con su estado
        $mensaje = $this->rondas->mensajePendientes($this->ronda, $this->jefe, $listo->tipo_proceso_id, [$listo->id]);
        $this->assertStringContainsString('Quedan 1 proceso(s)', $mensaje);
        $this->assertStringContainsString('1 '.$falta->estadoProceso->nombre.'.', $mensaje);
        $this->assertStringNotContainsString('N.°', $mensaje);
        $this->assertNull($this->rondas->mensajePendientes($this->ronda, $this->jefe, $listo->tipo_proceso_id, [$listo->id, $falta->id]));

        // Sin confirmar no se registra nada
        try {
            $this->registrar([$listo->id]);
            $this->fail('Debio pedir la confirmacion');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Confirme para registrar el memorando', $e->getMessage());
        }
        $this->assertSame(0, DB::table('solicitudes_publicacion_ronda')->count());

        // Confirmado: se registra solo para el proceso marcado; el otro sigue pendiente y sin memorando
        $this->rondas->registrarSolicitud($this->ronda, $listo->tipo_proceso_id, $this->jefe, [$listo->id], $this->pdfTemporal('memorando.pdf'), 'AIL-RONDA-001-M', [24, 48], true);
        $this->assertSame([$listo->id], DB::table('solicitud_ronda_procesos')->pluck('proceso_id')->map(fn ($i) => (int) $i)->all());
        $this->assertSame(0, DB::table('solicitudes_publicacion')->where('proceso_id', $falta->id)->count());
        $this->assertSame('PARA_LEGALIZAR', $falta->fresh()->estadoProceso->codigo);

        // Cuando el pendiente se legaliza, entra en otro memorando de la misma ronda y tipo
        $this->remitirLegalizados($falta->fresh(), $this->unidad, [], '', [], [], true);
        $this->assertNull($this->rondas->mensajePendientes($this->ronda, $this->jefe, $listo->tipo_proceso_id, [$falta->id]));
        $this->registrar([$falta->id], null, [24], 'AIL-RONDA-001-M2');
        $this->assertSame(2, DB::table('solicitud_ronda_procesos')->count());
        $this->assertSame(2, DB::table('solicitudes_publicacion_ronda')->count());
    }

    public function test_el_aviso_tambien_cuenta_los_legalizados_que_no_se_marcaron(): void
    {
        $a = $this->procesoListo($this->ronda);
        $b = $this->procesoListo($this->ronda, 'Otro legalizado');

        $mensaje = $this->rondas->mensajePendientes($this->ronda, $this->jefe, $a->tipo_proceso_id, [$a->id]);
        $this->assertStringContainsString('1 '.$b->estadoProceso->nombre.'.', $mensaje);
        $this->assertNull($this->rondas->mensajePendientes($this->ronda, $this->jefe, $a->tipo_proceso_id, [$a->id, $b->id]));

        $this->actingAs($this->jefe);
        Livewire::test(ViewRonda::class, ['record' => $this->ronda->getKey()])->assertActionVisible('registrar_solicitud');
    }

    public function test_con_el_memorando_registrado_la_ronda_se_cierra_para_ese_tipo(): void
    {
        $a = $this->procesoListo($this->ronda);
        $this->registrar([$a->id]);

        // la base lo impide
        try {
            $nuevo = new Proceso(['tipo_proceso_id' => $a->tipo_proceso_id, 'objeto_contratacion' => 'Tardio', 'ronda_id' => $this->ronda->id]);
            $nuevo->forceFill([
                'creado_por' => $this->unidad->id,
                'estado_macro_id' => $a->estado_macro_id,
                'estado_proceso_id' => \App\Models\EstadoProceso::where('codigo', 'INICIO')->value('id'),
            ]);
            // dentro de un savepoint: en PostgreSQL un error aborta toda la transaccion de la prueba
            DB::transaction(fn () => $nuevo->save());
            $this->fail('Debio impedir crear el proceso');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('ya tiene el memorando de solicitud de publicacion', $e->getMessage());
        }

        // y la pantalla lo avisa en el campo Ronda
        $this->actingAs($this->unidad);
        Livewire::test(CreateProceso::class)
            ->fillForm([
                'tipo_proceso_id' => $a->tipo_proceso_id,
                'ronda_id' => $this->ronda->id,
                'codigo_cpc' => '861100011',
                'objeto_contratacion' => 'Tardio',
                'categoria_producto' => 'MEDICAMENTO',
                'items' => [['cum' => '123', 'cantidad' => 5, 'descripcion' => 'Paracetamol']],
            ])
            ->call('create')
            ->assertHasFormErrors(['ronda_id']);
        $this->assertSame(0, Proceso::where('objeto_contratacion', 'Tardio')->count());
    }

    public function test_solo_se_incluyen_procesos_ya_legalizados(): void
    {
        $paraLegalizar = $this->procesoListo($this->ronda, 'Aun sin remitir', false);

        $this->assertTrue($this->rondas->elegibles($this->ronda, $this->jefe)->isEmpty());
        $this->expectException(DomainException::class);
        $this->registrar([$paraLegalizar->id]);
    }

    public function test_politica_unidad_ve_pero_no_crea_y_jefe_si(): void
    {
        $this->assertTrue($this->unidad->can('viewAny', Ronda::class));
        $this->assertFalse($this->unidad->can('create', Ronda::class));
        $this->assertFalse($this->unidad->can('update', $this->ronda));
        $this->assertTrue($this->jefe->can('create', Ronda::class));
        $this->assertTrue($this->jefe->can('update', $this->ronda));
        $this->assertTrue($this->jefe->tienePermiso(ServicioRonda::PERMISO));
        $this->assertFalse($this->jefe->tienePermiso('documentos.subir')); // el memorando usa su propia transicion de documento
        $this->assertFalse($this->unidad->tienePermiso(ServicioRonda::PERMISO));
        $this->assertFalse($this->analista->tienePermiso(ServicioRonda::PERMISO));
    }

    public function test_jefe_crea_ronda_desde_la_pantalla(): void
    {
        $this->actingAs($this->jefe);

        Livewire::test(CreateRonda::class)
            ->fillForm(['nombre' => 'Ronda 2', 'anio' => 2026, 'descripcion' => 'x', 'activa' => true])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($this->jefe->id, (int) Ronda::where('nombre', 'Ronda 2')->value('creada_por'));

        Livewire::test(CreateRonda::class)
            ->fillForm(['nombre' => 'Ronda 2', 'anio' => 2026])
            ->call('create')
            ->assertHasFormErrors(['nombre']);
    }

    public function test_accion_registrar_solicitud_en_la_ronda(): void
    {
        $a = $this->procesoListo($this->ronda);

        // la unidad requirente no entra a la ronda y por tanto no registra el memorando
        $this->actingAs($this->unidad);
        $this->get(\App\Filament\Resources\Rondas\RondaResource::getUrl('view', ['record' => $this->ronda->getKey()]))->assertForbidden();

        $this->actingAs($this->jefe);
        Livewire::test(ViewRonda::class, ['record' => $this->ronda->getKey()])
            ->assertActionVisible('registrar_solicitud')
            ->callAction('registrar_solicitud', [
                'tipo_proceso_id' => $a->tipo_proceso_id,
                'procesos' => [(string) $a->id],
                'memorando' => [$this->pdfTemporal('memorando.pdf')[0]],
                'nombre_memorando' => 'memorando.pdf',
                'numero_memorando' => 'AIL-UI-1-M',
                'numero_publicaciones' => 1,
                'horas_1' => 48,
            ])
            ->assertHasNoActionErrors();

        $this->assertSame(1, DB::table('solicitud_ronda_procesos')->where('proceso_id', $a->id)->count());

        // ya no queda nada por incluir: la accion se oculta
        Livewire::test(ViewRonda::class, ['record' => $this->ronda->getKey()])
            ->assertActionHidden('registrar_solicitud');
    }

    public function test_el_avance_se_muestra_por_grupos_de_estados(): void
    {
        $this->procesoListo($this->ronda);                                  // Para legalizar -> Legalización
        $this->procesoListo($this->ronda);
        $inicio = $this->proceso($this->unidad);
        $inicio->forceFill(['ronda_id' => $this->ronda->id])->save();       // Inicio

        $texto = $this->rondas->resumenTexto($this->ronda, $this->jefe);

        $this->assertStringContainsString('3 proceso(s)', $texto);
        $this->assertStringContainsString('Inicio: 1', $texto);
        $this->assertStringContainsString('En revisión/en corrección: -', $texto);
        $this->assertStringContainsString('Legalización: 2', $texto);
        $this->assertStringContainsString('Publicado: -', $texto);
    }

    public function test_el_proceso_exige_ronda(): void
    {
        $this->actingAs($this->unidad);

        Livewire::test(CreateProceso::class)
            ->fillForm([
                'tipo_proceso_id' => TipoProceso::value('id'),
                'codigo_cpc' => '861100011',
                'objeto_contratacion' => 'Sin ronda',
                'categoria_producto' => 'MEDICAMENTO',
                'items' => [['cum' => '123', 'cantidad' => 5, 'descripcion' => 'Paracetamol']],
            ])
            ->call('create')
            ->assertHasFormErrors(['ronda_id' => 'required']);
    }

    public function test_la_unidad_elige_ronda_al_crear_el_proceso(): void
    {
        $this->actingAs($this->unidad);

        Livewire::test(CreateProceso::class)
            ->fillForm([
                'tipo_proceso_id' => TipoProceso::value('id'),
                'ronda_id' => $this->ronda->id,
                'codigo_cpc' => '861100011',
                'objeto_contratacion' => 'Medicamentos en ronda',
                'categoria_producto' => 'MEDICAMENTO',
                'items' => [['cum' => '123', 'cantidad' => 5, 'descripcion' => 'Paracetamol']],
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($this->ronda->id, (int) Proceso::where('objeto_contratacion', 'Medicamentos en ronda')->value('ronda_id'));
    }

    public function test_la_ronda_lista_solo_los_procesos_visibles(): void
    {
        $mio = $this->procesoListo($this->ronda);
        $otraUnidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $ajeno = $this->proceso($otraUnidad);
        $ajeno->forceFill(['ronda_id' => $this->ronda->id])->save();
        $this->asignar($ajeno, $otraUnidad, 'UNIDAD_REQUIRENTE', $otraUnidad);

        $this->actingAs($this->unidad);
        Livewire::test(ProcesosRelationManager::class, ['ownerRecord' => $this->ronda, 'pageClass' => ViewRonda::class])
            ->assertCanSeeTableRecords([$mio])
            ->assertCanNotSeeTableRecords([$ajeno]);

        $this->actingAs($this->jefe);
        Livewire::test(ProcesosRelationManager::class, ['ownerRecord' => $this->ronda, 'pageClass' => ViewRonda::class])
            ->assertCanSeeTableRecords([$mio, $ajeno]);
    }

    public function test_el_filtro_por_memorando_muestra_solo_sus_procesos(): void
    {
        $a = $this->procesoListo($this->ronda, 'Con memorando');
        $b = $this->procesoListo($this->ronda, 'Sin memorando');
        $this->rondas->registrarSolicitud($this->ronda, $a->tipo_proceso_id, $this->jefe, [$a->id], $this->pdfTemporal('memorando.pdf'), 'AIL-RONDA-001-M', [24, 48], true);
        $numero = DB::table('solicitudes_publicacion_ronda')->value('numero_memorando');

        $this->actingAs($this->jefe);
        Livewire::test(ProcesosRelationManager::class, ['ownerRecord' => $this->ronda, 'pageClass' => ViewRonda::class])
            ->assertCanSeeTableRecords([$a, $b])
            ->filterTable('numero_memorando', $numero)
            ->assertCanSeeTableRecords([$a])
            ->assertCanNotSeeTableRecords([$b]);
    }

    public function test_el_aviso_cuenta_los_procesos_por_estado(): void
    {
        $a = $this->procesoListo($this->ronda);
        $this->procesoListo($this->ronda, 'Legalizado 2');
        $this->procesoListo($this->ronda, 'Legalizado 3');
        $this->procesoListo($this->ronda, 'Sin remitir', false);

        $mensaje = $this->rondas->mensajePendientes($this->ronda, $this->jefe, $a->tipo_proceso_id, [$a->id]);

        $this->assertSame('Quedan 3 proceso(s) de este tipo y ronda sin incluir en este memorando: 1 Para legalizar, 2 Legalizado.', $mensaje);
    }

    private function publicar(Proceso $p, int $secuencia, ?string $nc = 'NC-1798194964001-2026-00461', ?string $enlace = 'https://www.compraspublicas.gob.ec/ProcesoContratacion/compras/NCO/NCORegistroDetalle.cpe?&id=abc,&op=1'): void
    {
        DB::table('publicaciones')->updateOrInsert(
            ['proceso_id' => $p->id, 'ciclo' => $p->fresh()->ciclo, 'secuencia' => $secuencia],
            ['codigo_nc' => $nc ?? ' ', 'enlace' => $enlace, 'fecha_publicacion' => '2026-12-10 17:12:00-05', 'fecha_limite' => '2026-12-14 17:12:00-05'],
        );
    }

    public function test_la_publicacion_de_necesidad_lista_los_procesos_del_memorando(): void
    {
        $a = $this->procesoListo($this->ronda, 'Ácido acetilsalicílico');
        $b = $this->procesoListo($this->ronda, 'Midazolam');
        $solicitud = $this->registrar([$a->id, $b->id]);
        $this->publicar($a, 1);
        $this->publicar($b, 1);
        $servicio = app(\App\Services\ServicioPublicacionNecesidad::class);

        $d = $servicio->datos($solicitud, 1);
        $this->assertSame([], $d['faltantes']);
        $this->assertCount(2, $d['filas']);
        $this->assertEqualsCanonicalizing(['Ácido acetilsalicílico', 'Midazolam'], array_column($d['filas'], 'descripcion'));
        $this->assertSame('10/12/2026 17:12', $d['filas'][0]['inicio']);
        $this->assertSame('14/12/2026 17:12', $d['filas'][0]['limite']);

        $pdf = $servicio->generar($solicitud->fresh(), 1, $this->jefe);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'ronda.publicacion_necesidad_descargada')->count());
        $this->assertSame('AIL-RONDA-001-M_PUBLICACION_1.pdf', $servicio->nombreArchivo($solicitud, 1));
    }

    public function test_la_publicacion_de_necesidad_avisa_de_los_procesos_sin_informacion(): void
    {
        $a = $this->procesoListo($this->ronda, 'Completo');
        $b = $this->procesoListo($this->ronda, 'Sin publicacion 2');
        $c = $this->procesoListo($this->ronda, 'Sin enlace');
        $solicitud = $this->registrar([$a->id, $b->id, $c->id]);
        DB::table('publicaciones')->whereIn('proceso_id', [$a->id, $b->id, $c->id])->where('secuencia', 2)->delete();
        $this->publicar($a, 2);
        $this->publicar($c, 2, enlace: null);
        $servicio = app(\App\Services\ServicioPublicacionNecesidad::class);

        $d = $servicio->datos($solicitud, 2);
        $this->assertCount(1, $d['filas']);
        $this->assertCount(2, $d['faltantes']);
        $this->assertStringContainsString('sin la publicación 2', implode(' ', $d['faltantes']));
        $this->assertStringContainsString('falta enlace', implode(' ', $d['faltantes']));

        try {
            $servicio->generar($solicitud->fresh(), 2, $this->jefe);
            $this->fail('Debio avisar de los procesos pendientes');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Aún no está registrada la información de la publicación 2', $e->getMessage());
        }
        // solo el jefe, y solo publicaciones pedidas en el memorando
        $this->expectException(DomainException::class);
        $servicio->generar($solicitud->fresh(), 1, $this->analista);
    }

    public function test_el_boton_publicacion_de_necesidad_es_del_jefe_y_exige_memorando(): void
    {
        $a = $this->procesoListo($this->ronda);
        $this->actingAs($this->jefe);
        Livewire::test(ViewRonda::class, ['record' => $this->ronda->getKey()])->assertActionHidden('publicacion_necesidad');

        $this->registrar([$a->id]);
        Livewire::test(ViewRonda::class, ['record' => $this->ronda->getKey()])->assertActionVisible('publicacion_necesidad');

        $this->actingAs($this->analista);
        $this->assertFalse(app(\App\Services\ServicioPublicacionNecesidad::class)->puedeDescargar($this->ronda, $this->analista));
    }
}
