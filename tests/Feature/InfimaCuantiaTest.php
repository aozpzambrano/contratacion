<?php

namespace Tests\Feature;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Models\Proceso;
use App\Models\TipoDocumento;
use App\Models\TipoProceso;
use App\Models\TransicionProceso;
use App\Models\User;
use App\Services\ServicioDocumento;
use App\Services\ServicioInformeComision;
use App\Services\ServicioOferta;
use App\Services\ServicioProceso;
use App\Services\ServicioPublicacion;
use App\Services\ServicioRemisionOfertas;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Infima cuantia: mismo flujo que Abastecimiento Centralizado, pero sin comision (el analista hace el estudio de mercado). */
class InfimaCuantiaTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private ServicioProceso $procesos;

    private User $unidad;

    private User $analista;

    private User $jefe;

    private Proceso $proceso;

    /** @var array<int, int> */
    private array $items = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ServicioDocumento::DISCO);
        $this->procesos = app(ServicioProceso::class);

        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $this->jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();

        $p = $this->proceso($this->unidad);
        DB::table('procesos')->where('id', $p->id)->update(['tipo_proceso_id' => TipoProceso::where('codigo', Proceso::TIPO_INFIMA_CUANTIA)->value('id')]);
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

        $this->remitirLegalizados($this->proceso, $this->unidad, [24]);
        $this->procesos->asignarAnalista($this->proceso->fresh(), $this->analista, $this->jefe);
        app(ServicioPublicacion::class)->registrar($this->proceso->fresh(), $this->analista, 'NC-2026-001', 'https://sitio.ec/p', '2026-12-01 08:00', '2026-12-05 17:00');
    }

    private function oferta(string $id, string $razon, float $p1, float $p2): array
    {
        return [
            'identificacion' => $id, 'razon_social' => $razon, 'fecha_entrega' => '2026-12-03 10:30', 'precios' => [$this->items[1] => $p1, $this->items[2] => $p2],
            'archivos' => [$this->pdfTemporal("oferta_{$id}.pdf")],
        ];
    }

    private function registrarTresOfertas(): void
    {
        app(ServicioOferta::class)->registrar($this->proceso->fresh(), $this->analista, [
            $this->oferta('1790000000001', 'Farma Uno S.A.', 1.5, 2.25),
            $this->oferta('1790000000002', 'Farma Dos S.A.', 1.4, 2.5),
            $this->oferta('0912345678', 'Juan Perez (cedula)', 1.6, 2),
        ], $this->pdfTemporal('necesidad_finalizada.pdf'));
    }

    private function enEstudioDeMercado(): Proceso
    {
        $this->registrarTresOfertas();
        app(ServicioRemisionOfertas::class)->remitirAEstudioMercado($this->proceso->fresh(), $this->analista, $this->pdfTemporal('acta_proformas.pdf'));

        return $this->proceso->fresh();
    }

    private function archivos(): array
    {
        return ['memorando' => $this->pdfTemporal('memorando.pdf'), 'informe' => $this->pdfTemporal('estudio.pdf'), 'firmas' => $this->pdfTemporal('firmas.pdf')];
    }

    public function test_el_codigo_de_infima_cuantia_usa_el_prefijo_ic(): void
    {
        $this->assertMatchesRegularExpression('/^IC-AILEP-\d{4}-\d{3}$/', (string) $this->proceso->fresh()->codigo);
    }

    public function test_remitir_a_estudio_de_mercado_no_crea_comision_ni_pide_memorandos(): void
    {
        $proceso = $this->enEstudioDeMercado();

        $this->assertSame('ESTUDIO_MERCADO', $proceso->estadoProceso->codigo);
        $this->assertSame('PRECONTRACTUAL', $proceso->estadoMacro->codigo);
        $this->assertSame(0, User::where('email', 'like', 'comision.%')->count(), 'no hay usuario de comision');
        $this->assertSame(0, DB::table('documentos as d')->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->where('d.proceso_id', $proceso->id)->whereIn('t.codigo', ['MEMORANDO_SOLICITUD_DESIGNACION_COMISION', 'MEMORANDO_DESIGNACION_COMISION'])->count());
        $this->assertSame(1, DB::table('documentos as d')->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->where('d.proceso_id', $proceso->id)->where('t.codigo', 'ACTA_RECEPCION_PROFORMAS')->count());
    }

    public function test_en_infima_cuantia_no_se_solicita_la_designacion_de_la_comision(): void
    {
        $this->registrarTresOfertas();

        $this->expectException(DomainException::class);
        app(ServicioRemisionOfertas::class)->solicitarDesignacion($this->proceso->fresh(), $this->analista, $this->pdfTemporal('memo_solicitud.pdf'));
    }

    public function test_solo_el_analista_asignado_remite_el_estudio_de_mercado(): void
    {
        $proceso = $this->enEstudioDeMercado();
        $informes = app(ServicioInformeComision::class);

        $this->assertTrue($informes->puedeRemitir($proceso, $this->analista));
        $this->assertFalse($informes->puedeRemitir($proceso, $this->jefe));
        $this->assertFalse($informes->puedeRemitir($proceso, $this->unidad));
    }

    public function test_el_estudio_de_seleccion_elige_la_ganadora_y_pasa_a_certificaciones(): void
    {
        $proceso = $this->enEstudioDeMercado();
        $ganadora = $proceso->ofertas()->first();

        app(ServicioInformeComision::class)->remitir($proceso, $this->analista, ServicioInformeComision::SELECCION, $this->archivos(), [], $ganadora->id);

        $this->assertSame('PARA_CERTIFICACIONES', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame($ganadora->id, app(ServicioInformeComision::class)->ofertaGanadora($proceso)['id']);
        $this->assertSame(2, DB::table('ofertas as o')->join('estados_oferta as e', 'e.id', '=', 'o.estado_oferta_id')
            ->where('o.proceso_id', $proceso->id)->where('e.codigo', 'NO_SELECCIONABLE')->count());
        $this->assertSame(3, DB::table('documentos as d')->join('estados_documento as e', 'e.id', '=', 'd.estado_documento_id')
            ->join('tipos_documento as t', 't.id', '=', 'd.tipo_documento_id')
            ->whereIn('t.codigo', ['MEMORANDO_REMISION_INFORME', 'ESTUDIO_MERCADO_SELECCION', 'VALIDACION_FIRMAS_INFORME'])
            ->where('d.proceso_id', $proceso->id)->where('e.codigo', 'LEGALIZADO')->count());
    }

    public function test_el_estudio_exige_cada_pdf_y_la_oferta_ganadora(): void
    {
        $proceso = $this->enEstudioDeMercado();
        $informes = app(ServicioInformeComision::class);

        foreach (['memorando', 'informe', 'firmas'] as $falta) {
            $archivos = collect(['memorando', 'informe', 'firmas'])->mapWithKeys(fn ($c) => [$c => $c === $falta ? [] : $this->pdfTemporal($c.'.pdf')])->all();
            try {
                $informes->remitir($proceso, $this->analista, ServicioInformeComision::SELECCION, $archivos, [], $proceso->ofertas()->value('id'));
                $this->fail("Debio exigir: {$falta}");
            } catch (DomainException $e) {
                $this->assertStringContainsString('Cargue el documento', $e->getMessage(), $falta);
            }
        }
        try {
            $informes->remitir($proceso, $this->analista, ServicioInformeComision::SELECCION, $this->archivos(), [], null);
            $this->fail('Debio exigir la oferta ganadora');
        } catch (DomainException $e) {
            $this->assertStringContainsString('oferta', $e->getMessage());
        }
        $this->assertSame('ESTUDIO_MERCADO', $this->proceso->fresh()->estadoProceso->codigo);
    }

    public function test_el_estudio_de_devolucion_deja_el_proceso_para_reapertura(): void
    {
        $proceso = $this->enEstudioDeMercado();

        app(ServicioInformeComision::class)->remitir($proceso, $this->analista, ServicioInformeComision::DEVOLUCION, $this->archivos(), [], null, 'Las cotizaciones no cumplen las especificaciones.');

        $this->assertSame('PARA_REAPERTURA', $this->proceso->fresh()->estadoProceso->codigo);
        $this->assertSame('Las cotizaciones no cumplen las especificaciones.', DB::table('devoluciones')->where('proceso_id', $proceso->id)->value('motivo'));
    }

    public function test_la_pantalla_del_analista_muestra_remitir_estudio_de_mercado(): void
    {
        $this->enEstudioDeMercado();

        $this->actingAs($this->analista);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertActionVisible('remitir_informe');

        $this->actingAs($this->unidad);
        Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()])
            ->assertActionDoesNotExist('remitir_informe');
    }
}
