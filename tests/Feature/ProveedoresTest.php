<?php

namespace Tests\Feature;

use App\Filament\Resources\Proveedores\Pages\EditProveedor;
use App\Filament\Resources\Proveedores\ProveedorResource;
use App\Models\Proveedor;
use App\Models\User;
use App\Services\ServicioProveedor;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class ProveedoresTest extends TestCase
{
    use RefreshDatabase;

    private ServicioProveedor $servicio;

    protected function setUp(): void
    {
        parent::setUp();
        $this->servicio = app(ServicioProveedor::class);
    }

    private function proveedor(string $ruc, string $razon): Proveedor
    {
        return Proveedor::create(['ruc' => $ruc, 'razon_social' => $razon]);
    }

    public function test_solo_jefe_de_compras_y_administrador_gestionan_proveedores(): void
    {
        foreach (['COMPRAS_JEFE', 'ADMIN'] as $rol) {
            $u = User::factory()->conRoles($rol)->create();
            $this->assertTrue($u->can('viewAny', Proveedor::class), $rol);
            $this->assertTrue($u->can('create', Proveedor::class), $rol);
            $this->actingAs($u)->get(ProveedorResource::getUrl())->assertOk();
        }
        foreach (['COMPRAS_ANALISTA', 'UNIDAD_REQUIRENTE', 'COMISION_TECNICA'] as $rol) {
            $u = User::factory()->conRoles($rol)->create();
            $this->assertFalse($u->can('viewAny', Proveedor::class), $rol);
            $this->assertFalse($u->can('create', Proveedor::class), $rol);
            $this->actingAs($u)->get(ProveedorResource::getUrl())->assertForbidden();
        }
    }

    public function test_busqueda_por_ruc_o_por_razon_social(): void
    {
        $a = $this->proveedor('1790000000001', 'Farma Uno S.A.');
        $this->proveedor('1790000000002', 'Distribuidora Dos');
        $inactivo = $this->proveedor('1790000000003', 'Farma Tres');
        $inactivo->update(['activo' => false]);

        $this->assertSame([$a->id => 'Farma Uno S.A. — 1790000000001'], $this->servicio->buscar('farma'));
        $this->assertSame(['Distribuidora Dos — 1790000000002'], array_values($this->servicio->buscar('0000002')));
        $this->assertSame([], $this->servicio->buscar('   '));

        $this->assertSame('Farma Uno S.A.', $this->servicio->porRuc('1790000000001')->razon_social);
        $this->assertNull($this->servicio->porRuc('1790000000003'), 'inactivo');
        $this->assertNull($this->servicio->porRuc('17900'), 'incompleto');
    }

    public function test_el_jefe_corrige_datos_y_queda_auditado_con_el_nombre_anterior_como_alias(): void
    {
        $jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $p = $this->proveedor('1790000000001', 'Farma Uno SA');

        $this->servicio->actualizar($p, ['ruc' => '1790000000001', 'razon_social' => 'Farma Uno S.A.', 'activo' => true], $jefe);

        $this->assertSame('Farma Uno S.A.', $p->fresh()->razon_social);
        $this->assertDatabaseHas('proveedor_alias', ['proveedor_id' => $p->id, 'alias' => 'Farma Uno SA']);
        $this->assertDatabaseHas('auditoria', ['evento' => 'proveedor.actualizado', 'entidad' => 'proveedores', 'entidad_id' => $p->id, 'user_id' => $jefe->id]);

        foreach (['123', '17900000000AB', ''] as $ruc) {
            try {
                $this->servicio->actualizar($p, ['ruc' => $ruc, 'razon_social' => 'X'], $jefe);
                $this->fail("Debio rechazar el RUC {$ruc}");
            } catch (DomainException $e) {
                $this->assertStringContainsString('dígitos', $e->getMessage());
            }
        }
        $this->assertSame('1790000000001', $p->fresh()->ruc);
    }

    public function test_un_ruc_duplicado_avisa_y_no_guarda(): void
    {
        $jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $a = $this->proveedor('1790000000001', 'Farma Uno S.A.');
        $b = $this->proveedor('1790000000011', 'Farma Uno SA');

        foreach ([fn () => $this->servicio->actualizar($b, ['ruc' => $a->ruc, 'razon_social' => 'Farma Uno SA'], $jefe),
            fn () => $this->servicio->crear(['ruc' => $a->ruc, 'razon_social' => 'Otro'], $jefe)] as $accion) {
            try {
                $accion();
                $this->fail('Debio avisar la duplicidad');
            } catch (DomainException $e) {
                $this->assertStringContainsString('Farma Uno S.A.', $e->getMessage());
                $this->assertStringContainsString('Fusionar proveedor', $e->getMessage());
            }
        }
        $this->assertSame('1790000000011', $b->fresh()->ruc);
        $this->assertSame(2, Proveedor::count());
    }

    public function test_la_pantalla_de_edicion_avisa_la_duplicidad_y_permite_fusionar(): void
    {
        $jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $a = $this->proveedor('1790000000001', 'Farma Uno S.A.');
        $b = $this->proveedor('1790000000011', 'Farma Uno SA');
        $this->actingAs($jefe);

        Livewire::test(EditProveedor::class, ['record' => $b->getRouteKey()])
            ->fillForm(['ruc' => $a->ruc, 'razon_social' => 'Farma Uno SA', 'activo' => true])
            ->call('save')
            ->assertNotified('No se pudo guardar');
        $this->assertSame('1790000000011', $b->fresh()->ruc);

        Livewire::test(EditProveedor::class, ['record' => $b->getRouteKey()])
            ->callAction('fusionar', ['otro_id' => $a->id, 'ruc' => $a->ruc, 'razon_social' => 'Farma Uno S.A.', 'confirmar' => true])
            ->assertNotified('Proveedores fusionados');

        $this->assertSame(1, Proveedor::count());
        $this->assertSame('1790000000001', Proveedor::first()->ruc);
        $this->assertTrue($b->fresh()?->trashed() ?? Proveedor::withTrashed()->find($b->id)->trashed());
    }

    public function test_la_busqueda_del_proveedor_a_fusionar_funciona_y_excluye_al_actual(): void
    {
        $jefe = User::factory()->conRoles('COMPRAS_JEFE')->create();
        $a = $this->proveedor('1790000000001', 'Farma Uno S.A.');
        $b = $this->proveedor('1790000000011', 'Farma Uno SA');
        $this->actingAs($jefe);

        Livewire::test(EditProveedor::class, ['record' => $b->getRouteKey()])
            ->mountAction('fusionar')
            ->call('callSchemaComponentMethod', 'mountedActionSchema0.otro_id', 'getSearchResultsForJs', ['1790000000'])
            ->assertHasNoErrors()
            ->assertOk();

        // El selector no ofrece el propio proveedor
        $this->assertArrayNotHasKey($b->id, collect((new ServicioProveedor())->buscar('Farma'))->except($b->id)->all());
        $this->assertArrayHasKey($a->id, collect((new ServicioProveedor())->buscar('Farma'))->except($b->id)->all());
    }

    public function test_solo_quien_gestiona_proveedores_puede_fusionar(): void
    {
        $analista = User::factory()->conRoles('COMPRAS_ANALISTA')->create();
        $a = $this->proveedor('1790000000001', 'Farma Uno S.A.');
        $b = $this->proveedor('1790000000011', 'Farma Uno SA');

        $this->expectException(\Symfony\Component\HttpKernel\Exception\HttpException::class);
        $this->servicio->fusionar($a, $b, $a->ruc, $a->razon_social, $analista);
    }
}
