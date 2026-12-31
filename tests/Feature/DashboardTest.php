<?php

namespace Tests\Feature;

use App\Filament\Pages\VistaGerente;
use App\Filament\Resources\Procesos\Pages\ListProcesos;
use App\Filament\Widgets\CargaYTiemposWidget;
use App\Filament\Widgets\MisProcesosWidget;
use App\Models\Proceso;
use App\Models\User;
use App\Services\ServicioEscritorio;
use App\Services\ServicioGerente;
use App\Services\ServicioReporteExcel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Carga por analista, procesos detenidos, tiempos por etapa (16c) y Reporte Gerencial (16d). */
class DashboardTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private User $jefe;

    private User $analista;

    private User $unidad;

    private User $gerente;

    protected function setUp(): void
    {
        parent::setUp();
        $this->jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create(['name' => 'Ana Analista']);
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->gerente = User::factory()->conRoles('CONSULTA')->create();
    }

    private function enEstado(string $descripcion, string $estado): Proceso
    {
        $p = $this->proceso($this->unidad, $descripcion);
        $this->moverA($p, $estado);

        return $p->fresh();
    }

    private function moverA(Proceso $p, string $estado): void
    {
        DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
        DB::table('procesos')->where('id', $p->id)->update([
            'estado_proceso_id' => DB::table('estados_proceso')->where('codigo', $estado)->value('id'),
        ]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");
    }

    /** Proceso con oferta seleccionada, orden de compra e items adjudicados. */
    private function conOrden(string $objeto, string $numero, string $fecha, string $estado = 'ADMINISTRACION_CONTRATO'): Proceso
    {
        $p = $this->proceso($this->unidad, $objeto);
        [$oferta, $proveedor] = $this->ofertaSeleccionada($p);

        foreach ([[1, 'CUM-1', 10, '2.5000'], [2, 'CUM-2', 4, '10.0000']] as [$linea, $cum, $cantidad, $precio]) {
            $item = DB::table('proceso_items')->insertGetId([
                'proceso_id' => $p->id, 'numero_linea' => $linea, 'cum' => $cum, 'descripcion' => 'Item '.$cum, 'cantidad' => $cantidad,
            ]);
            DB::table('oferta_items')->insert([
                'proceso_id' => $p->id, 'oferta_id' => $oferta, 'proceso_item_id' => $item, 'precio_unitario' => $precio,
            ]);
        }

        DB::table('ordenes_compra')->insert([
            'proceso_id' => $p->id, 'oferta_id' => $oferta, 'proveedor_id' => $proveedor,
            'numero' => $numero, 'fecha_orden' => $fecha, 'administrador_nombre' => 'Adm. Contrato',
        ]);
        $this->moverA($p, $estado);

        return $p->fresh();
    }

    // ---- 16c ----

    public function test_la_carga_por_analista_cuenta_los_procesos_en_curso_asignados(): void
    {
        $a = $this->enEstado('A', 'EN_REVISION');
        $b = $this->enEstado('B', 'PUBLICADO');
        $fin = $this->enEstado('Finalizado', 'TERMINADO');
        $sin = $this->enEstado('Sin analista', 'EN_REVISION');
        foreach ([$a, $b, $fin] as $p) {
            $this->asignar($p, $this->analista, 'COMPRAS_ANALISTA', $this->jefe);
        }

        $carga = app(ServicioEscritorio::class)->cargaPorAnalista($this->jefe);

        $this->assertCount(1, $carga);
        $this->assertSame('Ana Analista', $carga[0]['analista']);
        $this->assertSame(2, $carga[0]['total']);   // el finalizado no cuenta
        $this->assertSame(0, $carga[0]['detenidos']);

        // Dentro de 20 dias ambos estarian detenidos (mas de 10 dias)
        $futuro = app(ServicioEscritorio::class)->cargaPorAnalista($this->jefe, 10, now()->addDays(20));
        $this->assertSame(2, $futuro[0]['detenidos']);
    }

    public function test_los_detenidos_son_los_que_superan_los_dias_y_no_incluyen_inicio_ni_finalizados(): void
    {
        $this->enEstado('Reciente', 'EN_REVISION');
        $this->enEstado('Inicio', 'INICIO');
        $this->enEstado('Terminado', 'TERMINADO');
        $servicio = app(ServicioEscritorio::class);

        $this->assertSame([], $servicio->detenidos($this->jefe));

        $detenidos = $servicio->detenidos($this->jefe, 10, 15, now()->addDays(20));
        $this->assertCount(1, $detenidos);
        $this->assertSame('Reciente', $detenidos[0]['objeto']);
        $this->assertGreaterThanOrEqual(19, $detenidos[0]['dias']);
        $this->assertNull($detenidos[0]['analista']);
    }

    public function test_los_tiempos_por_etapa_devuelven_todas_las_etapas(): void
    {
        $this->enEstado('A', 'EN_REVISION');

        $tiempos = app(ServicioEscritorio::class)->tiemposPorEtapa($this->jefe);

        $this->assertSame(array_keys(ServicioEscritorio::ETAPAS), array_keys($tiempos));
        foreach ($tiempos as $t) {
            $this->assertArrayHasKey('promedio', $t);
            $this->assertArrayHasKey('periodos', $t);
        }
    }

    public function test_el_widget_de_carga_solo_lo_ve_quien_asigna_analistas(): void
    {
        $this->enEstado('A', 'EN_REVISION');

        $this->actingAs($this->jefe);
        $this->get('/admin')->assertOk()->assertSee('Carga de trabajo y tiempos');
        Livewire::test(CargaYTiemposWidget::class)->assertOk()->call('cambiarDias', 30)->assertSet('dias', 30)
            ->call('cambiarDias', 7)->assertSet('dias', 30);

        $this->actingAs($this->analista);
        $this->get('/admin')->assertOk()->assertDontSee('Carga de trabajo y tiempos');
    }

    // ---- 16d ----

    public function test_la_vista_del_gerente_muestra_la_orden_con_items_y_total(): void
    {
        $p = $this->conOrden('Medicamentos del gerente', 'OC-001', '2026-03-10');

        $paginado = app(ServicioGerente::class)->procesos($this->gerente, []);

        $this->assertCount(1, $paginado);
        $f = $paginado->first();
        $this->assertSame($p->id, (int) $f->id);
        $this->assertSame('OC-001', $f->numero_orden);
        $this->assertSame('Adm. Contrato', $f->administrador);
        $this->assertEqualsWithDelta(65.0, (float) $f->total, 0.001);   // 10 x 2.5 + 4 x 10
        $this->assertCount(2, $f->items);
        $this->assertSame('CUM-1', $f->items[0]->cum);
        $this->assertEqualsWithDelta(25.0, (float) $f->items[0]->total, 0.001);
    }

    public function test_los_filtros_y_las_cifras_de_la_vista_del_gerente(): void
    {
        $this->conOrden('Proceso 2026', 'OC-A', '2026-03-10');
        $this->conOrden('Proceso 2025', 'OC-B', '2025-05-02', 'TERMINADO');
        $s = app(ServicioGerente::class);

        $this->assertSame(2, $s->cifras($this->gerente, [])['procesos']);
        $this->assertEqualsWithDelta(130.0, $s->cifras($this->gerente, [])['monto'], 0.001);
        $this->assertSame(2, $s->cifras($this->gerente, [])['proveedores']);
        $this->assertArrayHasKey('items', $s->cifras($this->gerente, []));
        $this->assertGreaterThanOrEqual(0, $s->cifras($this->gerente, [])['items']);

        $this->assertSame(1, $s->cifras($this->gerente, ['anio' => 2025])['procesos']);
        $this->assertSame(1, $s->cifras($this->gerente, ['texto' => 'OC-A'])['procesos']);
        $estado = DB::table('estados_proceso')->where('codigo', 'TERMINADO')->value('id');
        $this->assertSame(1, $s->cifras($this->gerente, ['estado' => $estado])['procesos']);
        $this->assertSame(0, $s->cifras($this->gerente, ['texto' => 'no existe'])['procesos']);
    }

    public function test_solo_ve_la_vista_del_gerente_quien_ve_todos_los_procesos(): void
    {
        $this->conOrden('Proceso', 'OC-1', '2026-03-10');

        $this->actingAs($this->gerente);
        $this->get(VistaGerente::getUrl())->assertOk()->assertSee('Tablero Compras Estratégicas');
        Livewire::test(VistaGerente::class)->assertOk()->assertSee('OC-1')->assertSee('CUM-1');

        $this->actingAs($this->analista);
        $this->get(VistaGerente::getUrl())->assertForbidden();
    }

    public function test_la_exportacion_trae_una_fila_por_item(): void
    {
        $this->conOrden('Proceso exportado', 'OC-9', '2026-03-10');

        $filas = app(ServicioGerente::class)->filasExportacion($this->gerente, []);

        $this->assertCount(3, $filas);   // encabezado + 2 items
        $this->assertSame('Objeto de la contratación', $filas[0][0]);
        $this->assertSame('OC-9', $filas[1][3]);
        $this->assertSame('CUM-2', $filas[2][2]);
        $this->assertSame('40.00', $filas[2][9]);
    }

    public function test_el_boton_exportar_descarga_un_csv(): void
    {
        $this->conOrden('Proceso exportado', 'OC-9', '2026-03-10');
        $this->actingAs($this->gerente);

        Livewire::test(VistaGerente::class)->callAction('exportar')->assertFileDownloaded();
    }

    public function test_el_excel_completo_trae_items_ofertas_y_hojas_de_apoyo(): void
    {
        $this->conOrden('Proceso exportado', 'OC-9', '2026-03-10');
        $ids = app(ServicioGerente::class)->idsProcesos($this->gerente, []);
        $this->assertCount(1, $ids);

        $hojas = app(ServicioReporteExcel::class)->hojas($ids);

        $this->assertSame(['Procesos e ítems', 'Publicaciones', 'Ofertas', 'Entregas'], array_keys($hojas));
        $items = $hojas['Procesos e ítems'];
        $this->assertCount(3, $items);   // encabezado + 2 ítems
        $enc = array_flip($items[0]);
        $this->assertSame('Administrador de la orden de compra', $items[0][$enc['Administrador de la orden de compra']]);
        $this->assertSame('OC-9', $items[1][$enc['N.º orden de compra']]);
        $this->assertSame('CUM-2', $items[2][$enc['CUM']]);
        $this->assertCount(count($items[0]), $items[1]);   // todas las filas con el mismo ancho
        $this->assertCount(count($items[0]), $items[2]);
    }

    public function test_el_boton_exportar_excel_descarga_un_xlsx_valido(): void
    {
        $this->conOrden('Proceso exportado', 'OC-9', '2026-03-10');
        $this->actingAs($this->gerente);

        Livewire::test(VistaGerente::class)->callAction('exportarExcel')->assertFileDownloaded();

        $ruta = app(ServicioReporteExcel::class)->generar(app(ServicioGerente::class)->idsProcesos($this->gerente, []));
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($ruta));
        $this->assertStringContainsString('Procesos e ítems', $zip->getFromName('xl/workbook.xml'));
        $zip->close();
        @unlink($ruta);
    }

    // ---- 16e: tarjetas por rol ----

    private function asignarA(Proceso $p, User $usuario, string $rol): void
    {
        $this->asignar($p, $usuario, $rol, $this->jefe);
    }

    public function test_las_tarjetas_del_analista_son_las_de_su_rol(): void
    {
        $t = app(ServicioEscritorio::class)->tarjetasPara($this->analista);

        $this->assertSame(['por_revision', 'para_publicar', 'publicados_ofertas', 'en_designacion', 'estudio_mercado', 'aprobados', 'generacion_expediente', 'cierre_soce'], array_keys($t['actuar']));
        $this->assertSame(['comision_tecnica'], array_keys($t['seguimiento']));
    }

    public function test_las_tarjetas_de_la_unidad_incluyen_corregir_y_legalizar(): void
    {
        $t = app(ServicioEscritorio::class)->tarjetasPara($this->unidad);

        $this->assertSame(['por_corregir', 'para_legalizar', 'para_certificaciones'], array_keys($t['actuar']));
        $this->assertSame(['en_revision_compras', 'por_publicar', 'publicados', 'en_comision'], array_keys($t['seguimiento']));
        $this->assertSame(['actuar' => [], 'seguimiento' => []], app(ServicioEscritorio::class)->tarjetasPara($this->gerente));
    }

    public function test_el_analista_cuenta_solo_sus_procesos_asignados(): void
    {
        $mio = $this->enEstado('Mio en revision', 'EN_REVISION');
        $this->asignarA($mio, $this->analista, 'COMPRAS_ANALISTA');
        $paraPublicar = $this->enEstado('Mio para publicar', 'PARA_PUBLICAR');
        $this->asignarA($paraPublicar, $this->analista, 'COMPRAS_ANALISTA');
        $this->enEstado('De otro', 'EN_REVISION');
        $aprobado = $this->enEstado('Mio aprobado', 'APROBADO');
        $this->asignarA($aprobado, $this->analista, 'COMPRAS_ANALISTA');
        $comision = $this->enEstado('Mio en comision', 'EN_COMISION');
        $this->asignarA($comision, $this->analista, 'COMPRAS_ANALISTA');

        $s = app(ServicioEscritorio::class);
        $this->assertSame(1, $s->contarEnEstados($this->analista, ServicioEscritorio::TARJETAS['por_revision'][1]));
        $this->assertSame(1, $s->contarEnEstados($this->analista, ServicioEscritorio::TARJETAS['para_publicar'][1]));
        $this->assertSame(1, $s->contarEnEstados($this->analista, ServicioEscritorio::TARJETAS['comision_tecnica'][1]));
        $this->assertSame(1, $s->contarEnEstados($this->analista, ServicioEscritorio::TARJETAS['aprobados'][1]));
        $this->assertSame(0, $s->contarEnEstados($this->analista, ServicioEscritorio::TARJETAS['publicados_ofertas'][1]));

        foreach ([['Mio publicado', 'PUBLICADO'], ['Mio en designacion', 'EN_DESIGNACION_COMISION'], ['Mio con expediente', 'GENERACION_EXPEDIENTE']] as [$nombre, $estado]) {
            $this->asignarA($this->enEstado($nombre, $estado), $this->analista, 'COMPRAS_ANALISTA');
        }
        $this->assertSame(1, $s->contarEnEstados($this->analista, ServicioEscritorio::TARJETAS['publicados_ofertas'][1]));
        $this->assertSame(1, $s->contarEnEstados($this->analista, ServicioEscritorio::TARJETAS['en_designacion'][1]));
        $this->assertSame(1, $s->contarEnEstados($this->analista, ServicioEscritorio::TARJETAS['generacion_expediente'][1]));
        $this->assertSame(1, $s->contarEnEstados($this->analista, ServicioEscritorio::TARJETAS['comision_tecnica'][1]));
    }

    public function test_la_unidad_cuenta_solo_los_procesos_que_creo(): void
    {
        $this->enEstado('Corregir', 'EN_CORRECCION');
        $this->enEstado('Devuelto', 'PARA_REVISION');
        $this->enEstado('Legalizado', 'LEGALIZADO');
        $this->enEstado('Publicado', 'PUBLICADO');
        $this->enEstado('Certificar', 'PARA_CERTIFICACIONES');
        $otra = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();

        $s = app(ServicioEscritorio::class);
        $this->assertSame(2, $s->contarEnEstados($this->unidad, ServicioEscritorio::TARJETAS['por_corregir'][1]));
        $this->assertSame(1, $s->contarEnEstados($this->unidad, ServicioEscritorio::TARJETAS['por_publicar'][1]));
        $this->assertSame(1, $s->contarEnEstados($this->unidad, ServicioEscritorio::TARJETAS['publicados'][1]));
        $this->assertSame(1, $s->contarEnEstados($this->unidad, ServicioEscritorio::TARJETAS['para_certificaciones'][1]));
        $this->assertSame(0, $s->contarEnEstados($otra, ServicioEscritorio::TARJETAS['por_corregir'][1]));
    }

    public function test_las_tarjetas_se_muestran_en_el_escritorio_y_enlazan_a_la_lista_filtrada(): void
    {
        $corregir = $this->enEstado('Corregir', 'EN_CORRECCION');
        $publicado = $this->enEstado('Publicado', 'PUBLICADO');

        $this->actingAs($this->unidad);
        $this->get('/admin')->assertOk()->assertSee('Para actuar')->assertSee('Por corregir')->assertSee('En seguimiento');
        Livewire::test(MisProcesosWidget::class)->assertOk()->assertSee('Para legalizar o re-publicar');

        Livewire::withQueryParams(['tab' => 'por_corregir'])->test(ListProcesos::class)
            ->assertCanSeeTableRecords([$corregir])->assertCanNotSeeTableRecords([$publicado]);

        $this->actingAs($this->gerente);
        $this->get('/admin')->assertOk()->assertDontSee('Para actuar');
    }

    // ---- 16f: Reporte Gerencial, procesos en tramite ----

    public function test_el_gerente_ve_los_procesos_en_tramite_sin_orden_de_compra(): void
    {
        $conOrden = $this->conOrden('Con orden', 'OC-1', '2026-03-10');
        $tramite = $this->enEstado('En comision sin orden', 'EN_COMISION');
        DB::table('proceso_items')->insert(['proceso_id' => $tramite->id, 'numero_linea' => 1, 'cum' => 'CUM-T', 'descripcion' => 'Item T', 'cantidad' => 7]);
        $this->enEstado('Inicio no cuenta', 'INICIO');
        $this->enEstado('Terminado no cuenta', 'TERMINADO');
        $s = app(ServicioGerente::class);

        $pagina = $s->procesos($this->gerente, ['modo' => 'tramite']);

        $this->assertCount(1, $pagina);
        $f = $pagina->first();
        $this->assertSame($tramite->id, (int) $f->id);
        $this->assertSame('CUM-T', $f->items[0]->cum);
        $this->assertNull($f->proveedor);
        $this->assertSame(1, $s->cifras($this->gerente, ['modo' => 'tramite'])['procesos']);
        $this->assertSame(0, $s->cifras($this->gerente, ['modo' => 'tramite'])['con_proveedor']);

        // el de orden de compra sigue en su modo
        $this->assertSame($conOrden->id, (int) $s->procesos($this->gerente, [])->first()->id);
    }

    public function test_en_tramite_muestra_el_proveedor_ya_seleccionado_y_exporta_por_item(): void
    {
        $p = $this->enEstado('Seleccionado', 'PARA_CERTIFICACIONES');
        $this->ofertaSeleccionada($p);
        DB::table('proceso_items')->insert(['proceso_id' => $p->id, 'numero_linea' => 1, 'cum' => 'CUM-S', 'descripcion' => 'Item S', 'cantidad' => 3]);
        $s = app(ServicioGerente::class);

        $this->assertSame(1, $s->cifras($this->gerente, ['modo' => 'tramite'])['con_proveedor']);
        $this->assertStringStartsWith('Proveedor adjudicado', $s->procesos($this->gerente, ['modo' => 'tramite'])->first()->proveedor);

        $filas = $s->filasExportacion($this->gerente, ['modo' => 'tramite']);
        $this->assertCount(2, $filas);
        $this->assertSame('CUM-S', $filas[1][2]);
        $this->assertSame(3, (int) $filas[1][3]);
    }

    public function test_devueltos_incluye_los_cerrados_sin_orden_y_filtra_por_ronda(): void
    {
        $cierre = $this->enEstado('Cerrado sin ofertas', 'CIERRE');
        $this->enEstado('Para reapertura', 'PARA_REAPERTURA');
        $this->enEstado('Terminado no cuenta', 'TERMINADO');
        $otraRonda = \App\Models\Ronda::create(['anio' => 2026, 'nombre' => 'Ronda 9']);
        $cierre->forceFill(['ronda_id' => $otraRonda->id])->save();
        $s = app(ServicioGerente::class);

        $this->assertSame(0, $s->cifras($this->gerente, ['modo' => 'tramite'])['procesos']);   // los devueltos ya no cuentan como en trámite
        $this->assertSame(2, $s->cifras($this->gerente, ['modo' => 'devueltos'])['procesos']);
        $estado = DB::table('estados_proceso')->where('codigo', 'CIERRE')->value('id');
        $this->assertSame(1, $s->cifras($this->gerente, ['modo' => 'devueltos', 'estado' => $estado])['procesos']);
        $this->assertSame(1, $s->cifras($this->gerente, ['modo' => 'devueltos', 'ronda' => $otraRonda->id])['procesos']);
        $this->assertSame(0, $s->cifras($this->gerente, ['modo' => 'devueltos', 'ronda' => 999999])['procesos']);
        $this->assertArrayHasKey($otraRonda->id, $s->opciones($this->gerente)['rondas']);
    }

    public function test_devueltos_muestra_la_razon_de_la_devolucion_y_la_exporta(): void
    {
        $con = $this->enEstado('Devuelto con razon', 'PARA_REAPERTURA');
        $this->enEstado('Cerrado sin razon', 'CIERRE');
        $this->enEstado('Sigue en comision', 'EN_COMISION');
        DB::table('proceso_items')->insert(['proceso_id' => $con->id, 'numero_linea' => 1, 'cum' => 'CUM-D', 'descripcion' => 'Item D', 'cantidad' => 3]);
        DB::table('devoluciones')->insert([
            'proceso_id' => $con->id, 'motivo' => 'Las especificaciones no coinciden con las ofertas.',
            'reapertura_permitida' => true, 'user_id' => $this->gerente->id,
        ]);
        $s = app(ServicioGerente::class);

        $this->assertSame(2, $s->cifras($this->gerente, ['modo' => 'devueltos'])['procesos']);
        $this->assertSame(1, $s->cifras($this->gerente, ['modo' => 'devueltos'])['sin_razon']);
        $this->assertSame(1, $s->cifras($this->gerente, ['modo' => 'tramite'])['procesos']);

        $fila = $s->procesos($this->gerente, ['modo' => 'devueltos'])->firstWhere('id', $con->id);
        $this->assertSame('Las especificaciones no coinciden con las ofertas.', $fila->razon_devolucion);

        $filas = $s->filasExportacion($this->gerente, ['modo' => 'devueltos']);
        $this->assertSame('Razón de la devolución', $filas[0][9]);
        $this->assertSame('Las especificaciones no coinciden con las ofertas.', $filas[1][9]);

        $this->actingAs($this->gerente);
        Livewire::test(VistaGerente::class)->call('cambiarModo', 'devueltos')->assertSet('modo', 'devueltos')
            ->assertSee('Razón de la devolución')->assertSee('Las especificaciones no coinciden con las ofertas.')
            ->assertSee('Sin razón registrada')->assertDontSee('Sigue en comision')
            ->callAction('exportar')->assertFileDownloaded();
    }

    public function test_el_filtro_de_estado_solo_ofrece_los_estados_del_boton_activo(): void
    {
        $s = app(ServicioGerente::class);
        $nombres = fn (string $modo) => array_values($s->opciones($this->gerente, $modo)['estados']);

        $devueltos = DB::table('estados_proceso')->whereIn('codigo', ['PARA_REAPERTURA', 'PARA_REPUBLICAR', 'CIERRE'])->orderBy('orden')->pluck('nombre')->all();
        $this->assertCount(3, $devueltos);
        $this->assertSame($devueltos, $nombres('devueltos'));

        $nombre = fn (string $codigo) => DB::table('estados_proceso')->where('codigo', $codigo)->value('nombre');

        $tramite = $nombres('tramite');
        $this->assertContains($nombre('EN_REVISION'), $tramite);
        $this->assertContains($nombre('GENERACION_ORDEN_COMPRA'), $tramite);
        foreach (['INICIO', 'CIERRE', 'PARA_REAPERTURA', 'PARA_REPUBLICAR', 'TERMINADO', 'ASIGNACION_ADMINISTRADOR'] as $codigo) {
            $this->assertNotContains($nombre($codigo), $tramite, $codigo);
        }

        $orden = $nombres('orden');
        $this->assertContains($nombre('GENERACION_ORDEN_COMPRA'), $orden);
        $this->assertContains($nombre('TERMINADO'), $orden);
        foreach (['INICIO', 'EN_REVISION', 'EN_COMISION', 'CIERRE', 'PARA_REAPERTURA', 'PARA_REPUBLICAR'] as $codigo) {
            $this->assertNotContains($nombre($codigo), $orden, $codigo);
        }
    }

    public function test_cambiar_de_boton_limpia_el_estado_y_la_lista_se_pagina(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->enEstado("Devuelto {$i}", 'CIERRE');
        }
        $this->actingAs($this->gerente);

        Livewire::test(VistaGerente::class)
            ->set('estado', (string) DB::table('estados_proceso')->where('codigo', 'CIERRE')->value('id'))
            ->call('cambiarModo', 'devueltos')->assertSet('estado', null)->assertSee('Devuelto 1')
            ->set('porPagina', 10)->assertDontSee('Devuelto 12')
            ->set('porPagina', 25)->assertSee('Devuelto 12');
    }

    public function test_la_pagina_cambia_entre_con_orden_y_en_tramite(): void
    {
        $this->conOrden('Con orden', 'OC-77', '2026-03-10');
        $this->enEstado('Objeto en tramite', 'EN_COMISION');
        $this->actingAs($this->gerente);

        Livewire::test(VistaGerente::class)->assertSee('OC-77')->assertDontSee('Objeto en tramite')
            ->call('cambiarModo', 'tramite')->assertSet('modo', 'tramite')
            ->assertSee('Objeto en tramite')->assertDontSee('OC-77')
            ->callAction('exportar')->assertFileDownloaded();
    }

    // ---- 16j: tarjetas de la fase contractual ----

    public function test_las_tarjetas_de_contractual_jefe_y_administrador_de_contrato(): void
    {
        $s = app(ServicioEscritorio::class);
        $contractual = User::factory()->conRoles('CONTRACTUAL')->create();
        $jefeAdmin = User::factory()->conRoles('JEFE_ADMIN_CONTRATO')->create();
        $admin = User::factory()->conRoles('ADMIN_CONTRATO')->create();

        $t = $s->tarjetasPara($contractual);
        $this->assertSame(['por_suscribir'], array_keys($t['actuar']));
        $this->assertSame(['por_designar', 'en_administracion', 'finalizados'], array_keys($t['seguimiento']));

        $t = $s->tarjetasPara($jefeAdmin);
        $this->assertSame(['por_designar'], array_keys($t['actuar']));
        $this->assertSame(['por_suscribir', 'en_administracion', 'finalizados'], array_keys($t['seguimiento']));

        $t = $s->tarjetasPara($admin);
        $this->assertSame(['en_administracion'], array_keys($t['actuar']));
        $this->assertSame(['finalizados'], array_keys($t['seguimiento']));
    }

    public function test_los_conteos_de_la_fase_contractual_respetan_la_visibilidad(): void
    {
        $s = app(ServicioEscritorio::class);
        $contractual = User::factory()->conRoles('CONTRACTUAL')->create();
        $jefeAdmin = User::factory()->conRoles('JEFE_ADMIN_CONTRATO')->create();
        $admin = User::factory()->conRoles('ADMIN_CONTRATO')->create();

        $this->enEstado('Por suscribir', 'GENERACION_ORDEN_COMPRA');
        $this->enEstado('Por designar', 'ASIGNACION_ADMINISTRADOR');
        $mio = $this->enEstado('Mio en administracion', 'ADMINISTRACION_CONTRATO');
        $this->asignarA($mio, $admin, 'ADMIN_CONTRATO');
        $this->enEstado('Otro en administracion', 'ADMINISTRACION_CONTRATO');
        $this->enEstado('Terminado', 'TERMINADO');
        $this->asignarA($this->enEstado('Mio finalizado', 'FINALIZADO_ACTA_DEFINITIVA'), $admin, 'ADMIN_CONTRATO');

        $e = fn (string $clave) => ServicioEscritorio::TARJETAS[$clave][1];

        $this->assertSame(1, $s->contarEnEstados($contractual, $e('por_suscribir')));
        $this->assertSame(1, $s->contarEnEstados($contractual, $e('por_designar')));
        $this->assertSame(2, $s->contarEnEstados($contractual, $e('en_administracion')));
        $this->assertSame(2, $s->contarEnEstados($contractual, $e('finalizados')));

        $this->assertSame(1, $s->contarEnEstados($jefeAdmin, $e('por_designar')));
        $this->assertSame(2, $s->contarEnEstados($jefeAdmin, $e('en_administracion')));

        // El administrador de contrato solo cuenta los procesos que tiene asignados
        $this->assertSame(1, $s->contarEnEstados($admin, $e('en_administracion')));
        $this->assertSame(1, $s->contarEnEstados($admin, $e('finalizados')));
        $this->assertSame(0, $s->contarEnEstados($admin, $e('por_designar')));
    }

    public function test_las_tarjetas_contractuales_se_ven_en_el_escritorio_y_en_las_pestanas_de_la_lista(): void
    {
        $admin = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $mio = $this->enEstado('Mio en administracion', 'ADMINISTRACION_CONTRATO');
        $this->asignarA($mio, $admin, 'ADMIN_CONTRATO');
        $this->actingAs($admin);

        $this->get('/admin')->assertOk()->assertSee('Para actuar')->assertSee('En administración de contrato')->assertSee('Finalizados');
        $this->assertSame(['todos', 'en_administracion', 'finalizados'], array_keys(Livewire::test(ListProcesos::class)->instance()->getTabs()));
        Livewire::withQueryParams(['tab' => 'en_administracion'])->test(ListProcesos::class)->assertCanSeeTableRecords([$mio]);
    }

    // ---- tableros Precontractual y Contractual (20k) ----

    public function test_el_tablero_precontractual_lista_procesos_con_orden_y_sus_cifras(): void
    {
        $this->conOrden('Proceso uno', 'OC-1', '2026-03-10');
        $this->conOrden('Proceso dos', 'OC-2', '2026-04-10', 'CERRADO_SOCE');
        $this->proceso($this->unidad, 'Sin orden de compra');

        $c = app(\App\Services\ServicioTableroFase::class)->cifras($this->gerente, 'precontractual', []);
        $this->assertSame(2, $c['procesos']);
        $this->assertSame(4, $c['items']);

        $this->actingAs($this->gerente);
        $this->get(\App\Filament\Pages\TableroPrecontractual::getUrl())->assertOk()->assertSee('Tablero Precontractual');
        Livewire::test(\App\Filament\Pages\TableroPrecontractual::class)->assertOk()->assertSee('OC-1')->assertSee('OC-2')->assertDontSee('Sin orden de compra')
            ->set('texto', 'OC-2')->assertSee('OC-2')->assertDontSee('OC-1')
            ->call('limpiar')->assertSee('OC-1');

        $this->actingAs($this->analista);
        $this->get(\App\Filament\Pages\TableroPrecontractual::getUrl())->assertForbidden();
        $this->get(\App\Filament\Pages\TableroContractual::getUrl())->assertForbidden();
    }

    public function test_el_tablero_contractual_separa_en_ejecucion_y_finalizados_y_muestra_las_entregas(): void
    {
        $ejecucion = $this->conOrden('En ejecucion', 'OC-E', '2026-03-10');
        $final = $this->conOrden('Finalizado', 'OC-F', '2026-03-11', 'CERRADO_SOCE');
        $s = app(\App\Services\ServicioTableroFase::class);

        $this->assertSame(2, $s->cifras($this->gerente, 'contractual', ['modo' => 'orden'])['procesos']);
        $this->assertSame([$ejecucion->id], $s->procesos($this->gerente, 'contractual', ['modo' => 'ejecucion'])->pluck('id')->all());
        $this->assertSame([$final->id], $s->procesos($this->gerente, 'contractual', ['modo' => 'finalizados'])->pluck('id')->all());
        $this->assertSame(2, $s->cifras($this->gerente, 'contractual', ['modo' => 'orden'])['proveedores']);
        $this->assertEquals(2 * (10 * 2.5 + 4 * 10), $s->cifras($this->gerente, 'contractual', ['modo' => 'orden'])['monto']);

        // plan de entregas y avance del proceso en ejecucion
        $oc = (int) DB::table('ordenes_compra')->where('proceso_id', $ejecucion->id)->value('id');
        foreach ([[1, 80], [2, 20]] as [$n, $pct]) {
            DB::table('entregas')->insert(['proceso_id' => $ejecucion->id, 'orden_compra_id' => $oc, 'numero_entrega' => $n, 'porcentaje' => $pct, 'fecha_maxima' => '2026-12-30']);
        }
        $fila = $s->procesos($this->gerente, 'contractual', ['modo' => 'ejecucion'])->first();
        $this->assertSame(2, (int) $fila->plan_entregas);
        $this->assertStringContainsString('1: 80 %', $fila->plan_porcentajes);
        $this->assertSame(0, (int) $fila->entregas_total);

        $this->actingAs($this->gerente);
        Livewire::test(\App\Filament\Pages\TableroContractual::class)->assertOk()->assertSee('Con orden de compra')->assertSee('En ejecución')->assertSee('Finalizados')
            ->call('cambiarModo', 'finalizados')->assertSee('OC-F')->assertDontSee('OC-E')
            ->call('cambiarModo', 'ejecucion')->assertSee('OC-E')->assertSee('Adm. Contrato')->assertSee('1: 80 %');
    }

    // ---- botones nuevos y exportaciones (20l) ----

    public function test_compras_estrategicas_tiene_en_ejecucion_y_finalizados(): void
    {
        $this->conOrden('Proceso ejecucion', 'OC-E', '2026-03-10');
        $this->conOrden('Proceso finalizado', 'OC-F', '2026-03-11', 'CERRADO_SOCE');
        $s = app(ServicioGerente::class);

        $this->assertSame(2, $s->cifras($this->gerente, ['modo' => 'orden'])['procesos']);
        $this->assertSame(1, $s->cifras($this->gerente, ['modo' => 'ejecucion'])['procesos']);
        $this->assertSame(1, $s->cifras($this->gerente, ['modo' => 'finalizados'])['procesos']);

        $this->actingAs($this->gerente);
        Livewire::test(VistaGerente::class)->assertSee('En ejecución')->assertSee('Finalizados')
            ->call('cambiarModo', 'ejecucion')->assertSet('modo', 'ejecucion')->assertSee('OC-E')->assertDontSee('OC-F')
            ->assertSee('Multas')->assertSee('Trámite de pago')->assertSee('Monto total')
            ->call('cambiarModo', 'finalizados')->assertSee('OC-F')->assertDontSee('OC-E')
            ->callAction('exportar')->assertFileDownloaded();
        Livewire::test(VistaGerente::class)->call('cambiarModo', 'ejecucion')->callAction('exportarExcel')->assertFileDownloaded();
        $this->assertContains('Multas', app(\App\Services\ServicioTableroFase::class)->filasExportacion($this->gerente, 'contractual', ['modo' => 'ejecucion'])[0]);
        $this->assertCount(3, $s->filasExportacion($this->gerente, ['modo' => 'ejecucion']), 'encabezado + 2 ítems del proceso en ejecución');
    }

    public function test_el_precontractual_tiene_en_tramite_y_devueltos_sin_orden(): void
    {
        $this->conOrden('Con orden', 'OC-77', '2026-03-10');
        $this->enEstado('Objeto en tramite', 'EN_COMISION');
        $this->enEstado('Objeto devuelto', 'CIERRE');
        $this->actingAs($this->gerente);

        Livewire::test(\App\Filament\Pages\TableroPrecontractual::class)
            ->assertSee('En trámite')->assertSee('Devueltos')->assertSee('OC-77')
            ->call('cambiarModo', 'tramite')->assertSee('Objeto en tramite')->assertDontSee('OC-77')->assertDontSee('Objeto devuelto')
            ->call('cambiarModo', 'devueltos')->assertSee('Objeto devuelto')->assertDontSee('Objeto en tramite')
            ->callAction('exportar')->assertFileDownloaded();
    }

    public function test_el_contractual_muestra_multas_y_tramite_de_pago(): void
    {
        $p = $this->conOrden('Con seguimiento', 'OC-S', '2026-03-10');
        DB::table('ordenes_compra')->where('proceso_id', $p->id)->update([
            'multas_estado' => 'EN_ANALISIS', 'multas_observacion' => 'Retraso en la primera entrega',
            'tramite_pago_estado' => 'EN_TRAMITE', 'tramite_pago_observacion' => 'Factura enviada a financiero',
        ]);
        $fila = app(\App\Services\ServicioTableroFase::class)->procesos($this->gerente, 'contractual', ['modo' => 'orden'])->first();
        $this->assertSame('En análisis', $fila->multas);
        $this->assertSame('En trámite', $fila->tramite_pago);

        $this->actingAs($this->gerente);
        Livewire::test(\App\Filament\Pages\TableroContractual::class)->assertSee('Multas')->assertSee('En análisis')->assertSee('Trámite de pago');
    }

    public function test_los_tableros_de_fase_exportan_csv_y_excel(): void
    {
        $this->conOrden('Proceso exportado', 'OC-9', '2026-03-10');
        $s = app(\App\Services\ServicioTableroFase::class);

        foreach (['precontractual', 'contractual'] as $fase) {
            $filas = $s->filasExportacion($this->gerente, $fase, ['modo' => 'orden']);
            $this->assertCount(3, $filas, "{$fase}: encabezado + 2 ítems");
            $this->assertCount(count($filas[0]), $filas[1]);
            $this->assertSame('OC-9', $filas[1][5]);
        }
        $this->assertContains('Multas', $s->filasExportacion($this->gerente, 'contractual', [])[0]);

        $this->actingAs($this->gerente);
        foreach ([\App\Filament\Pages\TableroPrecontractual::class, \App\Filament\Pages\TableroContractual::class] as $pagina) {
            Livewire::test($pagina)->callAction('exportar')->assertFileDownloaded();
            Livewire::test($pagina)->callAction('exportarExcel')->assertFileDownloaded();
        }
        $ruta = $s->generarExcel($s->filasExportacion($this->gerente, 'contractual', []), 'Tablero');
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($ruta));
        $zip->close();
        @unlink($ruta);
    }
    // ---- Matriz de seguimiento (entrega 25) ----

    public function test_la_matriz_de_seguimiento_es_un_boton_mas_y_no_reemplaza_a_los_otros(): void
    {
        $e = $this->conOrden('En ejecucion', 'OC-E', '2026-03-10');
        $this->conOrden('Finalizado', 'OC-F', '2026-03-11', 'CERRADO_SOCE');
        $s = app(\App\Services\ServicioTableroFase::class);

        $this->assertSame(['todos', 'orden', 'ejecucion', 'finalizados', 'matriz'], array_keys(\App\Services\ServicioTableroFase::modos('contractual')));
        $this->assertSame(['todos', 'orden', 'tramite', 'devueltos'], array_keys(\App\Services\ServicioTableroFase::modos('precontractual')));
        $this->assertSame(2, $s->procesos($this->gerente, 'contractual', ['modo' => 'matriz'])->total());
        $this->assertSame([$e->id], $s->procesos($this->gerente, 'contractual', ['modo' => 'ejecucion'])->pluck('id')->all());

        $this->actingAs($this->gerente);
        Livewire::test(\App\Filament\Pages\TableroContractual::class)->assertSee('Matriz de seguimiento')
            ->call('cambiarModo', 'matriz')->assertSee('OC-E')->assertSee('OC-F')->assertSee('Expediente completo')->assertSee('Cierre SOCE')
            ->assertSee('Cerrado en SOCE')->assertSee('Contratos en la matriz');
    }

    public function test_la_matriz_trae_una_fila_por_contrato_con_sus_totales_y_el_expediente(): void
    {
        $p = $this->conOrden('Contrato de la matriz', 'OC-M', '2026-03-10');
        $s = app(\App\Services\ServicioTableroFase::class);
        $fila = $s->procesos($this->gerente, 'contractual', ['modo' => 'matriz'])->first();

        $this->assertSame($p->id, (int) $fila->id);
        $this->assertSame('CUM-1, CUM-2', $fila->cums);
        $this->assertEquals(14.0, $fila->cantidad);
        $this->assertNull($fila->precio, 'con varios items no hay un solo precio');
        $this->assertEquals(10 * 2.5 + 4 * 10, (float) $fila->total);
        $this->assertSame(0, (int) $fila->entregas_total);
        $this->assertFalse($fila->expediente_completo);
        $this->assertCount(4, $fila->documentos_faltantes);
        $this->assertSame('—', $fila->cierre_soce);

        // documento contractual legalizado: deja de faltar
        $this->cargarDocumento($p, 'DESIGNACION_ADMINISTRADOR', $this->unidad);
        DB::select("select set_config('app.transicion_en_curso', 'documentos', false)");
        DB::table('documentos')->where('proceso_id', $p->id)->where('tipo_documento_id', DB::table('tipos_documento')->where('codigo', 'DESIGNACION_ADMINISTRADOR')->value('id'))
            ->update(['estado_documento_id' => DB::table('estados_documento')->where('codigo', 'LEGALIZADO')->value('id')]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");
        $fila = $s->procesos($this->gerente, 'contractual', ['modo' => 'matriz'])->first();
        $this->assertCount(3, $fila->documentos_faltantes);
        $this->assertNotContains('Designación del administrador', $fila->documentos_faltantes);
    }

    public function test_la_matriz_respeta_los_filtros_y_la_visibilidad(): void
    {
        $this->conOrden('Primero', 'OC-1', '2026-03-10');
        $this->conOrden('Segundo', 'OC-2', '2026-03-11');
        $s = app(\App\Services\ServicioTableroFase::class);

        $this->assertSame(1, $s->procesos($this->gerente, 'contractual', ['modo' => 'matriz', 'texto' => 'OC-2'])->total());
        $this->assertSame(0, $s->procesos($this->analista, 'contractual', ['modo' => 'matriz'])->total(), 'quien no ve procesos ajenos no ve contratos');
        $this->actingAs($this->analista);
        $this->get(\App\Filament\Pages\TableroContractual::getUrl())->assertForbidden();
    }

    public function test_la_matriz_se_exporta_a_excel_y_csv(): void
    {
        $this->conOrden('Exportable', 'OC-X', '2026-03-10');
        $s = app(\App\Services\ServicioTableroFase::class);
        $filas = $s->filasExportacion($this->gerente, 'contractual', ['modo' => 'matriz']);
        $this->assertCount(2, $filas, 'encabezado + un contrato');
        $this->assertContains('Con visita in situ', $filas[0]);
        $this->assertContains('Expediente contractual completo', $filas[0]);
        $this->assertContains('Cierre SOCE', $filas[0]);
        $this->assertSame('No', $filas[1][array_search('Expediente contractual completo', $filas[0], true)]);

        $ruta = $s->generarExcelMatriz($this->gerente, ['modo' => 'matriz']);
        $zip = new \ZipArchive;
        $this->assertTrue($zip->open($ruta));
        $this->assertStringContainsString('Por establecimiento', (string) $zip->getFromName('xl/workbook.xml'));
        $zip->close();
        @unlink($ruta);

        $this->actingAs($this->gerente);
        Livewire::test(\App\Filament\Pages\TableroContractual::class)->call('cambiarModo', 'matriz')
            ->callAction('exportarExcel')->assertFileDownloaded();
        Livewire::test(\App\Filament\Pages\TableroContractual::class)->call('cambiarModo', 'matriz')
            ->callAction('exportar')->assertFileDownloaded();
    }
}
