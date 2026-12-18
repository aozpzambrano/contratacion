<?php

namespace Tests\Feature;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Filament\Resources\Procesos\RelationManagers\DistribucionRelationManager;
use App\Filament\Resources\Procesos\RelationManagers\EstadosEntregaRelationManager;
use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Models\User;
use App\Services\ServicioDistribucion;
use App\Services\ServicioDocumento;
use App\Services\ServicioEjecucion;
use App\Services\ServicioEntregas;
use App\Services\ServicioCargaEntregas;
use App\Services\ServicioEstadosEntrega;
use App\Services\ServicioReporteEntregas;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Estado de cada entrega (establecimiento + parcial), historial, observaciones y liberacion de items. */
class EstadosEntregaTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private ServicioEstadosEntrega $estados;

    private User $unidad;

    private User $jefeAdmin;

    private User $administrador;

    private User $otroAdministrador;

    private User $analista;

    private Proceso $proceso;

    private object $item;

    protected function setUp(): void
    {
        parent::setUp();
        config(['entregas.liberacion_habilitada' => true]); // las pruebas de «Liberado»; la prueba de ocultamiento lo desactiva
        Storage::fake(ServicioDocumento::DISCO);
        $this->estados = app(ServicioEstadosEntrega::class);
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->jefeAdmin = User::factory()->conRoles('JEFE_ADMIN_CONTRATO')->create();
        $this->administrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $this->otroAdministrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();

        $this->proceso = $this->proceso($this->unidad, 'Contrato con distribucion');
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
        app(ServicioEntregas::class)->guardarPlan($this->proceso, $this->administrador, [
            ['porcentaje' => 80, 'fecha_maxima' => '2026-12-12'], ['porcentaje' => 20, 'fecha_maxima' => '2026-12-29'],
        ]);

        $this->establecimientosPrueba();
        $this->item = $this->itemDelProceso($this->proceso, 'CUM-X', 100);
        $this->generarDistribucion();
    }

    /** Genera la distribucion del item como lo hace la remision de documentos legalizados. */
    private function generarDistribucion(): void
    {
        $servicio = app(ServicioDistribucion::class);
        $tipo = TipoDocumento::where('codigo', 'DISTRIBUTIVO')->firstOrFail();
        [$ruta, $nombre] = $this->distributivoTemporal($this->proceso, 'CUM-X');
        $analisis = $servicio->analizar($this->proceso, [[$ruta, $nombre]], $tipo)[0];
        DB::transaction(function () use ($servicio, $tipo, $ruta, $nombre, $analisis) {
            $doc = app(ServicioDocumento::class)->guardarInterno($this->proceso, $tipo, 'Distributivo CUM-X', $ruta, $nombre, null, $this->administrador);
            DB::select('select aplicar_transicion_documento(?, ?, ?, ?)', [$doc->id, 'registrar_sin_revision', $this->administrador->id, null]);
            $servicio->registrar($this->proceso, $doc, $analisis, $this->administrador);
        });
    }

    /** @return array<int, int> ids de los parciales (T0001 y T0002, parciales 1 y 2) */
    private function parciales(): array
    {
        return DB::table('distribucion_parciales')->orderBy('id')->pluck('id')->map(fn ($i) => (int) $i)->all();
    }

    private function estadoDe(int $id): string
    {
        return (string) DB::table('distribucion_parciales')->where('id', $id)->value('estado');
    }

    public function test_las_entregas_nacen_por_recibir_con_su_proceso(): void
    {
        $ids = $this->parciales();
        $this->assertCount(4, $ids);
        $this->assertSame(4, DB::table('distribucion_parciales')->where('estado', 'POR_RECIBIR')->where('proceso_id', $this->proceso->id)->count());
        $this->assertSame(4, $this->proceso->parcialesEntrega()->count());
    }

    public function test_el_administrador_cambia_el_estado_de_varias_entregas_y_queda_historial(): void
    {
        $ids = $this->parciales();
        $n = $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0], $ids[1]], 'EN_TRANSITO', null);

        $this->assertSame(2, $n);
        $this->assertSame('EN_TRANSITO', $this->estadoDe($ids[0]));
        $this->assertSame('EN_TRANSITO', $this->estadoDe($ids[1]));
        $this->assertSame('POR_RECIBIR', $this->estadoDe($ids[2]));
        $h = $this->estados->historial($ids[0]);
        $this->assertCount(1, $h);
        $this->assertSame('POR_RECIBIR', $h[0]->estado_anterior);
        $this->assertSame('EN_TRANSITO', $h[0]->estado_nuevo);
        $this->assertSame($this->administrador->name, $h[0]->usuario);
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'distribucion.estado_cambiado')->count());

        // cualquier estado a cualquier otro (corregir una equivocacion)
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], 'POR_RECIBIR', null);
        $this->assertSame('POR_RECIBIR', $this->estadoDe($ids[0]));
        $this->assertCount(2, $this->estados->historial($ids[0]));
    }

    public function test_con_novedad_y_rechazado_exigen_observacion(): void
    {
        $ids = $this->parciales();
        foreach (['CON_NOVEDAD', 'RECHAZADO'] as $estado) {
            foreach ([null, '', '  ab '] as $obs) {
                try {
                    $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], $estado, $obs);
                    $this->fail('Debia exigir observacion');
                } catch (DomainException $e) {
                    $this->assertStringContainsString('observación', $e->getMessage());
                }
            }
        }
        $this->assertSame('POR_RECIBIR', $this->estadoDe($ids[0]));

        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], 'CON_NOVEDAD', 'Caja dañada en la recepción');
        $this->assertSame('CON_NOVEDAD', $this->estadoDe($ids[0]));
        $this->assertSame('Caja dañada en la recepción', $this->estados->historial($ids[0])[0]->observacion);
    }

    public function test_es_todo_o_nada_si_alguna_ya_esta_en_ese_estado(): void
    {
        $ids = $this->parciales();
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], 'ENTREGADO', null);
        try {
            $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0], $ids[1]], 'ENTREGADO', null);
            $this->fail('Debia rechazar');
        } catch (DomainException $e) {
            $this->assertStringContainsString('ya están en «Entregado»', $e->getMessage());
        }
        $this->assertSame('POR_RECIBIR', $this->estadoDe($ids[1]));
        $this->assertCount(1, $this->estados->historial($ids[0]));
        $this->assertCount(0, $this->estados->historial($ids[1]));
    }

    public function test_solo_el_administrador_asignado_puede_cambiar_estados(): void
    {
        $ids = $this->parciales();
        foreach ([$this->otroAdministrador, $this->analista, $this->unidad, $this->jefeAdmin] as $usuario) {
            $this->assertFalse($this->estados->puedeGestionar($this->proceso, $usuario));
            try {
                $this->estados->cambiarEstado($this->proceso, $usuario, [$ids[0]], 'ENTREGADO', null);
                $this->fail('Debia rechazar a '.$usuario->name);
            } catch (DomainException $e) {
                $this->assertStringContainsString('Administrador de Contrato', $e->getMessage());
            }
        }
        $this->assertSame('POR_RECIBIR', $this->estadoDe($ids[0]));
    }

    public function test_no_acepta_estados_inventados_ni_entregas_de_otro_proceso_ni_lista_vacia(): void
    {
        $ids = $this->parciales();
        foreach ([[$ids[0], 'ARCHIVADO'], [$ids[0], 'XX'], [null, 'ENTREGADO']] as [$id, $estado]) {
            try {
                $this->estados->cambiarEstado($this->proceso, $this->administrador, $id ? [$id] : [], $estado, null);
                $this->fail('Debia rechazar');
            } catch (DomainException) {
                $this->assertTrue(true);
            }
        }
        try {
            $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0], 999999], 'ENTREGADO', null);
            $this->fail('Debia rechazar');
        } catch (DomainException $e) {
            $this->assertStringContainsString('no pertenecen', $e->getMessage());
        }
        $this->assertSame('POR_RECIBIR', $this->estadoDe($ids[0]));
    }

    public function test_la_base_rechaza_estados_invalidos(): void
    {
        $ids = $this->parciales();
        try {
            DB::table('distribucion_parciales')->where('id', $ids[0])->update(['estado' => 'ARCHIVADO']);
            $this->fail('La BD debia rechazar el estado');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    public function test_el_historial_es_inmutable(): void
    {
        $ids = $this->parciales();
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], 'EN_TRANSITO', null);
        $this->expectException(QueryException::class);
        DB::table('distribucion_estados_historial')->update(['observacion' => 'cambiada']);
    }

    private function itemModelo(): \App\Models\ProcesoItem
    {
        return \App\Models\ProcesoItem::findOrFail($this->item->id);
    }

    public function test_liberado_es_un_estado_de_la_entrega_y_el_item_se_calcula(): void
    {
        $ids = $this->parciales();
        $itemId = (int) $this->item->id;
        $this->assertNull($this->estados->estadoItem($itemId));

        // se libera un establecimiento (sus dos parciales) y los demas conservan su estado
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0], $ids[1]], 'LIBERADO', null);
        $this->assertSame('LIBERADO', $this->estadoDe($ids[0]));
        $this->assertSame('POR_RECIBIR', $this->estadoDe($ids[2]));
        $this->assertNull($this->estados->estadoItem($itemId), 'el item no esta liberado mientras falten entregas');

        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[2], $ids[3]], 'LIBERADO', null);
        $this->assertSame('LIBERADO', $this->estados->estadoItem($itemId));
    }

    public function test_resumen_para_el_tablero(): void
    {
        $ids = $this->parciales();
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0], $ids[1]], 'LIBERADO', null);   // establecimiento 1 completo
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[2]], 'EN_TRANSITO', null);          // establecimiento 2: parcial 1 en transito, parcial 2 por recibir

        $r = $this->estados->resumen((int) $this->proceso->id);
        $this->assertEquals(['LIBERADO' => 2, 'EN_TRANSITO' => 1, 'POR_RECIBIR' => 1], array_filter($r['entregas']));
        $this->assertSame(100, array_sum($r['cantidad']));
        // por establecimiento: el 1 esta liberado; el 2 cuenta con su parcial menos avanzado (por recibir)
        $this->assertEquals(['LIBERADO' => 1, 'POR_RECIBIR' => 1], array_filter($r['establecimientos']));
        $this->assertSame(['LIBERADO' => 0, 'EN_CURSO' => 1], $r['items']);

        $this->assertSame('Entregas: 2 Liberados, 1 En tránsito, 1 Por recibir. Total: 4', $this->estados->textoResumen((int) $this->proceso->id));
        $this->assertStringStartsWith('Establecimientos: 1 Liberados, 1 Por recibir. Total: 2', $this->estados->textoResumen((int) $this->proceso->id, 'establecimientos'));

        // con novedad / rechazado mandan sobre el avance
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[3]], 'RECHAZADO', 'Lote rechazado en destino');
        $r = $this->estados->resumen((int) $this->proceso->id);
        $this->assertSame(1, $r['establecimientos']['RECHAZADO']);
        $this->assertSame(1, $r['establecimientos']['LIBERADO']);
    }

    public function test_sin_distribucion_el_resumen_esta_en_cero(): void
    {
        DB::table('distribucion_parciales')->delete();
        DB::table('distribucion_lineas')->delete();
        DB::table('distribuciones')->delete();
        $this->assertSame('Entregas: sin distribución.', $this->estados->textoResumen((int) $this->proceso->id));
        $this->assertSame(['LIBERADO' => 0, 'EN_CURSO' => 0], $this->estados->resumen((int) $this->proceso->id)['items']);
    }

    public function test_la_entrega_guarda_lote_y_fechas(): void
    {
        $id = $this->parciales()[0];
        DB::table('distribucion_parciales')->where('id', $id)->update([
            'lote' => 'L-2026-01', 'fecha_entrega' => '2026-12-20', 'fecha_vencimiento_lote' => '2028-06-30', 'fecha_entrega_real' => '2026-12-22',
        ]);
        $parcial = \App\Models\DistribucionParcial::findOrFail($id);
        $this->assertSame('L-2026-01', $parcial->lote);
        $this->assertSame('2028-06-30', $parcial->fecha_vencimiento_lote->format('Y-m-d'));
        $this->assertSame('2026-12-22', $parcial->fecha_entrega_real->format('Y-m-d'));
    }

    public function test_el_tipo_acta_de_liberacion_ya_no_tiene_tabla_por_item(): void
    {
        $this->assertNull(DB::selectOne("select to_regclass('liberaciones_item') as t")->t);
    }

    public function test_los_nuevos_documentos_los_registra_el_administrador_y_el_acta_de_liberacion_solo_por_su_accion(): void
    {
        $codigos = TipoDocumento::whereIn('id', app(ServicioEjecucion::class)->tiposRegistrables()->keys())->pluck('codigo')->all();
        foreach (['RECEPCION_TECNICA', 'ACTA_RECEPCION_CENTRO_LOGISTICO', 'ACTA_RECEPCION_ORIGEN', 'ACTA_REGULARIZACION', 'ACTA_PARCIAL_DEFINITIVA', 'ORDEN_DISTRIBUCION', 'PROPUESTA_ENTREGA', 'DOCUMENTO_SANITARIO_LOTE', 'FACTURA', 'INFORME_ADMINISTRACION'] as $c) {
            $this->assertContains($c, $codigos);
        }
        $this->assertContains('ACTA_LIBERACION', $codigos);

        $tipo = TipoDocumento::where('codigo', 'ORDEN_DISTRIBUCION')->firstOrFail();
        $n = app(ServicioEjecucion::class)->registrar($this->proceso, $this->administrador, (int) $tipo->id, null, [$this->pdfTemporal('orden.pdf')]);
        $this->assertSame(1, $n);
    }

    public function test_con_avance_de_entregas_no_se_puede_reemplazar_el_distributivo(): void
    {
        $this->asignar($this->proceso, $this->analista, 'COMPRAS_ANALISTA', $this->jefeAdmin);
        $this->assertFalse($this->estados->itemConAvance((int) $this->item->id));

        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$this->parciales()[0]], 'EN_TRANSITO', null);
        $this->assertTrue($this->estados->itemConAvance((int) $this->item->id));

        // aun si la entrega vuelve a «Por recibir» queda el historial: sigue habiendo avance registrado
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$this->parciales()[0]], 'POR_RECIBIR', null);
        $this->assertTrue($this->estados->itemConAvance((int) $this->item->id));

        try {
            app(ServicioDistribucion::class)->reemplazar(
                $this->proceso, $this->itemModelo(), $this->analista, ...[...$this->distributivoTemporal($this->proceso, 'CUM-X'), 'Corrección de cantidades por el requirente'],
            );
            $this->fail('Debia bloquear el reemplazo');
        } catch (DomainException $e) {
            $this->assertStringContainsString('avance de entregas', $e->getMessage());
        }
        $this->assertSame(0, DB::table('distribucion_reemplazos')->count());
        $this->assertSame(4, DB::table('distribucion_parciales')->count());
    }

    public function test_sin_avance_el_reemplazo_sigue_funcionando(): void
    {
        $this->asignar($this->proceso, $this->analista, 'COMPRAS_ANALISTA', $this->jefeAdmin);
        app(ServicioDistribucion::class)->reemplazar(
            $this->proceso, $this->itemModelo(), $this->analista, ...[...$this->distributivoTemporal($this->proceso, 'CUM-X'), 'Corrección de cantidades por el requirente'],
        );
        $this->assertSame(1, DB::table('distribucion_reemplazos')->count());
        $this->assertSame(4, DB::table('distribucion_parciales')->where('estado', 'POR_RECIBIR')->count());
    }

    public function test_resumen_del_item(): void
    {
        $ids = $this->parciales();
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0], $ids[1]], 'ENTREGADO', null);
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[2]], 'CON_NOVEDAD', 'Lote con novedad');
        $r = $this->estados->resumenItem((int) $this->item->id);
        $this->assertSame(2, $r['ENTREGADO']);
        $this->assertSame(1, $r['CON_NOVEDAD']);
        $this->assertSame(1, $r['POR_RECIBIR']);
        $this->assertSame(0, $r['RECHAZADO']);
    }

    public function test_pantalla_estados_de_entrega_y_accion_masiva(): void
    {
        $ids = $this->parciales();
        $this->estados->cambiarEstado($this->proceso, $this->administrador, array_slice($ids, 0, 3), 'ENTREGADO', null);
        $this->actingAs($this->administrador);
        $registros = $this->proceso->parcialesEntrega()->get();
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertSee('CUM-X')
            ->assertSee('Por recibir')
            ->callTableBulkAction('cambiar_estado', $registros->whereIn('id', array_slice($ids, 0, 2)), ['estado' => 'LIBERADO', 'observacion' => null]);
        $this->assertSame(2, DB::table('distribucion_parciales')->where('estado', 'LIBERADO')->count());

        // solo se libera lo ya entregado: la cuarta sigue «Por recibir»
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->callTableBulkAction('cambiar_estado', $registros->whereIn('id', [$ids[2], $ids[3]]), ['estado' => 'LIBERADO', 'observacion' => '']);
        $this->assertSame(2, DB::table('distribucion_parciales')->where('estado', 'LIBERADO')->count());

        // «Con novedad» exige observacion
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->callTableBulkAction('cambiar_estado', $registros->whereIn('id', [$ids[3]]), ['estado' => 'CON_NOVEDAD', 'observacion' => '']);
        $this->assertSame(0, DB::table('distribucion_parciales')->where('estado', 'CON_NOVEDAD')->count());
    }

    public function test_liberado_queda_oculto_mientras_no_se_habilite(): void
    {
        config(['entregas.liberacion_habilitada' => false]);
        $this->assertSame(['CON_NOVEDAD'], ServicioEstadosEntrega::estadosMasivosActivos());
        $this->assertArrayNotHasKey('LIBERADO', ServicioEstadosEntrega::estadosVisibles());

        $opciones = [];
        foreach (['orden', 'liberacion'] as $etapa) {
            try {
                app(ServicioCargaEntregas::class)->etapa($etapa);
                $opciones[] = $etapa;
            } catch (DomainException) {
            }
        }
        $this->assertSame(['orden'], $opciones);

        $ids = $this->parciales();
        $this->estados->cambiarEstado($this->proceso, $this->administrador, $ids, 'ENTREGADO', null);
        $this->actingAs($this->administrador);
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertDontSee('Liberado');
        $this->assertStringNotContainsString('Liberados', $this->estados->textoResumen((int) $this->proceso->id));
    }

    public function test_las_acciones_masivas_solo_permiten_liberado_y_con_novedad(): void
    {
        $this->assertSame(['LIBERADO', 'CON_NOVEDAD'], ServicioEstadosEntrega::ESTADOS_MASIVOS);
    }

    public function test_avance_del_item_por_establecimiento_y_por_entrega(): void
    {
        $ids = $this->parciales();
        $a = $this->estados->avanceItem((int) $this->item->id);
        $this->assertSame(['establecimientos' => 2, 'completos' => 0, 'entregas' => 4, 'entregadas' => 0], $a);

        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0], $ids[1]], 'ENTREGADO', null);
        $a = $this->estados->avanceItem((int) $this->item->id);
        $this->assertSame(1, $a['completos']);
        $this->assertSame(2, $a['entregadas']);

        $porEst = $this->estados->entregasPorEstablecimiento((int) $this->proceso->id);
        $this->assertCount(2, $porEst);
        $this->assertSame(4, array_sum(array_column($porEst, 'total')));
        $this->assertSame(2, array_sum(array_column($porEst, 'entregadas')));
    }

    public function test_los_filtros_de_establecimiento_y_provincia_y_la_agrupacion(): void
    {
        $this->actingAs($this->administrador);
        $est = DB::table('distribucion_lineas')->orderBy('id')->value('establecimiento_id');
        $prov = DB::table('establecimientos')->where('id', $est)->value('provincia');
        $prueba = Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class]);
        $prueba->assertCanSeeTableRecords($this->proceso->parcialesEntrega()->get())
            ->assertSee('entrega(s) (parciales)');
        $dePrimero = $this->proceso->parcialesEntrega()->whereHas('linea', fn ($l) => $l->where('establecimiento_id', $est))->get();
        $otros = $this->proceso->parcialesEntrega()->whereDoesntHave('linea', fn ($l) => $l->where('establecimiento_id', $est))->get();
        $prueba->filterTable('establecimiento', $est)
            ->assertCanSeeTableRecords($dePrimero)
            ->assertCanNotSeeTableRecords($otros);
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->filterTable('provincia', $prov)
            ->assertCanSeeTableRecords($dePrimero);
    }

    public function test_quien_no_es_el_administrador_no_ve_la_accion_masiva(): void
    {
        $this->actingAs($this->analista);
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertSee('CUM-X')
            ->assertDontSee('Cambiar estado');
    }

    public function test_pestana_distribucion_muestra_avance_y_el_item_liberado(): void
    {
        $ids = $this->parciales();
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], 'ENTREGADO', null);
        $this->actingAs($this->administrador);
        Livewire::test(DistribucionRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertSee('0 de 2 establecimientos completos · 1 de 4 entregas (parciales) entregadas')
            ->assertDontSee('Liberado');

        $this->estados->cambiarEstado($this->proceso, $this->administrador, array_slice($ids, 0, 4), 'LIBERADO', null);
        Livewire::test(DistribucionRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertSee('2 de 2 establecimientos completos · 4 de 4 entregas (parciales) entregadas, 4 liberadas')
            ->assertSee('Liberado');
    }

    public function test_la_pantalla_de_estados_muestra_el_resumen(): void
    {
        $this->estados->cambiarEstado($this->proceso, $this->administrador, array_slice($this->parciales(), 0, 3), 'EN_TRANSITO', null);
        $this->actingAs($this->administrador);
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertSee('Entregas: 3 En tránsito, 1 Por recibir. Total: 4');
    }

    // ---- cantidad entregada y reporte (20j) ----

    private function cantidadEntregada(int $id): ?int
    {
        $v = DB::table('distribucion_parciales')->where('id', $id)->value('cantidad_entregada');

        return $v === null ? null : (int) $v;
    }

    public function test_la_cantidad_entregada_se_llena_sola_al_pasar_a_entregado_y_se_limpia_al_volver_atras(): void
    {
        $ids = $this->parciales();
        $cantidad = (int) DB::table('distribucion_parciales')->where('id', $ids[0])->value('cantidad');
        $this->assertNull($this->cantidadEntregada($ids[0]));

        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], 'EN_TRANSITO', null);
        $this->assertNull($this->cantidadEntregada($ids[0]));
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], 'ENTREGADO', null);
        $this->assertSame($cantidad, $this->cantidadEntregada($ids[0]));
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], 'EN_TRANSITO', null);
        $this->assertNull($this->cantidadEntregada($ids[0]));
    }

    public function test_el_administrador_corrige_la_cantidad_entregada_con_observacion_e_historial(): void
    {
        $ids = $this->parciales();
        $cantidad = (int) DB::table('distribucion_parciales')->where('id', $ids[0])->value('cantidad');
        $requerida = (int) DB::table('distribucion_lineas')->where('id', DB::table('distribucion_parciales')->where('id', $ids[0])->value('linea_id'))->value('cantidad_requerida');
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], 'ENTREGADO', null);

        $this->estados->corregirCantidadEntregada($this->proceso, $this->administrador, $ids[0], $cantidad - 1, 'Faltó una caja en la recepción');
        $this->assertSame($cantidad - 1, $this->cantidadEntregada($ids[0]));
        $h = $this->estados->historial($ids[0]);
        $this->assertSame('Faltó una caja en la recepción', $h[0]->observacion);
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'distribucion.cantidad_entregada_corregida')->count());

        $casos = [
            'sin observación' => fn () => $this->estados->corregirCantidadEntregada($this->proceso, $this->administrador, $ids[0], 1, ''),
            'más de lo que le corresponde al establecimiento' => fn () => $this->estados->corregirCantidadEntregada($this->proceso, $this->administrador, $ids[0], $requerida + 1, 'Llegó de más'),
            'negativa' => fn () => $this->estados->corregirCantidadEntregada($this->proceso, $this->administrador, $ids[0], -1, 'Dato mal digitado'),
            'la misma cantidad' => fn () => $this->estados->corregirCantidadEntregada($this->proceso, $this->administrador, $ids[0], $cantidad - 1, 'Sin cambios'),
            'otro administrador' => fn () => $this->estados->corregirCantidadEntregada($this->proceso, $this->otroAdministrador, $ids[0], 1, 'No me corresponde'),
            'entrega aún por recibir' => fn () => $this->estados->corregirCantidadEntregada($this->proceso, $this->administrador, $ids[1], 1, 'Todavía no llega'),
        ];
        foreach ($casos as $nombre => $accion) {
            try {
                $accion();
                $this->fail("Debía rechazar: {$nombre}");
            } catch (DomainException) {
                $this->assertSame($cantidad - 1, $this->cantidadEntregada($ids[0]), $nombre);
            }
        }
    }

    public function test_la_entrega_puede_ser_el_total_del_establecimiento_pero_no_mas(): void
    {
        $p = DB::table('distribucion_parciales')->orderBy('id')->first();
        $hermanos = DB::table('distribucion_parciales')->where('linea_id', $p->linea_id)->orderBy('numero_parcial')->get();
        $this->assertGreaterThan(1, $hermanos->count(), 'la prueba necesita un establecimiento con dos parciales');
        $requerida = (int) DB::table('distribucion_lineas')->where('id', $p->linea_id)->value('cantidad_requerida');
        [$uno, $dos] = [(int) $hermanos[0]->id, (int) $hermanos[1]->id];

        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$uno], 'ENTREGADO', null);
        // se entregó todo el establecimiento de una vez: más que lo programado en el parcial 1
        $this->estados->corregirCantidadEntregada($this->proceso, $this->administrador, $uno, $requerida, 'Se entregó todo junto');
        $this->assertSame($requerida, $this->cantidadEntregada($uno));
        $this->assertGreaterThan((int) $hermanos[0]->cantidad, $this->cantidadEntregada($uno));

        // el parcial 2 ya no tiene nada por entregar: pasa a Entregado con 0 y no admite más
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$dos], 'ENTREGADO', null);
        $this->assertSame(0, $this->cantidadEntregada($dos));
        $this->expectException(DomainException::class);
        $this->estados->corregirCantidadEntregada($this->proceso, $this->administrador, $dos, 1, 'No cabe');
    }

    public function test_la_base_rechaza_entregar_mas_de_lo_que_le_corresponde_al_establecimiento(): void
    {
        $p = DB::table('distribucion_parciales')->orderBy('id')->first();
        $requerida = (int) DB::table('distribucion_lineas')->where('id', $p->linea_id)->value('cantidad_requerida');
        $this->expectException(QueryException::class);
        DB::table('distribucion_parciales')->where('id', $p->id)->update(['estado' => 'CON_NOVEDAD', 'cantidad_entregada' => $requerida + 1]);
    }

    public function test_el_reporte_cuenta_planificadas_confirmadas_y_realizadas(): void
    {
        $ids = $this->parciales();
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0], $ids[1]], 'EN_TRANSITO', null);
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], 'ENTREGADO', null);
        $c0 = (int) DB::table('distribucion_parciales')->where('id', $ids[0])->value('cantidad');
        $this->estados->corregirCantidadEntregada($this->proceso, $this->administrador, $ids[0], max(0, $c0 - 1), 'Llegó una unidad menos');

        $h = app(ServicioReporteEntregas::class)->hojas($this->proceso->id);
        $this->assertSame(['Resumen', 'Por ítem', 'Entregas'], array_keys($h));
        $resumen = array_column($h['Resumen'], 1, 0);
        $this->assertSame(4, $resumen['Número de entregas planificadas']);
        $this->assertSame(2, $resumen['Número de entregas confirmadas']);
        $this->assertSame(1, $resumen['Número de entregas realizadas']);
        $this->assertSame(max(0, $c0 - 1), $resumen['Cantidad total entregada realizada']);
        $this->assertSame((int) DB::table('distribucion_parciales')->sum('cantidad'), $resumen['Cantidad total planificada']);
        $this->assertCount(5, $h['Entregas'], 'encabezado + 4 entregas');
        $this->assertCount(2, $h['Por ítem'], 'encabezado + 1 ítem');
        $ruta = app(ServicioReporteEntregas::class)->generar($this->proceso->id);
        $this->assertFileExists($ruta);
        @unlink($ruta);
    }

    public function test_la_pantalla_ofrece_la_cantidad_entregada_y_el_reporte(): void
    {
        $ids = $this->parciales();
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], 'ENTREGADO', null);
        $this->actingAs($this->administrador);
        $t = Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso, 'pageClass' => ViewProceso::class]);
        $t->assertTableActionVisible('cantidad_entregada', $ids[0])->assertTableActionHidden('cantidad_entregada', $ids[1])
            ->callTableAction('cantidad_entregada', $ids[0], ['cantidad_entregada' => 0, 'observacion' => 'No llegó nada'])
            ->assertHasNoTableActionErrors();
        $this->assertSame(0, $this->cantidadEntregada($ids[0]));
    }

    public function test_la_pestana_estados_de_entrega_exige_administrador_asignado_y_no_la_ve_la_unidad(): void
    {
        $proceso = $this->proceso->fresh();

        $this->actingAs($this->analista);
        $this->assertTrue(EstadosEntregaRelationManager::canViewForRecord($proceso, ViewProceso::class));

        $this->actingAs($this->unidad);
        $this->assertFalse(EstadosEntregaRelationManager::canViewForRecord($proceso, ViewProceso::class));
        $this->assertFalse(DistribucionRelationManager::canViewForRecord($proceso, ViewProceso::class));

        // sin Administrador de Contrato asignado la pestaña desaparece
        DB::table('asignaciones_proceso')->where('proceso_id', $proceso->id)
            ->whereIn('rol_id', DB::table('roles')->where('codigo', 'ADMIN_CONTRATO')->pluck('id'))->update(['activo' => false]);
        $this->actingAs($this->analista);
        $this->assertFalse(EstadosEntregaRelationManager::canViewForRecord($proceso, ViewProceso::class));
    }
}
