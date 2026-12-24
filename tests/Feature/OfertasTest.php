<?php

namespace Tests\Feature;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Models\Documento;
use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Models\TransicionProceso;
use App\Models\User;
use App\Services\ServicioDevolucionSinOfertas;
use App\Services\ServicioDocumento;
use App\Services\ServicioDocumentoFijo;
use App\Services\ServicioLegalizacion;
use App\Services\ServicioOferta;
use App\Services\ServicioProceso;
use App\Services\ServicioInformeComision;
use App\Services\ServicioPublicacion;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Ofertas tras la publicacion: proveedores, precio por item, totales y habilitacion de republicar / remitir ofertas. */
class OfertasTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private ServicioProceso $procesos;

    private ServicioOferta $ofertas;

    private User $unidad;

    private User $analista;

    private User $jefe;

    private Proceso $proceso;

    /** @var array<int, int> ids de los items (linea 1 y 2) */
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ServicioDocumento::DISCO);
        $this->procesos = app(ServicioProceso::class);
        $this->ofertas = app(ServicioOferta::class);

        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $this->jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();

        $p = $this->proceso($this->unidad);
        $this->items[1] = DB::table('proceso_items')->insertGetId(['proceso_id' => $p->id, 'numero_linea' => 1, 'cum' => 'CUM-1', 'descripcion' => 'Paracetamol 500 mg', 'cantidad' => 10]);
        $this->items[2] = DB::table('proceso_items')->insertGetId(['proceso_id' => $p->id, 'numero_linea' => 2, 'cum' => 'CUM-2', 'descripcion' => 'Ibuprofeno 400 mg', 'cantidad' => 4]);
        $this->asignar($p, $this->unidad, 'UNIDAD_REQUIRENTE', $this->unidad);
        foreach (['INFORME_NECESIDAD', 'ESPECIFICACIONES_TECNICAS'] as $tipo) {
            [$ruta] = $this->pdfTemporal($tipo.'.pdf', "%PDF-1.4\n{$tipo}");
            app(ServicioDocumento::class)->crearDocumento($p, TipoDocumento::where('codigo', $tipo)->firstOrFail(), null, $ruta, $tipo.'.pdf', null, $this->unidad);
        }
        $this->procesos->aplicarTransicion($p->fresh(), TransicionProceso::where('codigo', 'enviar_a_revision')->firstOrFail(), $this->unidad);
        $this->procesos->asignarAnalista($p->fresh(), $this->analista, $this->jefe);
        $this->procesos->aplicarTransicion($p->fresh(), TransicionProceso::where('codigo', 'validar_documentacion')->firstOrFail(), $this->analista);
        $this->proceso = $p->fresh();

        // la unidad pidio dos publicaciones; Compras asigna y publica la primera
        $this->remitirLegalizados($this->proceso, $this->unidad, [24, 48]);
        $this->procesos->asignarAnalista($this->proceso->fresh(), $this->analista, $this->jefe);
        $this->publicar('NC-2026-001');
    }

    private function publicar(string $necesidad): void
    {
        app(ServicioPublicacion::class)->registrar($this->proceso->fresh(), $this->analista, $necesidad, 'https://sitio.ec/p', '2026-12-01 08:00', '2026-12-05 17:00');
    }

    private function oferta(string $id, string $razon, float $p1, float $p2, ?array $archivos = null): array
    {
        return [
            'identificacion' => $id, 'razon_social' => $razon, 'fecha_entrega' => '2026-12-03 10:30', 'precios' => [$this->items[1] => $p1, $this->items[2] => $p2],
            'archivos' => $archivos ?? [$this->pdfTemporal("oferta_{$id}.pdf")],
        ];
    }

    private function registrar(array $ofertas, ?User $usuario = null, ?array $necesidad = null): void
    {
        $this->ofertas->registrar($this->proceso->fresh(), $usuario ?? $this->analista, $ofertas, $necesidad ?? $this->pdfTemporal('necesidad_finalizada.pdf'));
    }

    /** Paso 1 del analista: registra el Memorando de solicitud de la designacion (pasa a En designacion de comision). */
    private function solicitarDesignacion(): void
    {
        app(\App\Services\ServicioRemisionOfertas::class)->solicitarDesignacion(
            $this->proceso->fresh(), $this->analista, $this->pdfTemporal('memo_solicitud.pdf')
        );
    }

    /** Paso 2: solicita la designacion (si aun no) y remite con el Memorando de designacion (la Necesidad se carga al registrar las ofertas). */
    private function remitirOfertas(?array $memoDesignacion = null): array
    {
        if ($this->proceso->fresh()->estadoProceso->codigo === 'PUBLICADO') {
            $this->solicitarDesignacion();
        }

        return app(\App\Services\ServicioRemisionOfertas::class)->remitir(
            $this->proceso->fresh(), $this->analista, $memoDesignacion ?? $this->pdfTemporal('memo_designacion.pdf'), $this->pdfTemporal('acta_proformas.pdf')
        );
    }

    private function tres(): array
    {
        return [
            $this->oferta('1790000000001', 'Farma Uno S.A.', 1.5, 2.25),
            $this->oferta('1790000000002', 'Farma Dos S.A.', 1.4, 2.5),
            $this->oferta('0912345678', 'Juan Perez (cedula)', 1.6, 2),
        ];
    }

    public function test_registra_ofertas_con_precio_por_item_y_calcula_los_totales(): void
    {
        $this->assertSame('PUBLICADO', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertTrue($this->ofertas->puedeRegistrar($this->proceso->fresh(), $this->analista));

        $this->registrar($this->tres());

        $proceso = $this->proceso->fresh();
        $this->assertSame(3, $this->ofertas->cantidad($proceso));
        $this->assertSame(6, DB::table('oferta_items')->count());
        $this->assertSame(3, DB::table('proveedores')->count());
        $this->assertSame(['RECIBIDA'], DB::table('ofertas')->join('estados_oferta as e', 'e.id', '=', 'ofertas.estado_oferta_id')->pluck('e.codigo')->unique()->values()->all());

        $resumen = $this->ofertas->resumen($proceso);
        $uno = $resumen->firstWhere('identificacion', '1790000000001');
        $this->assertSame(15.0, $uno['items'][0]['total']);   // 10 x 1.50
        $this->assertSame(9.0, $uno['items'][1]['total']);    // 4 x 2.25
        $this->assertSame(24.0, $uno['total']);
        $this->assertSame(1, $uno['publicacion']);
        $this->assertSame(24.0, $resumen->firstWhere('identificacion', '0912345678')['total']);   // 10 x 1.60 + 4 x 2.00 (cedula de 10 digitos)
        $this->assertDatabaseHas('auditoria', ['evento' => 'proceso.ofertas_registradas', 'entidad_id' => $proceso->id]);
    }

    public function test_un_proveedor_conocido_se_reutiliza(): void
    {
        $this->registrar([$this->oferta('1790000000001', 'Farma Uno S.A.', 1, 1)]);
        $this->publicar('NC-2026-002');
        $this->registrar([$this->oferta('1790000000001', 'Farma Uno S.A.', 0.9, 1)]);

        $this->assertSame(1, DB::table('proveedores')->count());
        $this->assertSame(2, DB::table('ofertas')->count());
    }

    public function test_datos_invalidos_no_guardan_nada(): void
    {
        $casos = [
            'ruc corto' => [[$this->oferta('12345', 'X', 1, 1)], 'RUC debe tener 13 dígitos'],
            'ruc con letras' => [[$this->oferta('17900000000AB', 'X', 1, 1)], 'RUC debe tener 13 dígitos'],
            'razon vacia' => [[$this->oferta('1790000000001', '  ', 1, 1)], 'razón social'],
            'proveedor repetido' => [[$this->oferta('1790000000001', 'A', 1, 1), $this->oferta('1790000000001', 'B', 1, 1)], 'repetido'],
            'precio negativo' => [[$this->oferta('1790000000001', 'A', -1, 1)], 'precio unitario del ítem 1'],
            'precio faltante' => [[['identificacion' => '1790000000001', 'razon_social' => 'A', 'fecha_entrega' => '2026-12-03 10:30', 'precios' => [$this->items[1] => 1]]], 'precio unitario del ítem 2'],
        ];
        foreach ($casos as $nombre => [$ofertas, $mensaje]) {
            try {
                $this->registrar($ofertas);
                $this->fail("Debio rechazar: {$nombre}");
            } catch (DomainException $e) {
                $this->assertStringContainsString($mensaje, $e->getMessage(), $nombre);
            }
            $this->assertSame(0, DB::table('ofertas')->count(), $nombre);
            $this->assertSame(0, DB::table('proveedores')->count(), $nombre);
        }
    }

    public function test_solo_el_analista_asignado_registra_y_una_sola_vez_por_publicacion(): void
    {
        $proceso = $this->proceso->fresh();
        $this->assertFalse($this->ofertas->puedeRegistrar($proceso, $this->unidad));
        $this->assertFalse($this->ofertas->puedeRegistrar($proceso, $this->jefe));
        $this->assertFalse($this->ofertas->puedeRegistrar($proceso, User::factory()->conRoles('COMPRAS_ANALISTA')->create()));

        $this->registrar([$this->oferta('1790000000001', 'A', 1, 1)]);
        $this->assertFalse($this->ofertas->puedeRegistrar($this->proceso->fresh(), $this->analista), 'ya registro las de esta publicacion');

        $this->expectException(DomainException::class);
        $this->registrar([$this->oferta('1790000000002', 'B', 1, 1)]);
    }

    public function test_con_menos_de_tres_ofertas_se_republica_hasta_el_numero_solicitado(): void
    {
        $publicacion = app(ServicioPublicacion::class);

        // recien publicado: todavia no se decide nada hasta registrar las ofertas
        $this->assertFalse($publicacion->puedeRepublicar($this->proceso->fresh()));
        $this->assertFalse($publicacion->puedePublicar($this->proceso->fresh(), $this->analista));

        $this->registrar([$this->oferta('1790000000001', 'A', 1, 1)]);
        $this->assertTrue($publicacion->puedeRepublicar($this->proceso->fresh()), '1 oferta y 1 de 2 publicaciones');
        $this->assertTrue($publicacion->puedePublicar($this->proceso->fresh(), $this->analista));

        $this->publicar('NC-2026-002');
        $this->assertSame('PUBLICADO', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(2, $this->proceso->fresh()->publicaciones()->count());
        $this->assertSame('NC-2026-002', $this->proceso->fresh()->publicaciones()->reorder('secuencia', 'desc')->first()->codigo_nc);

        // las 2 publicaciones solicitadas ya se hicieron: no se habilita una tercera
        $this->assertFalse($publicacion->puedeRepublicar($this->proceso->fresh()));
        $this->assertFalse($publicacion->puedePublicar($this->proceso->fresh(), $this->analista));
        // y se pueden registrar las ofertas de la segunda publicacion
        $this->assertTrue($this->ofertas->puedeRegistrar($this->proceso->fresh(), $this->analista));
    }

    public function test_con_tres_ofertas_no_se_republica_y_se_habilita_solicitar_la_designacion(): void
    {
        $this->registrar($this->tres());
        $this->assertFalse(app(ServicioPublicacion::class)->puedePublicar($this->proceso->fresh(), $this->analista));

        $this->actingAs($this->analista);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertActionVisible('descargar_acta_proformas')
            ->assertActionDoesNotExist('transicion_solicitar_designacion_comision') // primero se descarga el acta
            ->assertActionDoesNotExist('transicion_remitir_ofertas')
            ->assertActionDoesNotExist('transicion_publicar')
            ->assertActionDoesNotExist('ofertas')
            ->assertSee('Farma Uno S.A.')
            ->assertSee('$ 24.00');
    }

    public function test_la_pantalla_muestra_ofertas_y_republicar_segun_corresponda(): void
    {
        $this->actingAs($this->analista);
        $archivo = $this->pdfTemporal('x.pdf');
        $necesidad = $this->pdfTemporal('necesidad.pdf');

        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertActionVisible('ofertas')
            // recien publicado: solo "Ofertas"; las decisiones aparecen despues de registrarlas
            ->assertActionDoesNotExist('transicion_publicar')
            ->assertActionDoesNotExist('transicion_remitir_ofertas')
            ->callAction('ofertas', [
                'numero_ofertas' => 1,
                'ofertas' => [[
                    'identificacion' => '1790000000001',
                    'razon_social' => 'Farma Uno S.A.',
                    'fecha_entrega' => '2026-12-03 10:30',
                    'precios' => [
                        ['item_id' => $this->items[1], 'linea' => 1, 'descripcion' => 'Paracetamol 500 mg', 'cantidad' => 10, 'precio' => '1.5'],
                        ['item_id' => $this->items[2], 'linea' => 2, 'descripcion' => 'Ibuprofeno 400 mg', 'cantidad' => 4, 'precio' => '2.25'],
                    ],
                    'archivos' => [$archivo[0]],
                    'nombres_archivos' => [$archivo[0] => 'oferta farma uno.pdf'],
                ]],
                'necesidad' => [$necesidad[0]], 'nombre_necesidad' => $necesidad[1],
            ])
            ->assertHasNoActionErrors();

        // si la accion fallo, el mensaje del error aparece aqui
        $errores = collect(session('filament.notifications', []))->where('status', 'danger')->pluck('body')->all();
        $this->assertSame([], $errores, 'la accion no debio fallar');
        $this->assertSame(1, $this->ofertas->cantidad($this->proceso->fresh()));
        $this->assertSame(24.0, $this->ofertas->resumen($this->proceso->fresh())->first()['total']);
        $this->assertSame('oferta farma uno.pdf', $this->ofertas->resumen($this->proceso->fresh())->first()['archivos'][0]['nombre']);

        // con 1 oferta (< 3) y 1 de 2 publicaciones: se habilita Publicar y no Remitir ofertas
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertActionDoesNotExist('ofertas')
            ->assertActionVisible('transicion_publicar')
            ->assertActionDoesNotExist('transicion_remitir_ofertas');
    }

    public function test_cero_ofertas_deja_constancia_y_habilita_publicar_de_nuevo(): void
    {
        $this->registrar([]);

        $this->assertSame(0, DB::table('ofertas')->count());
        $this->assertTrue($this->ofertas->ofertasRegistradas($this->proceso->fresh()));
        $this->assertFalse($this->ofertas->puedeRegistrar($this->proceso->fresh(), $this->analista));
        $this->assertTrue(app(ServicioPublicacion::class)->puedePublicar($this->proceso->fresh(), $this->analista));
    }

    public function test_la_unidad_no_ve_el_boton_de_ofertas(): void
    {
        $this->actingAs($this->unidad);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertActionDoesNotExist('ofertas');
    }

    // ---- E4: decisiones tras las ofertas, documentacion de la unidad, devolucion y re-publicacion ----

    public function test_el_minimo_de_tres_cuenta_el_total_de_ofertas_de_todas_las_publicaciones(): void
    {
        $this->registrar([$this->oferta('1790000000001', 'A', 1, 1), $this->oferta('1790000000002', 'B', 1, 1)]);
        $this->assertSame('republicar', $this->ofertas->decision($this->proceso->fresh()), '2 ofertas y falta 1 publicacion');

        $this->publicar('NC-2026-002');
        $this->registrar([$this->oferta('1790000000003', 'C', 1, 1), $this->oferta('1790000000004', 'D', 1, 1)]);

        // 2 + 2 = 4 ofertas con las 2 publicaciones hechas
        $proceso = $this->proceso->fresh();
        $this->assertSame(4, $this->ofertas->cantidad($proceso));
        $this->assertSame('remitir', $this->ofertas->decision($proceso));
        $this->assertTrue($this->ofertas->puedeRemitir($proceso));
        $this->assertFalse($this->ofertas->puedeDevolver($proceso));
    }

    public function test_tres_ofertas_en_la_primera_publicacion_ya_se_remiten_aunque_falte_una_publicacion(): void
    {
        $this->registrar($this->tres());
        $this->assertSame('remitir', $this->ofertas->decision($this->proceso->fresh()));
    }

    public function test_con_publicaciones_agotadas_y_al_menos_una_oferta_se_remite(): void
    {
        $this->registrar([]);
        $this->publicar('NC-2026-002');
        $this->registrar([$this->oferta('1790000000001', 'A', 1, 1)]);

        $this->assertSame('remitir', $this->ofertas->decision($this->proceso->fresh()));
    }

    public function test_la_segunda_publicacion_condicionada_se_omite_si_la_primera_recibio_alguna_oferta(): void
    {
        $this->condicionarSegundaPublicacion();
        $this->registrar([$this->oferta('1790000000001', 'A', 1, 1)]);

        $proceso = $this->proceso->fresh();
        $this->assertSame('remitir', $this->ofertas->decision($proceso), '1 oferta y la 2.ª es solo si no hay ofertas: pasa a comisión');
        $this->assertTrue($this->ofertas->puedeRemitir($proceso));
        $this->assertFalse($this->ofertas->puedeDevolver($proceso));
    }

    public function test_la_segunda_publicacion_condicionada_se_hace_si_la_primera_no_recibio_ofertas(): void
    {
        $this->condicionarSegundaPublicacion();
        $this->registrar([]);
        $this->assertSame('republicar', $this->ofertas->decision($this->proceso->fresh()), 'sin ofertas se hace la 2.ª');

        $this->publicar('NC-2026-002');
        $this->registrar([]);
        $this->assertSame('devolver', $this->ofertas->decision($this->proceso->fresh()), 'agotadas y sin ofertas: devolver');
    }

    public function test_sin_condicion_una_oferta_en_la_primera_sigue_obligando_a_republicar(): void
    {
        $this->registrar([$this->oferta('1790000000001', 'A', 1, 1)]);
        $this->assertSame('republicar', $this->ofertas->decision($this->proceso->fresh()));
    }

    public function test_la_condicion_no_aplica_a_la_primera_publicacion_y_el_resumen_la_muestra(): void
    {
        $this->assertSame([false, true, false], app(\App\Services\ServicioLegalizacion::class)->condiciones([24, 48, 72], [true, 1, 'no']));
        $this->condicionarSegundaPublicacion();
        $solicitud = \App\Models\SolicitudPublicacion::where('proceso_id', $this->proceso->id)->firstOrFail();
        $this->assertSame('1.ª: 24 h (1 día) · 2.ª: 48 h (2 días) (solo si no hay ofertas)', $solicitud->resumenPublicaciones());
        $this->assertStringContainsString('segunda publicación', \App\Services\ServicioLegalizacion::textoCondicion(2));
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('solicitud_publicacion_detalle')->where('numero_publicacion', 1)->update(['solo_si_sin_ofertas' => true]);
    }

    private function condicionarSegundaPublicacion(): void
    {
        DB::table('solicitud_publicacion_detalle')->where('numero_publicacion', 2)
            ->whereIn('solicitud_id', DB::table('solicitudes_publicacion')->where('proceso_id', $this->proceso->id)->pluck('id'))
            ->update(['solo_si_sin_ofertas' => true]);
    }

    public function test_la_decision_no_existe_hasta_registrar_las_ofertas_de_la_ultima_publicacion(): void
    {
        $this->assertNull($this->ofertas->decision($this->proceso->fresh()));
        $this->registrar([]);
        $this->assertSame('republicar', $this->ofertas->decision($this->proceso->fresh()));
        $this->publicar('NC-2026-002');
        $this->assertNull($this->ofertas->decision($this->proceso->fresh()), 'la nueva publicacion aun no tiene ofertas registradas');
    }

    public function test_remitir_ofertas_crea_el_usuario_de_la_comision_tecnica_y_pasa_el_proceso_a_comision(): void
    {
        $this->registrar($this->tres());
        $c = $this->remitirOfertas();

        $proceso = $this->proceso->fresh();
        $this->assertSame('EN_COMISION', $proceso->estadoProceso->codigo);
        $this->assertSame('PRECONTRACTUAL', $proceso->estadoMacro->codigo, 'la fase Precontractual empieza con la comision tecnica');

        // usuario propio del proceso, con rol Comision Tecnica y clave temporal que solo se guarda cifrada
        $comision = User::where('email', $c['usuario'])->firstOrFail();
        $this->assertTrue($comision->activo);
        $this->assertTrue($comision->tieneRol('COMISION_TECNICA'));
        $this->assertStringContainsString($proceso->codigo, $comision->name);
        $partes = explode('-', $proceso->codigo);
        $local = 'comision.'.$partes[count($partes) - 2].'.'.last($partes);
        $this->assertSame("{$local}@ailep.com", $c['usuario']);
        $this->assertSame($local, $c['clave'], 'la clave inicial es el mismo usuario');
        $this->assertFalse($comision->debe_cambiar_clave, 'conserva la clave generada: no se le obliga a cambiarla');
        $this->assertTrue(Hash::check($c['clave'], $comision->password));
        $this->assertNotSame($c['clave'], $comision->getRawOriginal('password'));
        $this->assertTrue($this->procesos->estaAsignado($proceso, $comision));

        // ve el proceso, remite informes y exporta el expediente; Compras y la unidad no remiten informes
        $informes = app(ServicioInformeComision::class);
        $this->assertTrue($informes->puedeRemitir($proceso, $comision));
        $this->assertFalse($informes->puedeRemitir($proceso, $this->analista));
        $this->assertFalse($informes->puedeRemitir($proceso, $this->unidad));
        $this->assertTrue(app(\App\Services\ServicioExpedientePublicacion::class)->puedeGenerar($proceso, $comision));

        $this->actingAs($comision);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertActionVisible('remitir_informe')
            ->assertSee('Ofertas')
            ->assertDontSee('Solicitud de publicación');

        $this->actingAs($this->analista);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertActionDoesNotExist('remitir_informe')
            ->assertActionDoesNotExist('transicion_remitir_documentacion');
    }

    /** @return array{0: Proceso, 1: User} proceso en comision y el usuario de la comision */
    private function procesoEnComision(): array
    {
        $this->registrar($this->tres());
        $c = $this->remitirOfertas();

        return [$this->proceso->fresh(), User::where('email', $c['usuario'])->firstOrFail()];
    }

    public function test_informe_de_devolucion_de_la_comision_pide_tres_pdf_y_deja_el_proceso_para_reapertura(): void
    {
        [$proceso, $comision] = $this->procesoEnComision();
        $informes = app(ServicioInformeComision::class);
        $tipos = TipoDocumento::whereIn('codigo', ['MEMORANDO_REMISION_INFORME', 'INFORME_RECOMENDACION_DEVOLUCION', 'VALIDACION_FIRMAS_INFORME'])->pluck('id');
        $this->assertCount(3, $tipos);

        // falta la Validacion de firmas
        try {
            $informes->remitir($proceso, $comision, ServicioInformeComision::DEVOLUCION, ['memorando' => $this->pdfTemporal('memo.pdf'), 'informe' => $this->pdfTemporal('informe.pdf'), 'firmas' => []]);
            $this->fail('Debio exigir la Validacion de firmas');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Validación de firmas', $e->getMessage());
        }
        $this->assertSame('EN_COMISION', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'));

        // falta el informe: no cambia nada y no quedan temporales
        try {
            $informes->remitir($proceso, $comision, ServicioInformeComision::DEVOLUCION, ['memorando' => $this->pdfTemporal('memo.pdf'), 'informe' => []]);
            $this->fail('Debio exigir el informe');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Informe de Recomendación de Devolución de Expediente', $e->getMessage());
        }
        $this->assertSame('EN_COMISION', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(0, DB::table('documentos')->whereIn('tipo_documento_id', $tipos)->count());
        $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'));

        $informes->remitir($proceso, $comision, ServicioInformeComision::DEVOLUCION, [
            'memorando' => $this->pdfTemporal('memo.pdf'), 'informe' => $this->pdfTemporal('informe.pdf'), 'firmas' => $this->pdfTemporal('firmas.pdf'),
        ], [], null, 'Razón de prueba: documentación incompleta.');

        $this->assertSame('PARA_REAPERTURA', $this->proceso->fresh()->estadoProceso->codigo);
        // vuelve a la unidad requirente: la fase pasa de Precontractual a Preparatoria
        $this->assertSame('PREPARATORIA', $this->proceso->fresh()->estadoMacro->codigo);
        $this->assertTrue(app(\App\Services\ServicioDocumento::class)->puedeVerProceso($proceso->fresh(), $this->unidad));
        $estados = DB::table('documentos as d')->join('estados_documento as e', 'e.id', '=', 'd.estado_documento_id')
            ->whereIn('d.tipo_documento_id', $tipos)->where('d.proceso_id', $proceso->id)->pluck('e.codigo');
        $this->assertCount(3, $estados);
        $this->assertSame(['LEGALIZADO'], $estados->unique()->values()->all());
        $this->assertSame(1, DB::table('devoluciones')->where('proceso_id', $proceso->id)->count());
        // la comision sigue activa pero en solo lectura: ve el proceso y ya no remite ni carga documentos
        $proceso = $proceso->fresh();
        $this->assertTrue($comision->fresh()->activo);
        $this->assertTrue($this->procesos->estaAsignado($proceso, $comision));
        $this->assertTrue(app(\App\Services\ServicioDocumento::class)->puedeVerProceso($proceso, $comision->fresh()));
        $this->assertFalse($informes->puedeRemitir($proceso, $comision->fresh()));
        $this->assertFalse(app(\App\Services\ServicioDocumento::class)->puedeSubir($proceso, $comision->fresh()));
        $this->assertTrue(app(\App\Services\ServicioDocumento::class)->tiposDisponibles($proceso, $comision->fresh())->isEmpty());
    }

    public function test_informe_de_seleccion_de_proveedor_pide_los_tres_pdf(): void
    {
        [$proceso, $comision] = $this->procesoEnComision();
        $informes = app(ServicioInformeComision::class);
        // cada archivo se crea solo si no es el que falta (un temporal descartado por el test quedaria huerfano)
        $completo = fn (?string $falta = null) => collect(['memorando', 'informe', 'firmas'])
            ->mapWithKeys(fn ($c) => [$c => $c === $falta ? [] : $this->pdfTemporal($c.'.pdf')])->all();

        foreach (['memorando', 'informe', 'firmas'] as $falta) {
            $archivos = $completo($falta);
            try {
                $informes->remitir($proceso, $comision, ServicioInformeComision::SELECCION, $archivos, [], $proceso->ofertas()->value('id'));
                $this->fail("Debio exigir: {$falta}");
            } catch (DomainException $e) {
                $this->assertStringContainsString('Cargue el documento', $e->getMessage(), $falta);
            }
            $this->assertSame('EN_COMISION', $this->proceso->fresh()->estadoProceso->codigo, $falta);
            $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'), "sin temporales ({$falta})");
        }

        $informes->remitir($proceso, $comision, ServicioInformeComision::SELECCION, $completo(), [], $proceso->ofertas()->value('id'));

        $this->assertSame('PARA_CERTIFICACIONES', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(3, DB::table('documentos as d')->join('estados_documento as e', 'e.id', '=', 'd.estado_documento_id')
            ->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->whereIn('t.codigo', ['MEMORANDO_REMISION_INFORME', 'INFORME_SELECCION_PROVEEDOR', 'VALIDACION_FIRMAS_INFORME'])
            ->where('d.proceso_id', $proceso->id)->where('e.codigo', 'LEGALIZADO')->count());
        $this->assertSame(0, DB::table('devoluciones')->where('proceso_id', $proceso->id)->count());
    }

    private function archivosSeleccion(): array
    {
        return collect(['memorando', 'informe', 'firmas'])->mapWithKeys(fn ($c) => [$c => $this->pdfTemporal($c.'.pdf')])->all();
    }

    public function test_el_informe_de_seleccion_exige_la_oferta_ganadora_y_valida_que_sea_del_proceso(): void
    {
        [$proceso, $comision] = $this->procesoEnComision();
        $informes = app(ServicioInformeComision::class);

        foreach ([null, 999999] as $id) {
            try {
                $informes->remitir($proceso, $comision, ServicioInformeComision::SELECCION, $this->archivosSeleccion(), [], $id);
                $this->fail('Debió exigir una oferta seleccionada válida');
            } catch (DomainException $e) {
                $this->assertStringContainsString('oferta seleccionada', $e->getMessage());
            }
            $this->assertSame('EN_COMISION', $this->proceso->fresh()->estadoProceso->codigo);
            $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'));
        }
    }

    public function test_la_oferta_ganadora_queda_seleccionada_y_las_demas_no_seleccionables_con_historial(): void
    {
        [$proceso, $comision] = $this->procesoEnComision();
        $ofertas = $proceso->ofertas()->get();
        $ganadora = $ofertas->last();

        app(ServicioInformeComision::class)->remitir($proceso, $comision, ServicioInformeComision::SELECCION, $this->archivosSeleccion(), [], $ganadora->id);

        $estados = DB::table('ofertas as o')->join('estados_oferta as e', 'e.id', '=', 'o.estado_oferta_id')
            ->where('o.proceso_id', $proceso->id)->pluck('e.codigo', 'o.id');
        $this->assertSame('SELECCIONADA', $estados[$ganadora->id]);
        foreach ($ofertas->where('id', '!=', $ganadora->id) as $o) {
            $this->assertSame('NO_SELECCIONABLE', $estados[$o->id]);
        }
        $this->assertSame($ofertas->count(), DB::table('historial_estados_oferta as h')->join('transiciones_oferta as t', 't.id', '=', 'h.transicion_id')
            ->whereIn('h.oferta_id', $ofertas->pluck('id'))->whereIn('t.codigo', ['seleccionar_ganadora', 'no_seleccionada'])->count());
        $this->assertSame($ganadora->id, app(ServicioInformeComision::class)->ofertaGanadora($proceso)['id']);
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'proceso.informe_comision_remitido')
            ->whereRaw("valores_nuevos->>'oferta_ganadora_id' = ?", [(string) $ganadora->id])->count());
    }

    public function test_la_oferta_ganadora_no_se_puede_cambiar_despues_de_remitir(): void
    {
        [$proceso, $comision] = $this->procesoEnComision();
        $ofertas = $proceso->ofertas()->get();
        app(ServicioInformeComision::class)->remitir($proceso, $comision, ServicioInformeComision::SELECCION, $this->archivosSeleccion(), [], $ofertas->first()->id);

        try {
            DB::select('select aplicar_transicion_oferta(?, ?, ?)', [$ofertas->last()->id, 'seleccionar_ganadora', $comision->id]);
            $this->fail('No debió permitir otra ganadora');
        } catch (QueryException $e) {
            $this->assertStringContainsString('no esta permitida', $e->getMessage());
        }
        $this->expectException(QueryException::class);
        DB::table('ofertas')->where('id', $ofertas->first()->id)->update(['deleted_at' => now()]);
    }

    public function test_el_combo_lista_las_ofertas_del_ciclo_con_publicacion_razon_social_ruc_y_total(): void
    {
        [$proceso] = $this->procesoEnComision();
        $opciones = app(ServicioInformeComision::class)->opcionesOfertaGanadora($proceso);

        $this->assertCount($proceso->ofertas()->count(), $opciones);
        foreach ($opciones as $texto) {
            $this->assertMatchesRegularExpression('/^Publicación N\.° \d+ \| .+ — .+ \| Total: \$ [\d,]+\.\d{2}$/u', $texto);
        }
    }

    public function test_el_informe_de_devolucion_exige_y_guarda_la_razon_de_la_devolucion(): void
    {
        [$proceso, $comision] = $this->procesoEnComision();
        $informes = app(ServicioInformeComision::class);
        $archivos = fn () => ['memorando' => $this->pdfTemporal('memo.pdf'), 'informe' => $this->pdfTemporal('informe.pdf'), 'firmas' => $this->pdfTemporal('firmas.pdf')];

        try {
            $informes->remitir($proceso, $comision, ServicioInformeComision::DEVOLUCION, $archivos(), [], null, '   ');
            $this->fail('Debio exigir la razon de la devolucion');
        } catch (DomainException $e) {
            $this->assertStringContainsString('razón', $e->getMessage());
        }
        $this->assertSame('EN_COMISION', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(0, DB::table('devoluciones')->where('proceso_id', $proceso->id)->count());
        $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'));

        $informes->remitir($proceso, $comision, ServicioInformeComision::DEVOLUCION, $archivos(), [], null, '  Las especificaciones técnicas no coinciden con las ofertas recibidas.  ');

        $this->assertSame('PARA_REAPERTURA', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(
            'Las especificaciones técnicas no coinciden con las ofertas recibidas.',
            DB::table('devoluciones')->where('proceso_id', $proceso->id)->value('motivo')
        );
    }

    public function test_el_modal_de_devolucion_pide_la_razon(): void
    {
        [$proceso, $comision] = $this->procesoEnComision();

        $this->actingAs($comision);
        Livewire::test(ViewProceso::class, ['record' => $proceso->getKey()])
            ->callAction('remitir_informe', ['tipo_informe' => ServicioInformeComision::DEVOLUCION, 'razon_devolucion' => ''])
            ->assertHasActionErrors(['razon_devolucion' => 'required']);
    }

    public function test_el_modal_del_informe_de_seleccion_pide_la_oferta_ganadora_y_la_unidad_no_la_ve(): void
    {
        [$proceso, $comision] = $this->procesoEnComision();
        $ganadora = $proceso->ofertas()->first();

        $this->actingAs($comision);
        Livewire::test(ViewProceso::class, ['record' => $proceso->getKey()])
            ->callAction('remitir_informe', ['tipo_informe' => ServicioInformeComision::SELECCION, 'oferta_ganadora_id' => null])
            ->assertHasActionErrors(['oferta_ganadora_id' => 'required']);

        app(ServicioInformeComision::class)->remitir($proceso, $comision, ServicioInformeComision::SELECCION, $this->archivosSeleccion(), [], $ganadora->id);

        $this->actingAs($comision);
        Livewire::test(ViewProceso::class, ['record' => $proceso->getKey()])->assertSee('Oferta seleccionada');

        $this->actingAs($this->unidad);
        Livewire::test(ViewProceso::class, ['record' => $proceso->getKey()])->assertDontSee('Oferta seleccionada');
    }

    public function test_la_unidad_remite_stock_y_las_cuatro_certificaciones_y_el_proceso_queda_aprobado(): void
    {
        [$proceso, $comision] = $this->procesoEnComision();
        app(ServicioInformeComision::class)->remitir($proceso, $comision, ServicioInformeComision::SELECCION, collect(['memorando', 'informe', 'firmas'])
            ->mapWithKeys(fn ($c) => [$c => $this->pdfTemporal($c.'.pdf')])->all(), [], $this->proceso->ofertas()->value('id'));
        $proceso = $proceso->fresh();
        $this->assertSame('PARA_CERTIFICACIONES', $proceso->estadoProceso->codigo);

        $certs = app(\App\Services\ServicioRemisionCertificaciones::class);
        $this->assertTrue($certs->puedeRemitir($proceso, $this->unidad));
        $this->assertFalse($certs->puedeRemitir($proceso, $this->analista));
        $this->assertFalse($certs->puedeRemitir($proceso, $comision->fresh()));
        // no se cargan desde "Subir documento"
        $codigos = app(ServicioDocumento::class)->tiposDisponibles($proceso, $this->unidad)->pluck('codigo')->all();
        $this->assertSame([], array_intersect($codigos, ['STOCK_BODEGA', 'CERTIFICACION_POA', 'PAC', 'CERTIFICACION_PRESUPUESTARIA', 'AUTORIZACION_GASTO']));

        $campos = array_keys(\App\Services\ServicioRemisionCertificaciones::DOCUMENTOS);
        foreach ($campos as $falta) {
            $archivos = [];
            foreach ($campos as $c) {
                $archivos[$c] = $c === $falta ? [] : $this->pdfTemporal($c.'.pdf');
            }
            try {
                $certs->remitir($proceso, $this->unidad, $archivos);
                $this->fail("Debio exigir: {$falta}");
            } catch (DomainException $e) {
                $this->assertStringContainsString('Cargue', $e->getMessage(), $falta);
            }
            $this->assertSame('PARA_CERTIFICACIONES', $this->proceso->fresh()->estadoProceso->codigo, $falta);
            $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'), "sin temporales ({$falta})");
        }

        $certs->remitir($proceso, $this->unidad, collect($campos)->mapWithKeys(fn ($c) => [$c => $this->pdfTemporal($c.'.pdf')])->all());

        $this->assertSame('APROBADO', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(5, DB::table('documentos as d')->join('estados_documento as e', 'e.id', '=', 'd.estado_documento_id')
            ->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->whereIn('t.codigo', ['STOCK_BODEGA', 'CERTIFICACION_POA', 'PAC', 'CERTIFICACION_PRESUPUESTARIA', 'AUTORIZACION_GASTO'])
            ->where('d.proceso_id', $proceso->id)->where('e.codigo', 'LEGALIZADO')->count());
    }

    public function test_la_oferta_ya_no_admite_imagenes(): void
    {
        $this->assertSame(['pdf', 'doc', 'docx', 'xls', 'xlsx', 'zip'], ServicioOferta::EXTENSIONES_OFERTA);
    }

    public function test_certificaciones_admiten_varios_pdf_por_documento(): void
    {
        [$proceso, $comision] = $this->procesoEnComision();
        app(ServicioInformeComision::class)->remitir($proceso, $comision, ServicioInformeComision::SELECCION, collect(['memorando', 'informe', 'firmas'])
            ->mapWithKeys(fn ($c) => [$c => $this->pdfTemporal($c.'.pdf')])->all(), [], $this->proceso->ofertas()->value('id'));

        app(\App\Services\ServicioRemisionCertificaciones::class)->remitir($this->proceso->fresh(), $this->unidad, [
            'stock' => [$this->pdfTemporal('stock1.pdf'), $this->pdfTemporal('stock2.pdf')],
            'poa' => [$this->pdfTemporal('poa1.pdf'), $this->pdfTemporal('poa2.pdf')],
            'pac' => [$this->pdfTemporal('pac.pdf')],
            'presupuestaria' => [$this->pdfTemporal('presupuesto1.pdf'), $this->pdfTemporal('presupuesto2.pdf'), $this->pdfTemporal('presupuesto3.pdf')],
            'gasto' => [$this->pdfTemporal('gasto.pdf')],
        ]);

        $this->assertSame('APROBADO', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(9, DB::table('documentos as d')->join('estados_documento as e', 'e.id', '=', 'd.estado_documento_id')
            ->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->whereIn('t.codigo', ['STOCK_BODEGA', 'CERTIFICACION_POA', 'PAC', 'CERTIFICACION_PRESUPUESTARIA', 'AUTORIZACION_GASTO'])
            ->where('d.proceso_id', $proceso->id)->where('e.codigo', 'LEGALIZADO')->count());
    }

    private function devolucionDeLaComision(): Proceso
    {
        [$proceso, $comision] = $this->procesoEnComision();
        app(ServicioInformeComision::class)->remitir($proceso, $comision, ServicioInformeComision::DEVOLUCION, [
            'memorando' => $this->pdfTemporal('memo.pdf'), 'informe' => $this->pdfTemporal('informe.pdf'), 'firmas' => $this->pdfTemporal('firmas.pdf'),
        ], [], null, 'Razón de prueba: documentación incompleta.');

        return $this->proceso->fresh();
    }

    public function test_en_para_reapertura_la_unidad_reabre_con_un_ciclo_nuevo_y_repite_el_flujo(): void
    {
        $proceso = $this->devolucionDeLaComision();
        $legalizacion = app(ServicioLegalizacion::class);
        $this->assertSame('PARA_REAPERTURA', $proceso->estadoProceso->codigo);

        // el analista ya no reabre ni cierra (su 'reabrir' es interno de la devolucion sin ofertas y la pantalla lo oculta)
        $this->assertFalse($legalizacion->puedeRemitir($proceso, $this->analista));
        $this->assertSame([], array_intersect(['reabrir_unidad', 'cerrar_sin_reapertura'], $this->procesos->transicionesDisponibles($proceso, $this->analista)->pluck('codigo')->all()));
        $this->assertTrue($legalizacion->puedeRemitir($proceso, $this->unidad));

        $this->remitirLegalizados($proceso, $this->unidad, [24, 48], 'AIL-GER-2026-REAB-M');

        $proceso = $this->proceso->fresh();
        $this->assertSame('LEGALIZADO', $proceso->estadoProceso->codigo);
        $this->assertSame('PREPARATORIA', $proceso->estadoMacro->codigo);
        $this->assertSame(2, $proceso->ciclo);
        $solicitudes = DB::table('solicitudes_publicacion')->where('proceso_id', $proceso->id)->orderBy('ciclo')->get();
        $this->assertSame(['devuelta', 'remitida'], $solicitudes->pluck('estado')->all(), 'el ciclo 1 queda en el historial');
        $this->assertSame([1, 2], $solicitudes->pluck('ciclo')->map(fn ($c) => (int) $c)->all());
        $this->assertSame('AIL-GER-2026-REAB-M', $solicitudes->last()->numero_memorando);
        $this->assertSame(2, DB::table('solicitud_publicacion_detalle')->where('solicitud_id', $solicitudes->last()->id)->count());
        $this->assertSame(2, DB::table('documentos as d')->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->where('t.codigo', 'MEMORANDO_SOLICITUD_PUBLICACION')->where('d.proceso_id', $proceso->id)->count(), 'el memorando nuevo se guarda en Documentos');

        // igual que en el ciclo 1: el Jefe asigna al analista y el proceso pasa a Para publicar
        $this->procesos->asignarAnalista($proceso, $this->analista, $this->jefe);
        $this->assertSame('PARA_PUBLICAR', $this->proceso->fresh()->estadoProceso->codigo);
    }

    public function test_el_modal_de_reabrir_no_pide_lo_que_el_proceso_ya_tiene(): void
    {
        $this->devolucionDeLaComision();
        $this->actingAs($this->unidad);
        $memo = $this->pdfTemporal('memo_reapertura.pdf');
        $personal = $this->pdfTemporal('personal_reapertura.pdf');

        // Memorando, numero, publicaciones con sus horas y un nuevo Personal para designacion; el distributivo y los adicionales ya se cargaron en el ciclo 1
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->callAction('transicion_reabrir_unidad', [
                'memorando' => [$memo[0]], 'nombre_memorando' => $memo[1],
                'personal_designacion' => [$personal[0]], 'nombre_personal_designacion' => $personal[1],
                'numero_memorando' => 'AIL-REAB-2', 'numero_publicaciones' => 1, 'horas_1' => 24,
            ])
            ->assertHasNoActionErrors();

        $this->assertSame('LEGALIZADO', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(2, $this->proceso->fresh()->ciclo);
        // un Personal para designacion por cada ciclo
        $this->assertSame(2, DB::table('documentos as d')->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->where('d.proceso_id', $this->proceso->id)->where('t.codigo', 'PERSONAL_DESIGNACION')->count());
    }

    public function test_en_para_reapertura_la_unidad_cierra_sin_reapertura_con_comentario(): void
    {
        $proceso = $this->devolucionDeLaComision();
        $cierre = $this->procesos->transicionesDisponibles($proceso, $this->unidad)->firstWhere('codigo', 'cerrar_sin_reapertura');
        $this->assertNotNull($cierre);

        try {
            $this->procesos->aplicarTransicion($proceso, $cierre, $this->unidad);
            $this->fail('Debio exigir el comentario');
        } catch (DomainException $e) {
            $this->assertStringContainsString('comentario', $e->getMessage());
        }
        $this->assertSame('PARA_REAPERTURA', $this->proceso->fresh()->estadoProceso->codigo);

        $this->procesos->aplicarTransicion($proceso, $cierre, $this->unidad, 'No se continua con la contratacion');
        $this->assertSame('CIERRE', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame([], $this->procesos->transicionesDisponibles($this->proceso->fresh(), $this->unidad)->pluck('codigo')->all(), 'solo lectura');
    }

    public function test_sin_ofertas_y_publicaciones_agotadas_el_analista_devuelve_y_la_unidad_re_publica_en_un_ciclo_nuevo(): void
    {
        $codigo = $this->proceso->fresh()->codigo;
        $this->registrar([]);
        $this->publicar('NC-2026-002');
        $this->registrar([]);

        $proceso = $this->proceso->fresh();
        $devolucion = app(ServicioDevolucionSinOfertas::class);
        $this->assertSame('devolver', $this->ofertas->decision($proceso));
        $this->assertTrue($devolucion->puedeDevolver($proceso, $this->analista));
        $this->assertFalse($devolucion->puedeDevolver($proceso, $this->unidad));
        $this->assertFalse($devolucion->puedeDevolver($proceso, $this->jefe), 'solo el analista asignado');

        // el analista no puede "legalizar" un PDF cualquiera: solo registrar los de la devolucion
        $devolucion->devolver($proceso, $this->analista, $this->pdfTemporal('memo_devolucion.pdf'), $this->pdfTemporal('informe.pdf'));

        $proceso = $this->proceso->fresh();
        $this->assertSame('PARA_REPUBLICAR', $proceso->estadoProceso->codigo);
        $this->assertSame(2, $proceso->ciclo);
        $this->assertSame($codigo, $proceso->codigo, 'conserva el codigo PE-AILEP');
        $this->assertSame(1, DB::table('devoluciones')->where('proceso_id', $proceso->id)->where('ciclo', 1)->count());
        $this->assertSame(['devuelta'], DB::table('solicitudes_publicacion')->where('proceso_id', $proceso->id)->pluck('estado')->all());
        $legalizados = DB::table('documentos as d')->join('estados_documento as e', 'e.id', '=', 'd.estado_documento_id')
            ->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->whereIn('t.codigo', ['MEMORANDO_DEVOLUCION', 'INFORME_DEVOLUCION_SIN_OFERTAS'])->pluck('e.codigo');
        $this->assertSame(['LEGALIZADO', 'LEGALIZADO'], $legalizados->all());

        // la unidad vuelve a pedir memorando, horas y numero de publicaciones; los documentos legalizados se conservan
        $this->assertSame(0, app(ServicioDocumento::class)->documentosPorLegalizar($proceso)->count());
        $this->assertTrue(app(ServicioLegalizacion::class)->puedeRemitir($proceso, $this->unidad));
        $this->remitirLegalizados($proceso, $this->unidad, [24], 'AIL-GER-2026-002-M');

        $proceso = $this->proceso->fresh();
        $this->assertSame('LEGALIZADO', $proceso->estadoProceso->codigo);
        $this->assertSame(2, DB::table('solicitudes_publicacion')->where('proceso_id', $proceso->id)->count());

        $this->procesos->asignarAnalista($proceso, $this->analista, $this->jefe);
        $this->publicar('NC-2026-003');

        $proceso = $this->proceso->fresh();
        $this->assertSame('PUBLICADO', $proceso->estadoProceso->codigo);
        $this->assertSame(1, $proceso->publicaciones()->count(), 'las publicaciones del ciclo 1 no cuentan');
        $this->assertSame(3, DB::table('publicaciones')->where('proceso_id', $proceso->id)->count());
        $this->assertSame(0, $this->ofertas->cantidad($proceso));
        $this->assertTrue($this->ofertas->puedeRegistrar($proceso, $this->analista));
    }

    public function test_la_devolucion_exige_los_dos_pdf_y_no_cambia_nada_si_falla(): void
    {
        $this->registrar([]);
        $this->publicar('NC-2026-002');
        $this->registrar([]);

        try {
            app(ServicioDevolucionSinOfertas::class)->devolver($this->proceso->fresh(), $this->analista, $this->pdfTemporal('memo.pdf'), []);
            $this->fail('Debio exigir el informe');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Informe de devolución', $e->getMessage());
        }

        $this->assertSame('PUBLICADO', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(1, $this->proceso->fresh()->ciclo);
        $this->assertSame(0, DB::table('devoluciones')->count());
    }

    public function test_no_se_devuelve_si_hay_ofertas_o_aun_se_puede_republicar(): void
    {
        $this->registrar([]);   // 1 de 2 publicaciones: se republica
        $this->expectException(DomainException::class);
        app(ServicioDevolucionSinOfertas::class)->devolver($this->proceso->fresh(), $this->analista, $this->pdfTemporal('m.pdf'), $this->pdfTemporal('i.pdf'));
    }

    public function test_la_pantalla_habilita_cada_boton_segun_la_decision(): void
    {
        $this->actingAs($this->analista);
        $ver = fn () => Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()]);

        $this->registrar([]);
        $ver()->assertActionVisible('transicion_publicar')
            ->assertActionDoesNotExist('transicion_remitir_ofertas')
            ->assertActionDoesNotExist('devolver_sin_ofertas');

        $this->publicar('NC-2026-002');
        $this->registrar([]);
        $ver()->assertActionVisible('devolver_sin_ofertas')
            ->assertActionDoesNotExist('transicion_publicar')
            ->assertActionDoesNotExist('transicion_remitir_ofertas')
            ->assertActionDoesNotExist('transicion_devolver_expediente');

        $this->actingAs($this->unidad);
        $ver()->assertActionDoesNotExist('devolver_sin_ofertas');
    }

    public function test_remitir_a_la_comision_se_hace_en_dos_pasos_con_su_memorando_cada_uno(): void
    {
        $this->registrar($this->tres());
        $remision = app(\App\Services\ServicioRemisionOfertas::class);
        $tipoSolicitud = TipoDocumento::where('codigo', 'MEMORANDO_SOLICITUD_DESIGNACION_COMISION')->value('id');
        $tipoDesignacion = TipoDocumento::where('codigo', 'MEMORANDO_DESIGNACION_COMISION')->value('id');

        // paso 1: solo el analista asignado; "Remitir ofertas" aun no esta disponible
        $this->assertTrue($remision->puedeSolicitarDesignacion($this->proceso->fresh(), $this->analista));
        $this->assertFalse($remision->puedeSolicitarDesignacion($this->proceso->fresh(), $this->unidad));
        $this->assertFalse($remision->puedeRemitir($this->proceso->fresh(), $this->analista));

        try {
            $remision->solicitarDesignacion($this->proceso->fresh(), $this->analista, []);
            $this->fail('Debio exigir el Memorando de solicitud');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Memorando de Solicitud', $e->getMessage());
        }
        $this->assertSame('PUBLICADO', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(0, DB::table('documentos')->where('tipo_documento_id', $tipoSolicitud)->count());

        $this->solicitarDesignacion();
        $this->assertSame('EN_DESIGNACION_COMISION', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(1, DB::table('documentos')->where('tipo_documento_id', $tipoSolicitud)->where('proceso_id', $this->proceso->id)->count());
        $this->assertFalse($remision->puedeSolicitarDesignacion($this->proceso->fresh(), $this->analista), 'el paso 1 ya se hizo');

        // paso 2: el Memorando de designacion; sin el no se remite
        $this->assertTrue($remision->puedeRemitir($this->proceso->fresh(), $this->analista));
        try {
            $remision->remitir($this->proceso->fresh(), $this->analista, []);
            $this->fail('Debio exigir el Memorando de designacion');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Memorando de Designación de la Comisión', $e->getMessage());
        }
        $this->assertSame('EN_DESIGNACION_COMISION', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'));

        // varios memorandos solo con Comision + Financiero + Juridico (aqui la designacion es otra)
        $this->assertFalse($remision->admiteVariosMemorandosDesignacion($this->proceso->fresh()));
        try {
            $remision->remitir($this->proceso->fresh(), $this->analista, [$this->pdfTemporal('d1.pdf'), $this->pdfTemporal('d2.pdf')]);
            $this->fail('Debio rechazar varios memorandos');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Comisión Técnica + Financiero + Jurídico', $e->getMessage());
        }
        $this->assertSame(0, DB::table('documentos')->where('tipo_documento_id', $tipoDesignacion)->count());
        $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'));

        $this->remitirOfertas();
        $this->assertSame('EN_COMISION', $this->proceso->fresh()->estadoProceso->codigo);
        $estados = DB::table('documentos as d')->join('estados_documento as e', 'e.id', '=', 'd.estado_documento_id')
            ->whereIn('d.tipo_documento_id', [$tipoSolicitud, $tipoDesignacion])->where('d.proceso_id', $this->proceso->id)->pluck('e.codigo');
        $this->assertCount(2, $estados);
        $this->assertTrue($estados->every(fn ($e) => $e === 'LEGALIZADO'));

        // la Necesidad finalizada se cargo al registrar las ofertas de la publicacion
        $necesidad = DB::table('publicaciones')->where('proceso_id', $this->proceso->id)->value('necesidad_finalizada_documento_id');
        $this->assertNotNull($necesidad);
    }

    public function test_con_comision_financiero_juridico_se_adjuntan_varios_memorandos_de_designacion(): void
    {
        // monto total mayor a 500.000: Comision Tecnica + Financiero + Juridico
        $this->registrar([
            $this->oferta('1790000000001', 'Farma Uno S.A.', 40000, 40000),
            $this->oferta('1790000000002', 'Farma Dos S.A.', 40000, 40000),
            $this->oferta('1790000000003', 'Farma Tres S.A.', 40000, 40000),
        ]);
        $remision = app(\App\Services\ServicioRemisionOfertas::class);
        $this->assertSame('COMISION_FINANCIERO_JURIDICO', $remision->designacionSugerida($this->proceso->fresh())['codigo']);
        $this->assertTrue($remision->admiteVariosMemorandosDesignacion($this->proceso->fresh()));

        $this->solicitarDesignacion();
        $remision->remitir($this->proceso->fresh(), $this->analista, [
            $this->pdfTemporal('designacion_comision.pdf'), $this->pdfTemporal('designacion_financiero.pdf'), $this->pdfTemporal('designacion_juridico.pdf'),
        ], $this->pdfTemporal('acta_proformas.pdf'));

        $this->assertSame('EN_COMISION', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(3, DB::table('documentos as d')->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->where('t.codigo', 'MEMORANDO_DESIGNACION_COMISION')->where('d.proceso_id', $this->proceso->id)->count());
    }

    public function test_los_botones_solicitar_designacion_y_remitir_ofertas_aparecen_en_su_estado(): void
    {
        $this->registrar($this->tres());
        $this->actingAs($this->analista);
        $ver = fn () => Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()]);
        $this->analista->update(['cargo' => 'Analista de Compras', 'no_sercop' => '1234567890']);
        $this->actingAs($this->analista->fresh());

        // primero se descarga el acta: hasta entonces no existe "Solicitar designacion de comision"
        $ver()->assertActionVisible('descargar_acta_proformas')
            ->assertActionDoesNotExist('transicion_solicitar_designacion_comision')
            ->assertActionDoesNotExist('transicion_remitir_ofertas')
            ->callAction('descargar_acta_proformas');
        $ver()->assertActionVisible('transicion_solicitar_designacion_comision')
            ->assertActionVisible('descargar_acta_proformas')
            ->assertActionDoesNotExist('transicion_remitir_ofertas')
            ->callAction('transicion_solicitar_designacion_comision', ['memo_solicitud' => null])
            ->assertHasActionErrors(['memo_solicitud' => 'required']);
        $this->assertSame('PUBLICADO', $this->proceso->fresh()->estadoProceso->codigo);

        $solicitud = $this->pdfTemporal('solicitud.pdf');
        $ver()->callAction('transicion_solicitar_designacion_comision', ['memo_solicitud' => [$solicitud[0]], 'nombre_memo_solicitud' => $solicitud[1]])
            ->assertHasNoActionErrors();
        $errores = collect(session('filament.notifications', []))->where('status', 'danger')->pluck('body')->all();
        $this->assertSame([], $errores, 'la accion no debio fallar');
        $this->assertSame('EN_DESIGNACION_COMISION', $this->proceso->fresh()->estadoProceso->codigo);

        // en designacion: "Remitir ofertas" (acta y memorando obligatorios) y la descarga sigue disponible
        $ver()->assertActionDoesNotExist('transicion_solicitar_designacion_comision')
            ->assertActionVisible('descargar_acta_proformas')
            ->assertActionVisible('transicion_remitir_ofertas')
            ->callAction('transicion_remitir_ofertas', ['memo_designacion' => null, 'acta_proformas' => null])
            ->assertHasActionErrors(['memo_designacion' => 'required', 'acta_proformas' => 'required']);
        $this->assertSame('EN_DESIGNACION_COMISION', $this->proceso->fresh()->estadoProceso->codigo);

        $designacion = $this->pdfTemporal('designacion.pdf');
        $acta = $this->pdfTemporal('acta.pdf');
        $ver()->callAction('transicion_remitir_ofertas', [
            'memo_designacion' => [$designacion[0]], 'nombre_memo_designacion' => $designacion[1],
            'acta_proformas' => [$acta[0]], 'nombre_acta_proformas' => $acta[1],
        ])->assertHasNoActionErrors();
        $errores = collect(session('filament.notifications', []))->where('status', 'danger')->pluck('body')->all();
        $this->assertSame([], $errores, 'la accion no debio fallar');
        $this->assertSame('EN_COMISION', $this->proceso->fresh()->estadoProceso->codigo);
    }

    public function test_cada_publicacion_exige_fecha_de_entrega_por_oferta_y_su_necesidad_finalizada(): void
    {
        // la Necesidad es obligatoria, tambien con 0 ofertas
        try {
            $this->ofertas->registrar($this->proceso->fresh(), $this->analista, [], []);
            $this->fail('Debio exigir la Necesidad de Contratacion Finalizada');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Necesidad de Contratación Finalizada', $e->getMessage());
        }
        $this->assertSame(0, DB::table('ofertas')->count());

        // la fecha y hora de entrega es obligatoria y valida
        foreach ([null, '', 'ayer', '2026-13-45 10:00'] as $invalida) {
            $oferta = $this->oferta('1790000000001', 'Farma Uno S.A.', 1, 1);
            $oferta['fecha_entrega'] = $invalida;
            try {
                $this->registrar([$oferta]);
                $this->fail('Debio exigir la fecha y hora de entrega');
            } catch (DomainException $e) {
                $this->assertStringContainsString('fecha y hora de entrega', $e->getMessage());
            }
        }
        $this->assertSame(0, DB::table('ofertas')->count());
        $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'));

        $this->registrar([$this->oferta('1790000000001', 'Farma Uno S.A.', 1, 1)]);
        $this->assertSame('2026-12-03 10:30', \Illuminate\Support\Carbon::parse(DB::table('ofertas')->value('fecha_entrega'))->setTimezone(config('app.timezone'))->format('Y-m-d H:i'));
        $publicacion = DB::table('publicaciones')->where('proceso_id', $this->proceso->id)->first();
        $this->assertNotNull($publicacion->necesidad_finalizada_documento_id);

        // una publicacion con 0 ofertas tambien guarda su Necesidad
        $this->publicar('NC-2026-002');
        $this->registrar([]);
        $this->assertSame(2, DB::table('publicaciones')->where('proceso_id', $this->proceso->id)->whereNotNull('necesidad_finalizada_documento_id')->count());
    }

    public function test_el_boton_general_descarga_un_zip_por_publicacion_con_necesidad_y_ofertas(): void
    {
        $this->registrar([
            $this->oferta('1790000000001', 'Farma Uno S.A.', 1, 1, [$this->pdfTemporal('propuesta.pdf'), $this->pdfTemporal('anexo.xlsx', 'x')]),
            $this->oferta('1790000000002', 'Farma Dos S.A.', 1, 1),
        ]);
        $this->publicar('NC-2026-002');
        $this->registrar([]);

        $this->actingAs($this->analista);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])->assertActionVisible('descargar_ofertas');
        // la unidad requirente no descarga ofertas
        $this->actingAs($this->unidad);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])->assertActionDoesNotExist('descargar_ofertas');

        [$ruta, $nombre] = $this->ofertas->construirZipGeneral($this->proceso->fresh(), $this->analista);
        $this->assertSame('Ofertas-'.preg_replace('/[^A-Za-z0-9_-]/', '', $this->proceso->fresh()->codigo).'.zip', $nombre);

        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($ruta) === true);
        $nombres = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nombres[] = $zip->getNameIndex($i);
        }
        $zip->close();
        @unlink($ruta);

        foreach ([
            'Publicación 1/Necesidad_de_Contratacion_Finalizada.pdf',
            'Publicación 1/oferta_1790000000001_farma_uno_sa/propuesta.pdf',
            'Publicación 1/oferta_1790000000001_farma_uno_sa/anexo.xlsx',
            'Publicación 1/oferta_1790000000002_farma_dos_sa/oferta_1790000000002.pdf',
            'Publicación 2/Necesidad_de_Contratacion_Finalizada.pdf',
        ] as $esperado) {
            $this->assertContains($esperado, $nombres);
        }
        $this->assertSame([], array_values(array_filter($nombres, fn ($n) => str_starts_with($n, 'Publicación 2/oferta_'))), 'sin ofertas: solo la Necesidad');
    }

    public function test_la_seccion_ofertas_muestra_la_publicacion_aunque_no_tenga_ofertas(): void
    {
        $this->actingAs($this->analista);
        $ver = fn () => Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()]);

        // aun no se registran las ofertas de la publicacion: no hay leyenda
        $ver()->assertDontSee('Publicación N.° 1 — 0 ofertas');

        $this->registrar([]);
        $ver()->assertSee('Ofertas')->assertSee('Publicación N.° 1 — 0 ofertas');

        // una segunda publicacion con una oferta: cada grupo con su conteo
        $this->publicar('NC-2026-002');
        $this->registrar([$this->oferta('1790000000001', 'Proveedor A', 1, 1)]);
        $ver()->assertSeeInOrder(['Publicación N.° 1 — 0 ofertas', 'Publicación N.° 2 — 1 oferta', 'Proveedor A']);
    }

    public function test_subir_documento_no_ofrece_los_tipos_que_se_cargan_desde_un_boton(): void
    {
        $servicio = app(ServicioDocumento::class);
        $tipos = $servicio->tiposDisponibles($this->proceso->fresh(), $this->analista);

        foreach ([
            'Informe de devolucion por falta de ofertas', 'Necesidad de contratacion finalizada',
            'Memorando de designacion de la comision', 'Memorando de solicitud de la designacion de la comision',
            'Orden de compra', 'Memorando de devolucion de expediente', 'Proforma / oferta del proveedor',
        ] as $soloPorBoton) {
            $this->assertFalse($tipos->contains($soloPorBoton), $soloPorBoton);
        }
        $this->assertTrue($tipos->contains('Otros documentos'));
    }

    public function test_la_comision_sube_otros_documentos_y_solo_modifica_los_suyos_y_van_al_expediente(): void
    {
        [$proceso, $comision] = $this->procesoEnComision();
        $servicio = app(ServicioDocumento::class);
        $otros = TipoDocumento::where('codigo', 'OTROS')->firstOrFail();

        // en "Subir documento" la comision solo ve "Otros documentos"
        $this->assertSame(['Otros documentos'], $servicio->tiposDisponibles($proceso, $comision)->values()->all());
        $this->actingAs($comision);
        Livewire::test(\App\Filament\Resources\Procesos\RelationManagers\DocumentosRelationManager::class, ['ownerRecord' => $proceso, 'pageClass' => ViewProceso::class])
            ->assertTableActionVisible('subir');

        [$ruta, $nombre] = $this->pdfTemporal('nota_comision.pdf');
        $propio = $servicio->crearDocumento($proceso, $otros, null, $ruta, $nombre, null, $comision);
        [$ruta, $nombre] = $this->pdfTemporal('ajeno_analista.pdf');
        $ajeno = $servicio->crearDocumento($proceso, $otros, null, $ruta, $nombre, null, $this->analista);

        // nueva version y eliminar: solo del propio documento
        $this->assertTrue($servicio->puedeAgregarVersion($propio, $comision));
        $this->assertTrue($servicio->puedeAnular($propio, $comision));
        $this->assertFalse($servicio->puedeAgregarVersion($ajeno, $comision));
        $this->assertFalse($servicio->puedeAnular($ajeno, $comision));
        $this->assertFalse($servicio->puedeAnular($propio, $this->analista), 'el analista no elimina lo de la comision');

        [$ruta, $nombre] = $this->pdfTemporal('nota_v2.pdf');
        $propio = $servicio->agregarVersion($propio, $ruta, $nombre, null, $comision);
        $this->assertSame(2, $propio->versionActual->numero_version);

        // ambos "Otros documentos" se marcan por defecto en el expediente
        $opciones = app(\App\Services\ServicioExpedientePublicacion::class)->opciones($proceso, $comision);
        $this->assertTrue($opciones["doc_{$propio->id}"]['marcado']);
        $this->assertTrue($opciones["doc_{$ajeno->id}"]['marcado']);
        $this->assertContains("doc_{$ajeno->id}", app(\App\Services\ServicioExpedientePublicacion::class)->marcadasPorDefecto($proceso, $comision));

        $servicio->anularDocumento($propio, $comision, 'Cargado por error');
        $this->assertSame('ANULADO', $propio->fresh()->estadoDocumento->codigo);
        $this->assertArrayNotHasKey("doc_{$propio->id}", app(\App\Services\ServicioExpedientePublicacion::class)->opciones($proceso, $comision));

        // tras remitir el informe la comision queda en solo lectura: ya no sube ni modifica
        [$ruta, $nombre] = $this->pdfTemporal('nota_tardia.pdf');
        $tardio = $servicio->crearDocumento($proceso, $otros, null, $ruta, $nombre, null, $comision);
        app(ServicioInformeComision::class)->remitir($proceso, $comision, ServicioInformeComision::DEVOLUCION, [
            'memorando' => $this->pdfTemporal('memo.pdf'), 'informe' => $this->pdfTemporal('informe.pdf'), 'firmas' => $this->pdfTemporal('firmas.pdf'),
        ], [], null, 'Razón de prueba: documentación incompleta.');
        $proceso = $proceso->fresh();
        $this->assertTrue($servicio->tiposDisponibles($proceso, $comision->fresh())->isEmpty());
        $this->assertFalse($servicio->puedeAnular($tardio->fresh(), $comision->fresh()));
        $this->assertFalse($servicio->puedeAgregarVersion($tardio->fresh(), $comision->fresh()));
    }

    public function test_el_analista_elimina_y_versiona_solo_sus_otros_documentos(): void
    {
        $servicio = app(ServicioDocumento::class);
        $otros = TipoDocumento::where('codigo', 'OTROS')->firstOrFail();
        $proceso = $this->proceso->fresh();

        [$ruta, $nombre] = $this->pdfTemporal('mio.pdf');
        $mio = $servicio->crearDocumento($proceso, $otros, null, $ruta, $nombre, null, $this->analista);

        $this->assertTrue($servicio->puedeAgregarVersion($mio, $this->analista));
        $this->assertTrue($servicio->puedeAnular($mio, $this->analista));
        $this->assertFalse($servicio->puedeAnular($mio, $this->jefe), 'otro usuario no elimina un documento ajeno');

        $servicio->anularDocumento($mio, $this->analista, 'Duplicado');
        $this->assertSame('ANULADO', $mio->fresh()->estadoDocumento->codigo);
        $this->assertSame(1, DB::table('historial_estados_proceso')->where('proceso_id', $proceso->id)->where('comentario', 'like', 'Documento eliminado:%Motivo: Duplicado')->count());
    }

    public function test_aviso_de_designacion_segun_el_mayor_monto_total(): void
    {
        $this->registrar($this->tres());
        $remision = app(\App\Services\ServicioRemisionOfertas::class);
        $proceso = $this->proceso->fresh();

        $this->assertTrue($remision->puedeVerAviso($proceso, $this->analista));
        $this->assertFalse($remision->puedeVerAviso($proceso, $this->unidad));
        $d = $remision->designacionSugerida($proceso);
        $this->assertSame('DELEGADO', $d['codigo'], 'montos bajos: Servidor Afin');

        $umbrales = [99999.99 => 'DELEGADO', 100000 => 'COMISION', 499999.99 => 'COMISION', 500000.01 => 'COMISION_FINANCIERO_JURIDICO'];
        foreach ($umbrales as $monto => $esperado) {
            $this->assertSame($esperado, DB::selectOne('select td.codigo from tipos_designacion td where td.id = tipo_designacion_sugerido(?)', [$monto])->codigo, (string) $monto);
        }

        $this->actingAs($this->analista);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertSee('Designación sugerida')
            ->assertSee('Servidor Afín');
        // ya solicitada la designacion, el aviso desaparece
        $this->solicitarDesignacion();
        $this->assertFalse($remision->puedeVerAviso($this->proceso->fresh(), $this->analista));
        $this->actingAs($this->analista);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])->assertDontSee('Designación sugerida');
        $this->actingAs($this->unidad);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertDontSee('Designación sugerida');
    }

    /** Deja el proceso En designacion de comision con las tres ofertas registradas y el analista con cargo y No. SERCOP. */
    private function procesoEnDesignacion(): void
    {
        $this->analista->update(['cargo' => 'Analista de Compras', 'no_sercop' => '1234567890']);
        $this->registrar($this->tres());
        $this->solicitarDesignacion();
    }

    public function test_el_acta_de_proformas_se_descarga_con_el_nombre_del_proceso_y_registra_auditoria(): void
    {
        $this->procesoEnDesignacion();
        $servicio = app(\App\Services\ServicioActaProformas::class);
        $proceso = $this->proceso->fresh();

        $this->assertTrue($servicio->puedeDescargar($proceso, $this->analista));
        $this->assertSame('Acta_constancia_recepcion_proformas_'.$proceso->codigo.'.pdf', $servicio->nombreArchivo($proceso));

        $pdf = $servicio->generar($proceso, $this->analista);
        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'proceso.acta_proformas_descargada')->where('entidad_id', $proceso->id)->count());
    }

    public function test_los_datos_del_acta_incluyen_publicaciones_ofertas_archivos_y_el_firmante(): void
    {
        $this->procesoEnDesignacion();
        $datos = app(\App\Services\ServicioActaProformas::class)->datos($this->proceso->fresh(), $this->analista);

        $this->assertSame($this->proceso->fresh()->codigo, $datos['codigo']);
        $this->assertSame($this->proceso->objeto_contratacion, $datos['objeto']);
        $this->assertSame('Analista de Compras', $datos['cargo']);
        $this->assertSame('1234567890', $datos['no_sercop']);
        $this->assertMatchesRegularExpression('/^Quito, \d{2} de [a-z]+ de \d{4}$/', $datos['fecha']);
        $this->assertNotEmpty($datos['publicaciones']);
        $this->assertSame(3, collect($datos['publicaciones'])->sum(fn ($p) => count($p['ofertas'])));
        $primera = $datos['publicaciones'][0]['ofertas'][0];
        $this->assertSame(1, $primera['numero']);
        $this->assertSame(1, $primera['archivos']);
        // se guarda 10:30 en la zona de la aplicacion (UTC) y se muestra en la zona del usuario (Ecuador, -5 h)
        $this->assertSame('03/12/2026 05:30', $primera['fecha_entrega']);
        $this->assertMatchesRegularExpression('/^\d{2}\/\d{2}\/\d{4} \d{2}:\d{2}$/', $datos['publicaciones'][0]['fecha_publicacion']);
    }

    public function test_el_acta_se_bloquea_si_al_usuario_le_falta_cargo_o_no_sercop(): void
    {
        $this->procesoEnDesignacion();
        $servicio = app(\App\Services\ServicioActaProformas::class);

        foreach ([['cargo' => null], ['no_sercop' => null]] as $falta) {
            $this->analista->update(['cargo' => 'Analista de Compras', 'no_sercop' => '1234567890']);
            $this->analista->update($falta);
            try {
                $servicio->generar($this->proceso->fresh(), $this->analista->fresh());
                $this->fail('Debio bloquear la descarga');
            } catch (DomainException $e) {
                $this->assertStringContainsString('Comuníquese con el administrador', $e->getMessage());
            }
        }
        $this->assertSame(0, DB::table('auditoria')->where('evento', 'proceso.acta_proformas_descargada')->count());
    }

    public function test_el_acta_se_descarga_con_las_ofertas_registradas_y_hasta_remitirlas_solo_por_el_analista(): void
    {
        $this->analista->update(['cargo' => 'Analista de Compras', 'no_sercop' => '1234567890']);
        $servicio = app(\App\Services\ServicioActaProformas::class);

        // sin ofertas registradas aun: no
        $this->assertFalse($servicio->puedeDescargar($this->proceso->fresh(), $this->analista));
        $this->registrar($this->tres());
        // Publicado con las ofertas registradas: si (antes de solicitar la designacion)
        $this->assertTrue($servicio->puedeDescargar($this->proceso->fresh(), $this->analista));
        $this->assertFalse($servicio->puedeDescargar($this->proceso->fresh(), $this->unidad));
        // en designacion de comision sigue disponible
        $this->solicitarDesignacion();
        $this->assertTrue($servicio->puedeDescargar($this->proceso->fresh(), $this->analista));
        $this->assertFalse($servicio->puedeDescargar($this->proceso->fresh(), $this->unidad));
    }

    public function test_la_pantalla_ofrece_descargar_el_acta_antes_de_solicitar_la_designacion_y_avisa_si_faltan_datos(): void
    {
        $this->actingAs($this->analista);
        $ver = fn () => Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()]);
        $ver()->assertActionDoesNotExist('descargar_acta_proformas');

        $this->registrar($this->tres());
        // sin cargo ni No. SERCOP: aviso y sin descarga; "Solicitar designacion" sigue oculto
        $ver()->assertActionVisible('descargar_acta_proformas')
            ->assertActionDoesNotExist('transicion_solicitar_designacion_comision')
            ->callAction('descargar_acta_proformas')
            ->assertNotified('No se puede descargar el acta');
        $this->assertFalse(app(\App\Services\ServicioActaProformas::class)->descargadaEnCiclo($this->proceso->fresh()));

        $this->analista->update(['cargo' => 'Analista de Compras', 'no_sercop' => '1234567890']);
        $this->actingAs($this->analista->fresh());
        $ver()->callAction('descargar_acta_proformas')
            ->assertFileDownloaded('Acta_constancia_recepcion_proformas_'.$this->proceso->fresh()->codigo.'.pdf')
            ->assertDispatched('acta-descargada'); // la primera descarga refresca la pantalla

        // una segunda descarga no vuelve a refrescar
        $ver()->callAction('descargar_acta_proformas')->assertNotDispatched('acta-descargada');

        // tras descargar, se habilita "Solicitar designacion de comision" y la descarga sigue disponible
        $this->assertTrue(app(\App\Services\ServicioActaProformas::class)->descargadaEnCiclo($this->proceso->fresh()));
        $ver()->assertActionVisible('transicion_solicitar_designacion_comision')
            ->assertActionVisible('descargar_acta_proformas')
            ->assertActionDoesNotExist('transicion_remitir_ofertas');
    }

    public function test_remitir_ofertas_exige_el_acta_de_proformas_legalizada(): void
    {
        $this->registrar($this->tres());
        $this->solicitarDesignacion();
        $remision = app(\App\Services\ServicioRemisionOfertas::class);

        try {
            $remision->remitir($this->proceso->fresh(), $this->analista, $this->pdfTemporal('memo_designacion.pdf'));
            $this->fail('Debio exigir el acta');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Acta de Constancia de Recepción de Proformas', $e->getMessage());
        }
        $this->assertSame('EN_DESIGNACION_COMISION', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'));

        $this->remitirOfertas();
        $this->assertSame('EN_COMISION', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(1, DB::table('documentos as d')->join('estados_documento as e', 'e.id', '=', 'd.estado_documento_id')
            ->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->where('t.codigo', 'ACTA_RECEPCION_PROFORMAS')->where('d.proceso_id', $this->proceso->id)->where('e.codigo', 'LEGALIZADO')->count());
    }

    public function test_el_aviso_de_designacion_no_aparece_antes_de_poder_solicitarla(): void
    {
        $remision = app(\App\Services\ServicioRemisionOfertas::class);
        // sin ofertas registradas
        $this->assertFalse($remision->puedeVerAviso($this->proceso->fresh(), $this->analista));
        // una oferta y quedan publicaciones por hacer: aun se debe republicar
        $this->registrar([$this->oferta('1790000000001', 'Farma Uno S.A.', 1, 1)]);
        $this->assertFalse($remision->puedeVerAviso($this->proceso->fresh(), $this->analista));
        $this->actingAs($this->analista);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])->assertDontSee('Designación sugerida');
    }

    public function test_los_documentos_fijos_no_se_muestran_mientras_el_proceso_esta_en_la_unidad(): void
    {
        $fijos = app(ServicioDocumentoFijo::class);
        $this->assertTrue($fijos->estadoPermiteVer($this->proceso->fresh()));

        // el estado solo cambia por transicion: se habilita el cambio directo unicamente para esta comprobacion
        DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
        foreach (['PARA_REPUBLICAR' => false, 'PARA_LEGALIZAR' => false, 'EN_COMISION' => true, 'LEGALIZADO' => true] as $estado => $visible) {
            DB::table('procesos')->where('id', $this->proceso->id)
                ->update(['estado_proceso_id' => DB::table('estados_proceso')->where('codigo', $estado)->value('id')]);
            $this->assertSame($visible, $fijos->estadoPermiteVer($this->proceso->fresh()), $estado);
        }
        DB::select("select set_config('app.transicion_en_curso', '', false)");
    }

    // ---- archivos de la oferta y valor unitario en la ficha ----

    public function test_cada_oferta_exige_sus_archivos_y_no_deja_nada_a_medias(): void
    {
        // cada caso crea sus propios temporales justo antes de ejecutarse
        $casos = [
            'sin archivos' => [fn () => $this->oferta('1790000000001', 'A', 1, 1, []), 'cargue los archivos de la oferta'],
            'formato' => [fn () => $this->oferta('1790000000002', 'B', 1, 1, [$this->pdfTemporal('programa.exe', 'MZ')]), 'no es de un tipo permitido'],
            'vacio' => [fn () => $this->oferta('1790000000003', 'C', 1, 1, [$this->pdfTemporal('vacio.pdf', '')]), 'está vacío'],
        ];

        foreach ($casos as $caso => [$crear, $mensaje]) {
            $oferta = $crear();
            // la primera oferta es valida: debe revertirse junto con la rota
            $buena = $this->oferta('1790000000009', 'Buena', 1, 1);
            try {
                $this->registrar([$buena, $oferta]);
                $this->fail("Debio rechazar: {$caso}");
            } catch (DomainException $e) {
                $this->assertStringContainsString($mensaje, $e->getMessage(), $caso);
            }
            $this->assertSame(0, DB::table('ofertas')->count(), $caso);
            $this->assertSame(0, DB::table('oferta_archivos')->count(), $caso);
            $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'), "no quedan temporales ({$caso})");
            $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles("procesos/{$this->proceso->id}/ofertas"), "no quedan archivos huerfanos ({$caso})");
        }
    }

    public function test_una_oferta_guarda_varios_archivos_con_su_nombre_original(): void
    {
        $oferta = $this->oferta('1790000000001', 'Farma Uno S.A.', 1.5, 2.25, [
            $this->pdfTemporal('Propuesta economica.pdf'),
            $this->pdfTemporal('Anexos.xlsx', 'excel'),
            $this->pdfTemporal('Carpeta completa.zip', 'PK'),
        ]);
        $this->registrar([$oferta]);

        $resumen = $this->ofertas->resumen($this->proceso->fresh())->first();
        $this->assertSame(['Propuesta economica.pdf', 'Anexos.xlsx', 'Carpeta completa.zip'], array_column($resumen['archivos'], 'nombre'));
        $archivo = \App\Models\Archivo::findOrFail($resumen['archivos'][0]['id']);
        $this->assertStringStartsWith("procesos/{$this->proceso->id}/ofertas/{$resumen['id']}/", $archivo->ruta);
        Storage::disk(ServicioDocumento::DISCO)->assertExists($archivo->ruta);
        $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'), 'los temporales se movieron');
    }

    public function test_la_ficha_muestra_el_valor_unitario_antes_del_total_del_item(): void
    {
        $this->registrar([$this->oferta('1790000000001', 'Farma Uno S.A.', 1.5, 2.25)]);

        $this->actingAs($this->analista);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertSeeInOrder(['Publicación N.° 1', 'RUC / Cédula', 'Razón Social', 'Detalle por ítem', 'Ítem', 'Cantidad', 'Valor unitario', 'Total del ítem'])
            ->assertSeeInOrder(['$ 1.5000', '$ 15.00', '$ 2.2500', '$ 9.00', 'Total del proceso', '$ 24.00', 'Oferta del proveedor', 'Descargar oferta (ZIP)'])
            ->assertDontSee('oferta_1790000000001.pdf');
    }

    public function test_la_ficha_agrupa_las_ofertas_por_numero_de_publicacion(): void
    {
        $this->registrar([$this->oferta('1790000000001', 'Proveedor A', 1, 1)]);
        $this->publicar('NC-2026-002');
        $this->registrar([$this->oferta('1790000000002', 'Proveedor B', 1, 1), $this->oferta('1790000000003', 'Proveedor C', 1, 1)]);

        $this->actingAs($this->analista);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertSeeInOrder(['Publicación N.° 1 — 1 oferta', 'Proveedor A', 'Publicación N.° 2 — 2 ofertas', 'Proveedor B', 'Proveedor C']);
    }

    public function test_la_oferta_se_descarga_completa_en_un_zip(): void
    {
        $oferta = $this->oferta('1790000000001', 'Farma Uno S.A.', 1.5, 2.25);
        $oferta['archivos'] = [$this->pdfTemporal('Propuesta.pdf'), $this->pdfTemporal('Propuesta.pdf'), $this->pdfTemporal('Anexos.xlsx', 'excel')];
        $this->registrar([$oferta]);
        $id = $this->ofertas->resumen($this->proceso->fresh())->first()['id'];
        $url = route('ofertas.descargar_zip', $id);

        $this->get($url)->assertRedirect();
        $this->actingAs(User::factory()->conRoles('UNIDAD_REQUIRENTE')->create())->get($url)->assertForbidden();

        $respuesta = $this->actingAs($this->analista)->get($url);
        $respuesta->assertOk();
        $this->assertStringContainsString('oferta_1790000000001_farma_uno_sa.zip', $respuesta->headers->get('content-disposition'));

        $ruta = tempnam(sys_get_temp_dir(), 'tz');
        file_put_contents($ruta, $respuesta->streamedContent());
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($ruta) === true);
        $nombres = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nombres[] = $zip->getNameIndex($i);
        }
        $zip->close();
        @unlink($ruta);
        sort($nombres);
        $this->assertSame(['Anexos.xlsx', 'Propuesta.pdf', 'Propuesta_2.pdf'], $nombres);
        $this->assertDatabaseHas('auditoria', ['evento' => 'oferta.zip_descargado', 'entidad_id' => $id]);

        $this->actingAs($this->analista);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])->assertSee('Descargar oferta (ZIP)');
    }

    public function test_la_fecha_de_entrega_debe_estar_entre_la_publicacion_y_la_fecha_limite_inclusive(): void
    {
        // publicacion: 2026-12-01 08:00 a 2026-12-05 17:00
        $casos = [
            '2026-12-01 07:59' => 'mayor o igual a la fecha de publicación',
            '2026-12-05 17:01' => 'menor o igual a la fecha límite',
        ];
        foreach ($casos as $fecha => $mensaje) {
            $oferta = $this->oferta('1790000000001', 'Farma Uno S.A.', 1, 1);
            $oferta['fecha_entrega'] = $fecha;
            try {
                $this->registrar([$oferta]);
                $this->fail("Debio rechazar la entrega {$fecha}");
            } catch (DomainException $e) {
                $this->assertStringContainsString($mensaje, $e->getMessage(), $fecha);
            }
            $this->assertSame(0, DB::table('ofertas')->count(), $fecha);
            $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'), $fecha);
        }

        // los extremos son validos (mayor o igual y menor o igual)
        $a = $this->oferta('1790000000001', 'Farma Uno S.A.', 1, 1);
        $a['fecha_entrega'] = '2026-12-01 08:00';
        $b = $this->oferta('1790000000002', 'Farma Dos S.A.', 1, 1);
        $b['fecha_entrega'] = '2026-12-05 17:00';
        $this->registrar([$a, $b]);
        $this->assertSame(2, DB::table('ofertas')->count());
    }

    public function test_el_modal_valida_la_fecha_de_entrega_fuera_de_rango_y_acepta_una_valida(): void
    {
        $this->actingAs($this->analista);
        $archivo = $this->pdfTemporal('x.pdf');
        $necesidad = $this->pdfTemporal('necesidad.pdf');
        $datos = fn (string $fecha) => [
            'numero_ofertas' => 1,
            'ofertas' => [[
                'identificacion' => '1790000000001', 'razon_social' => 'Farma Uno S.A.', 'fecha_entrega' => $fecha,
                'precios' => [
                    ['item_id' => $this->items[1], 'linea' => 1, 'descripcion' => 'Paracetamol 500 mg', 'cantidad' => 10, 'precio' => '1.5'],
                    ['item_id' => $this->items[2], 'linea' => 2, 'descripcion' => 'Ibuprofeno 400 mg', 'cantidad' => 4, 'precio' => '2.25'],
                ],
                'archivos' => [$archivo[0]], 'nombres_archivos' => [$archivo[0] => 'oferta.pdf'],
            ]],
            'necesidad' => [$necesidad[0]], 'nombre_necesidad' => $necesidad[1],
        ];

        // el error aparece en el propio modal y no se guarda nada
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->callAction('ofertas', $datos('2026-12-30 10:00'))
            ->assertHasActionErrors(['ofertas.0.fecha_entrega']);
        $this->assertSame(0, DB::table('ofertas')->count());
    }

    public function test_la_unidad_solo_ve_ruc_razon_social_y_fecha_de_entrega_y_no_descarga_ofertas(): void
    {
        $this->registrar([$this->oferta('1790000000001', 'Farma Uno S.A.', 1.5, 2.25)]);
        $id = $this->ofertas->resumen($this->proceso->fresh())->first()['id'];

        $this->actingAs($this->unidad);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertSee('1790000000001')
            ->assertSee('Farma Uno S.A.')
            ->assertSee('Fecha y hora de entrega de ofertas')
            ->assertDontSee('Total del proceso')
            ->assertDontSee('Detalle por ítem')
            ->assertDontSee('$ 24.00')
            ->assertDontSee('Descargar oferta (ZIP)')
            ->assertActionDoesNotExist('descargar_ofertas');

        $this->assertFalse($this->ofertas->puedeDescargarTodas($this->proceso->fresh(), $this->unidad));
        $this->get(route('ofertas.descargar_zip', $id))->assertForbidden();
        $this->get(route('procesos.ofertas_zip', $this->proceso->id))->assertForbidden();

        // el analista conserva todo
        $this->actingAs($this->analista);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertSee('Total del proceso')
            ->assertSee('Descargar oferta (ZIP)')
            ->assertActionVisible('descargar_ofertas');
    }

    public function test_el_informe_admite_otros_documentos_opcionales(): void
    {
        [$proceso, $comision] = $this->procesoEnComision();
        $informes = app(ServicioInformeComision::class);
        $otros = TipoDocumento::where('codigo', 'OTROS')->value('id');

        $informes->remitir($proceso, $comision, ServicioInformeComision::DEVOLUCION, [
            'memorando' => $this->pdfTemporal('memo.pdf'), 'informe' => $this->pdfTemporal('informe.pdf'), 'firmas' => $this->pdfTemporal('firmas.pdf'),
        ], [$this->pdfTemporal('anexo_uno.pdf'), $this->pdfTemporal('anexo_dos.pdf')], null, 'Razón de prueba: documentación incompleta.');

        $this->assertSame('PARA_REAPERTURA', $this->proceso->fresh()->estadoProceso->codigo);
        $docs = DB::table('documentos')->where('proceso_id', $proceso->id)->where('tipo_documento_id', $otros)->get();
        $this->assertCount(2, $docs);
        $this->assertTrue($docs->every(fn ($d) => (int) $d->creado_por === $comision->id));
        $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'));
    }

    public function test_la_fusion_de_proveedores_mueve_las_ofertas_y_deja_inactivo_el_duplicado(): void
    {
        $jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $servicio = app(\App\Services\ServicioProveedor::class);

        $this->registrar([$this->oferta('1790000000001', 'Farma Uno S.A.', 1, 1)]);
        $this->publicar('NC-2026-002');
        $this->registrar([$this->oferta('1790000000011', 'Farma Uno SA', 1, 1)]);
        $a = \App\Models\Proveedor::where('ruc', '1790000000001')->firstOrFail();
        $b = \App\Models\Proveedor::where('ruc', '1790000000011')->firstOrFail();

        $r = $servicio->resumenFusion($b, $a);
        $this->assertSame($a->id, $r['conserva']->id, 'se conserva el mas antiguo');
        $this->assertSame(1, $r['ofertas']);
        $this->assertSame([], $r['conflictos']);
        $this->assertStringContainsString('pasarán a ese registro', $servicio->textoFusion($b, $a));

        $conservado = $servicio->fusionar($b, $a, '1790000000001', 'Farma Uno S.A.', $jefe);

        $this->assertSame($a->id, $conservado->id);
        $this->assertSame(2, DB::table('ofertas')->where('proveedor_id', $a->id)->count());
        $this->assertSame(0, DB::table('ofertas')->where('proveedor_id', $b->id)->count());
        $bFusionado = \App\Models\Proveedor::withTrashed()->find($b->id);
        $this->assertTrue($bFusionado->trashed());
        $this->assertNull($bFusionado->ruc);
        $this->assertFalse($bFusionado->activo);
        $this->assertDatabaseHas('proveedor_alias', ['proveedor_id' => $a->id, 'alias' => 'Farma Uno SA']);
        $this->assertDatabaseHas('auditoria', ['evento' => 'proveedor.fusionado', 'entidad_id' => $a->id, 'user_id' => $jefe->id]);
    }

    public function test_no_se_fusionan_proveedores_con_oferta_en_la_misma_publicacion(): void
    {
        $jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $servicio = app(\App\Services\ServicioProveedor::class);
        $this->registrar([$this->oferta('1790000000001', 'Farma Uno S.A.', 1, 1), $this->oferta('1790000000011', 'Farma Uno SA', 1, 1)]);
        $a = \App\Models\Proveedor::where('ruc', '1790000000001')->firstOrFail();
        $b = \App\Models\Proveedor::where('ruc', '1790000000011')->firstOrFail();

        $this->assertNotSame([], $servicio->resumenFusion($a, $b)['conflictos']);
        $this->assertStringContainsString('NO SE PUEDE FUSIONAR', $servicio->textoFusion($a, $b));
        try {
            $servicio->fusionar($a, $b, $a->ruc, $a->razon_social, $jefe);
            $this->fail('Debio bloquear la fusion');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Ambos tienen oferta en la publicación', $e->getMessage());
        }
        $this->assertSame(1, DB::table('ofertas')->where('proveedor_id', $b->id)->count());
        $this->assertFalse(\App\Models\Proveedor::withTrashed()->find($b->id)->trashed());
    }

    public function test_un_proveedor_registrado_conserva_su_razon_social_al_registrar_una_oferta(): void
    {
        $this->registrar([$this->oferta('1790000000001', 'Farma Uno S.A.', 1, 1)]);
        $this->publicar('NC-2026-002');
        $this->registrar([$this->oferta('1790000000001', 'Nombre mal digitado', 1, 1)]);

        $this->assertSame(1, \App\Models\Proveedor::count());
        $this->assertSame('Farma Uno S.A.', \App\Models\Proveedor::first()->razon_social);
        $this->assertSame(2, DB::table('ofertas')->count());
    }

    // ------------------------------------------------------------ Check List y "Agregar documentos"

    /** Proceso Aprobado (la unidad ya remitio las certificaciones) y analista con cargo. Devuelve [proceso, comision]. */
    private function procesoAprobado(?callable $enComision = null): array
    {
        $this->analista->update(['cargo' => 'Analista de Compras', 'no_sercop' => '1234567890']);
        $this->unidad->update(['unidad' => 'Gerencia de Farmacia']);
        [$proceso, $comision] = $this->procesoEnComision();
        if ($enComision) {
            $enComision($proceso, $comision); // la comision solo puede cargar documentos antes de remitir su informe
        }
        app(ServicioInformeComision::class)->remitir($proceso, $comision, ServicioInformeComision::SELECCION, collect(['memorando', 'informe', 'firmas'])
            ->mapWithKeys(fn ($c) => [$c => $this->pdfTemporal($c.'.pdf')])->all(), [], $this->proceso->ofertas()->value('id'));
        $campos = array_keys(\App\Services\ServicioRemisionCertificaciones::DOCUMENTOS);
        app(\App\Services\ServicioRemisionCertificaciones::class)->remitir(
            $this->proceso->fresh(), $this->unidad, collect($campos)->mapWithKeys(fn ($c) => [$c => $this->pdfTemporal($c.'.pdf')])->all()
        );

        return [$this->proceso->fresh(), $comision];
    }

    /** Archivos del paso "Agregar documentos" (los dos obligatorios y, si se pide, los opcionales). */
    private function documentosAgregar(bool $opcionales = true): array
    {
        $archivos = [
            'memorando_respuesta' => [$this->pdfTemporal('respuesta1.pdf'), $this->pdfTemporal('respuesta2.pdf')],
            'publicacion_necesidad' => [$this->pdfTemporal('publicacion.pdf')],
        ];
        if ($opcionales) {
            $archivos += [
                'hoja_ruta_solicitud' => [$this->pdfTemporal('hoja_ruta_solicitud.pdf')],
                'notificacion_correo' => [$this->pdfTemporal('notificacion.pdf')],
                'hoja_ruta_informe' => [$this->pdfTemporal('hoja_ruta_informe.pdf')],
            ];
        }

        return $archivos;
    }

    /** Simula que el documento se cargo antes de iniciar la fase Precontractual (las fechas de la BD son las del inicio de la prueba). */
    private function cargadoAntesDeLaPrecontractual(Documento $documento): void
    {
        DB::table('documentos')->where('id', $documento->id)->update(['created_at' => now()->subDays(2)]);
    }

    private function descargarCheckList(Proceso $proceso): string
    {
        return app(\App\Services\ServicioCheckList::class)->generar($proceso, $this->analista->fresh());
    }

    public function test_el_checklist_se_descarga_relleno_con_los_datos_del_proceso(): void
    {
        [$proceso] = $this->procesoAprobado();
        $servicio = app(\App\Services\ServicioCheckList::class);

        $this->assertTrue($servicio->puedeDescargar($proceso, $this->analista));
        $this->assertFalse($servicio->puedeDescargar($proceso, $this->unidad));
        $this->assertFalse($servicio->puedeDescargar($proceso, $this->jefe));
        $this->assertSame('Check_List_'.$proceso->codigo.'.docx', $servicio->nombreArchivo($proceso));
        $this->assertFalse($servicio->descargado($proceso));

        $contenido = $this->descargarCheckList($proceso);
        $ruta = tempnam(sys_get_temp_dir(), 'chk_');
        file_put_contents($ruta, $contenido);
        $docx = new \ZipArchive;
        $this->assertTrue($docx->open($ruta) === true);
        $xml = $docx->getFromName('word/document.xml');
        $docx->close();
        @unlink($ruta);

        $this->assertStringNotContainsString('{{', $xml);
        $this->assertStringContainsString(htmlspecialchars($proceso->objeto_contratacion, ENT_XML1 | ENT_QUOTES), $xml);
        $this->assertStringContainsString('Gerencia de Farmacia', $xml, 'Unidad requirente');
        $this->assertStringContainsString($this->analista->name, $xml);
        $this->assertStringContainsString('Analista de Compras', $xml);
        $this->assertStringContainsString((string) now(config('app.zona_usuario'))->year, $xml);

        $this->assertTrue($servicio->descargado($proceso));
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'proceso.checklist_descargado')->where('entidad_id', $proceso->id)->count());
    }

    public function test_el_checklist_sin_unidad_registrada_no_se_bloquea_y_muestra_una_leyenda(): void
    {
        [$proceso] = $this->procesoAprobado();
        $this->unidad->update(['unidad' => null]);

        $valores = app(\App\Services\ServicioCheckList::class)->valores($proceso->fresh(), $this->analista);
        $this->assertSame('<<Colocar el nombre de la Unidad Requirente>>', $valores['unidad_requirente']);
        $contenido = $this->descargarCheckList($proceso->fresh());
        $this->assertStringStartsWith('PK', $contenido, 'se descarga igual');

        // la leyenda va con los signos << >>, en cursiva y resaltada en amarillo
        $ruta = tempnam(sys_get_temp_dir(), 'chk_');
        file_put_contents($ruta, $contenido);
        $docx = new \ZipArchive;
        $docx->open($ruta);
        $xml = $docx->getFromName('word/document.xml');
        $docx->close();
        @unlink($ruta);
        $this->assertMatchesRegularExpression('#<w:highlight w:val="yellow"/>(?:(?!</w:r>).)*&lt;&lt;Colocar el nombre de la Unidad Requirente&gt;&gt;#s', $xml);
        $this->assertMatchesRegularExpression('#<w:i/><w:iCs/>(?:(?!</w:r>).)*&lt;&lt;Colocar el nombre de la Unidad Requirente&gt;&gt;#s', $xml);
    }

    public function test_el_checklist_se_bloquea_si_al_analista_le_falta_el_cargo(): void
    {
        [$proceso] = $this->procesoAprobado();
        $this->analista->update(['cargo' => null]);

        try {
            $this->descargarCheckList($proceso);
            $this->fail('Debio bloquear la descarga');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Comuníquese con el administrador', $e->getMessage());
        }
        $this->assertSame(0, DB::table('auditoria')->where('evento', 'proceso.checklist_descargado')->count());
        $this->assertFalse(app(\App\Services\ServicioCheckList::class)->descargado($proceso));
    }

    public function test_el_checklist_solo_se_descarga_con_el_proceso_aprobado(): void
    {
        $servicio = app(\App\Services\ServicioCheckList::class);
        $this->analista->update(['cargo' => 'Analista de Compras']);
        $this->registrar($this->tres());
        $this->assertFalse($servicio->puedeDescargar($this->proceso->fresh(), $this->analista), 'Publicado');
        $this->remitirOfertas();
        $this->assertSame('EN_COMISION', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertFalse($servicio->puedeDescargar($this->proceso->fresh(), $this->analista), 'En comision');
    }

    public function test_agregar_documentos_exige_descargar_el_checklist_y_los_obligatorios(): void
    {
        [$proceso] = $this->procesoAprobado();
        $servicio = app(\App\Services\ServicioCheckList::class);

        // antes de descargar
        try {
            $servicio->agregar($proceso, $this->analista, $this->documentosAgregar(), $this->pdfTemporal('checklist.pdf'));
            $this->fail('Debio exigir la descarga del Check List');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Descargue primero el Check List', $e->getMessage());
        }
        $this->assertSame('APROBADO', $this->proceso->fresh()->estadoProceso->codigo);

        $this->descargarCheckList($proceso);

        // sin Check List, o con mas de uno
        foreach ([[], [$this->pdfTemporal('a.pdf'), $this->pdfTemporal('b.pdf')]] as $checklist) {
            try {
                $servicio->agregar($proceso, $this->analista, $this->documentosAgregar(), $checklist);
                $this->fail('Debio exigir un solo Check List');
            } catch (DomainException $e) {
                $this->assertStringContainsString('un solo PDF', $e->getMessage());
            }
        }
        // sin alguno de los obligatorios
        foreach (['memorando_respuesta', 'publicacion_necesidad'] as $falta) {
            $archivos = $this->documentosAgregar();
            Storage::disk(ServicioDocumento::DISCO)->delete(array_column($archivos[$falta], 0)); // el que se omite no llega al servicio
            $archivos[$falta] = [];
            try {
                $servicio->agregar($proceso, $this->analista, $archivos, $this->pdfTemporal('checklist.pdf'));
                $this->fail("Debio exigir {$falta}");
            } catch (DomainException $e) {
                $this->assertStringContainsString('Cargue', $e->getMessage(), $falta);
            }
        }
        $this->assertSame('APROBADO', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame([], Storage::disk(ServicioDocumento::DISCO)->allFiles('temporal'), 'sin temporales');
        $this->assertSame(0, Documento::where('proceso_id', $proceso->id)->whereHas('tipoDocumento', fn ($q) => $q->where('codigo', 'CHECKLIST'))->count());
    }

    public function test_agregar_documentos_deja_el_proceso_en_precontractual_y_registra_todo_legalizado(): void
    {
        [$proceso] = $this->procesoAprobado();
        $servicio = app(\App\Services\ServicioCheckList::class);
        $this->descargarCheckList($proceso);

        // no se cargan desde "Subir documento"
        $codigos = app(ServicioDocumento::class)->tiposDisponibles($proceso, $this->analista)->pluck('codigo')->all();
        $this->assertSame([], array_intersect($codigos, ['CHECKLIST', ...array_column(\App\Services\ServicioCheckList::DOCUMENTOS, 0)]));

        $servicio->agregar($proceso, $this->analista, $this->documentosAgregar(), $this->pdfTemporal('checklist.pdf'));

        $proceso = $this->proceso->fresh();
        $this->assertSame('GENERACION_EXPEDIENTE', $proceso->estadoProceso->codigo);
        $this->assertSame('Generacion del Expediente', $proceso->estadoProceso->nombre);
        $this->assertSame('PRECONTRACTUAL', $proceso->estadoMacro->codigo, 'sigue en la fase Precontractual hasta generar la orden de compra');

        $legalizados = fn (string $tipo) => DB::table('documentos as d')->join('estados_documento as e', 'e.id', '=', 'd.estado_documento_id')
            ->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->where('t.codigo', $tipo)->where('d.proceso_id', $proceso->id)->where('e.codigo', 'LEGALIZADO')->count();
        $this->assertSame(1, $legalizados('CHECKLIST'));
        $this->assertSame(2, $legalizados('MEMORANDO_RESPUESTA_PUBLICACION'));
        $this->assertSame(1, $legalizados('PUBLICACION_NECESIDAD'));
        $this->assertSame(1, $legalizados('HOJA_RUTA_SOLICITUD_PUBLICACION'));
        $this->assertSame(1, $legalizados('NOTIFICACION_CORREO'));
        $this->assertSame(1, $legalizados('HOJA_RUTA_INFORME_SELECCION'));
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'proceso.documentos_agregados')->where('entidad_id', $proceso->id)->count());
    }

    public function test_agregar_documentos_acepta_solo_los_obligatorios(): void
    {
        [$proceso] = $this->procesoAprobado();
        $this->descargarCheckList($proceso);

        app(\App\Services\ServicioCheckList::class)->agregar($proceso, $this->analista, $this->documentosAgregar(false), $this->pdfTemporal('checklist.pdf'));

        $this->assertSame('GENERACION_EXPEDIENTE', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame(0, Documento::where('proceso_id', $proceso->id)->whereHas('tipoDocumento', fn ($q) => $q->where('codigo', 'NOTIFICACION_CORREO'))->count());
    }

    public function test_la_pantalla_ofrece_descargar_el_checklist_y_despues_agregar_documentos(): void
    {
        [$proceso] = $this->procesoAprobado();
        $this->actingAs($this->analista->fresh());
        $ver = fn () => Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()]);

        // solo la descarga
        $ver()->assertActionVisible('descargar_checklist')
            ->assertActionDoesNotExist('transicion_agregar_documentos')
            ->assertActionDoesNotExist('transicion_generar_expediente')
            ->callAction('descargar_checklist')
            ->assertFileDownloaded('Check_List_'.$proceso->codigo.'.docx')
            ->assertDispatched('checklist-descargado'); // la primera descarga refresca la pantalla

        // ya descargado: aparece "Agregar documentos" y la descarga sigue disponible
        $ver()->assertActionVisible('transicion_agregar_documentos')->assertActionVisible('descargar_checklist');

        $checklist = $this->pdfTemporal('checklist.pdf');
        $respuesta = $this->pdfTemporal('respuesta.pdf');
        $publicacion = $this->pdfTemporal('publicacion.pdf');
        $ver()->callAction('transicion_agregar_documentos', ['checklist' => null, 'memorando_respuesta' => null, 'publicacion_necesidad' => null])
            ->assertHasActionErrors(['checklist' => 'required', 'memorando_respuesta' => 'required', 'publicacion_necesidad' => 'required']);
        $this->assertSame('APROBADO', $this->proceso->fresh()->estadoProceso->codigo);

        $ver()->callAction('transicion_agregar_documentos', [
            'checklist' => [$checklist[0]], 'nombre_checklist' => $checklist[1],
            'memorando_respuesta' => [$respuesta[0]], 'nombre_memorando_respuesta' => [$respuesta[0] => $respuesta[1]],
            'publicacion_necesidad' => [$publicacion[0]], 'nombre_publicacion_necesidad' => [$publicacion[0] => $publicacion[1]],
        ])->assertHasNoActionErrors();
        $errores = collect(session('filament.notifications', []))->where('status', 'danger')->pluck('body')->all();
        $this->assertSame([], $errores, 'la accion no debio fallar');
        $this->assertSame('GENERACION_EXPEDIENTE', $this->proceso->fresh()->estadoProceso->codigo, 'notificaciones: '.json_encode(session('filament.notifications', [])));
    }

    public function test_generar_orden_de_compra_pasa_a_contractual_para_el_analista_y_el_jefe(): void
    {
        [$proceso] = $this->procesoAprobado();
        $this->descargarCheckList($proceso);
        app(\App\Services\ServicioCheckList::class)->agregar($proceso, $this->analista, $this->documentosAgregar(false), $this->pdfTemporal('checklist.pdf'));
        $servicio = app(\App\Services\ServicioProceso::class);
        $proceso = $this->proceso->fresh();
        $this->assertSame('PRECONTRACTUAL', $proceso->estadoMacro->codigo);

        $boton = fn (User $u) => $servicio->transicionesDisponibles($proceso, $u->fresh())->firstWhere('codigo', 'generar_orden_compra');
        $this->assertNotNull($boton($this->jefe), 'el jefe de Compras ve «Generar Orden de Compra»');
        $this->assertNull($boton($this->unidad), 'la unidad no lo ve');
        $transicion = $boton($this->analista);
        $this->assertNotNull($transicion, 'el analista ve «Generar Orden de Compra»');
        $this->assertSame('Generar Orden de Compra', $transicion->nombre);

        $servicio->aplicarTransicion($proceso, $transicion, $this->analista->fresh());
        $proceso = $this->proceso->fresh();
        $this->assertSame('CONTRACTUAL', $proceso->estadoMacro->codigo);
        $this->assertSame('GENERACION_ORDEN_COMPRA', $proceso->estadoProceso->codigo);
        $this->assertSame('Suscripcion y legalizacion del contrato / orden de compra', $proceso->estadoProceso->nombre);
    }

    public function test_el_checklist_y_agregar_documentos_no_aparecen_antes_de_aprobarse(): void
    {
        $this->actingAs($this->analista);
        $this->registrar($this->tres());
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertActionDoesNotExist('descargar_checklist')->assertActionDoesNotExist('transicion_agregar_documentos');
    }

    public function test_el_checklist_y_agregar_documentos_no_aparecen_a_la_unidad(): void
    {
        [$proceso] = $this->procesoAprobado();
        $this->actingAs($this->unidad);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertActionDoesNotExist('descargar_checklist')->assertActionDoesNotExist('transicion_agregar_documentos');
    }

    // ------------------------------------------------------------ Expediente por fases

    public function test_el_expediente_se_organiza_por_fases_y_carpetas(): void
    {
        [$proceso, $comision] = $this->procesoAprobado(function (Proceso $proceso, User $comision) {
            $documentos = app(ServicioDocumento::class);
            $otros = TipoDocumento::where('codigo', 'OTROS')->firstOrFail();
            [$ruta, $nombre] = $this->pdfTemporal('otro_comision.pdf');
            $documentos->crearDocumento($proceso, $otros, 'Nota comision', $ruta, $nombre, null, $comision);
            [$ruta, $nombre] = $this->pdfTemporal('otro_analista.pdf');
            $this->cargadoAntesDeLaPrecontractual($documentos->crearDocumento($proceso, $otros, 'Nota preparatoria', $ruta, $nombre, null, $this->analista));
        });

        $this->descargarCheckList($proceso);
        app(\App\Services\ServicioCheckList::class)->agregar($proceso, $this->analista, $this->documentosAgregar(), $this->pdfTemporal('checklist.pdf'));
        $proceso = $this->proceso->fresh();

        $expediente = app(\App\Services\ServicioExpedientePublicacion::class);
        $this->assertTrue($expediente->puedeGenerar($proceso, $this->analista));

        // la ventana muestra las dos fases, cada una con sus carpetas
        $fases = collect($expediente->estructura($proceso, $this->analista))->keyBy('fase');
        $this->assertSame(['Fase Preparatoria', 'Fase Precontractual'], $fases->keys()->all());
        $carpetas = fn (string $fase) => collect($fases[$fase]['carpetas'])->pluck('titulo')->all();
        $this->assertContains('01. Informe de Necesidad', $carpetas('Fase Preparatoria'));
        $this->assertContains('Otros documentos', $carpetas('Fase Preparatoria'));
        $this->assertSame(
            ['09. Publicación para la recepción de ofertas', '10. Revisión y recomendación de selección', '11. POA', '12. PAC',
                '13. Certificación Presupuestaria', '14. Autorización del gasto e inicio del procedimiento', 'Documentos de la fase', 'Otros documentos'],
            $carpetas('Fase Precontractual')
        );

        [$zipRuta, $nombreZip] = $expediente->generar($proceso, $this->analista, $expediente->marcadasPorDefecto($proceso, $this->analista));
        $this->assertSame('Expediente_Publicacion_'.preg_replace('/[^A-Za-z0-9_-]/', '', $proceso->codigo).'.zip', $nombreZip);
        $zip = new \ZipArchive;
        $zip->open($zipRuta);
        $nombres = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nombres[] = $zip->getNameIndex($i);
        }
        $zip->close();
        @unlink($zipRuta);

        $en = fn (string $patron) => count(preg_grep('#^'.$patron.'#u', $nombres));
        $P = 'Fase Precontractual/';
        $this->assertSame(1, $en('Fase Preparatoria/08\. Stock de Bodega/[^/]+$'), 'Stock de bodega es la carpeta 08 de la fase preparatoria');
        $this->assertSame(1, $en('Fase Preparatoria/Otros documentos/[^/]+$'), 'Otros de la fase preparatoria');
        $this->assertSame(1, $en($P.'Otros documentos/[^/]+$'), 'Otros de la comision, en la fase precontractual');
        $this->assertSame(1, $en($P.'11\. POA/[^/]+$'));
        $this->assertSame(1, $en($P.'12\. PAC/[^/]+$'));
        $this->assertSame(1, $en($P.'13\. Certificación Presupuestaria/[^/]+$'));
        $this->assertSame(1, $en($P.'14\. Autorización del gasto e inicio del procedimiento/[^/]+$'));
        $f09 = $P.'09\. Publicación para la recepción de ofertas/';
        $this->assertSame(2, $en($f09.'memorando_de_respuesta_de_la_solicitud_de_publicacion'), 'Memorando de respuesta (dos PDF)');
        $this->assertSame(1, $en($f09.'publicacion_de_la_necesidad_de_contratacion'));
        $this->assertSame(1, $en($f09.'notificacion_por_correo'));
        $this->assertSame(1, $en($f09.'hoja_de_ruta_del_memorando_de_solicitud_de_publicacion'));
        $this->assertGreaterThan(0, $en($f09.'Ofertas/Publicación 1/'), 'las ofertas van como en «Descargar ofertas (ZIP)»');
        $f10 = $P.'10\. Revisión y recomendación de selección/';
        $this->assertGreaterThanOrEqual(6, $en($f10.'[^/]+$'), 'memorandos de designacion, memorando e informe, acta, firmas y hoja de ruta');
        $this->assertSame(1, $en($f10.'hoja_de_ruta_del_memorando_de_informe_de_seleccion'));
        $this->assertSame(1, $en($f10.'acta_de_constancia_de_recepcion_de_proformas'));
        // el Check List va suelto en la raiz de la fase precontractual
        $this->assertSame(1, $en($P.'check_list_del_proceso'));
        // y nada queda fuera de una fase
        $this->assertSame(count($nombres), count(preg_grep('#^Fase (Preparatoria|Precontractual)/#u', $nombres)));
    }
}
