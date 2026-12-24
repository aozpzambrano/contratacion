<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SolicitudPublicacionDetalle extends Model
{
    protected $table = 'solicitud_publicacion_detalle';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['solo_si_sin_ofertas' => 'boolean'];
    }
}
