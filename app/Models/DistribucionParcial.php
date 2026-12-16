<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Entrega de un item a un establecimiento en un parcial (cantidad y estado). */
class DistribucionParcial extends Model
{
    protected $table = 'distribucion_parciales';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'estado_actualizado_at' => 'datetime', 'cantidad' => 'integer', 'cantidad_entregada' => 'integer', 'numero_parcial' => 'integer',
            'fecha_entrega' => 'date', 'fecha_vencimiento_lote' => 'date', 'fecha_entrega_real' => 'date',
        ];
    }

    public function linea(): BelongsTo
    {
        return $this->belongsTo(DistribucionLinea::class, 'linea_id');
    }
}
