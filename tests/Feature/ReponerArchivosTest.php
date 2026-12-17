<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ServicioDocumento;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\CreaProcesos;
use Tests\TestCase;

/** Comando prueba:reponer-archivos: crea PDF en blanco para los archivos registrados que no existen en el disco. */
class ReponerArchivosTest extends TestCase
{
    use CreaProcesos;
    use RefreshDatabase;

    public function test_repone_los_pdf_que_faltan_y_actualiza_su_tamano_y_hash(): void
    {
        Storage::fake(ServicioDocumento::DISCO);
        $unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $p = $this->proceso($unidad, 'Proceso sin archivos');
        $this->cargarDocumento($p, 'INFORME_NECESIDAD', $unidad);
        $archivo = DB::table('archivos')->orderByDesc('id')->first();
        $this->assertFalse(Storage::disk(ServicioDocumento::DISCO)->exists($archivo->ruta));

        $this->artisan('prueba:reponer-archivos', ['--simular' => true])->assertSuccessful();
        $this->assertFalse(Storage::disk(ServicioDocumento::DISCO)->exists($archivo->ruta), 'en modo simular no crea nada');

        $this->artisan('prueba:reponer-archivos')->assertSuccessful();
        $disco = Storage::disk(ServicioDocumento::DISCO);
        $this->assertTrue($disco->exists($archivo->ruta));
        $this->assertStringStartsWith('%PDF-', $disco->get($archivo->ruta));
        $nuevo = DB::table('archivos')->where('id', $archivo->id)->first();
        $this->assertSame(strlen($disco->get($archivo->ruta)), (int) $nuevo->tamano_bytes);
        $this->assertSame(hash('sha256', $disco->get($archivo->ruta)), $nuevo->hash_sha256);
    }

    public function test_no_toca_los_archivos_que_ya_existen(): void
    {
        Storage::fake(ServicioDocumento::DISCO);
        $unidad = User::factory()->conRoles('UNIDAD_REQUIRENTE')->create();
        $p = $this->proceso($unidad, 'Proceso con archivo');
        $this->cargarDocumento($p, 'INFORME_NECESIDAD', $unidad);
        $archivo = DB::table('archivos')->orderByDesc('id')->first();
        Storage::disk(ServicioDocumento::DISCO)->put($archivo->ruta, '%PDF-1.4 real');

        $this->artisan('prueba:reponer-archivos')->assertSuccessful();
        $this->assertSame('%PDF-1.4 real', Storage::disk(ServicioDocumento::DISCO)->get($archivo->ruta));
    }
}
