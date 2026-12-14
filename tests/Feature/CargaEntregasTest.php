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

    public function test_sin_columna_de_parcial_se_exige_cuando_hay_varios(): void
    {
        $filas = $this->filas($this->todasConDatos());
        $filas = array_map(fn ($f) => [...array_slice($f, 0, 11), ...array_slice($f, 12)], $filas);
        $this->rechaza($filas, 'indique el PARCIAL');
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

        $this->assertSame(self::ENCABEZADO, array_slice($filas[0], 0, 15));
        $this->assertCount(4, $filas); // encabezado + 3 por recibir
        $this->assertSame('CUM-X', $filas[1][0]);
    }

    public function test_pantalla_muestra_las_acciones_solo_al_administrador(): void
    {
        $this->actingAs($this->administrador);
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertSee('Cargar orden de distribución')
            ->assertSee('Descargar plantilla de la orden');

        $this->actingAs($this->unidad);
        Livewire::test(EstadosEntregaRelationManager::class, ['ownerRecord' => $this->proceso->fresh(), 'pageClass' => ViewProceso::class])
            ->assertDontSee('Cargar orden de distribución');
    }
}
