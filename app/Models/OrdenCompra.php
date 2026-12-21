<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Orden de compra del proceso (una por proceso y proveedor). La registra el rol Contractual al suscribir y legalizar. */
class OrdenCompra extends Model
{
    protected $table = 'ordenes_compra';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['fecha_orden' => 'date', 'compromiso_presupuestario' => 'boolean', 'grupo' => 'integer', 'plazo_dias' => 'integer'];
    }

    public function proceso(): BelongsTo
    {
        return $this->belongsTo(Proceso::class, 'proceso_id');
    }

    public function abogado(): BelongsTo
    {
        return $this->belongsTo(User::class, 'abogado_id');
    }

    public function proveedor(): BelongsTo
    {
        return $this->belongsTo(Proveedor::class, 'proveedor_id');
    }

    public function entregas(): HasMany
    {
        return $this->hasMany(Entrega::class, 'orden_compra_id')->orderBy('numero_entrega');
    }
}
