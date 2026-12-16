<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Designacion de la comision del proceso (tipo, monto de referencia, fecha y observacion). */
class Designacion extends Model
{
    protected $table = 'designaciones';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['fecha' => 'datetime', 'monto_referencia' => 'decimal:2'];
    }

    public function proceso(): BelongsTo
    {
        return $this->belongsTo(Proceso::class, 'proceso_id');
    }
}
