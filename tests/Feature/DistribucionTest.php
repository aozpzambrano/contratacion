<?php

namespace Tests\Feature;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Filament\Resources\Procesos\RelationManagers\DistribucionRelationManager;
use App\Models\Distribucion;
use App\Models\Documento;
use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Models\User;
use App\Services\ServicioDistribucion;
use App\Services\ServicioDocumento;
use App\Services\ServicioProceso;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** El Distributivo (Excel por item) genera la distribucion por establecimiento y sus parciales; si algo no cuadra se rechaza completo. */
class DistribucionTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private const ENCABEZADO = ['CUM/CUDIM', 'DESCRIPCIÓN', 'MED/DM', 'UNICODIGO', 'ESTABLECIMIENTO', 'CANTIDAD REQUERIDA', 'PARCIAL 1', 'PARCIAL 2'];

    private ServicioProceso $procesos;

    private User $unidad;

    private User $analista;

    private User $jefe;

    private Proceso $proceso;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ServicioDocumento::DISCO);
        $this->procesos = app(ServicioProceso::class);
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $this->jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();

        $p = $this->proceso($this->unidad, 'Medicamentos para distribuir');
        $this->asignar($p, $this->unidad, 'UNIDAD_REQUIRENTE', $this->unidad);
        foreach (['INFORME_NECESIDAD', 'ESPECIFICACIONES_TECNICAS'] as $tipo) {
            [$ruta] = $this->pdfTemporal($tipo.'.pdf', "%PDF-1.4\n{$tipo}");
            app(ServicioDocumento::class)->crearDocumento($p, TipoDocumento::where('codigo', $tipo)->firstOrFail(), null, $ruta, $tipo.'.pdf', null, $this->unidad);
        }
        $this->procesos->aplicarTransicion($p->fresh(), \App\Models\TransicionProceso::where('codigo', 'enviar_a_revision')->firstOrFail(), $this->unidad);
        $this->procesos->asignarAnalista($p->fresh(), $this->analista, $this->jefe);
        $this->procesos->aplicarTransicion($p->fresh(), \App\Models\TransicionProceso::where('codigo', 'validar_documentacion')->firstOrFail(), $this->analista);
        $this->proceso = $p->fresh();
        $this->establecimientosPrueba();
        $this->itemDelProceso($this->proceso, 'CUM-X', 100);
    }

    /** Filas del Excel: [UNICODIGO, requerida, parcial 1, parcial 2] para el CUM indicado. */
    private function excel(array $reparto, string $cum = 'CUM-X', string $nombre = 'distributivo.xlsx'): array
    {
        $filas = [self::ENCABEZADO];
        foreach ($reparto as [$codigo, $requerida, $p1, $p2]) {
            $filas[] = [$cum, 'Item de prueba', 'MED', $codigo, 'ESTABLECIMIENTO', $requerida, $p1, $p2];
        }

        return $this->xlsxTemporal($filas, $nombre);
    }

    private function remitir(array $distributivos): void
    {
        $this->remitirLegalizados($this->proceso, $this->unidad, [24], 'AIL-9', $distributivos);
    }

    private function sinCambios(): void
    {
        $this->assertSame(0, DB::table('distribuciones')->count());
        $this->assertSame(0, DB::table('distribucion_lineas')->count());
        $this->assertSame(0, Documento::where('proceso_id', $this->proceso->id)->whereHas('tipoDocumento', fn ($q) => $q->where('codigo', 'DISTRIBUTIVO'))->count());
        $this->assertSame('PARA_LEGALIZAR', $this->proceso->fresh()->estadoProceso->codigo);
    }

    public function test_remitir_genera_la_distribucion_por_establecimiento_y_parciales(): void
    {
        $this->remitir([$this->excel([['T0001', 60, 24, 36], ['T0002', 40, 16, 24]])]);

        $this->assertSame('LEGALIZADO', $this->proceso->fresh()->estadoProceso->codigo);
        $d = Distribucion::firstOrFail();
        $item = DB::table('proceso_items')->where('proceso_id', $this->proceso->id)->where('cum', 'CUM-X')->first();
        $this->assertSame((int) $item->id, (int) $d->proceso_item_id);
        $this->assertSame(2, (int) $d->numero_entregas);
        $this->assertSame(100, (int) $d->total_cantidad);
        $this->assertSame(2, (int) $d->total_establecimientos);
        $this->assertSame('DISTRIBUTIVO', $d->documento->tipoDocumento->codigo);
        $this->assertSame(2, $d->lineas()->count());
        $porParcial = DB::table('distribucion_parciales as p')->join('distribucion_lineas as l', 'l.id', '=', 'p.linea_id')
            ->where('l.distribucion_id', $d->id)->groupBy('p.numero_parcial')->selectRaw('p.numero_parcial, sum(p.cantidad) as total')->pluck('total', 'numero_parcial');
        $this->assertSame([1 => 40, 2 => 60], $porParcial->map(fn ($v) => (int) $v)->all());
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'distribucion.generada')->where('entidad_id', $d->id)->count());
    }

    public function test_entrega_total_o_sin_columnas_de_parciales_es_una_sola_entrega(): void
    {
        $filas = [['CUM/CUDIM', 'UNICODIGO', 'CANTIDAD REQUERIDA', 'ENTREGA TOTAL'], ['CUM-X', 'T0001', 70, 70], ['CUM-X', 'T0002', 30, 30]];
        $this->remitir([$this->xlsxTemporal($filas)]);
        $d = Distribucion::firstOrFail();
        $this->assertSame(1, (int) $d->numero_entregas);
        $this->assertSame(2, DB::table('distribucion_parciales')->where('numero_parcial', 1)->count());
        $this->assertSame(0, DB::table('distribucion_parciales')->where('numero_parcial', '>', 1)->count());
    }

    public function test_acepta_titulos_antes_del_encabezado_codigos_numericos_filas_de_totales_y_parciales_en_cero(): void
    {
        DB::table('establecimientos')->insert(['codigo' => '000101', 'entidad' => 'HOSPITAL NUMERICO', 'nivel' => 2, 'tipologia' => 'HOSPITAL', 'provincia' => 'AZUAY', 'canton' => 'CUENCA', 'parroquia' => 'X']);
        $filas = [
            ['DISTRIBUTIVO DE PRUEBA'], [],
            self::ENCABEZADO,
            ['CUM-X', 'Item', 'MED', 101, 'A', 60, 60, 0],
            ['cum-x ', 'Item', 'MED', ' T0001 ', 'B', 40, 0, 40],
            ['CUM-X', 'Item', 'MED', 'T0002', 'C', 0, 0, 0],   // sin cantidad: no recibe el item
            ['', '', '', '', 'TOTAL', 100, 60, 40],            // fila de totales
            ['CUM-X', '', '', '', 'TOTAL', '=SUM(F4:F6)', '=SUM(G4:G6)', '=SUM(H4:H6)'], // total que repite el CUM y trae formulas
            ['', '', '', '', '', 100, 60, 40],                  // total sin etiqueta ni establecimiento
        ];
        $this->remitir([$this->xlsxTemporal($filas)]);
        $d = Distribucion::firstOrFail();
        $this->assertSame(2, (int) $d->total_establecimientos);
        $this->assertSame(2, (int) $d->numero_entregas);
        $this->assertSame(['000101', 'T0001'], $d->lineas()->with('establecimiento')->orderBy('id')->get()->pluck('establecimiento.codigo')->all());
    }

    public function test_si_algo_no_cuadra_se_rechaza_todo_el_archivo_sin_guardar_nada(): void
    {
        DB::table('establecimientos')->where('codigo', 'T0002')->update(['activo' => false]);
        $casos = [
            'establecimiento inexistente' => [[['T0001', 50, 20, 30], ['T9999', 50, 20, 30]], 'no existe(n) en el catálogo de establecimientos: T9999'],
            'establecimiento inactivo' => [[['T0001', 50, 20, 30], ['T0002', 50, 20, 30]], 'inactivo(s): T0002'],
            'suma distinta a la del item' => [[['T0001', 60, 24, 36]], 'no coincide con la cantidad del ítem CUM-X en el proceso (100)'],
            'parciales que no suman' => [[['T0001', 100, 40, 50]], 'no suman la cantidad requerida (100)'],
            'codigo repetido' => [[['T0001', 50, 20, 30], ['T0001', 50, 20, 30]], 'el UNICODIGO T0001 está repetido'],
            'cantidad no numerica' => [[['T0001', 'abc', 20, 30]], 'la CANTIDAD REQUERIDA debe ser un número entero'],
        ];
        foreach ($casos as $nombre => [$reparto, $mensaje]) {
            try {
                $this->remitir([$this->excel($reparto)]);
                $this->fail("Debio rechazar: {$nombre}");
            } catch (DomainException $e) {
                $this->assertStringContainsString('se rechazó el archivo completo', $e->getMessage(), $nombre);
                $this->assertStringContainsString($mensaje, $e->getMessage(), $nombre);
            }
            $this->sinCambios();
        }
    }

    public function test_informa_todas_las_filas_con_problemas(): void
    {
        try {
            $this->remitir([$this->excel([['T0001', 40, 10, 10], ['T0002', 'x', 1, 1], ['T0001', 60, 30, 30]])]);
            $this->fail('Debio rechazar el archivo');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Fila 2: los parciales (10 + 10 = 20) no suman la cantidad requerida (40)', $e->getMessage());
            $this->assertStringContainsString('Fila 3: la CANTIDAD REQUERIDA debe ser un número entero', $e->getMessage());
            $this->assertStringContainsString('Fila 4: el UNICODIGO T0001 está repetido (primera vez en la fila 2)', $e->getMessage());
        }
        $this->sinCambios();
    }

    public function test_cum_ajeno_varios_cum_encabezado_faltante_archivo_danado_y_cum_repetido_en_dos_archivos(): void
    {
        $this->itemDelProceso($this->proceso, 'CUM-Y', 50);
        $casos = [
            'cum que no es del proceso' => [fn () => [$this->excel([['T0001', 100, 40, 60]], 'CUM-ZZZ')], 'no corresponde a ningún ítem del proceso'],
            'dos cum en un archivo' => [fn () => [$this->xlsxTemporal([self::ENCABEZADO, ['CUM-X', 'a', 'MED', 'T0001', 'A', 100, 40, 60], ['CUM-Y', 'a', 'MED', 'T0002', 'B', 50, 20, 30]])], 'un solo CUM'],
            'sin encabezado' => [fn () => [$this->xlsxTemporal([['hola', 'mundo'], ['1', '2']])], 'no se encontró el encabezado'],
            'archivo danado' => [fn () => [$this->pdfTemporal('distributivo.xlsx', 'esto no es un excel')], 'no se pudo leer el archivo'],
            'mismo cum en dos archivos' => [fn () => [$this->excel([['T0001', 100, 40, 60]], 'CUM-X', 'uno.xlsx'), $this->excel([['T0002', 100, 40, 60]], 'CUM-X', 'dos.xlsx')], 'ya viene en el archivo «uno.xlsx»'],
        ];
        foreach ($casos as $nombre => [$archivos, $mensaje]) {
            try {
                $this->remitir($archivos());
                $this->fail("Debio rechazar: {$nombre}");
            } catch (DomainException $e) {
                $this->assertStringContainsString($mensaje, $e->getMessage(), $nombre);
            }
            $this->sinCambios();
        }
    }

    public function test_un_distributivo_por_item_y_el_item_no_se_distribuye_dos_veces(): void
    {
        $this->itemDelProceso($this->proceso, 'CUM-Y', 50);
        $this->remitir([$this->excel([['T0001', 100, 40, 60]], 'CUM-X', 'x.xlsx'), $this->excel([['T0002', 50, 20, 30]], 'CUM-Y', 'y.xlsx')]);
        $this->assertSame(2, Distribucion::count());
        $this->assertSame(['CUM-X', 'CUM-Y'], Distribucion::with('item')->get()->pluck('item.cum')->sort()->values()->all());

        // el mismo item no se puede volver a distribuir
        $tipo = TipoDocumento::where('codigo', 'DISTRIBUTIVO')->firstOrFail();
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('el ítem CUM-X ya tiene su distribución cargada');
        app(ServicioDistribucion::class)->analizar($this->proceso, [$this->excel([['T0001', 100, 40, 60]], 'CUM-X')], $tipo);
    }

    public function test_la_base_exige_que_los_parciales_y_el_total_cuadren(): void
    {
        $this->remitir([$this->excel([['T0001', 100, 40, 60]])]);
        $linea = DB::table('distribucion_lineas')->first();

        // un parcial que deja de sumar la cantidad requerida
        try {
            DB::transaction(function () use ($linea) {
                DB::table('distribucion_parciales')->where('linea_id', $linea->id)->where('numero_parcial', 1)->update(['cantidad' => 10]);
                DB::statement('SET CONSTRAINTS ALL IMMEDIATE'); // en produccion se comprueba al confirmar; la prueba corre dentro de una transaccion
            });
            $this->fail('La base debio rechazar el parcial');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('no coincide con la cantidad requerida', $e->getMessage());
        }
        // una cantidad por establecimiento que deja de sumar la cantidad del item
        try {
            DB::transaction(function () use ($linea) {
                DB::table('distribucion_lineas')->where('id', $linea->id)->update(['cantidad_requerida' => 90]);
                DB::table('distribucion_parciales')->where('linea_id', $linea->id)->where('numero_parcial', 2)->update(['cantidad' => 50]);
                DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
            });
            $this->fail('La base debio rechazar la distribucion');
        } catch (\Illuminate\Database\QueryException $e) {
            $this->assertStringContainsString('La distribucion suma 90 y la cantidad del item es 100', $e->getMessage());
        }
    }

    public function test_el_distributivo_ya_no_se_sube_suelto_ni_admite_versiones(): void
    {
        $this->assertFalse(app(ServicioDocumento::class)->tiposDisponibles($this->proceso, $this->unidad)->contains(
            fn ($nombre, $id) => TipoDocumento::find($id)->codigo === 'DISTRIBUTIVO'
        ));

        $this->remitir([$this->excel([['T0001', 100, 40, 60]])]);
        $doc = Distribucion::firstOrFail()->documento;
        foreach ([$this->unidad, $this->analista, $this->jefe] as $usuario) {
            $this->assertFalse(app(ServicioDocumento::class)->puedeAgregarVersion($doc, $usuario));
        }
    }

    public function test_exporta_la_distribucion_completa_a_excel(): void
    {
        $this->remitir([$this->excel([['T0001', 60, 24, 36], ['T0002', 40, 16, 24]])]);
        $ruta = app(ServicioDistribucion::class)->exportar(Distribucion::firstOrFail());

        $lector = new Reader;
        $lector->open($ruta);
        $filas = [];
        foreach ($lector->getSheetIterator() as $hoja) {
            foreach ($hoja->getRowIterator() as $fila) {
                $filas[] = $fila->toArray();
            }
            break;
        }
        $lector->close();
        @unlink($ruta);

        $this->assertCount(3, $filas);
        $this->assertSame('UBICACIÓN', $filas[0][7]);
        $this->assertSame('PARCIAL 2', $filas[0][12]);
        $this->assertSame('T0001', $filas[1][2]);
        $this->assertSame(60, (int) $filas[1][10]);
        $this->assertSame(24, (int) $filas[1][11]);
        $this->assertSame(24, (int) $filas[2][12]);
    }

    public function test_el_proceso_muestra_la_distribucion_de_cada_item(): void
    {
        $this->itemDelProceso($this->proceso, 'CUM-Y', 50);
        $this->remitir([$this->excel([['T0001', 100, 40, 60]], 'CUM-X')]);

        $this->actingAs($this->analista);
        $items = DB::table('proceso_items')->where('proceso_id', $this->proceso->id)->orderBy('numero_linea')->get();
        $this->assertCount(2, $items);
        Livewire::test(DistribucionRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertSee('CUM-X')
            ->assertSee('CUM-Y')
            ->assertDontSee('Generada')
            ->assertDontSee('Sin distribución');
    }
    // ---- reemplazo del distributivo (entrega 19a) ----

    private function reemplazar(array $archivo, string $novedad = 'Se corrige la cantidad de los establecimientos', ?User $usuario = null, string $cum = 'CUM-X'): void
    {
        $item = \App\Models\ProcesoItem::where('proceso_id', $this->proceso->id)->where('cum', $cum)->firstOrFail();
        app(ServicioDistribucion::class)->reemplazar($this->proceso->fresh(), $item, $usuario ?? $this->analista, $archivo[0], $archivo[1], $novedad);
    }

    public function test_el_analista_reemplaza_la_distribucion_con_novedad_y_queda_historial(): void
    {
        $this->remitir([$this->excel([['T0001', 60, 24, 36], ['T0002', 40, 16, 24]])]);
        $anterior = Distribucion::firstOrFail();
        $this->assertTrue(app(ServicioDistribucion::class)->puedeReemplazar($this->proceso->fresh(), $this->analista));

        $this->reemplazar($this->excel([['T0001', 100, 100, 0]], 'CUM-X', 'corregido.xlsx'), '  Se concentra la entrega en un solo establecimiento ');

        $nueva = Distribucion::firstOrFail();
        $this->assertNotSame($anterior->id, $nueva->id);
        $this->assertSame(1, Distribucion::count());
        $this->assertSame(1, (int) $nueva->total_establecimientos);
        $this->assertSame(100, (int) $nueva->total_cantidad);
        $this->assertSame(1, DB::table('distribucion_lineas')->count());

        $r = DB::table('distribucion_reemplazos')->first();
        $this->assertSame('Se concentra la entrega en un solo establecimiento', $r->novedad);
        $this->assertSame((int) $anterior->documento_id, (int) $r->documento_anterior_id);
        $this->assertSame((int) $nueva->documento_id, (int) $r->documento_nuevo_id);
        $this->assertSame([2, 1], [(int) $r->establecimientos_anterior, (int) $r->establecimientos_nuevo]);
        $this->assertSame($this->analista->id, (int) $r->user_id);
        // el documento anterior se conserva
        $this->assertNotNull(Documento::find($anterior->documento_id));
        $this->assertStringContainsString('reemplazo 1', Documento::findOrFail($nueva->documento_id)->titulo);
        $this->assertDatabaseHas('auditoria', ['evento' => 'distribucion.reemplazada', 'entidad_id' => $nueva->id]);

        // un segundo reemplazo se numera y el historial no admite cambios
        $this->reemplazar($this->excel([['T0001', 50, 50, 0], ['T0002', 50, 50, 0]]), 'Vuelve a repartirse en dos establecimientos');
        $this->assertSame(2, DB::table('distribucion_reemplazos')->count());
        $this->assertStringContainsString('reemplazo 2', Documento::findOrFail(Distribucion::firstOrFail()->documento_id)->titulo);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('distribucion_reemplazos')->update(['novedad' => 'cambiada a escondidas']);
    }

    public function test_el_reemplazo_exige_novedad_y_permiso_y_no_cambia_nada_si_falla(): void
    {
        $this->remitir([$this->excel([['T0001', 60, 24, 36], ['T0002', 40, 16, 24]])]);
        $anterior = Distribucion::firstOrFail();
        $servicio = app(ServicioDistribucion::class);

        foreach ([$this->unidad, $this->jefe] as $usuario) {
            $this->assertFalse($servicio->puedeReemplazar($this->proceso->fresh(), $usuario));
        }
        $casos = [
            'sin permiso' => [fn () => $this->reemplazar($this->excel([['T0001', 100, 40, 60]]), 'Se corrige el reparto', $this->unidad), 'No puede reemplazar'],
            'novedad corta' => [fn () => $this->reemplazar($this->excel([['T0001', 100, 40, 60]]), 'corregir'), 'Registre la novedad'],
            'archivo con novedades' => [fn () => $this->reemplazar($this->excel([['T0001', 70, 24, 36], ['T0002', 40, 16, 24]])), 'se rechazó el archivo completo'],
            'item sin distribucion' => [function () {
                $this->itemDelProceso($this->proceso, 'CUM-Y', 50);
                $this->reemplazar($this->excel([['T0001', 50, 20, 30]], 'CUM-Y'), 'Se corrige el reparto', null, 'CUM-Y');
            }, 'no tiene distribución cargada'],
        ];
        foreach ($casos as $nombre => [$accion, $mensaje]) {
            try {
                $accion();
                $this->fail("{$nombre}: debió rechazarse");
            } catch (DomainException $e) {
                $this->assertStringContainsString($mensaje, $e->getMessage(), $nombre);
            }
        }

        $this->assertSame($anterior->id, Distribucion::firstOrFail()->id);
        $this->assertSame(0, DB::table('distribucion_reemplazos')->count());
        $this->assertSame(2, DB::table('distribucion_lineas')->count());
    }

    public function test_un_archivo_de_otro_cum_no_reemplaza_la_distribucion_de_este_item(): void
    {
        $this->itemDelProceso($this->proceso, 'CUM-Y', 50);
        $this->remitir([$this->excel([['T0001', 100, 40, 60]], 'CUM-X'), $this->excel([['T0001', 50, 20, 30]], 'CUM-Y', 'y.xlsx')]);
        $this->assertSame(2, Distribucion::count());

        try {
            $this->reemplazar($this->excel([['T0001', 50, 20, 30]], 'CUM-Y', 'y2.xlsx'));   // se carga en el item CUM-X
            $this->fail('debió rechazarse');
        } catch (DomainException $e) {
            $this->assertStringContainsString('corresponde al CUM CUM-Y, no al ítem CUM-X', $e->getMessage());
            $this->assertStringContainsString('se rechazó el archivo completo', $e->getMessage());
        }
        $this->assertSame(0, DB::table('distribucion_reemplazos')->count());

        // el item correcto si se puede reemplazar
        $this->reemplazar($this->excel([['T0002', 50, 20, 30]], 'CUM-Y', 'y3.xlsx'), 'El establecimiento correcto es T0002', null, 'CUM-Y');
        $this->assertSame(1, DB::table('distribucion_reemplazos')->count());
    }

    public function test_la_pestana_muestra_la_accion_de_reemplazo_solo_al_analista_asignado(): void
    {
        $this->remitir([$this->excel([['T0001', 100, 40, 60]])]);

        $this->actingAs($this->analista);
        $item = \App\Models\ProcesoItem::where('proceso_id', $this->proceso->id)->where('cum', 'CUM-X')->firstOrFail();
        Livewire::test(DistribucionRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertTableActionVisible('reemplazar', $item);

        // el Jefe de Compras ve la pestaña pero no reemplaza; la Unidad Requirente ya no la ve
        $this->actingAs($this->jefe);
        Livewire::test(DistribucionRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertTableActionVisible('detalle', $item)
            ->assertTableActionHidden('reemplazar', $item);
        $this->actingAs($this->unidad);
        $this->assertFalse(DistribucionRelationManager::canViewForRecord($this->proceso->fresh(), ViewProceso::class));
    }

    public function test_la_pestana_distribucion_aparece_solo_despues_de_cargar_el_excel(): void
    {
        $this->actingAs($this->analista);
        $this->assertFalse(DistribucionRelationManager::canViewForRecord($this->proceso->fresh(), ViewProceso::class));

        $this->remitir([$this->excel([['T0001', 100, 40, 60]], 'CUM-X')]);

        $this->actingAs($this->analista);
        $this->assertTrue(DistribucionRelationManager::canViewForRecord($this->proceso->fresh(), ViewProceso::class));

        // la Unidad Requirente no ve la pestaña
        $this->actingAs($this->unidad);
        $this->assertFalse(DistribucionRelationManager::canViewForRecord($this->proceso->fresh(), ViewProceso::class));
    }
}
