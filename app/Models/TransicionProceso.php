<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TransicionProceso extends Model
{
    protected $table = 'transiciones_proceso';

    protected function casts(): array
    {
        return ['requiere_comentario' => 'boolean', 'activo' => 'boolean', 'validaciones' => 'array'];
    }

    /** Transiciones que aplican a un proceso: las de todos los tipos (tipo NULL) y las de su tipo. */
    public function scopeParaProceso(Builder $consulta, Proceso $proceso): Builder
    {
        return $consulta->where(fn (Builder $q) => $q->whereNull('tipo_proceso_id')->orWhere('tipo_proceso_id', $proceso->tipo_proceso_id));
    }

    /**
     * Para el mismo codigo (y estado de origen) prevalece la transicion del tipo del proceso sobre la generica.
     *
     * @param  Collection<int, TransicionProceso>  $transiciones
     * @return Collection<int, TransicionProceso>
     */
    public static function prevalecientes(Collection $transiciones): Collection
    {
        return $transiciones
            ->groupBy(fn (TransicionProceso $t) => ($t->estado_origen_id ?? 0).'|'.$t->codigo)
            ->map(fn (Collection $g) => $g->first(fn (TransicionProceso $t) => $t->tipo_proceso_id !== null) ?? $g->first())
            ->sortBy('id')
            ->values();
    }

    public function tipoProceso(): BelongsTo
    {
        return $this->belongsTo(TipoProceso::class, 'tipo_proceso_id');
    }

    public function permiso(): BelongsTo
    {
        return $this->belongsTo(Permiso::class, 'permiso_id');
    }

    public function estadoOrigen(): BelongsTo
    {
        return $this->belongsTo(EstadoProceso::class, 'estado_origen_id');
    }

    public function estadoDestino(): BelongsTo
    {
        return $this->belongsTo(EstadoProceso::class, 'estado_destino_id');
    }
}
