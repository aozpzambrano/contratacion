<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Establecimiento de salud (destino de la distribucion de un distributivo).
 * "codigo" es el UNICODIGO ya mapeado en la otra unidad; no es la llave primaria.
 */
class Establecimiento extends Model
{
    protected $table = 'establecimientos';

    protected $fillable = ['codigo', 'entidad', 'nivel', 'tipologia', 'provincia', 'canton', 'parroquia', 'ubicacion', 'activo'];

    protected function casts(): array
    {
        return [
            'nivel' => 'integer',
            'activo' => 'boolean',
        ];
    }
}
