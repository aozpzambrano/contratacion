<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ServicioImportarUsuarios;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Importacion de usuarios desde Excel (clave inicial = parte del correo antes del dominio). */
class ImportarUsuariosTest extends TestCase
{
    use RefreshDatabase;

    private const ENCABEZADO = ['NÚMERO DE CÉDULA', 'APELLIDOS Y NOMBRES', 'CORREO ELECTRÓNICO', 'UNIDAD ADMINISTRATIVA', 'DENOMINACIÓN DEL CARGO', 'ROL'];

    /** @param array<int, array<int, string>> $filas */
    private function excel(array $filas): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'usr').'.xlsx';
        $w = new \OpenSpout\Writer\XLSX\Writer;
        $w->openToFile($ruta);
        foreach (array_merge([self::ENCABEZADO], $filas) as $fila) {
            $w->addRow(\OpenSpout\Common\Entity\Row::fromValues($fila));
        }
        $w->close();

        return $ruta;
    }

    private function filas(): array
    {
        return [
            ['0503153421', 'Arcos Gómez Andrea Elizabeth', 'Andrea.Arcos@logisticasalud.gob.ec', 'Gerencia de Compras Estratégicas', 'Gerente', 'Compras - Jefe'],
            ['1719415364', 'Benalcázar Abalco Paola Maribel ', 'paola.benalcazar@logisticasalud.gob.ec', 'Subgerencia de Gestión Precontractual', 'Analista Senior', 'Compras - Analista'],
        ];
    }

    public function test_crea_los_usuarios_con_su_rol_y_la_clave_inicial_del_correo(): void
    {
        $r = app(ServicioImportarUsuarios::class)->importar($this->excel($this->filas()));

        $this->assertSame(['creados' => 2, 'actualizados' => 0], $r);
        $u = User::where('email', 'andrea.arcos@logisticasalud.gob.ec')->firstOrFail();
        $this->assertTrue(Hash::check('andrea.arcos', $u->password));
        $this->assertTrue($u->debe_cambiar_clave);
        $this->assertSame('0503153421', $u->cedula);
        $this->assertTrue($u->tieneRol('COMPRAS_JEFE'));
        $this->assertTrue(User::where('cedula', '1719415364')->firstOrFail()->tieneRol('COMPRAS_ANALISTA'));
        $this->assertSame('Benalcázar Abalco Paola Maribel', User::where('cedula', '1719415364')->value('name'));
    }

    public function test_al_repetir_actualiza_sin_tocar_la_clave(): void
    {
        $servicio = app(ServicioImportarUsuarios::class);
        $servicio->importar($this->excel($this->filas()));
        $u = User::where('cedula', '0503153421')->firstOrFail();
        $u->forceFill(['password' => Hash::make('nueva-clave-propia'), 'debe_cambiar_clave' => false])->save();

        $filas = $this->filas();
        $filas[0][4] = 'Gerente de Compras Estratégicas';
        $r = $servicio->importar($this->excel($filas));

        $this->assertSame(['creados' => 0, 'actualizados' => 2], $r);
        $u->refresh();
        $this->assertTrue(Hash::check('nueva-clave-propia', $u->password));
        $this->assertFalse($u->debe_cambiar_clave);
        $this->assertSame('Gerente de Compras Estratégicas', $u->cargo);
        $this->assertSame(1, $u->roles()->count());
    }

    public function test_con_errores_no_guarda_nada(): void
    {
        $filas = $this->filas();
        $filas[] = ['123', 'Sin cédula válida', 'correo-malo', 'Unidad', 'Cargo', 'Rol inventado'];
        $filas[] = ['1719415364', 'Repetida', 'otro@logisticasalud.gob.ec', 'Unidad', 'Cargo', 'Compras - Analista'];

        $a = app(ServicioImportarUsuarios::class)->analizar($this->excel($filas));
        $this->assertGreaterThanOrEqual(4, count($a['errores']));

        try {
            app(ServicioImportarUsuarios::class)->importar($this->excel($filas));
            $this->fail('Debía rechazar el archivo');
        } catch (DomainException) {
        }
        $this->assertSame(0, User::where('email', 'like', '%@logisticasalud.gob.ec')->count());
    }

    public function test_el_comando_sin_ejecutar_solo_revisa(): void
    {
        $ruta = $this->excel($this->filas());
        $this->artisan('usuarios:importar', ['archivo' => $ruta])->assertSuccessful();
        $this->assertSame(0, User::where('email', 'like', '%@logisticasalud.gob.ec')->count());

        $this->artisan('usuarios:importar', ['archivo' => $ruta, '--ejecutar' => true])->assertSuccessful();
        $this->assertSame(2, User::where('email', 'like', '%@logisticasalud.gob.ec')->count());
    }
}
