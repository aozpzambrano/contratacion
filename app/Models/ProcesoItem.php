<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ProcesoItem extends Model
{
    protected $table = 'proceso_items';

    protected $fillable = ['numero_linea', 'cum', 'descripcion', 'cantidad'];

    /** Distribucion por establecimiento generada desde el Distributivo (una por item). */
    public function distribucion(): HasOne
    {
        return $this->hasOne(Distribucion::class, 'proceso_item_id');
    }
}
