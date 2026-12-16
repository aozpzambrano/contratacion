<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Visita in situ a un establecimiento de un proceso (una sola por proceso y establecimiento). */
class VisitaInSitu extends Model
{
    protected $table = 'visitas_in_situ';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['fecha_visita' => 'date'];
    }
}
