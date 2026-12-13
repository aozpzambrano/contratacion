<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Distribucion de un item del proceso por establecimiento, generada desde el Excel del Distributivo. */
class Distribucion extends Model
{
    protected $table = 'distribuciones';

    public const UPDATED_AT = null;

    public function documento(): BelongsTo
    {
        return $this->belongsTo(Documento::class, 'documento_id');
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(ProcesoItem::class, 'proceso_item_id');
    }

    public function lineas(): HasMany
    {
        return $this->hasMany(DistribucionLinea::class, 'distribucion_id');
    }
}
