<?php

namespace Tests\Feature;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Models\Proceso;
use App\Models\User;
use App\Services\ServicioContrato;
use App\Services\ServicioDatosOrden;
use App\Services\ServicioDocumento;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Grupo, abogado y compromiso presupuestario de la orden de compra; estado de multas, suspension y tramite de pago. */
class DatosOrdenTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    private ServicioDatosOrden $servicio;

    private User $unidad;

    private User $contractual;

    private User $administrador;

    private User $otroAdministrador;

    private User $abogado;

    private Proceso $proceso;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(ServicioDocumento::DISCO);
        $this->servicio = app(ServicioDatosOrden::class);
        $this->unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $this->contractual = User::factory()->conRoles('CONTRACTUAL')->create();
        $jefeAdmin = User::factory()->conRoles('JEFE_ADMIN_CONTRATO')->create();
        $this->administrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $this->otroAdministrador = User::factory()->conRoles('ADMIN_CONTRATO')->create();
        $this->abogado = User::factory()->conRoles('ABOGADO')->create(['name' => 'Abogada Uno']);

        $this->proceso = $this->proceso($this->unidad, 'Contrato con seguimiento');
        $this->cambiarEstado($this->proceso, 'ADMINISTRACION_CONTRATO', 'EJECUCION_CONTRACTUAL');
        $this->proceso = $this->proceso->fresh();
        $this->asignar($this->proceso, $this->administrador, 'ADMIN_CONTRATO', $jefeAdmin);
        [$oferta, $proveedor] = $this->ofertaSeleccionada($this->proceso);
        DB::table('ordenes_compra')->insert([
            'proceso_id' => $this->proceso->id, 'oferta_id' => $oferta, 'proveedor_id' => $proveedor,
            'numero' => 'OC-PRUEBA-001', 'fecha_orden' => '2026-12-01', 'grupo' => 1, 'abogado_id' => $this->abogado->id, 'compromiso_presupuestario' => true,
        ]);
    }

    private function cambiarEstado(Proceso $p, string $estado, string $macro): void
    {
        DB::select("select set_config('app.transicion_en_curso', 'procesos', false)");
        DB::table('procesos')->where('id', $p->id)->update([
            'estado_proceso_id' => DB::table('estados_proceso')->where('codigo', $estado)->value('id'),
            'estado_macro_id' => DB::table('estados_macro')->where('codigo', $macro)->value('id'),
        ]);
        DB::select("select set_config('app.transicion_en_curso', '', false)");
    }

    private function orden(): object
    {
        return DB::table('ordenes_compra')->where('proceso_id', $this->proceso->id)->first();
    }

    private function seguimiento(array $multas = ['NO_APLICA', ''], array $suspension = ['NO_APLICA', ''], array $pago = ['PENDIENTE', '']): array
    {
        return [
            'multas' => ['estado' => $multas[0], 'observacion' => $multas[1]],
            'suspension' => ['estado' => $suspension[0], 'observacion' => $suspension[1]],
            'tramite_pago' => ['estado' => $pago[0], 'observacion' => $pago[1]],
        ];
    }

    public function test_el_listado_de_abogados_solo_trae_usuarios_activos_con_el_rol(): void
    {
        User::factory()->conRoles('ABOGADO')->create(['name' => 'Abogado Inactivo', 'activo' => false]);
        User::factory()->conRoles('COMPRAS_ANALISTA')->create(['name' => 'No es abogado']);

        $this->assertSame([$this->abogado->id => 'Abogada Uno'], $this->servicio->abogados()->all());
    }

    public function test_valida_grupo_abogado_y_compromiso_presupuestario(): void
    {
        $ok = ['grupo' => '2', 'abogado_id' => $this->abogado->id, 'compromiso_presupuestario' => 'SI'];
        $this->assertSame(['grupo' => 2, 'abogado_id' => $this->abogado->id, 'compromiso_presupuestario' => true], $this->servicio->validarDatos($ok));
        $this->assertFalse($this->servicio->validarDatos(['compromiso_presupuestario' => 'NO'] + $ok)['compromiso_presupuestario']);

        $casos = [
            'sin grupo' => [['grupo' => ''] + $ok, 'Registre el grupo'],
            'grupo cero' => [['grupo' => 0] + $ok, 'entre 1 y'],
            'grupo decimal' => [['grupo' => '1.5'] + $ok, 'número entero'],
            'grupo texto' => [['grupo' => 'A'] + $ok, 'número entero'],
            'grupo enorme' => [['grupo' => 100] + $ok, 'entre 1 y'],
            'sin abogado' => [['abogado_id' => null] + $ok, 'Elija al abogado'],
            'no es abogado' => [['abogado_id' => $this->administrador->id] + $ok, 'rol Abogado'],
            'sin compromiso' => [['compromiso_presupuestario' => null] + $ok, 'compromiso presupuestario'],
            'compromiso raro' => [['compromiso_presupuestario' => 'TAL VEZ'] + $ok, 'compromiso presupuestario'],
        ];
        foreach ($casos as $nombre => [$datos, $mensaje]) {
            try {
                $this->servicio->validarDatos($datos);
                $this->fail("{$nombre}: debió rechazarse");
            } catch (DomainException $e) {
                $this->assertStringContainsString($mensaje, $e->getMessage(), $nombre);
            }
        }
    }

    public function test_solo_el_administrador_asignado_corrige_los_datos_de_la_orden(): void
    {
        $this->assertTrue($this->servicio->puedeEditar($this->proceso, $this->administrador));
        foreach ([$this->otroAdministrador, $this->contractual, $this->unidad] as $usuario) {
            $this->assertFalse($this->servicio->puedeEditar($this->proceso, $usuario));
        }

        $otra = User::factory()->conRoles('ABOGADO')->create(['name' => 'Abogado Dos']);
        $this->servicio->guardarDatos($this->proceso, $this->administrador, ['grupo' => 4, 'abogado_id' => $otra->id, 'compromiso_presupuestario' => 'NO']);
        $orden = $this->orden();
        $this->assertSame([4, $otra->id, false], [(int) $orden->grupo, (int) $orden->abogado_id, (bool) $orden->compromiso_presupuestario]);
        $auditoria = DB::table('auditoria')->where('evento', 'orden_compra.datos_actualizados')->first();
        $this->assertSame(1, (int) json_decode($auditoria->valores_anteriores, true)['grupo']);
        $this->assertSame(4, (int) json_decode($auditoria->valores_nuevos, true)['grupo']);

        $this->expectException(DomainException::class);
        $this->servicio->guardarDatos($this->proceso, $this->otroAdministrador, ['grupo' => 5, 'abogado_id' => $otra->id, 'compromiso_presupuestario' => 'SI']);
    }

    public function test_el_seguimiento_exige_observacion_salvo_en_el_estado_inicial(): void
    {
        $orden = $this->orden();
        $this->assertSame(['NO_APLICA', 'NO_APLICA', 'PENDIENTE'], [$orden->multas_estado, $orden->suspension_estado, $orden->tramite_pago_estado]);

        // estados iniciales sin observacion: valido
        $this->servicio->guardarSeguimiento($this->proceso, $this->administrador, $this->seguimiento());

        $casos = [
            'multa aplicada sin observacion' => [$this->seguimiento(['APLICADA', '']), 'Multas'],
            'observacion muy corta' => [$this->seguimiento(['APLICADA', 'abc']), 'Multas'],
            'suspension sin observacion' => [$this->seguimiento(['NO_APLICA', ''], ['SUSPENDIDO', ' ']), 'Suspensión'],
            'pago en tramite sin observacion' => [$this->seguimiento(['NO_APLICA', ''], ['NO_APLICA', ''], ['EN_TRAMITE', '']), 'Trámite de pago'],
            'estado inexistente' => [$this->seguimiento(['INVENTADO', 'x']), 'Elija el estado de Multas'],
        ];
        foreach ($casos as $nombre => [$datos, $mensaje]) {
            try {
                $this->servicio->guardarSeguimiento($this->proceso, $this->administrador, $datos);
                $this->fail("{$nombre}: debió rechazarse");
            } catch (DomainException $e) {
                $this->assertStringContainsString($mensaje, $e->getMessage(), $nombre);
            }
        }

        $this->servicio->guardarSeguimiento($this->proceso, $this->administrador, $this->seguimiento(
            ['APLICADA', 'Multa por retraso de 5 días'], ['SUSPENDIDO', 'Suspensión por pedido del proveedor'], ['EN_TRAMITE', 'Factura recibida en Financiero'],
        ));
        $orden = $this->orden();
        $this->assertSame(['APLICADA', 'SUSPENDIDO', 'EN_TRAMITE'], [$orden->multas_estado, $orden->suspension_estado, $orden->tramite_pago_estado]);
        $this->assertSame('Multa por retraso de 5 días', $orden->multas_observacion);
        $this->assertDatabaseHas('auditoria', ['evento' => 'orden_compra.seguimiento_actualizado', 'entidad_id' => $orden->id]);
        $this->assertSame('Aplicada', $this->servicio->nombreEstado('multas', 'APLICADA'));
    }

    public function test_la_base_exige_la_observacion_aunque_se_salte_la_aplicacion(): void
    {
        $this->expectException(QueryException::class);
        DB::table('ordenes_compra')->where('proceso_id', $this->proceso->id)->update(['multas_estado' => 'APLICADA']);
    }

    public function test_contractual_registra_los_datos_al_legalizar_y_no_puede_omitirlos(): void
    {
        $p = $this->proceso($this->unidad, 'Orden por suscribir');
        $this->cambiarEstado($p, 'GENERACION_ORDEN_COMPRA', 'CONTRACTUAL');
        $p = $p->fresh();
        $this->ofertaSeleccionada($p);
        $contratos = app(ServicioContrato::class);

        try {
            $contratos->legalizar($p, $this->contractual, $this->pdfTemporal('contrato.pdf'), 'OC-77', '2026-12-01', ['grupo' => 1]);
            $this->fail('Debió exigir el abogado y el compromiso presupuestario');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Elija al abogado', $e->getMessage());
        }
        $this->assertSame('GENERACION_ORDEN_COMPRA', $p->fresh()->estadoProceso->codigo);
        $this->assertNull(DB::table('ordenes_compra')->where('proceso_id', $p->id)->first());

        $contratos->legalizar($p, $this->contractual, $this->pdfTemporal('contrato.pdf'), 'OC-77', '2026-12-01',
            ['grupo' => 2, 'abogado_id' => $this->abogado->id, 'compromiso_presupuestario' => 'SI']);
        $orden = DB::table('ordenes_compra')->where('proceso_id', $p->id)->first();
        $this->assertSame([2, $this->abogado->id, true], [(int) $orden->grupo, (int) $orden->abogado_id, (bool) $orden->compromiso_presupuestario]);
        $this->assertSame('NO_APLICA', $orden->multas_estado);
        $this->assertSame('PENDIENTE', $orden->tramite_pago_estado);
    }

    public function test_el_administrador_ve_las_acciones_y_las_usa_desde_la_pantalla_del_proceso(): void
    {
        $this->actingAs($this->administrador);
        $ver = fn () => Livewire::test(ViewProceso::class, ['record' => $this->proceso->getRouteKey()]);

        $ver()->assertActionVisible('datos_orden_compra')->assertActionVisible('seguimiento_contrato');

        $ver()->callAction('seguimiento_contrato', $this->seguimiento(['APLICADA', ''], ['NO_APLICA', ''], ['PENDIENTE', '']))
            ->assertHasActionErrors();
        $this->assertSame('NO_APLICA', $this->orden()->multas_estado);

        $ver()->callAction('seguimiento_contrato', $this->seguimiento(['APLICADA', 'Multa por retraso'], ['NO_APLICA', ''], ['PENDIENTE', '']))
            ->assertHasNoActionErrors();
        $this->assertSame('APLICADA', $this->orden()->multas_estado);

        $ver()->callAction('datos_orden_compra', ['grupo' => 6, 'abogado_id' => $this->abogado->id, 'compromiso_presupuestario' => 'NO'])
            ->assertHasNoActionErrors();
        $this->assertSame(6, (int) $this->orden()->grupo);

        // la orden muestra los datos
        $ver()->assertSee('Abogada Uno')->assertSee('Aplicada');

        // la unidad (creadora del proceso) ve la pantalla pero no las acciones
        $this->actingAs($this->unidad);
        $ver()->assertActionDoesNotExist('datos_orden_compra')->assertActionDoesNotExist('seguimiento_contrato');
    }
}
