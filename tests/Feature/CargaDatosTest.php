<?php

namespace Tests\Feature;

use App\Models\Documento;
use App\Models\Proceso;
use App\Models\User;
use App\Models\TipoDocumento;
use App\Services\ServicioCorreccionDatos;
use App\Services\ServicioDocumento;
use App\Services\ServicioEjecucion;
use App\Services\ServicioProceso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Rol «Administrador de datos» (CARGA_DATOS): ve y edita todos los procesos y carga documentos en cualquier estado. */
class CargaDatosTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private User $datos;

    private User $unidad;

    private User $analista;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ServicioDocumento::DISCO);
        $this->datos = User::factory()->conRoles('CARGA_DATOS')->create();
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
    }

    private function enEstado(Proceso $p, string $estado, string $macro): Proceso
    {
        DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
        DB::table('procesos')->where('id', $p->id)->update([
            'estado_proceso_id' => DB::table('estados_proceso')->where('codigo', $estado)->value('id'),
            'estado_macro_id' => DB::table('estados_macro')->where('codigo', $macro)->value('id'),
        ]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");

        return $p->fresh();
    }

    public function test_el_rol_existe_con_las_cuatro_fases_y_sin_permisos_de_administracion(): void
    {
        $this->assertTrue($this->datos->tieneRol('CARGA_DATOS'));
        $fases = DB::table('rol_fase as rf')->join('roles as r', 'r.id', '=', 'rf.rol_id')->where('r.codigo', 'CARGA_DATOS')->count();
        $this->assertSame(4, $fases);

        foreach (['procesos.editar', 'documentos.subir', 'documentos.anular', 'ordenes_compra.editar', 'publicaciones.editar', 'ofertas.editar', 'designaciones.registrar', 'procesos.ver'] as $permiso) {
            $this->assertTrue($this->datos->tienePermiso($permiso), $permiso);
        }
        foreach (['publicaciones.registrar', 'ordenes_compra.registrar', 'ofertas.registrar', 'ejecucion.registrar', 'entregas.registrar', 'usuarios.ver', 'usuarios.crear', 'roles.editar', 'catalogos.editar', 'flujos.editar', 'procesos.asignar_responsables', 'procesos.autorizar_transicion'] as $permiso) {
            $this->assertFalse($this->datos->tienePermiso($permiso), $permiso);
        }
    }

    public function test_ve_todos_los_procesos_sin_estar_asignado(): void
    {
        $a = $this->proceso($this->unidad, 'Uno');
        $b = $this->enEstado($this->proceso($this->unidad, 'Dos'), 'PUBLICADO', 'PRECONTRACTUAL');

        $ids = Proceso::visiblesPara($this->datos)->pluck('procesos.id')->all();
        $this->assertContains($a->id, $ids);
        $this->assertContains($b->id, $ids);
        $this->assertSame([], Proceso::visiblesPara($this->analista)->pluck('procesos.id')->all());
    }

    public function test_edita_el_proceso_en_cualquier_estado_y_los_demas_no(): void
    {
        $p = $this->enEstado($this->proceso($this->unidad), 'ADMINISTRACION_CONTRATO', 'EJECUCION_CONTRACTUAL');

        $this->assertTrue($this->datos->can('update', $p));
        $this->assertFalse($this->unidad->can('update', $p));
        $this->assertFalse($this->analista->can('update', $p));
    }

    public function test_sube_documentos_en_cualquier_estado_incluso_finalizado(): void
    {
        $servicio = app(ServicioDocumento::class);
        foreach ([['INICIO', 'PREPARATORIA'], ['PUBLICADO', 'PRECONTRACTUAL'], ['ADMINISTRACION_CONTRATO', 'EJECUCION_CONTRACTUAL'], ['CERRADO_SOCE', 'FINALIZADO']] as [$estado, $macro]) {
            $p = $this->enEstado($this->proceso($this->unidad, $estado), $estado, $macro);
            $this->assertTrue($servicio->puedeSubir($p, $this->datos), $estado);
        }

        $final = $this->enEstado($this->proceso($this->unidad, 'final'), 'CERRADO_SOCE', 'FINALIZADO');
        $this->assertFalse($servicio->puedeSubir($final, $this->analista));
        $this->assertFalse($servicio->puedeSubir($final, $this->unidad));
    }

    public function test_agrega_versiones_y_anula_documentos_fuera_de_los_estados_normales(): void
    {
        $servicio = app(ServicioDocumento::class);
        $p = $this->enEstado($this->proceso($this->unidad), 'PUBLICADO', 'PRECONTRACTUAL');
        $this->cargarDocumento($p, 'INFORME_NECESIDAD', $this->unidad);
        $documento = Documento::where('proceso_id', $p->id)->firstOrFail();

        $this->assertTrue($servicio->puedeAgregarVersion($documento, $this->datos));
        $this->assertFalse($servicio->puedeAgregarVersion($documento, $this->unidad));
        $this->assertTrue($servicio->puedeAnular($documento, $this->datos));
        $this->assertFalse($servicio->puedeAnular($documento, $this->unidad));

        $servicio->anularDocumento($documento, $this->datos, 'Documento cargado por error');
        $this->assertSame('ANULADO', $documento->fresh('estadoDocumento')->estadoDocumento->codigo);
        $this->assertFalse($servicio->puedeAgregarVersion($documento->fresh(), $this->datos));
    }

    public function test_no_tiene_el_boton_de_registrar_documento_de_la_gestion(): void
    {
        $ejecucion = app(ServicioEjecucion::class);
        foreach ([['PUBLICADO', 'PRECONTRACTUAL'], ['ADMINISTRACION_CONTRATO', 'EJECUCION_CONTRACTUAL']] as [$estado, $macro]) {
            $p = $this->enEstado($this->proceso($this->unidad, $estado), $estado, $macro);
            $this->assertFalse($ejecucion->puedeRegistrar($p, $this->datos), $estado);
        }
    }

    public function test_no_cambia_el_estado_por_el_flujo(): void
    {
        foreach ([['PUBLICADO', 'PRECONTRACTUAL'], ['GENERACION_EXPEDIENTE', 'PRECONTRACTUAL'], ['ADMINISTRACION_CONTRATO', 'EJECUCION_CONTRACTUAL']] as [$estado, $macro]) {
            $p = $this->enEstado($this->proceso($this->unidad, $estado), $estado, $macro);
            $this->assertSame([], app(ServicioProceso::class)->transicionesDisponibles($p, $this->datos)->pluck('codigo')->all(), $estado);
        }
    }

    public function test_tipos_de_documento_solo_hasta_el_estado_alcanzado_y_sin_repetir_los_de_un_solo_documento(): void
    {
        $servicio = app(ServicioDocumento::class);
        $id = fn (string $codigo) => (int) TipoDocumento::where('codigo', $codigo)->value('id');

        $inicio = $this->enEstado($this->proceso($this->unidad), 'INICIO', 'PREPARATORIA');
        $tipos = $servicio->tiposDisponibles($inicio, $this->datos);
        $this->assertTrue($tipos->has($id('INFORME_NECESIDAD')));
        $this->assertFalse($tipos->has($id('PROFORMA')));
        $this->assertFalse($tipos->has($id('ORDEN_COMPRA')));
        $this->assertFalse($tipos->has($id('ACTA_ENTREGA_RECEPCION_DEFINITIVA')));

        $publicado = $this->enEstado($this->proceso($this->unidad, 'pub'), 'PUBLICADO', 'PRECONTRACTUAL');
        $tipos = $servicio->tiposDisponibles($publicado, $this->datos);
        $this->assertTrue($tipos->has($id('PROFORMA')));
        $this->assertTrue($tipos->has($id('INFORME_NECESIDAD')));
        $this->assertFalse($tipos->has($id('CHECKLIST')));
        $this->assertFalse($tipos->has($id('ACTA_ENTREGA_RECEPCION_DEFINITIVA')));

        $ejecucion = $this->enEstado($this->proceso($this->unidad, 'ejec'), 'ADMINISTRACION_CONTRATO', 'EJECUCION_CONTRACTUAL');
        $this->assertTrue($servicio->tiposDisponibles($ejecucion, $this->datos)->has($id('ACTA_ENTREGA_RECEPCION_DEFINITIVA')));

        // un tipo de un solo documento ya cargado no se ofrece otra vez
        $this->cargarDocumento($inicio, 'INFORME_NECESIDAD', $this->unidad);
        $this->assertFalse($servicio->tiposDisponibles($inicio->fresh(), $this->datos)->has($id('INFORME_NECESIDAD')));
    }

    public function test_un_proceso_lateral_solo_avanza_hasta_publicado(): void
    {
        $servicio = app(ServicioDocumento::class);
        $p = $this->enEstado($this->proceso($this->unidad), 'PARA_REAPERTURA', 'PREPARATORIA');
        $tipos = $servicio->tiposDisponibles($p, $this->datos);

        $this->assertTrue($tipos->has((int) TipoDocumento::where('codigo', 'PROFORMA')->value('id')));
        $this->assertFalse($tipos->has((int) TipoDocumento::where('codigo', 'ORDEN_COMPRA')->value('id')));
    }

    public function test_registra_y_corrige_publicaciones_en_cualquier_estado(): void
    {
        $servicio = app(ServicioCorreccionDatos::class);
        $p = $this->enEstado($this->proceso($this->unidad), 'ADMINISTRACION_CONTRATO', 'EJECUCION_CONTRACTUAL');
        $datos = ['necesidad' => 'NIC-001', 'enlace' => 'https://example.com/p', 'fecha_publicacion' => '2026-05-04 09:00:00', 'fecha_limite' => '2026-05-06 17:00:00'];

        $pub = $servicio->guardarPublicacion($p, $this->datos, null, $datos);
        $this->assertSame(1, (int) $pub->secuencia);

        $servicio->guardarPublicacion($p, $this->datos, $pub->id, ['necesidad' => 'NIC-002', 'fecha_limite' => '2026-05-07 17:00:00'] + $datos);
        $this->assertSame('NIC-002', DB::table('publicaciones')->where('id', $pub->id)->value('codigo_nc'));
        $this->assertSame(2, DB::table('auditoria')->whereIn('evento', ['datos.publicacion_registrada', 'datos.publicacion_corregida'])->count());

        $this->expectException(\DomainException::class);
        $servicio->guardarPublicacion($p, $this->analista, null, $datos);
    }

    public function test_no_registra_publicaciones_ni_ofertas_si_el_proceso_no_llego_a_ese_estado(): void
    {
        $servicio = app(ServicioCorreccionDatos::class);
        $p = $this->enEstado($this->proceso($this->unidad), 'INICIO', 'PREPARATORIA');
        $this->assertFalse($servicio->visible($p, $this->datos, 'publicaciones'));
        $this->assertFalse($servicio->visible($p, $this->datos, 'ofertas'));
        $this->assertFalse($servicio->visible($p, $this->datos, 'designaciones'));
        $this->assertFalse($servicio->visible($p, $this->datos, 'orden_compra'));

        foreach ([
            fn () => $servicio->guardarPublicacion($p, $this->datos, null, ['necesidad' => 'N', 'fecha_publicacion' => '2026-05-04 09:00:00', 'fecha_limite' => '2026-05-06 09:00:00']),
            fn () => $servicio->guardarDesignacion($p, $this->datos, null, ['tipo_designacion_id' => 1]),
            fn () => $servicio->guardarOrdenCompra($p, $this->datos, ['numero' => 'OC-1']),
        ] as $intento) {
            try {
                $intento();
                $this->fail('Debio rechazarse: el proceso esta en Inicio');
            } catch (\DomainException $e) {
                $this->assertStringContainsString('todavía no llegó', $e->getMessage());
            }
        }

        $publicado = $this->enEstado($this->proceso($this->unidad, 'otro'), 'PUBLICADO', 'PRECONTRACTUAL');
        $this->assertTrue($servicio->visible($publicado, $this->datos, 'publicaciones'));
        $this->assertTrue($servicio->visible($publicado, $this->datos, 'ofertas'));
        $this->assertFalse($servicio->visible($publicado, $this->datos, 'designaciones'));
        $this->assertFalse($servicio->visible($publicado, $this->datos, 'orden_compra'));
    }

    public function test_agrega_archivos_a_una_oferta_nueva_y_a_una_existente(): void
    {
        $servicio = app(ServicioCorreccionDatos::class);
        $p = $this->enEstado($this->proceso($this->unidad), 'PUBLICADO', 'PRECONTRACTUAL');
        $this->itemDelProceso($p, null, 10);
        $pub = $servicio->guardarPublicacion($p, $this->datos, null, ['necesidad' => 'NIC-1', 'fecha_publicacion' => '2026-05-04 09:00:00', 'fecha_limite' => '2026-05-06 17:00:00']);
        $base = ['publicacion_id' => $pub->id, 'identificacion' => '1790012345001', 'razon_social' => 'Proveedor Uno S.A.'];

        $oferta = $servicio->guardarOferta($p, $this->datos, null, $base + ['archivos' => [$this->pdfTemporal('oferta1.pdf'), $this->pdfTemporal('oferta2.pdf')]]);
        $this->assertSame(2, DB::table('oferta_archivos')->where('oferta_id', $oferta->id)->count());

        $servicio->guardarOferta($p, $this->datos, $oferta->id, $base + ['archivos' => [$this->pdfTemporal('oferta3.pdf')]]);
        $this->assertSame(3, DB::table('oferta_archivos')->where('oferta_id', $oferta->id)->count());

        // un archivo de tipo no permitido revierte todo y no deja la oferta a medias
        try {
            $servicio->guardarOferta($p, $this->datos, null, ['identificacion' => '1790099999001', 'razon_social' => 'Otro S.A.'] + $base + ['archivos' => [$this->pdfTemporal('virus.exe')]]);
            $this->fail('Debio rechazarse el archivo .exe');
        } catch (\DomainException) {
        }
        $this->assertSame(1, DB::table('ofertas')->where('proceso_id', $p->id)->count());
    }

    public function test_registra_y_corrige_designaciones_y_orden_de_compra(): void
    {
        $servicio = app(ServicioCorreccionDatos::class);
        $p = $this->enEstado($this->proceso($this->unidad), 'GENERACION_ORDEN_COMPRA', 'CONTRACTUAL');
        $this->itemDelProceso($p, null, 10);
        $pub = $servicio->guardarPublicacion($p, $this->datos, null, ['necesidad' => 'NIC-1', 'fecha_publicacion' => '2026-05-04 09:00:00', 'fecha_limite' => '2026-05-06 17:00:00']);
        $oferta = $servicio->guardarOferta($p, $this->datos, null, ['publicacion_id' => $pub->id, 'identificacion' => '1790012345001', 'razon_social' => 'Proveedor Uno S.A.']);

        $tipo = (int) DB::table('tipos_designacion')->value('id');
        $id = $servicio->guardarDesignacion($p, $this->datos, null, ['tipo_designacion_id' => $tipo, 'monto_referencia' => 1500.5, 'fecha' => '2026-05-07 10:00:00']);
        $servicio->guardarDesignacion($p, $this->datos, $id, ['tipo_designacion_id' => $tipo, 'monto_referencia' => 2000]);
        $this->assertSame('2000.00', (string) DB::table('designaciones')->where('id', $id)->value('monto_referencia'));

        $orden = ['oferta_id' => $oferta->id, 'numero' => 'OC-2026-001', 'fecha_orden' => '2026-05-20'];
        $ordenId = $servicio->guardarOrdenCompra($p, $this->datos, $orden);
        $this->assertSame($ordenId, $servicio->guardarOrdenCompra($p, $this->datos, ['numero' => 'OC-2026-002', 'tramite_pago' => ['estado' => 'PAGADO', 'observacion' => 'Pagado en junio']] + $orden));
        $fila = DB::table('ordenes_compra')->where('id', $ordenId)->first();
        $this->assertSame('OC-2026-002', $fila->numero);
        $this->assertSame('PAGADO', $fila->tramite_pago_estado);
        $this->assertSame(1, DB::table('ordenes_compra')->where('proceso_id', $p->id)->count());

        // un estado distinto del inicial exige observacion
        $this->expectException(\DomainException::class);
        $servicio->guardarOrdenCompra($p, $this->datos, ['multas' => ['estado' => 'APLICADA', 'observacion' => '']] + $orden);
    }

    public function test_carga_y_reemplaza_la_necesidad_finalizada_de_una_publicacion(): void
    {
        $servicio = app(ServicioCorreccionDatos::class);
        $p = $this->enEstado($this->proceso($this->unidad), 'PUBLICADO', 'PRECONTRACTUAL');
        $datos = ['necesidad' => 'NIC-001', 'fecha_publicacion' => '2026-05-04 09:00:00', 'fecha_limite' => '2026-05-06 17:00:00'];
        $pub = $servicio->guardarPublicacion($p, $this->datos, null, $datos);
        $this->assertNull(DB::table('publicaciones')->where('id', $pub->id)->value('necesidad_finalizada_documento_id'));

        $doc = $servicio->cargarNecesidadFinalizada($p, $this->datos, $pub->id, $this->pdfTemporal('necesidad1.pdf', "%PDF-1.4\nuno"));
        $this->assertSame((int) $doc->id, (int) DB::table('publicaciones')->where('id', $pub->id)->value('necesidad_finalizada_documento_id'));
        $this->assertSame('LEGALIZADO', $this->estadoDocumento($doc));
        $this->assertSame('NECESIDAD_CONTRATACION_FINALIZADA', $doc->fresh('tipoDocumento')->tipoDocumento->codigo);
        $this->assertStringContainsString('Publicación N.° 1', $doc->titulo);

        // reemplazo: la publicación apunta al nuevo y el anterior queda anulado
        $nuevo = $servicio->cargarNecesidadFinalizada($p, $this->datos, $pub->id, $this->pdfTemporal('necesidad2.pdf', "%PDF-1.4\ndos"));
        $this->assertSame((int) $nuevo->id, (int) DB::table('publicaciones')->where('id', $pub->id)->value('necesidad_finalizada_documento_id'));
        $this->assertSame('ANULADO', $this->estadoDocumento($doc));
        $this->assertSame('LEGALIZADO', $this->estadoDocumento($nuevo));
        $this->assertSame(2, DB::table('auditoria')->where('evento', 'datos.necesidad_finalizada_cargada')->count());
    }

    public function test_la_necesidad_finalizada_exige_permiso_publicacion_del_proceso_y_estado_publicado(): void
    {
        $servicio = app(ServicioCorreccionDatos::class);
        $publicado = $this->enEstado($this->proceso($this->unidad, 'a'), 'PUBLICADO', 'PRECONTRACTUAL');
        $otro = $this->enEstado($this->proceso($this->unidad, 'b'), 'PUBLICADO', 'PRECONTRACTUAL');
        $datos = ['necesidad' => 'NIC-001', 'fecha_publicacion' => '2026-05-04 09:00:00', 'fecha_limite' => '2026-05-06 17:00:00'];
        $pub = $servicio->guardarPublicacion($publicado, $this->datos, null, $datos);

        $casos = [
            'sin permiso' => [fn () => $servicio->cargarNecesidadFinalizada($publicado, $this->analista, $pub->id, $this->pdfTemporal('n.pdf')), 'No tiene permiso'],
            'publicación de otro proceso' => [fn () => $servicio->cargarNecesidadFinalizada($otro, $this->datos, $pub->id, $this->pdfTemporal('n.pdf')), 'no pertenece'],
            'proceso que no llegó a publicado' => [function () use ($servicio) {
                $p = $this->enEstado($this->proceso($this->unidad, 'c'), 'INICIO', 'PREPARATORIA');
                $servicio->cargarNecesidadFinalizada($p, $this->datos, 1, $this->pdfTemporal('n.pdf'));
            }, 'todavía no llegó'],
        ];
        foreach ($casos as $nombre => [$accion, $mensaje]) {
            try {
                $accion();
                $this->fail("{$nombre}: debió rechazarse");
            } catch (\DomainException $e) {
                $this->assertStringContainsString($mensaje, $e->getMessage(), $nombre);
            }
        }
        $this->assertNull(DB::table('publicaciones')->where('id', $pub->id)->value('necesidad_finalizada_documento_id'));
    }

    public function test_el_administrador_de_datos_carga_el_distributivo_de_un_item_y_ve_cuales_faltan(): void
    {
        $this->establecimientosPrueba();
        $p = $this->enEstado($this->proceso($this->unidad), 'PUBLICADO', 'PRECONTRACTUAL');
        $x = \App\Models\ProcesoItem::findOrFail($this->itemDelProceso($p, 'CUM-X', 100)->id);
        $y = \App\Models\ProcesoItem::findOrFail($this->itemDelProceso($p, 'CUM-Y', 50)->id);
        $servicio = app(\App\Services\ServicioDistribucion::class);
        $encabezado = ['CUM/CUDIM', 'DESCRIPCIÓN', 'MED/DM', 'UNICODIGO', 'ESTABLECIMIENTO', 'CANTIDAD REQUERIDA', 'PARCIAL 1', 'PARCIAL 2'];
        $excel = fn (string $cum, int $total) => $this->xlsxTemporal([$encabezado, [$cum, 'Item', 'MED', 'T0001', 'EST', $total, $total, 0]], "{$cum}.xlsx");

        // la pestaña aparece aunque no haya distribuciones, y la unidad requirente no la ve
        $this->actingAs($this->datos);
        $this->assertTrue(\App\Filament\Resources\Procesos\RelationManagers\DistribucionRelationManager::canViewForRecord($p->fresh(), \App\Filament\Resources\Procesos\Pages\ViewProceso::class));
        $this->actingAs($this->unidad);
        $this->assertFalse(\App\Filament\Resources\Procesos\RelationManagers\DistribucionRelationManager::canViewForRecord($p->fresh(), \App\Filament\Resources\Procesos\Pages\ViewProceso::class));
        $this->assertFalse($servicio->puedeCargarDatos($this->analista));

        // el Distributivo (Excel) se ofrece en «Subir documento»: no se guarda suelto, genera la distribución (cargarVariosDatos)
        $this->assertTrue(app(ServicioDocumento::class)->tiposDisponibles($p->fresh(), $this->datos)->has((int) TipoDocumento::where('codigo', 'DISTRIBUTIVO')->value('id')));

        // un archivo de otro CUM no se acepta en el ítem
        try {
            [$ruta, $nombre] = $excel('CUM-Y', 50);
            $servicio->cargarDatos($p->fresh(), $x, $this->datos, $ruta, $nombre);
            $this->fail('debió rechazarse');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('CUM-Y', $e->getMessage());
        }
        $this->assertSame(0, DB::table('distribuciones')->count());

        [$ruta, $nombre] = $excel('CUM-X', 100);
        $d = $servicio->cargarDatos($p->fresh(), $x, $this->datos, $ruta, $nombre);
        $this->assertSame((int) $x->id, (int) $d->proceso_item_id);
        $this->assertSame(1, (int) $d->total_establecimientos);
        $this->assertSame(1, DB::table('distribuciones')->count());
        $this->assertNull($y->fresh()->distribucion);

        // ya tiene distribución: se reemplaza, no se vuelve a cargar
        [$ruta, $nombre] = $excel('CUM-X', 100);
        try {
            $servicio->cargarDatos($p->fresh(), $x->fresh(), $this->datos, $ruta, $nombre);
            $this->fail('debió rechazarse');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('Reemplazar', $e->getMessage());
        }
    }

    public function test_publicacion_exige_fecha_limite_posterior(): void
    {
        $p = $this->enEstado($this->proceso($this->unidad), 'PUBLICADO', 'PRECONTRACTUAL');
        $this->expectException(\DomainException::class);
        app(ServicioCorreccionDatos::class)->guardarPublicacion($p, $this->datos, null, [
            'necesidad' => 'NIC-001', 'fecha_publicacion' => '2026-05-06 09:00:00', 'fecha_limite' => '2026-05-04 09:00:00',
        ]);
    }

    public function test_registra_y_corrige_ofertas_con_precios_por_item(): void
    {
        $servicio = app(ServicioCorreccionDatos::class);
        $p = $this->enEstado($this->proceso($this->unidad), 'PARA_CERTIFICACIONES', 'PRECONTRACTUAL');
        $item1 = $this->itemDelProceso($p, null, 10);
        $item2 = $this->itemDelProceso($p, '99-9999', 5);
        $pub = $servicio->guardarPublicacion($p, $this->datos, null, [
            'necesidad' => 'NIC-001', 'fecha_publicacion' => '2026-05-04 09:00:00', 'fecha_limite' => '2026-05-06 17:00:00',
        ]);

        $oferta = $servicio->guardarOferta($p, $this->datos, null, [
            'publicacion_id' => $pub->id, 'identificacion' => '1790012345001', 'razon_social' => 'Proveedor Uno S.A.',
            'fecha_entrega' => '2026-05-05 10:00:00', 'precios' => [$item1->id => 1.5, $item2->id => 2],
        ]);
        $this->assertSame(2, DB::table('oferta_items')->where('oferta_id', $oferta->id)->count());
        $this->assertSame('RECIBIDA', DB::table('estados_oferta')->where('id', $oferta->estado_oferta_id)->value('codigo'));

        // correccion: cambia un precio y quita el otro item
        $servicio->guardarOferta($p, $this->datos, $oferta->id, [
            'publicacion_id' => $pub->id, 'identificacion' => '1790012345001', 'razon_social' => 'Proveedor Uno S.A.',
            'precios' => [$item1->id => 1.75, $item2->id => ''],
        ]);
        $this->assertSame([$item1->id => 1.75], $servicio->preciosDeOferta($oferta->id));
        $this->assertSame(1, DB::table('proveedores')->where('ruc', '1790012345001')->count());
    }

    public function test_solo_el_administrador_de_datos_usa_el_registro_de_publicaciones_y_ofertas(): void
    {
        $servicio = app(ServicioCorreccionDatos::class);
        $this->assertTrue($servicio->puedePublicaciones($this->datos));
        $this->assertTrue($servicio->puedeOfertas($this->datos));
        foreach ([$this->analista, $this->unidad] as $otro) {
            $this->assertFalse($servicio->puedePublicaciones($otro));
            $this->assertFalse($servicio->puedeOfertas($otro));
        }
    }

    public function test_puede_crear_y_editar_rondas(): void
    {
        $this->assertTrue($this->datos->tienePermiso('rondas.crear'));
        $this->assertTrue($this->datos->tienePermiso('rondas.editar'));
        $this->assertFalse($this->analista->tienePermiso('rondas.editar'));
    }
    // ---- entrega 24c: lo que sube el Administrador de datos queda legalizado

    /** Sube un documento por el servicio (como la pantalla «Subir documento»). */
    private function subirPorServicio(Proceso $p, string $tipo, User $usuario): Documento
    {
        [$ruta, $nombre] = $this->pdfTemporal($tipo.'.pdf', "%PDF-1.4\n{$tipo}");

        return app(ServicioDocumento::class)->crearDocumento($p, TipoDocumento::where('codigo', $tipo)->firstOrFail(), null, $ruta, $nombre, null, $usuario);
    }

    private function estadoDocumento(Documento $d): string
    {
        return $d->fresh('estadoDocumento')->estadoDocumento->codigo;
    }

    public function test_el_documento_nuevo_del_administrador_de_datos_nace_legalizado_con_su_archivo(): void
    {
        $p = $this->enEstado($this->proceso($this->unidad), 'PUBLICADO', 'PRECONTRACTUAL');
        $d = $this->subirPorServicio($p, 'INFORME_NECESIDAD', $this->datos);

        $this->assertSame('LEGALIZADO', $this->estadoDocumento($d));
        $legal = $d->fresh()->legalizacionVigente();
        $this->assertNotNull($legal);
        $this->assertSame($d->fresh()->versionActual->archivo_id, $legal->archivo_id);
        $this->assertSame($this->datos->id, (int) $legal->user_id);
        $this->assertSame(1, DB::table('historial_estados_documento')->where('documento_id', $d->id)->where('estado_destino_id', DB::table('estados_documento')->where('codigo', 'LEGALIZADO')->value('id'))->count());
    }

    public function test_la_version_nueva_del_administrador_de_datos_es_la_legalizada(): void
    {
        $p = $this->enEstado($this->proceso($this->unidad), 'PUBLICADO', 'PRECONTRACTUAL');
        $this->cargarDocumento($p, 'INFORME_NECESIDAD', $this->unidad);
        $d = Documento::where('proceso_id', $p->id)->firstOrFail();
        $this->assertNotSame('LEGALIZADO', $this->estadoDocumento($d));

        [$ruta, $nombre] = $this->pdfTemporal('corregido.pdf', "%PDF-1.4\nv2");
        app(ServicioDocumento::class)->agregarVersion($d, $ruta, $nombre, 'Correccion', $this->datos);
        $d = $d->fresh();
        $this->assertSame('LEGALIZADO', $this->estadoDocumento($d));
        $this->assertSame(2, (int) $d->versionActual->numero_version);
        $this->assertSame($d->versionActual->archivo_id, $d->legalizacionVigente()->archivo_id);

        // otra version sobre un documento ya legalizado: la nueva queda como la legalizada vigente
        [$ruta, $nombre] = $this->pdfTemporal('corregido3.pdf', "%PDF-1.4\nv3");
        app(ServicioDocumento::class)->agregarVersion($d, $ruta, $nombre, null, $this->datos);
        $d = $d->fresh();
        $this->assertSame(3, (int) $d->versionActual->numero_version);
        $this->assertSame($d->versionActual->archivo_id, $d->legalizacionVigente()->archivo_id);
        $this->assertSame('LEGALIZADO', $this->estadoDocumento($d));
    }

    public function test_el_administrador_de_datos_anula_un_documento_legalizado(): void
    {
        $servicio = app(ServicioDocumento::class);
        $p = $this->enEstado($this->proceso($this->unidad), 'PUBLICADO', 'PRECONTRACTUAL');
        $d = $this->subirPorServicio($p, 'INFORME_NECESIDAD', $this->datos);
        $this->assertSame('LEGALIZADO', $this->estadoDocumento($d));

        $this->assertTrue($servicio->puedeAnular($d->fresh(), $this->datos));
        $this->assertFalse($servicio->puedeAnular($d->fresh(), $this->unidad));
        $servicio->anularDocumento($d->fresh(), $this->datos, 'Cargado por error');
        $this->assertSame('ANULADO', $this->estadoDocumento($d));
    }

    public function test_lo_que_suben_los_demas_roles_no_se_legaliza_solo(): void
    {
        $p = $this->enEstado($this->proceso($this->unidad), 'INICIO', 'PREPARATORIA');
        $this->cargarDocumento($p, 'INFORME_NECESIDAD', $this->unidad);
        $d = Documento::where('proceso_id', $p->id)->firstOrFail();
        $this->assertNotSame('LEGALIZADO', $this->estadoDocumento($d));
        $this->assertNull($d->fresh()->legalizacionVigente());
    }

    public function test_el_permiso_de_legalizar_datos_es_solo_de_los_roles_de_carga(): void
    {
        $roles = DB::table('rol_permiso as rp')->join('roles as r', 'r.id', '=', 'rp.rol_id')->join('permisos as p', 'p.id', '=', 'rp.permiso_id')
            ->where('p.codigo', 'documentos.legalizar_datos')->orderBy('r.codigo')->pluck('r.codigo')->all();
        $this->assertSame(['CARGA_DATOS', 'CARGA_DOCUMENTOS'], $roles);
    }

    public function test_carga_varios_distributivos_a_la_vez_asociados_por_cum_y_rechaza_todo_si_uno_falla(): void
    {
        $this->establecimientosPrueba();
        $p = $this->enEstado($this->proceso($this->unidad), 'PUBLICADO', 'PRECONTRACTUAL');
        $x = $this->itemDelProceso($p, 'CUM-X', 100);
        $y = $this->itemDelProceso($p, 'CUM-Y', 50);
        $servicio = app(\App\Services\ServicioDistribucion::class);
        $encabezado = ['CUM/CUDIM', 'DESCRIPCIÓN', 'MED/DM', 'UNICODIGO', 'ESTABLECIMIENTO', 'CANTIDAD REQUERIDA', 'PARCIAL 1', 'PARCIAL 2'];
        $excel = fn (string $cum, int $total) => $this->xlsxTemporal([$encabezado, [$cum, 'Item', 'MED', 'T0001', 'EST', $total, $total, 0]], "{$cum}.xlsx");

        // si uno de los archivos no corresponde a ningún ítem no se guarda ninguno
        try {
            $servicio->cargarVariosDatos($p->fresh(), [$excel('CUM-X', 100), $excel('CUM-NO-EXISTE', 5)], $this->datos);
            $this->fail('debió rechazarse');
        } catch (\DomainException $e) {
            $this->assertStringContainsString('CUM-NO-EXISTE', $e->getMessage());
        }
        $this->assertSame(0, DB::table('distribuciones')->count());

        $distribuciones = $servicio->cargarVariosDatos($p->fresh(), [$excel('CUM-X', 100), $excel('CUM-Y', 50)], $this->datos);
        $this->assertCount(2, $distribuciones);
        $this->assertSame(2, DB::table('distribuciones')->count());
        $this->assertEqualsCanonicalizing([(int) $x->id, (int) $y->id], DB::table('distribuciones')->pluck('proceso_item_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(2, Documento::where('proceso_id', $p->id)->whereHas('tipoDocumento', fn ($q) => $q->where('codigo', 'DISTRIBUTIVO'))
            ->whereHas('estadoDocumento', fn ($q) => $q->where('codigo', 'LEGALIZADO'))->count());
    }
}
