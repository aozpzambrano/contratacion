<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Ronda de contratacion (tabla rondas_contratacion): agrupa procesos definidos en la reunion de convenios. */
class Ronda extends Model
{
    protected $table = 'rondas_contratacion';

    protected $fillable = ['nombre', 'anio', 'descripcion', 'activa'];

    protected function casts(): array
    {
        return ['activa' => 'boolean'];
    }

    public function procesos(): HasMany
    {
        return $this->hasMany(Proceso::class, 'ronda_id');
    }

    public function solicitudes(): HasMany
    {
        return $this->hasMany(SolicitudPublicacionRonda::class, 'ronda_id')->orderByDesc('id');
    }

    public function creadora(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creada_por');
    }
}
