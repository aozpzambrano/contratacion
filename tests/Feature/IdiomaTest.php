<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class IdiomaTest extends TestCase
{
    public function test_el_idioma_por_defecto_es_espanol(): void
    {
        $this->assertSame('es', config('app.fallback_locale'));
    }

    public function test_los_mensajes_de_validacion_estan_traducidos(): void
    {
        $this->assertNotSame('validation.required', __('validation.required'));

        $v = Validator::make(['ronda' => ''], ['ronda' => 'required'], [], ['ronda' => 'ronda']);
        $this->assertTrue($v->fails());
        $this->assertSame('El campo ronda es obligatorio.', $v->errors()->first('ronda'));
    }

    public function test_las_reglas_de_fecha_tienen_mensaje(): void
    {
        $this->assertNotSame('validation.before_or_equal', __('validation.before_or_equal', ['date' => 'hoy']));
        $this->assertStringContainsString('anterior o igual', __('validation.before_or_equal', ['date' => 'hoy']));
    }
}
