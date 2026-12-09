<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Entrega del contrato: porcentaje que cubre, fecha maxima (plazo) y fecha real (cuando se cumple).
 * Los porcentajes de las entregas de una orden de compra suman 100 (lo exige la base de datos).
 */
class Entrega extends Model
{
    protected $table = 'entregas';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'porcentaje' => 'decimal:2',
            'fecha_maxima' => 'date',
            'fecha_entrega' => 'date',
        ];
    }

    public function ordenCompra(): BelongsTo
    {
        return $this->belongsTo(OrdenCompra::class, 'orden_compra_id');
    }
}
