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
use Illuminate\Support\Carbon;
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

    public function test_la_orden_no_pide_pdf_y_se_carga_solo_con_el_excel(): void
    {
        $cfg = $this->carga->etapa('orden');
        $this->assertFalse($cfg['pdf_obligatorio']);
        $this->assertFalse($cfg['pdf_visible']);
        $this->assertStringNotContainsString('PDF', $cfg['descripcion']);

        $r = $this->carga->cargar($this->proceso, $this->administrador, 'orden', $this->xlsxTemporal($this->filas($this->todasConDatos()), 'orden.xlsx'), []);

        $this->assertSame(4, $r['actualizadas']);
        $this->assertSame(4, DB::table('distribucion_parciales')->where('estado', 'EN_TRANSITO')->count());
        $this->assertSame(0, DB::table('documentos as d')->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')->where('t.codigo', 'ORDEN_DISTRIBUCION')->count());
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

    // ---- entrega automatica: En transito -> Entregado el dia de la fecha de entrega, a las 23:59 ----

    private function enTransito(): void
    {
        $this->cargar($this->filas($this->todasConDatos()));
    }

    private function ecuador(string $fechaHora): Carbon
    {
        return Carbon::parse($fechaHora, 'America/Guayaquil');
    }

    public function test_antes_de_las_2359_del_dia_de_entrega_no_cambia_y_a_las_2359_si(): void
    {
        $this->enTransito(); // fecha de entrega 20/12/2026

        $this->assertSame(0, $this->estados->entregarVencidas($this->ecuador('2026-12-20 23:58')));
        $this->assertSame(0, $this->estados->entregarVencidas($this->ecuador('2026-12-19 23:59')));
        $this->assertSame(4, DB::table('distribucion_parciales')->where('estado', 'EN_TRANSITO')->count());

        $this->assertSame(4, $this->estados->entregarVencidas($this->ecuador('2026-12-20 23:59')));
        $this->assertSame(4, DB::table('distribucion_parciales')->where('estado', 'ENTREGADO')->count());
        $this->assertSame(0, $this->estados->entregarVencidas($this->ecuador('2026-12-20 13:00')), 'no se repite');
    }

    public function test_la_fecha_real_es_la_fecha_de_entrega_y_el_historial_dice_que_fue_automatico(): void
    {
        $this->enTransito();
        $this->estados->entregarVencidas($this->ecuador('2026-12-20 23:59'));

        $p = DB::table('distribucion_parciales')->orderBy('id')->first();
        $this->assertSame('2026-12-20', $p->fecha_entrega_real);
        $this->assertSame('L-01', $p->lote, 'no cambia el lote');
        $h = DB::table('distribucion_estados_historial')->where('parcial_id', $p->id)->orderByDesc('id')->first();
        $this->assertNull($h->user_id);
        $this->assertSame('EN_TRANSITO', $h->estado_anterior);
        $this->assertSame('ENTREGADO', $h->estado_nuevo);
        $this->assertSame('automatico', json_decode($h->datos, true)['origen']);
        $this->assertSame('Sistema (automático)', $this->estados->historial((int) $p->id)->first()->usuario);
        $this->assertSame(1, DB::table('auditoria')->where('evento', 'distribucion.entrega_automatica')->count());
    }

    public function test_si_la_fecha_ya_paso_se_pone_al_dia_y_lo_futuro_y_lo_no_despachado_no_se_toca(): void
    {
        $this->cargar($this->filas([['L-01', '20/12/2026', '30/06/2028'], ['L-01', '22/12/2026', '30/06/2028'], ['', '', ''], ['', '', '']]));
        $ids = DB::table('distribucion_parciales')->orderBy('id')->pluck('id')->all();

        $this->assertSame(1, $this->estados->entregarVencidas($this->ecuador('2026-12-21 08:00')), 'la del 20 ya paso; la del 22 no');
        $this->assertSame('ENTREGADO', DB::table('distribucion_parciales')->where('id', $ids[0])->value('estado'));
        $this->assertSame('EN_TRANSITO', DB::table('distribucion_parciales')->where('id', $ids[1])->value('estado'));
        $this->assertSame('POR_RECIBIR', DB::table('distribucion_parciales')->where('id', $ids[2])->value('estado'));
    }

    public function test_el_comando_programado_existe_y_corre(): void
    {
        $this->artisan('entregas:actualizar-entregadas')->assertSuccessful();
    }

    public function test_el_administrador_corrige_la_fecha_real_con_observacion_y_queda_historial(): void
    {
        Carbon::setTestNow($this->ecuador('2026-12-30 10:00')); // despues de las fechas de entrega de la prueba
        $this->enTransito();
        $this->estados->entregarVencidas($this->ecuador('2026-12-20 23:59'));
        $ids = DB::table('distribucion_parciales')->orderBy('id')->pluck('id')->all();

        $n = $this->estados->corregirFechaReal($this->proceso, $this->administrador, [$ids[0], $ids[1]], '2026-12-21', 'Llegó un día después por el paro de transporte');
        $this->assertSame(2, $n);
        $p = DB::table('distribucion_parciales')->where('id', $ids[0])->first();
        $this->assertSame('ENTREGADO', $p->estado);
        $this->assertSame('2026-12-21', $p->fecha_entrega_real);
        $this->assertSame('2026-12-20', $p->fecha_entrega, 'la fecha programada no se toca');
        $h = DB::table('distribucion_estados_historial')->where('parcial_id', $ids[0])->orderByDesc('id')->first();
        $this->assertSame($this->administrador->id, (int) $h->user_id);
        $datos = json_decode($h->datos, true);
        $this->assertSame('correccion_fecha_real', $datos['origen']);
        $this->assertSame('2026-12-20', $datos['anterior']['fecha_entrega_real']);
        $this->assertSame('2026-12-21', $datos['nuevo']['fecha_entrega_real']);
    }

    public function test_la_correccion_valida_observacion_fecha_estado_y_usuario(): void
    {
        Carbon::setTestNow($this->ecuador('2026-12-30 10:00')); // despues de las fechas de entrega de la prueba
        $this->enTransito();
        $ids = DB::table('distribucion_parciales')->orderBy('id')->pluck('id')->all();
        $casos = [
            'no están «Entregado»' => fn () => $this->estados->corregirFechaReal($this->proceso, $this->administrador, [$ids[0]], '2026-12-21', 'Llegó otro día'),
        ];
        foreach ($casos as $mensaje => $f) {
            try {
                $f();
                $this->fail('Debia rechazar');
            } catch (DomainException $e) {
                $this->assertStringContainsString($mensaje, $e->getMessage());
            }
        }

        $this->estados->entregarVencidas($this->ecuador('2026-12-20 23:59'));
        $malos = [
            'observación' => ['2026-12-21', ' hola'],
            'futura' => ['2999-01-01', 'Llegó otro día'],
            'válida' => ['21/12/2026', 'Llegó otro día'],
            'ya tienen esa fecha' => ['2026-12-20', 'Llegó otro día'],
        ];
        foreach ($malos as $mensaje => [$fecha, $obs]) {
            try {
                $this->estados->corregirFechaReal($this->proceso, $this->administrador, [$ids[0]], $fecha, $obs);
                $this->fail("Debia rechazar: {$mensaje}");
            } catch (DomainException $e) {
                $this->assertStringContainsString($mensaje, $e->getMessage());
            }
        }
        $this->expectException(DomainException::class);
        $this->estados->corregirFechaReal($this->proceso, $this->unidad, [$ids[0]], '2026-12-21', 'Llegó otro día');
    }

    public function test_la_pantalla_corrige_la_fecha_real_de_una_entrega(): void
    {
        Carbon::setTestNow($this->ecuador('2026-12-30 10:00')); // despues de las fechas de entrega de la prueba
        $this->enTransito();
        $this->estados->entregarVencidas($this->ecuador('2026-12-20 23:59'));
        $registro = $this->proceso->parcialesEntrega()->orderBy('id')->first();
        $this->actingAs($this->administrador);
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertTableActionVisible('corregir_fecha_real', $registro)
            ->callTableAction('corregir_fecha_real', $registro, ['fecha' => '2026-12-22', 'observacion' => 'Llegó dos días después']);
        $this->assertSame('2026-12-22', DB::table('distribucion_parciales')->where('id', $registro->id)->value('fecha_entrega_real'));
    }

    // ---- orden de distribucion con el formato real: parcial por cantidad, varios lotes y datos opcionales ----

    private const ENCABEZADO_ORDEN = ['CUM/CUDIM', 'DESCRIPCIÓN', 'MED/DM', 'UNICODIGO', 'ESTABLECIMIENTO', 'PROVINCIA', 'CANTON', 'PARROQUIA', 'NIVEL', '+TIPO_ENTIDAD', 'CANTIDAD REQUERIDA',
        'MODELO DE COMPRA', 'ESTRATEGIA', 'OBSERVACIONES (CPL)', "CANTIDAD A ENTREGAR\n(UNIDADES) ", 'BULTOS/CAJAS', 'Lote', 'VALOR UNITARIO', 'VALOR TOTAL',
        'FECHA ELABORACION', 'FECHA EXPIRACIÓN', 'FECHA DESPACHO', 'FECHA DE ENTREGA ', 'HORA DE ENTREGA'];

    /**
     * Excel de orden con el formato del usuario (sin columna PARCIAL). Cada dato: [codigo, cantidad a entregar, lote, elaboracion, expiracion, entrega, hora, bultos, valor unitario, valor total].
     */
    private function filasOrden(array $datos): array
    {
        $filas = [self::ENCABEZADO_ORDEN];
        foreach ($datos as [$codigo, $cantidad, $lote, $elabora, $vence, $entrega, $hora, $bultos, $vu, $vt]) {
            $e = DB::table('establecimientos')->where('codigo', $codigo)->first();
            $requerida = (int) DB::table('distribucion_lineas')->where('establecimiento_id', $e->id)->value('cantidad_requerida');
            $filas[] = ['CUM-X', 'Item de prueba CUM-X', 'MED', $codigo, $e->entidad, $e->provincia, $e->canton, $e->parroquia, $e->nivel, $e->tipologia, $requerida,
                null, null, null, $cantidad, $bultos, $lote, $vu, $vt, $elabora, $vence, null, $entrega, $hora];
        }
        $filas[] = ['TOTAL', null, null, null, null, null, null, null, null, null, 100];

        return $filas;
    }

    private function cargarOrden(array $filas): array
    {
        return $this->carga->cargar($this->proceso, $this->administrador, 'orden', $this->xlsxTemporal($filas, 'orden_real.xlsx'), $this->pdfTemporal('orden_legalizada.pdf'));
    }

    private function parcialDe(string $codigo, int $numero): object
    {
        return DB::table('distribucion_parciales as p')->join('distribucion_lineas as l', 'l.id', '=', 'p.linea_id')
            ->join('establecimientos as e', 'e.id', '=', 'l.establecimiento_id')->where('e.codigo', $codigo)->where('p.numero_parcial', $numero)->select('p.*')->first();
    }

    public function test_la_orden_con_formato_real_identifica_el_parcial_por_la_cantidad_y_guarda_varios_lotes(): void
    {
        $r = $this->cargarOrden($this->filasOrden([
            ['T0001', 20, "87260120AD\n87260210AA\n87260283AB", "1/4/2026\n01/05/2026\n01/07/2026", "31/3/2028\n30/04/2028\n30/06/2028", '20/12/2026', '11:00', 30, 28.1, 33720],
            ['T0002', 30, '87260283AB', 46204, 46934, '22/12/2026', '14.00', 12, 28.1, 22480],
        ]));

        $this->assertSame(2, $r['actualizadas']);
        $a = $this->parcialDe('T0001', 1);
        $this->assertSame('EN_TRANSITO', $a->estado);
        $this->assertSame('87260120AD / 87260210AA / 87260283AB', $a->lote);
        $this->assertSame('2028-03-31', $a->fecha_vencimiento_lote, 'queda el vencimiento mas proximo');
        $this->assertSame('2026-12-20', $a->fecha_entrega);
        $this->assertSame('11:00:00', $a->hora_entrega);
        $this->assertSame(30, (int) $a->bultos);
        $this->assertEquals(33720.0, (float) $a->valor_total);

        $lotes = DB::table('distribucion_parcial_lotes')->where('parcial_id', $a->id)->orderBy('orden')->get();
        $this->assertCount(3, $lotes);
        $this->assertSame('87260210AA', $lotes[1]->lote);
        $this->assertSame('2026-05-01', $lotes[1]->fecha_elaboracion);
        $this->assertSame('2028-04-30', $lotes[1]->fecha_vencimiento);

        $b = $this->parcialDe('T0002', 2);
        $this->assertSame('EN_TRANSITO', $b->estado);
        $this->assertSame('14:00:00', $b->hora_entrega);
        $lote = DB::table('distribucion_parcial_lotes')->where('parcial_id', $b->id)->first();
        $this->assertSame('2026-07-01', $lote->fecha_elaboracion);
        $this->assertSame('2028-06-30', $lote->fecha_vencimiento);

        // los demas parciales siguen por recibir
        $this->assertSame(2, DB::table('distribucion_parciales')->where('estado', 'POR_RECIBIR')->count());
        $this->assertSame('POR_RECIBIR', $this->parcialDe('T0001', 2)->estado);
    }

    public function test_acepta_el_archivo_de_distribucion_con_los_encabezados_del_usuario(): void
    {
        // encabezados del archivo «distribucion_..._entrega_parcial1.xlsx»: CUM, ENTIDAD, CANTÓN, TIPOLOGÍA, sin MED/DM, con PARCIAL 1 / PARCIAL 2
        $filas = [['CUM', 'DESCRIPCIÓN', 'UNICODIGO', 'ENTIDAD', 'PROVINCIA', 'CANTÓN', 'PARROQUIA', 'UBICACIÓN', 'NIVEL', 'TIPOLOGÍA', 'CANTIDAD REQUERIDA',
            'PARCIAL 1', 'PARCIAL 2', 'MODELO DE COMPRA', 'MODELO LOGÍSTICO', 'OBSERVACIONES', "CANTIDAD A ENTREGAR\n(UNIDADES) ", 'BULTOS/CAJAS', 'Lote',
            'VALOR UNITARIO', 'VALOR TOTAL', 'FECHA ELABORACION', 'FECHA EXPIRACIÓN', 'FECHA DESPACHO', 'FECHA DE ENTREGA ', 'HORA DE ENTREGA']];
        foreach (['T0001', 'T0002'] as $codigo) {
            $e = DB::table('establecimientos')->where('codigo', $codigo)->first();
            $requerida = (int) DB::table('distribucion_lineas')->where('establecimiento_id', $e->id)->value('cantidad_requerida');
            $filas[] = ['CUM-X', 'Item de prueba CUM-X', $codigo, $e->entidad, $e->provincia, $e->canton, $e->parroquia, null, $e->nivel, $e->tipologia, $requerida,
                20, 30, null, null, null, 20, 30, "87260120AD\n87260210AA\n87260283AB", 0.17, 3.4, "1/4/2026\n01/05/2026\n01/07/2026", "31/3/2028\n30/04/2028\n30/06/2028", null, '20/12/2026', '14.00'];
        }
        $r = $this->cargarOrden($filas);

        $this->assertSame(2, $r['actualizadas']);
        $this->assertSame('EN_TRANSITO', $this->parcialDe('T0001', 1)->estado);
        $this->assertSame('EN_TRANSITO', $this->parcialDe('T0002', 1)->estado);
        $this->assertSame('14:00:00', $this->parcialDe('T0002', 1)->hora_entrega);
    }

    public function test_la_misma_cantidad_en_dos_filas_toma_un_parcial_distinto_cada_vez(): void
    {
        DB::table('distribucion_parciales')->whereIn('id', [$this->parcialDe('T0001', 1)->id, $this->parcialDe('T0001', 2)->id])->update(['cantidad' => 25]);
        $r = $this->cargarOrden($this->filasOrden([
            ['T0001', 25, 'L-A', '01/05/2026', '30/04/2028', '20/12/2026', null, null, null, null],
            ['T0001', 25, 'L-B', '01/05/2026', '30/04/2028', '20/12/2026', null, null, null, null],
        ]));
        $this->assertSame(2, $r['actualizadas']);
        $this->assertSame('L-A', $this->parcialDe('T0001', 1)->lote);
        $this->assertSame('L-B', $this->parcialDe('T0001', 2)->lote);
        $this->assertNull($this->parcialDe('T0001', 1)->hora_entrega, 'sin dato en el Excel no se guarda');
    }

    public function test_si_ningun_parcial_tiene_esa_cantidad_se_rechaza_y_se_indican_los_parciales(): void
    {
        try {
            $this->cargarOrden($this->filasOrden([['T0001', 1200, 'L-A', '01/05/2026', '30/04/2028', '20/12/2026', null, null, null, null]]));
            $this->fail('Debia rechazar');
        } catch (DomainException $e) {
            $this->assertStringContainsString('no hay un parcial de 1200 unidades', $e->getMessage());
            $this->assertStringContainsString('20, 30', $e->getMessage());
        }
        $this->sinCambios();
    }

    public function test_valida_lotes_y_fechas_de_la_orden_real(): void
    {
        $casos = [
            'hay 2 lote(s) y 1 fecha(s) de expiración' => [['T0001', 20, "A\nB", '01/05/2026', '30/04/2028', '20/12/2026', null, null, null, null]],
            'hay 2 lote(s) y 1 fecha(s) de elaboración' => [['T0001', 20, "A\nB", '01/05/2026', "30/04/2028\n30/05/2028", '20/12/2026', null, null, null, null]],
            'lotes repetidos' => [['T0001', 20, "A\nA", "01/05/2026\n01/05/2026", "30/04/2028\n30/05/2028", '20/12/2026', null, null, null, null]],
            'elaboración del lote A debe ser anterior' => [['T0001', 20, 'A', '01/05/2029', '30/04/2028', '20/12/2026', null, null, null, null]],
            'posterior a la FECHA DE ENTREGA' => [['T0001', 20, 'A', '01/05/2026', '19/12/2026', '20/12/2026', null, null, null, null]],
            'HORA DE ENTREGA' => [['T0001', 20, 'A', '01/05/2026', '30/04/2028', '20/12/2026', '25:61', null, null, null]],
            'BULTOS/CAJAS' => [['T0001', 20, 'A', '01/05/2026', '30/04/2028', '20/12/2026', null, 'muchos', null, null]],
            'VALOR TOTAL' => [['T0001', 20, 'A', '01/05/2026', '30/04/2028', '20/12/2026', null, null, null, 'caro']],
        ];
        foreach ($casos as $mensaje => $datos) {
            $this->rechaza($this->filasOrden($datos), $mensaje);
        }
    }

    public function test_una_nueva_orden_no_toca_entregas_que_ya_no_estan_por_recibir(): void
    {
        $this->cargarOrden($this->filasOrden([['T0001', 20, "A\nB", "01/05/2026\n01/06/2026", "30/04/2028\n30/05/2028", '20/12/2026', null, null, null, null]]));
        try {
            $this->cargarOrden($this->filasOrden([['T0001', 20, 'C', '01/05/2026', '30/04/2028', '21/12/2026', null, null, null, null]]));
            $this->fail('Debia rechazar');
        } catch (DomainException $e) {
            $this->assertStringContainsString('no actualiza ninguna entrega', $e->getMessage());
        }
        $this->assertSame('A / B', $this->parcialDe('T0001', 1)->lote);
        $this->assertSame(2, DB::table('distribucion_parcial_lotes')->where('parcial_id', $this->parcialDe('T0001', 1)->id)->count());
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
        $this->estados->entregarVencidas($this->ecuador('2026-12-20 23:59'));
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
        $this->assertSame('L-01', $p->lote, 'la liberacion no cambia los datos');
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
        $this->estados->entregarVencidas($this->ecuador('2026-12-20 23:59'));
        DB::table('distribucion_parciales')->whereIn('id', [$ids[1], $ids[2], $ids[3]])->update(['estado' => 'EN_TRANSITO']);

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
    // ---- visita in situ en el Excel de la orden de distribucion (entrega 22)

    /**
     * Agrega al Excel de la orden las columnas de visita in situ. $visitas: «T0001» => [fecha, observacion] para todas las filas
     * del establecimiento, o «T0001#2» => [...] para su segunda fila.
     */
    private function conVisitas(array $filas, array $visitas): array
    {
        $filas[0] = [...$filas[0], 'FECHA VISITA IN SITU', 'OBSERVACION VISITA IN SITU'];
        $vistos = [];
        foreach (array_slice(array_keys($filas), 1) as $indice) {
            $codigo = (string) $filas[$indice][3];
            $vistos[$codigo] = ($vistos[$codigo] ?? 0) + 1;
            $filas[$indice] = [...$filas[$indice], ...($visitas["{$codigo}#{$vistos[$codigo]}"] ?? $visitas[$codigo] ?? ['', ''])];
        }

        return $filas;
    }

    private function idEstablecimiento(string $codigo): int
    {
        return (int) DB::table('establecimientos')->where('codigo', $codigo)->value('id');
    }

    public function test_la_orden_registra_la_visita_in_situ_y_admite_fecha_futura(): void
    {
        $futura = now(ServicioEstadosEntrega::ZONA_HORARIA)->addDays(30);
        $f = $futura->format('d/m/Y');
        $r = $this->cargar($this->conVisitas($this->filas($this->todasConDatos()), ['T0001' => [$f, 'Programada'], 'T0002' => ['10/12/2026', '']]));
        $this->assertSame(4, $r['actualizadas']);
        $this->assertSame(2, $r['visitas']);
        $v = DB::table('visitas_in_situ')->where('establecimiento_id', $this->idEstablecimiento('T0001'))->first();
        $this->assertSame($futura->toDateString(), $v->fecha_visita);
        $this->assertSame('Programada', $v->observacion);
        $this->assertSame('2026-12-10', DB::table('visitas_in_situ')->where('establecimiento_id', $this->idEstablecimiento('T0002'))->value('fecha_visita'));
        $this->assertNull(DB::table('visitas_in_situ')->where('establecimiento_id', $this->idEstablecimiento('T0002'))->value('observacion'));
    }

    public function test_un_archivo_solo_con_visitas_no_exige_pdf_ni_cambia_estados(): void
    {
        $this->cargar($this->filas($this->todasConDatos()));
        $r = $this->carga->cargar($this->proceso, $this->administrador, 'orden',
            $this->xlsxTemporal($this->conVisitas($this->filas([]), ['T0001' => ['11/12/2026', 'ok'], 'T0002' => ['12/12/2026', '']])), []);
        $this->assertSame(0, $r['actualizadas']);
        $this->assertSame(2, $r['visitas']);
        $this->assertSame(4, DB::table('distribucion_parciales')->where('estado', 'EN_TRANSITO')->count());
        $this->assertSame(2, DB::table('visitas_in_situ')->count());
    }

    public function test_sin_visitas_ni_datos_sigue_rechazando_y_exigiendo_pdf(): void
    {
        try {
            $this->carga->cargar($this->proceso, $this->administrador, 'orden', $this->xlsxTemporal($this->filas($this->todasConDatos())), []);
            $this->fail('Debia exigir PDF');
        } catch (DomainException $e) {
            $this->assertStringContainsString('PDF', $e->getMessage());
        }
        try {
            $this->cargar($this->conVisitas($this->filas([]), []));
            $this->fail('Debia rechazar');
        } catch (DomainException $e) {
            $this->assertStringContainsString('no actualiza ninguna entrega', $e->getMessage());
        }
        $this->assertSame(0, DB::table('visitas_in_situ')->count());
    }

    public function test_visita_incoherente_o_invalida_rechaza_todo_el_archivo(): void
    {
        $casos = [
            'distintas fechas' => [['T0001#1' => ['10/12/2026', ''], 'T0001#2' => ['11/12/2026', '']], 'no coincide'],
            'observacion sin fecha' => [['T0001' => ['', 'solo texto']], 'pero no la FECHA'],
            'fecha invalida' => [['T0001' => ['32/13/2026', '']], 'no es una fecha válida'],
        ];
        foreach ($casos as $nombre => [$visitas, $texto]) {
            try {
                $this->cargar($this->conVisitas($this->filas($this->todasConDatos()), $visitas));
                $this->fail("Debia rechazar: {$nombre}");
            } catch (DomainException $e) {
                $this->assertStringContainsString($texto, $e->getMessage(), $nombre);
            }
        }
        $this->sinCambios();
        $this->assertSame(0, DB::table('visitas_in_situ')->count());
    }

    public function test_la_plantilla_de_la_orden_trae_las_columnas_de_visita_con_lo_registrado(): void
    {
        app(\App\Services\ServicioVisitasInSitu::class)->registrar($this->proceso, $this->administrador, $this->idEstablecimiento('T0001'), '2026-12-10', 'ya visitado');
        $ruta = $this->carga->plantilla($this->proceso, 'orden');
        $lector = new Reader;
        $lector->open($ruta);
        $filas = [];
        foreach ($lector->getSheetIterator() as $hoja) {
            foreach ($hoja->getRowIterator() as $fila) {
                $filas[] = array_map(fn ($c) => $c instanceof \DateTimeInterface ? $c->format('d/m/Y') : (string) $c, $fila->toArray());
            }
            break;
        }
        $lector->close();
        @unlink($ruta);
        $n = count($filas[0]);
        $this->assertSame(['FECHA VISITA IN SITU', 'OBSERVACION VISITA IN SITU'], array_slice($filas[0], $n - 2));
        $this->assertSame(['10/12/2026', 'ya visitado'], array_slice($filas[1], $n - 2));
        $this->assertSame(['', ''], array_slice($filas[3], $n - 2));
    }
}
