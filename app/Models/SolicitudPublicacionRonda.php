<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Memorando de solicitud de publicacion registrado una sola vez para varios procesos de una ronda y un tipo. */
class SolicitudPublicacionRonda extends Model
{
    protected $table = 'solicitudes_publicacion_ronda';

    protected function casts(): array
    {
        return ['fecha_registro' => 'datetime'];
    }

    public function ronda(): BelongsTo
    {
        return $this->belongsTo(Ronda::class, 'ronda_id');
    }

    public function tipoProceso(): BelongsTo
    {
        return $this->belongsTo(TipoProceso::class, 'tipo_proceso_id');
    }

    public function registradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrada_por');
    }

    public function detalle(): HasMany
    {
        return $this->hasMany(SolicitudRondaDetalle::class, 'solicitud_id')->orderBy('numero_publicacion');
    }

    public function procesos(): BelongsToMany
    {
        return $this->belongsToMany(Proceso::class, 'solicitud_ronda_procesos', 'solicitud_id', 'proceso_id');
    }

    /** "1.ª: 24 h (1 día) · 2.ª: 48 h (2 días)" */
    public function resumenPublicaciones(): string
    {
        return $this->detalle->map(
            fn ($d) => "{$d->numero_publicacion}.ª: ".SolicitudPublicacion::textoHoras((int) $d->horas).($d->solo_si_sin_ofertas ? ' (solo si no hay ofertas)' : '')
        )->implode(' · ');
    }
}
