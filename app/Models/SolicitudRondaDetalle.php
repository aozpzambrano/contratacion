<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SolicitudRondaDetalle extends Model
{
    protected $table = 'solicitud_ronda_detalle';

    public $timestamps = false;

    protected function casts(): array
    {
        return ['solo_si_sin_ofertas' => 'boolean'];
    }
}
