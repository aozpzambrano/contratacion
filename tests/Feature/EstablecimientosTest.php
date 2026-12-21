<?php

namespace Tests\Feature;

use App\Filament\Resources\Establecimientos\EstablecimientoResource;
use App\Filament\Resources\Establecimientos\Pages\CreateEstablecimiento;
use App\Filament\Resources\Establecimientos\Pages\EditEstablecimiento;
use App\Filament\Resources\Establecimientos\Pages\ListEstablecimientos;
use App\Models\Establecimiento;
use App\Models\User;
use App\Services\ServicioEstablecimientos;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class EstablecimientosTest extends TestCase
{
    use RefreshDatabase;

    private const ENCABEZADO = "UNICODIGO\tENTIDAD\tPROVINCIA\tCANTÓN\tPARROQUIA\tNIVEL\tTIPOLOGIA";

    private function tsv(string ...$filas): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'est').'.tsv';
        file_put_contents($ruta, implode("\r\n", [self::ENCABEZADO, ...$filas])."\r\n");

        return $ruta;
    }

    private function importar(string $ruta, string $extension = 'tsv'): array
    {
        return app(ServicioEstablecimientos::class)->importar($ruta, $extension);
    }

    public function test_el_administrador_gestiona_y_los_demas_roles_solo_consultan(): void
    {
        $admin = User::factory()->conRoles('ADMIN')->create();
        $this->assertTrue($admin->can('viewAny', Establecimiento::class));
        $this->assertTrue($admin->can('create', Establecimiento::class));
        $this->actingAs($admin)->get(EstablecimientoResource::getUrl())->assertOk();

        foreach (['COMPRAS_JEFE', 'COMPRAS_ANALISTA', 'UNIDAD_REQUIRENTE'] as $rol) {
            $u = User::factory()->conRoles($rol)->create();
            $this->assertTrue($u->can('viewAny', Establecimiento::class), $rol);
            $this->assertFalse($u->can('create', Establecimiento::class), $rol);
            $this->assertFalse($u->can('update', new Establecimiento), $rol);
            $this->assertFalse($u->can('delete', new Establecimiento), $rol);
        }
        $this->assertFalse($admin->can('delete', new Establecimiento), 'los establecimientos se desactivan, no se eliminan');
    }

    public function test_importa_crea_actualiza_y_no_toca_lo_demas(): void
    {
        $ruta = $this->tsv(
            "000101\tHOSPITAL GENERAL VICENTE CORRAL MOSCOSO\tAZUAY\tCUENCA\tHUAYNA CAPAC\t2\tHOSPITAL GENERAL",
            "000004\tREMIGIO CRESPO\tAZUAY\tGUALACEO\tREMIGIO CRESPO TORAL (GULAG)\t1\tCENTRO DE SALUD TIPO A",
        );
        $this->assertSame(['total' => 2, 'creados' => 2, 'actualizados' => 0, 'sin_cambios' => 0], $this->importar($ruta));
        $e = Establecimiento::where('codigo', '000101')->firstOrFail();
        $this->assertSame('HOSPITAL GENERAL VICENTE CORRAL MOSCOSO', $e->entidad);
        $this->assertSame(2, $e->nivel);
        $this->assertTrue($e->activo);

        // mismo archivo: nada cambia
        $this->assertSame(['total' => 2, 'creados' => 0, 'actualizados' => 0, 'sin_cambios' => 2], $this->importar($ruta));

        // un dato corregido y un establecimiento nuevo; el desactivado sigue desactivado y el que no viene no se toca
        Establecimiento::where('codigo', '000004')->update(['activo' => false]);
        $ruta2 = $this->tsv(
            "000101\tHOSPITAL GENERAL VICENTE CORRAL MOSCOSO\tAZUAY\tCUENCA\tHUAYNA CAPAC\t3\tHOSPITAL GENERAL",
            "000006\tCENTRO DE SALUD N. 1\tAZUAY\tCUENCA\tCAÑARIBAMBA\t1\tCENTRO DE SALUD TIPO B",
        );
        $this->assertSame(['total' => 2, 'creados' => 1, 'actualizados' => 1, 'sin_cambios' => 0], $this->importar($ruta2));
        $this->assertSame(3, Establecimiento::where('codigo', '000101')->value('nivel'));
        $this->assertFalse(Establecimiento::where('codigo', '000004')->value('activo'));
        $this->assertSame(3, Establecimiento::count());
        $this->assertSame(3, DB::table('auditoria')->where('evento', 'establecimientos.importado')->count());
    }

    public function test_si_hay_errores_no_importa_nada_e_informa_todas_las_filas(): void
    {
        $ruta = $this->tsv(
            "000101\tHOSPITAL UNO\tAZUAY\tCUENCA\tHUAYNA CAPAC\t2\tHOSPITAL GENERAL",
            "000102\t\tAZUAY\tCUENCA\tHUAYNA CAPAC\t2\tHOSPITAL GENERAL",
            "000101\tHOSPITAL REPETIDO\tAZUAY\tCUENCA\tHUAYNA CAPAC\t2\tHOSPITAL GENERAL",
            "000103\tHOSPITAL TRES\tAZUAY\tCUENCA\tHUAYNA CAPAC\tdos\tHOSPITAL GENERAL",
        );
        try {
            $this->importar($ruta);
            $this->fail('Debio rechazar el archivo');
        } catch (DomainException $e) {
            $mensaje = $e->getMessage();
            $this->assertStringContainsString('3 fila(s) con errores', $mensaje);
            $this->assertStringContainsString('Fila 3: falta ENTIDAD', $mensaje);
            $this->assertStringContainsString('Fila 4: el código 000101 está repetido', $mensaje);
            $this->assertStringContainsString('Fila 5: NIVEL debe ser un número entero positivo', $mensaje);
        }
        $this->assertSame(0, Establecimiento::count());
    }

    public function test_exige_las_columnas_y_un_formato_valido(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'est').'.tsv';
        file_put_contents($ruta, "UNICODIGO\tENTIDAD\n000101\tHOSPITAL\n");
        try {
            $this->importar($ruta);
            $this->fail('Debio exigir las columnas');
        } catch (DomainException $e) {
            $this->assertStringContainsString('Faltan columnas', $e->getMessage());
            $this->assertStringContainsString('PROVINCIA', $e->getMessage());
        }

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Formato no admitido');
        $this->importar($ruta, 'pdf');
    }

    public function test_importa_excel_con_los_encabezados_del_distributivo_y_completa_codigos_numericos(): void
    {
        $ruta = tempnam(sys_get_temp_dir(), 'est').'.xlsx';
        $w = new Writer;
        $w->openToFile($ruta);
        $w->addRow(Row::fromValues(['CUM/CUDIM', 'UNICODIGO', 'ESTABLECIMIENTO', 'PROVINCIA', 'CANTON', 'PARROQUIA', 'NIVEL', '+TIPO_ENTIDAD']));
        $w->addRow(Row::fromValues(['V03AB23LPR088A6', 101, 'HOSPITAL GENERAL VICENTE CORRAL MOSCOSO', 'AZUAY', 'CUENCA', 'HUAYNA CAPAC', 2, 'HOSPITAL GENERAL']));
        $w->addRow(Row::fromValues(['V03AB23LPR088A6', '001781', 'HOSPITAL DE ESPECIALIDADES EUGENIO ESPEJO', 'PICHINCHA', 'DISTRITO METROPOLITANO DE QUITO', 'ITCHIMBIA', '3', 'HOSPITAL DE ESPECIALIDADES']));
        $w->close();

        $this->assertSame(2, $this->importar($ruta, 'xlsx')['creados']);
        $this->assertSame('HOSPITAL GENERAL', Establecimiento::where('codigo', '000101')->value('tipologia'));
        $this->assertSame(3, Establecimiento::where('codigo', '001781')->value('nivel'));
    }

    public function test_el_listado_inicial_carga_los_2106_establecimientos_y_se_puede_repetir(): void
    {
        $this->assertSame(0, Artisan::call('establecimientos:importar'));
        $this->assertSame(2106, Establecimiento::count());
        $this->assertSame('LA "T"', Establecimiento::where('codigo', '000658')->value('entidad'), 'las comillas del nombre se conservan');
        $this->assertSame('HOSPITAL GENERAL VICENTE CORRAL MOSCOSO', Establecimiento::where('codigo', '000101')->value('entidad'));

        $this->assertSame(0, Artisan::call('establecimientos:importar'));
        $this->assertSame(2106, Establecimiento::count());
        $ultima = DB::table('auditoria')->where('evento', 'establecimientos.importado')->orderByDesc('id')->first();
        $this->assertSame(2106, json_decode($ultima->valores_nuevos, true)['sin_cambios']);
    }

    public function test_el_administrador_crea_edita_y_desactiva_desde_el_panel(): void
    {
        $admin = User::factory()->conRoles('ADMIN')->create();
        $this->actingAs($admin);

        Livewire::test(CreateEstablecimiento::class)
            ->fillForm(['codigo' => '000101', 'entidad' => 'HOSPITAL UNO', 'nivel' => 2, 'tipologia' => 'HOSPITAL GENERAL',
                'provincia' => 'AZUAY', 'canton' => 'CUENCA', 'parroquia' => 'HUAYNA CAPAC', 'activo' => true])
            ->call('create')
            ->assertHasNoFormErrors();
        $e = Establecimiento::where('codigo', '000101')->firstOrFail();
        $this->assertDatabaseHas('auditoria', ['evento' => 'establecimientos.creado', 'entidad' => 'establecimientos', 'entidad_id' => $e->id]);

        // el codigo no se repite
        Livewire::test(CreateEstablecimiento::class)
            ->fillForm(['codigo' => '000101', 'entidad' => 'OTRO', 'nivel' => 1, 'tipologia' => 'PUESTO DE SALUD',
                'provincia' => 'AZUAY', 'canton' => 'CUENCA', 'parroquia' => 'X'])
            ->call('create')
            ->assertHasFormErrors(['codigo']);
        $this->assertSame(1, Establecimiento::count());

        Livewire::test(EditEstablecimiento::class, ['record' => $e->getRouteKey()])
            ->fillForm(['entidad' => 'HOSPITAL UNO CORREGIDO', 'activo' => false])
            ->call('save')
            ->assertHasNoFormErrors();
        $e->refresh();
        $this->assertSame('HOSPITAL UNO CORREGIDO', $e->entidad);
        $this->assertFalse($e->activo);
        $this->assertDatabaseHas('auditoria', ['evento' => 'establecimientos.actualizado', 'entidad_id' => $e->id]);
    }

    public function test_el_listado_y_la_importacion_segun_el_rol(): void
    {
        $this->importar($this->tsv("000101\tHOSPITAL UNO\tAZUAY\tCUENCA\tHUAYNA CAPAC\t2\tHOSPITAL GENERAL"));

        $this->actingAs(User::factory()->conRoles('ADMIN')->create());
        Livewire::test(ListEstablecimientos::class)
            ->assertCanSeeTableRecords(Establecimiento::all())
            ->assertActionVisible('importar');

        // la Unidad Requirente ya no entra al modulo
        $this->actingAs(User::factory()->conRoles('UNIDAD_REQUIRENTE')->create());
        $this->get(EstablecimientoResource::getUrl())->assertForbidden();

        // el Jefe de Compras tampoco: sin menu y 403 por la direccion
        $this->actingAs(User::factory()->conRoles('COMPRAS_JEFE')->create());
        $this->get(EstablecimientoResource::getUrl())->assertForbidden();
        $this->assertFalse(EstablecimientoResource::shouldRegisterNavigation());
    }
    public function test_la_ubicacion_es_opcional_y_una_celda_vacia_no_borra_la_que_ya_tiene(): void
    {
        $con = function (string ...$filas): string {
            $ruta = tempnam(sys_get_temp_dir(), 'est').'.tsv';
            file_put_contents($ruta, implode("\r\n", [self::ENCABEZADO."\tUBICACION", ...$filas])."\r\n");

            return $ruta;
        };
        $this->importar($con("000101\tHOSPITAL UNO\tAZUAY\tCUENCA\tHUAYNA CAPAC\t2\tHOSPITAL GENERAL\tAv. Loja y Calle Larga, frente al parque"));
        $this->assertSame('Av. Loja y Calle Larga, frente al parque', Establecimiento::where('codigo', '000101')->value('ubicacion'));

        // archivo sin la columna: no toca la ubicacion
        $r = $this->importar($this->tsv("000101\tHOSPITAL UNO\tAZUAY\tCUENCA\tHUAYNA CAPAC\t2\tHOSPITAL GENERAL"));
        $this->assertSame(1, $r['sin_cambios']);
        $this->assertSame('Av. Loja y Calle Larga, frente al parque', Establecimiento::where('codigo', '000101')->value('ubicacion'));

        // columna presente pero celda vacia: tampoco borra
        $r = $this->importar($con("000101\tHOSPITAL UNO\tAZUAY\tCUENCA\tHUAYNA CAPAC\t2\tHOSPITAL GENERAL\t"));
        $this->assertSame(1, $r['sin_cambios']);
        $this->assertSame('Av. Loja y Calle Larga, frente al parque', Establecimiento::where('codigo', '000101')->value('ubicacion'));

        // con un valor nuevo se actualiza; los nuevos sin ubicacion quedan en null
        $r = $this->importar($con("000101\tHOSPITAL UNO\tAZUAY\tCUENCA\tHUAYNA CAPAC\t2\tHOSPITAL GENERAL\tCalle Nueva 12-34", "000102\tCENTRO DOS\tAZUAY\tCUENCA\tX\t1\tCENTRO DE SALUD TIPO A\t"));
        $this->assertSame(1, $r['actualizados']);
        $this->assertSame(1, $r['creados']);
        $this->assertSame('Calle Nueva 12-34', Establecimiento::where('codigo', '000101')->value('ubicacion'));
        $this->assertNull(Establecimiento::where('codigo', '000102')->value('ubicacion'));

        // limite de longitud
        $this->expectException(DomainException::class);
        $this->importar($con("000103\tCENTRO TRES\tAZUAY\tCUENCA\tX\t1\tCENTRO DE SALUD TIPO A\t".str_repeat('a', 501)));
    }

    public function test_el_administrador_registra_la_ubicacion_desde_el_panel(): void
    {
        $this->actingAs(User::factory()->conRoles('ADMIN')->create());

        Livewire::test(CreateEstablecimiento::class)
            ->fillForm(['codigo' => '000201', 'entidad' => 'HOSPITAL DOS', 'nivel' => 2, 'tipologia' => 'HOSPITAL GENERAL',
                'provincia' => 'AZUAY', 'canton' => 'CUENCA', 'parroquia' => 'HUAYNA CAPAC', 'ubicacion' => '  Av. de las Américas  y   Calle 5 ', 'activo' => true])
            ->call('create')
            ->assertHasNoFormErrors();
        $e = Establecimiento::where('codigo', '000201')->firstOrFail();
        $this->assertSame('Av. de las Américas y Calle 5', $e->ubicacion);

        Livewire::test(EditEstablecimiento::class, ['record' => $e->getRouteKey()])
            ->fillForm(['ubicacion' => ''])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertNull($e->fresh()->ubicacion);
    }
}
