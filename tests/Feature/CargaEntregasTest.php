<?php

namespace Tests\Feature;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Filament\Resources\Procesos\RelationManagers\EstadosEntregaRelationManager;
use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Models\User;
use App\Services\ServicioCargaEntregas;
use App\Services\ServicioDistribucion;
use App\Services\ServicioDocumento;
use App\Services\ServicioEntregas;
use App\Services\ServicioEstadosEntrega;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Reader\XLSX\Reader;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Carga masiva de la orden de distribucion: Excel (actualiza lote y fechas, deja En transito) + PDF legalizado (respaldo). */
class CargaEntregasTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private const ENCABEZADO = ['CUM/CUDIM', 'DESCRIPCIÓN', 'MED/DM', 'UNICODIGO', 'ESTABLECIMIENTO', 'PROVINCIA', 'CANTON', 'PARROQUIA', 'NIVEL', 'TIPO_ENTIDAD', 'CANTIDAD REQUERIDA', 'PARCIAL', 'LOTE', 'FECHA DE ENTREGA', 'FECHA DE VENCIMIENTO DEL LOTE'];

    private ServicioEstadosEntrega $estados;

    private ServicioCargaEntregas $carga;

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
        $this->carga = app(ServicioCargaEntregas::class);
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

    /** Filas del Excel de la orden con los datos reales de la distribucion: [lote, entrega, vencimiento] por parcial (en orden de id). */
    private function filas(array $datos, array $cambios = []): array
    {
        $filas = [self::ENCABEZADO];
        $parciales = DB::table('distribucion_parciales as p')
            ->join('distribucion_lineas as l', 'l.id', '=', 'p.linea_id')
            ->join('establecimientos as e', 'e.id', '=', 'l.establecimiento_id')
            ->orderBy('p.id')->select('p.id', 'p.numero_parcial', 'l.cantidad_requerida', 'e.*')->get();
        foreach ($parciales as $i => $p) {
            [$lote, $entrega, $vence] = $datos[$i] ?? ['', '', ''];
            $fila = ['CUM-X', 'Item de prueba CUM-X', 'MED', $p->codigo, $p->entidad, $p->provincia, $p->canton, $p->parroquia, $p->nivel, $p->tipologia,
                (int) $p->cantidad_requerida, (int) $p->numero_parcial, $lote, $entrega, $vence];
            foreach ($cambios[$i] ?? [] as $columna => $valor) {
                $fila[$columna] = $valor;
            }
            $filas[] = $fila;
        }

        return $filas;
    }

    private function todasConDatos(): array
    {
        return array_fill(0, 4, ['L-01', '20/12/2026', '30/06/2028']);
    }

    private function cargar(array $filas, ?User $usuario = null, string $nombre = 'orden.xlsx'): array
    {
        return $this->carga->cargar($this->proceso, $usuario ?? $this->administrador, 'orden', $this->xlsxTemporal($filas, $nombre), $this->pdfTemporal('orden_legalizada.pdf'));
    }

    private function sinCambios(): void
    {
        $this->assertSame(4, DB::table('distribucion_parciales')->where('estado', 'POR_RECIBIR')->count());
        $this->assertSame(0, DB::table('distribucion_estados_historial')->count());
        $this->assertSame(0, DB::table('documentos as d')->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')->where('t.codigo', 'ORDEN_DISTRIBUCION')->count());
    }

    private function rechaza(array $filas, string $mensaje): void
    {
        try {
            $this->cargar($filas);
            $this->fail('Debia rechazar el archivo');
        } catch (DomainException $e) {
            $this->assertStringContainsString($mensaje, $e->getMessage());
        }
        $this->sinCambios();
    }

    public function test_la_orden_deja_las_entregas_en_transito_con_lote_y_fechas(): void
    {
        $r = $this->cargar($this->filas($this->todasConDatos()));

        $this->assertSame(4, $r['actualizadas']);
        $this->assertSame(0, $r['pendientes']);
        $this->assertSame([], $r['advertencias']);
        $this->assertSame(4, DB::table('distribucion_parciales')->where('estado', 'EN_TRANSITO')->count());
        $p = DB::table('distribucion_parciales')->orderBy('id')->first();
        $this->assertSame('L-01', $p->lote);
        $this->assertSame('2026-12-20', $p->fecha_entrega);
        $this->assertSame('2028-06-30', $p->fecha_vencimiento_lote);
        $this->assertNull($p->fecha_entrega_real);

        $h = DB::table('distribucion_estados_historial')->where('parcial_id', $p->id)->first();
        $this->assertSame('POR_RECIBIR', $h->estado_anterior);
        $this->assertSame('EN_TRANSITO', $h->estado_nuevo);
        $datos = json_decode($h->datos, true);
        $this->assertSame('orden', $datos['origen']);
        $this->assertSame('L-01', $datos['nuevo']['lote']);
        $this->assertNull($datos['anterior']['lote']);

        $doc = DB::table('documentos as d')->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->where('d.proceso_id', $this->proceso->id)->where('t.codigo', 'ORDEN_DISTRIBUCION')->select('d.*')->first();
        $this->assertNotNull($doc);
        $this->assertSame((int) $doc->id, (int) $datos['documento_id']);
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'distribucion.carga_masiva')->count());
    }

    public function test_acepta_fechas_como_numero_de_serie_iso_y_con_guiones(): void
    {
        $serie = (new \DateTimeImmutable('2026-12-20'))->diff(new \DateTimeImmutable('1899-12-30'))->days;
        $this->cargar($this->filas([
            ['A1', $serie, '2028-06-30'], ['A2', '2026-12-21', '30-06-2028'], ['A3', '22/12/2026', '2028/06/30'], ['A4', '23-12-2026', '01/07/2028'],
        ]));
        $this->assertSame(
            ['2026-12-20', '2026-12-21', '2026-12-22', '2026-12-23'],
            DB::table('distribucion_parciales')->orderBy('id')->pluck('fecha_entrega')->all()
        );
    }

    public function test_las_filas_sin_datos_se_saltan_y_se_avisa_de_los_pendientes(): void
    {
        $datos = $this->todasConDatos();
        $datos[2] = ['', '', ''];
        $datos[3] = ['', '', ''];
        $r = $this->cargar($this->filas($datos));

        $this->assertSame(2, $r['actualizadas']);
        $this->assertCount(2, $r['omitidas']);
        $this->assertSame(2, $r['pendientes']);
        $ids = DB::table('distribucion_parciales')->orderBy('id')->pluck('estado')->all();
        $this->assertSame(['EN_TRANSITO', 'EN_TRANSITO', 'POR_RECIBIR', 'POR_RECIBIR'], $ids);
    }

    public function test_las_filas_que_no_estan_por_recibir_se_saltan_sin_error(): void
    {
        $ids = DB::table('distribucion_parciales')->orderBy('id')->pluck('id')->all();
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], 'ENTREGADO', null);
        $r = $this->cargar($this->filas($this->todasConDatos()));

        $this->assertSame(3, $r['actualizadas']);
        $this->assertCount(1, $r['omitidas']);
        $this->assertStringContainsString('Entregado', $r['omitidas'][0]);
        $this->assertSame('ENTREGADO', DB::table('distribucion_parciales')->where('id', $ids[0])->value('estado'));
        $this->assertNull(DB::table('distribucion_parciales')->where('id', $ids[0])->value('lote'));
    }

    public function test_si_ninguna_fila_se_puede_actualizar_se_rechaza(): void
    {
        $this->rechaza($this->filas([]), 'no actualiza ninguna entrega');
    }

    public function test_faltan_columnas_obligatorias(): void
    {
        $filas = array_map(fn ($f) => array_values(array_diff_key($f, [3 => 1, 7 => 1])), $this->filas($this->todasConDatos()));
        $this->rechaza($filas, 'UNICODIGO');
        $filas = array_map(fn ($f) => array_slice($f, 0, 12), $this->filas($this->todasConDatos()));
        $this->rechaza($filas, 'FECHA DE VENCIMIENTO DEL LOTE');
    }

    public function test_el_cum_o_el_establecimiento_debe_estar_en_el_distributivo(): void
    {
        $this->rechaza($this->filas($this->todasConDatos(), [1 => [0 => 'CUM-OTRO']]), 'no está en la distribución');
        $this->rechaza($this->filas($this->todasConDatos(), [1 => [3 => 'T9999']]), 'no está en la distribución');
    }

    public function test_la_cantidad_requerida_debe_coincidir_exactamente(): void
    {
        $this->rechaza($this->filas($this->todasConDatos(), [2 => [10 => 51]]), 'no coincide con el distributivo');
    }

    public function test_valida_fechas_lote_y_filas_incompletas_y_no_guarda_nada(): void
    {
        $this->rechaza($this->filas($this->todasConDatos(), [0 => [13 => 'pronto']]), 'no es una fecha válida');
        $this->rechaza($this->filas($this->todasConDatos(), [0 => [14 => '19/12/2026']]), 'posterior a la FECHA DE ENTREGA');
        $this->rechaza($this->filas($this->todasConDatos(), [1 => [12 => '']]), 'faltan datos');
        $this->rechaza($this->filas($this->todasConDatos(), [1 => [12 => str_repeat('L', 101)]]), 'supera 100 caracteres');
    }

    public function test_parcial_inexistente_o_repetido(): void
    {
        $this->rechaza($this->filas($this->todasConDatos(), [0 => [11 => 7]]), 'no tiene el parcial 7');
        $this->rechaza($this->filas($this->todasConDatos(), [1 => [11 => 1]]), 'repite');
    }

    /** Una fila por establecimiento (la primera de cada uno) para las cargas de entrega total. */
    private function porEstablecimiento(array $filas): array
    {
        return [$filas[0], $filas[1], $filas[3]];
    }

    public function test_sin_columna_de_parcial_se_toma_la_entrega_total(): void
    {
        $filas = $this->porEstablecimiento($this->filas($this->todasConDatos()));
        $filas = array_map(fn ($f) => [...array_slice($f, 0, 11), ...array_slice($f, 12)], $filas);
        $r = $this->cargar($filas);

        $this->assertSame(4, $r['actualizadas']);
        $this->assertSame(4, DB::table('distribucion_parciales')->where('estado', 'EN_TRANSITO')->where('lote', 'L-01')->count());
    }

    public function test_total_en_la_columna_parcial_aplica_a_todos_los_parciales_del_establecimiento(): void
    {
        $filas = $this->porEstablecimiento($this->filas($this->todasConDatos(), [0 => [11 => 'TOTAL'], 2 => [11 => 'Entrega total']]));
        $filas[2][12] = 'L-02';
        $r = $this->cargar($filas);

        $this->assertSame(4, $r['actualizadas']);
        $this->assertSame(['L-01', 'L-01', 'L-02', 'L-02'], DB::table('distribucion_parciales')->orderBy('id')->pluck('lote')->all());
    }

    public function test_parcial_en_blanco_con_varios_parciales_se_rechaza(): void
    {
        $this->rechaza($this->filas($this->todasConDatos(), [0 => [11 => '']]), 'indique el PARCIAL (o TOTAL');
    }

    public function test_total_y_parcial_del_mismo_establecimiento_se_repiten(): void
    {
        $filas = $this->filas($this->todasConDatos(), [0 => [11 => 'TOTAL']]);
        $this->rechaza($filas, 'repite');
    }

    public function test_la_cantidad_del_parcial_si_viene_debe_coincidir(): void
    {
        $filas = $this->filas($this->todasConDatos());
        $filas[0][] = 'CANTIDAD DEL PARCIAL';
        $cantidades = DB::table('distribucion_parciales')->orderBy('id')->pluck('cantidad')->all();
        foreach ($cantidades as $i => $q) {
            $filas[$i + 1][] = (int) $q;
        }
        $r = $this->cargar($filas);
        $this->assertSame(4, $r['actualizadas']);
    }

    public function test_cantidad_del_parcial_distinta_se_rechaza(): void
    {
        $filas = $this->filas($this->todasConDatos());
        $filas[0][] = 'CANTIDAD DEL PARCIAL';
        foreach (array_keys($filas) as $i) {
            if ($i > 0) {
                $filas[$i][] = 7;
            }
        }
        $this->rechaza($filas, 'CANTIDAD DEL PARCIAL');
    }

    public function test_cantidad_del_parcial_en_una_fila_total_es_la_cantidad_requerida(): void
    {
        $filas = $this->porEstablecimiento($this->filas($this->todasConDatos(), [0 => [11 => 'TOTAL'], 2 => [11 => 'TOTAL']]));
        $filas[0][] = 'CANTIDAD DEL PARCIAL';
        $filas[1][] = 50;
        $filas[2][] = 50;
        $r = $this->cargar($filas);
        $this->assertSame(4, $r['actualizadas']);
    }

    public function test_las_columnas_descriptivas_solo_advierten(): void
    {
        $r = $this->cargar($this->filas($this->todasConDatos(), [0 => [5 => 'GUAYAS', 4 => 'OTRO NOMBRE']]));
        $this->assertSame(4, $r['actualizadas']);
        $this->assertCount(2, $r['advertencias']);
        $this->assertStringContainsString('PROVINCIA', implode(' ', $r['advertencias']));
    }

    public function test_el_encabezado_puede_tener_titulos_antes_y_filas_de_totales(): void
    {
        $filas = $this->filas($this->todasConDatos());
        $encabezado = array_shift($filas);
        $filas = [['ORDEN DE DISTRIBUCION'], [], $encabezado, ...$filas, ['', '', '', '', 'TOTAL', '', '', '', '', '', 100]];
        $r = $this->cargar($filas);
        $this->assertSame(4, $r['actualizadas']);
    }

    public function test_exige_xlsx_y_pdf(): void
    {
        try {
            $this->carga->cargar($this->proceso, $this->administrador, 'orden', $this->pdfTemporal('datos.pdf'), $this->pdfTemporal('orden.pdf'));
            $this->fail('Debia exigir xlsx');
        } catch (DomainException $e) {
            $this->assertStringContainsString('.xlsx', $e->getMessage());
        }
        try {
            $this->carga->cargar($this->proceso, $this->administrador, 'orden', $this->xlsxTemporal($this->filas($this->todasConDatos())), $this->xlsxTemporal([['x']], 'orden.xlsx'));
            $this->fail('Debia exigir PDF');
        } catch (DomainException $e) {
            $this->assertStringContainsString('PDF', $e->getMessage());
        }
        $this->sinCambios();
    }

    public function test_solo_el_administrador_asignado_puede_cargar(): void
    {
        foreach ([$this->otroAdministrador, $this->analista, $this->unidad, $this->jefeAdmin] as $usuario) {
            $this->assertFalse($this->carga->puedeCargar($this->proceso, $usuario));
            try {
                $this->cargar($this->filas($this->todasConDatos()), $usuario);
                $this->fail('Debia rechazar a '.$usuario->name);
            } catch (DomainException $e) {
                $this->assertStringContainsString('Administrador de Contrato', $e->getMessage());
            }
        }
        $this->sinCambios();
    }

    public function test_la_plantilla_trae_las_entregas_por_recibir(): void
    {
        $ids = DB::table('distribucion_parciales')->orderBy('id')->pluck('id')->all();
        $this->estados->cambiarEstado($this->proceso, $this->administrador, [$ids[0]], 'EN_TRANSITO', null);
        $ruta = $this->carga->plantilla($this->proceso, 'orden');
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

        $this->assertSame([...array_slice(self::ENCABEZADO, 0, 12), 'CANTIDAD DEL PARCIAL', ...array_slice(self::ENCABEZADO, 12)], array_slice($filas[0], 0, 16));
        $this->assertCount(4, $filas); // encabezado + 3 por recibir
        $this->assertSame('CUM-X', $filas[1][0]);
        $this->assertSame('PARCIAL 2', $filas[1][11]); // el primer parcial ya esta en transito
        $this->assertSame(30, (int) $filas[1][12]);    // cantidad del parcial 2 de 50 (20 + 30)
    }

    public function test_pantalla_muestra_las_acciones_solo_al_administrador(): void
    {
        $this->actingAs($this->administrador);
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertSee('Cargar archivo')
            ->assertSee('Descargar plantilla')
            ->assertDontSee('Descargar plantilla de la orden');

        $this->actingAs($this->unidad);
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertDontSee('Cargar archivo');
    }

    // ---- fechas reales de entrega: En transito -> Entregado ----

    /** Excel de fechas reales: [lote, fecha real, vencimiento] por parcial; sustituye el titulo FECHA DE ENTREGA por FECHA REAL DE ENTREGA. */
    private function filasReales(array $datos, array $cambios = []): array
    {
        $filas = $this->filas($datos, $cambios);
        $filas[0][13] = 'FECHA REAL DE ENTREGA';

        return $filas;
    }

    private function cargarReal(array $filas, ?array $pdf = null): array
    {
        return $this->carga->cargar($this->proceso, $this->administrador, 'real', $this->xlsxTemporal($filas, 'fechas_reales.xlsx'), $pdf ?? []);
    }

    private function enTransito(): void
    {
        $this->cargar($this->filas($this->todasConDatos()));
    }

    public function test_las_fechas_reales_dejan_las_entregas_entregadas_y_reemplazan_lote_y_vencimiento(): void
    {
        $this->enTransito();
        $r = $this->cargarReal($this->filasReales(array_fill(0, 4, ['L-99', '22/12/2026', '31/12/2028'])));

        $this->assertSame(4, $r['actualizadas']);
        $this->assertSame(4, DB::table('distribucion_parciales')->where('estado', 'ENTREGADO')->count());
        $p = DB::table('distribucion_parciales')->orderBy('id')->first();
        $this->assertSame('L-99', $p->lote);
        $this->assertSame('2026-12-22', $p->fecha_entrega_real);
        $this->assertSame('2028-12-31', $p->fecha_vencimiento_lote);
        $this->assertSame('2026-12-20', $p->fecha_entrega, 'la fecha programada se conserva');

        $h = DB::table('distribucion_estados_historial')->where('parcial_id', $p->id)->orderByDesc('id')->first();
        $this->assertSame('EN_TRANSITO', $h->estado_anterior);
        $this->assertSame('ENTREGADO', $h->estado_nuevo);
        $datos = json_decode($h->datos, true);
        $this->assertSame('real', $datos['origen']);
        $this->assertSame('L-01', $datos['anterior']['lote']);
        $this->assertSame('L-99', $datos['nuevo']['lote']);
        $this->assertNull($datos['documento_id']);
    }

    public function test_el_pdf_de_respaldo_es_opcional_y_si_se_adjunta_queda_en_el_expediente(): void
    {
        $this->enTransito();
        $this->cargarReal($this->filasReales(array_fill(0, 2, ['L-02', '22/12/2026', '31/12/2028'])));
        $this->assertSame(0, DB::table('documentos as d')->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')->where('t.codigo', 'DOCUMENTO_ENTREGA')->count());

        $datos = array_fill(0, 4, ['', '', '']);
        $datos[2] = ['L-03', '23/12/2026', '31/12/2028'];
        $datos[3] = ['L-03', '23/12/2026', '31/12/2028'];
        $r = $this->cargarReal($this->filasReales($datos), $this->pdfTemporal('respaldo.pdf'));
        $this->assertSame(2, $r['actualizadas']);
        $this->assertSame(1, DB::table('documentos as d')->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')->where('t.codigo', 'DOCUMENTO_ENTREGA')->count());
    }

    public function test_las_filas_que_no_estan_en_transito_se_saltan(): void
    {
        $ids = DB::table('distribucion_parciales')->orderBy('id')->pluck('id')->all();
        $datos = $this->todasConDatos();
        $datos[2] = ['', '', ''];
        $datos[3] = ['', '', ''];
        $this->cargar($this->filas($datos)); // solo las dos primeras quedan en transito

        $r = $this->cargarReal($this->filasReales(array_fill(0, 4, ['L-04', '22/12/2026', '31/12/2028'])));
        $this->assertSame(2, $r['actualizadas']);
        $this->assertCount(2, $r['omitidas']);
        $this->assertStringContainsString('Por recibir', $r['omitidas'][0]);
        $this->assertSame(['ENTREGADO', 'ENTREGADO', 'POR_RECIBIR', 'POR_RECIBIR'], DB::table('distribucion_parciales')->orderBy('id')->pluck('estado')->all());
        $this->assertSame($ids[2], (int) DB::table('distribucion_parciales')->where('estado', 'POR_RECIBIR')->orderBy('id')->value('id'));
    }

    public function test_el_vencimiento_debe_ser_posterior_a_la_fecha_real(): void
    {
        $this->enTransito();
        try {
            $this->cargarReal($this->filasReales(array_fill(0, 4, ['L-05', '22/12/2026', '21/12/2026'])));
            $this->fail('Debia rechazar');
        } catch (DomainException $e) {
            $this->assertStringContainsString('posterior a la FECHA REAL DE ENTREGA', $e->getMessage());
        }
        $this->assertSame(4, DB::table('distribucion_parciales')->where('estado', 'EN_TRANSITO')->count());
    }

    public function test_el_excel_de_la_orden_no_sirve_para_las_fechas_reales(): void
    {
        $this->enTransito();
        try {
            $this->cargarReal($this->filas($this->todasConDatos()));
            $this->fail('Debia rechazar');
        } catch (DomainException $e) {
            $this->assertStringContainsString('FECHA REAL DE ENTREGA', $e->getMessage());
        }
    }

    public function test_sin_entregas_en_transito_no_hay_nada_que_actualizar(): void
    {
        try {
            $this->cargarReal($this->filasReales(array_fill(0, 4, ['L-06', '22/12/2026', '31/12/2028'])));
            $this->fail('Debia rechazar');
        } catch (DomainException $e) {
            $this->assertStringContainsString('no actualiza ninguna entrega', $e->getMessage());
        }
        $this->sinCambios();
    }

    public function test_la_plantilla_de_fechas_reales_trae_las_entregas_en_transito_con_su_lote(): void
    {
        $this->enTransito();
        $ruta = $this->carga->plantilla($this->proceso, 'real');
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

        $this->assertSame('CANTIDAD DEL PARCIAL', $filas[0][12]);
        $this->assertSame('FECHA REAL DE ENTREGA', $filas[0][14]);
        $this->assertCount(5, $filas);
        $this->assertSame('PARCIAL 1', $filas[1][11]);
        $this->assertSame(20, (int) $filas[1][12]);
        $this->assertSame('L-01', $filas[1][13]);
        $this->assertSame('30/06/2028', $filas[1][15]);
        $this->assertSame('', (string) $filas[1][14]);
    }

    // ---- acta de liberacion: Entregado -> Liberado ----

    /** Excel de liberacion: columnas fijas + PARCIAL + CANTIDAD DEL PARCIAL (+ ESTADO si se pasa). $estados: valor de ESTADO por parcial, o null para omitir la columna. */
    private function filasLiberacion(?array $estados = null): array
    {
        $base = $this->filas([]);
        $filas = [];
        foreach ($base as $i => $f) {
            $fila = array_slice($f, 0, 13);
            if ($i === 0) {
                $fila = array_slice($f, 0, 11);
                $fila[] = 'PARCIAL';
                $fila[] = 'CANTIDAD DEL PARCIAL';
                if ($estados !== null) {
                    $fila[] = 'ESTADO';
                }
            } elseif ($estados !== null) {
                $fila[] = $estados[$i - 1] ?? '';
            }
            $filas[] = $fila;
        }

        return $filas;
    }

    private function entregadas(): void
    {
        $this->enTransito();
        $this->cargarReal($this->filasReales(array_fill(0, 4, ['L-07', '22/12/2026', '31/12/2028'])));
    }

    private function cargarLiberacion(array $filas, ?array $pdf = null): array
    {
        return $this->carga->cargar($this->proceso, $this->administrador, 'liberacion', $this->xlsxTemporal($filas, 'liberacion.xlsx'), $pdf ?? $this->pdfTemporal('acta.pdf'));
    }

    private function totalDocumentos(string $codigo): int
    {
        return DB::table('documentos as d')->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')->where('t.codigo', $codigo)->count();
    }

    public function test_sin_columna_estado_se_liberan_todas_las_entregas_listadas(): void
    {
        $this->entregadas();
        $r = $this->cargarLiberacion($this->filasLiberacion());

        $this->assertSame(4, $r['actualizadas']);
        $this->assertSame(4, DB::table('distribucion_parciales')->where('estado', 'LIBERADO')->count());
        $this->assertSame(1, $this->totalDocumentos('ACTA_LIBERACION'));
        $p = DB::table('distribucion_parciales')->orderBy('id')->first();
        $this->assertSame('L-07', $p->lote, 'la liberacion no cambia los datos');
        $h = DB::table('distribucion_estados_historial')->where('parcial_id', $p->id)->orderByDesc('id')->first();
        $this->assertSame('ENTREGADO', $h->estado_anterior);
        $this->assertSame('LIBERADO', $h->estado_nuevo);
        $datos = json_decode($h->datos, true);
        $this->assertSame('liberacion', $datos['origen']);
        $this->assertNotNull($datos['documento_id']);
    }

    public function test_con_columna_estado_solo_se_liberan_las_filas_que_dicen_liberado(): void
    {
        $this->entregadas();
        $r = $this->cargarLiberacion($this->filasLiberacion(['Liberado', 'LIBERADO', 'Entregado', '']));

        $this->assertSame(2, $r['actualizadas']);
        $this->assertSame(2, $r['pendientes']);
        $this->assertCount(2, $r['omitidas']);
        $this->assertSame(2, DB::table('distribucion_parciales')->where('estado', 'LIBERADO')->count());
        $this->assertSame(2, DB::table('distribucion_parciales')->where('estado', 'ENTREGADO')->count());
    }

    public function test_si_ninguna_fila_dice_liberado_se_rechaza(): void
    {
        $this->entregadas();
        try {
            $this->cargarLiberacion($this->filasLiberacion(['Entregado', '', '', '']));
            $this->fail('Debia rechazar');
        } catch (DomainException $e) {
            $this->assertStringContainsString('no actualiza ninguna entrega', $e->getMessage());
        }
        $this->assertSame(4, DB::table('distribucion_parciales')->where('estado', 'ENTREGADO')->count());
        $this->assertSame(0, $this->totalDocumentos('ACTA_LIBERACION'));
    }

    public function test_las_entregas_que_no_estan_entregadas_se_saltan(): void
    {
        $this->enTransito();
        $ids = DB::table('distribucion_parciales')->orderBy('id')->pluck('id')->all();
        $datos = array_fill(0, 4, ['', '', '']);
        $datos[0] = ['L-08', '22/12/2026', '31/12/2028'];
        $this->cargarReal($this->filasReales($datos));

        $r = $this->cargarLiberacion($this->filasLiberacion());
        $this->assertSame(1, $r['actualizadas']);
        $this->assertSame('LIBERADO', DB::table('distribucion_parciales')->where('id', $ids[0])->value('estado'));
        $this->assertSame('EN_TRANSITO', DB::table('distribucion_parciales')->where('id', $ids[1])->value('estado'));
    }

    public function test_el_acta_en_pdf_es_obligatoria(): void
    {
        $this->entregadas();
        try {
            $this->cargarLiberacion($this->filasLiberacion(), []);
            $this->fail('Debia rechazar');
        } catch (DomainException $e) {
            $this->assertStringContainsString('PDF', $e->getMessage());
        }
        $this->assertSame(4, DB::table('distribucion_parciales')->where('estado', 'ENTREGADO')->count());
    }

    public function test_varias_actas_quedan_registradas_como_documentos(): void
    {
        $this->entregadas();
        $r = $this->cargarLiberacion($this->filasLiberacion(), [$this->pdfTemporal('acta_a.pdf'), $this->pdfTemporal('acta_b.pdf'), $this->pdfTemporal('acta_c.pdf')]);

        $this->assertSame(4, $r['actualizadas']);
        $this->assertSame(3, $this->totalDocumentos('ACTA_LIBERACION'));
        $p = DB::table('distribucion_parciales')->orderBy('id')->first();
        $h = DB::table('distribucion_estados_historial')->where('parcial_id', $p->id)->orderByDesc('id')->first();
        $this->assertCount(3, json_decode($h->datos, true)['documento_ids']);
    }

    public function test_el_item_queda_liberado_cuando_todas_sus_entregas_estan_liberadas(): void
    {
        $this->entregadas();
        $this->cargarLiberacion($this->filasLiberacion(['Liberado', 'Liberado', '', '']));
        $itemId = (int) $this->itemDelProceso($this->proceso, 'CUM-X', 100)->id;
        $this->assertNull(app(ServicioEstadosEntrega::class)->estadoItem($itemId));
        $this->cargarLiberacion($this->filasLiberacion(['', '', 'Liberado', 'Liberado']));
        $this->assertSame('LIBERADO', app(ServicioEstadosEntrega::class)->estadoItem($itemId));
    }

    public function test_la_plantilla_de_liberacion_trae_las_entregadas_con_estado_entregado(): void
    {
        $this->entregadas();
        $ruta = $this->carga->plantilla($this->proceso, 'liberacion');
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

        $this->assertCount(5, $filas);
        $this->assertSame('ESTADO', end($filas[0]));
        $this->assertSame('Entregado', end($filas[1]));
        $this->assertSame('PARCIAL 1', $filas[1][11]);
    }

    public function test_pantalla_muestra_las_cargas_de_cada_etapa(): void
    {
        $this->actingAs($this->administrador);
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertSee('Cargar archivo')
            ->assertSee('Descargar plantilla')
            ->assertDontSee('Cargar fechas reales de entrega');
    }
}
