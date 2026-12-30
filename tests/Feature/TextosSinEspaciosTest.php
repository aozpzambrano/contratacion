<?php

namespace Tests\Feature;

use App\Filament\Resources\Rondas\Pages\CreateRonda;
use App\Models\Ronda;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Los textos se guardan sin espacios, tabulaciones ni saltos de linea al inicio o al final. */
class TextosSinEspaciosTest extends TestCase
{
    use RefreshDatabase;

    public function test_el_formulario_guarda_los_textos_sin_espacios_en_los_extremos(): void
    {
        $this->actingAs(User::factory()->conRoles('ADMIN')->create());

        Livewire::test(CreateRonda::class)
            ->fillForm(['nombre' => "  Ronda 9 \t\n", 'anio' => 2027, 'descripcion' => "\n  Convenio\ncon dos líneas \t\n\n"])
            ->call('create')
            ->assertHasNoFormErrors();

        $ronda = Ronda::where('anio', 2027)->firstOrFail();
        $this->assertSame('Ronda 9', $ronda->nombre);
        // lo de adentro se respeta: solo se limpian los extremos
        $this->assertSame("Convenio\ncon dos líneas", $ronda->descripcion);
    }

    public function test_un_texto_solo_con_espacios_no_cumple_el_campo_obligatorio(): void
    {
        $this->actingAs(User::factory()->conRoles('ADMIN')->create());

        Livewire::test(CreateRonda::class)
            ->fillForm(['nombre' => " \t\n ", 'anio' => 2027])
            ->call('create')
            ->assertHasFormErrors(['nombre' => 'required']);
    }

    public function test_los_modelos_limpian_los_textos_al_guardar_aunque_no_pasen_por_el_formulario(): void
    {
        $ronda = new Ronda(['nombre' => "\tRonda 8  ", 'anio' => 2027, 'descripcion' => "  texto\n"]);
        $ronda->save();
        $this->assertSame('Ronda 8', $ronda->fresh()->nombre);
        $this->assertSame('texto', $ronda->fresh()->descripcion);

        $ronda->update(['descripcion' => "\u{00A0} otra \n"]);
        $this->assertSame('otra', $ronda->fresh()->descripcion);
    }

    public function test_la_clave_no_se_recorta(): void
    {
        $usuario = User::factory()->create(['password' => ' con espacios ']);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check(' con espacios ', $usuario->fresh()->password));
    }
}
