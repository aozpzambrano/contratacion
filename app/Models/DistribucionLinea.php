<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Cantidad requerida por un establecimiento para un item, repartida en parciales. */
class DistribucionLinea extends Model
{
    protected $table = 'distribucion_lineas';

    public $timestamps = false;

    public function establecimiento(): BelongsTo
    {
        return $this->belongsTo(Establecimiento::class, 'establecimiento_id');
    }

    public function distribucion(): BelongsTo
    {
        return $this->belongsTo(Distribucion::class, 'distribucion_id');
    }

    public function parciales(): HasMany
    {
        return $this->hasMany(DistribucionParcial::class, 'linea_id')->orderBy('numero_parcial');
    }
}
