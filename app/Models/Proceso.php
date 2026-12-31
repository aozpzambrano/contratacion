<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class Proceso extends Model
{
    use SoftDeletes;

    protected $table = 'procesos';

    /**
     * Los estados (estado_macro_id, estado_proceso_id) y el ciclo NO son editables a mano:
     * solo cambian con las transiciones (aplicar_transicion_proceso) y un trigger lo impone.
     */
    protected $fillable = [
        'tipo_proceso_id', 'objeto_contratacion', 'codigo_cpc', 'categoria_producto', 'observacion', 'ronda_id',
    ];

    /** Titulo del campo (formularios, filtros y fichas) de la categoria del producto. */
    public const ETIQUETA_CATEGORIA = 'Medicamentos y Dispositivos (BES)';

    /** Categoria del producto (columna categoria_producto): codigo => nombre. */
    public const CATEGORIAS = [
        'MEDICAMENTO' => 'Medicamentos',
        'BES' => 'Dispositivos (BES)',
    ];

    /** Nombre de cada categoria en formularios y fichas (el mismo que en listados y filtros). */
    public const CATEGORIAS_LARGO = self::CATEGORIAS;

    /** Roles que ven todos los procesos. El resto ve solo los asignados (y la unidad requirente, los que creo). */
    public const ROLES_VEN_TODOS = ['ADMIN', 'CONSULTA', 'COMPRAS_JEFE', 'COMPRAS_ESTRATEGICAS', self::ROL_CARGA_DATOS];

    /** Rol de carga inicial y correccion: edita procesos y carga documentos en cualquier estado, sin pasar por el flujo. */
    public const ROL_CARGA_DATOS = 'CARGA_DATOS';

    /**
     * Carga de documentos y datos solo en los procesos asignados al usuario (se suma al rol del analista, de forma temporal).
     * Hace lo mismo que CARGA_DATOS, pero no esta en ROLES_VEN_TODOS (solo ve sus procesos asignados) y no tiene
     * Rondas, Proveedores ni Establecimientos.
     */
    public const ROL_CARGA_ASIGNADOS = 'CARGA_DOCUMENTOS';

    /** Roles que cargan documentos y datos fuera del flujo normal. */
    public const ROLES_CARGA = [self::ROL_CARGA_DATOS, self::ROL_CARGA_ASIGNADOS];

    /** Roles que ven todos los procesos que estan en la fase Contractual (suscripcion, designacion, administracion y cierre). */
    public const ROLES_FASE_CONTRACTUAL = ['CONTRACTUAL', 'JEFE_ADMIN_CONTRATO'];

    public const ESTADOS_FASE_CONTRACTUAL = ['GENERACION_ORDEN_COMPRA', 'ASIGNACION_ADMINISTRADOR', 'ADMINISTRACION_CONTRATO', 'PENDIENTE_CIERRE_SOCE', 'CERRADO_SOCE', 'FINALIZADO_ACTA_DEFINITIVA', 'TERMINADO'];

    /** Estados en los que se pueden corregir los datos del proceso (supuesto de la Entrega D1). */
    public const ESTADOS_EDITABLES = ['INICIO', 'EN_CORRECCION'];

    public function tipoProceso(): BelongsTo
    {
        return $this->belongsTo(TipoProceso::class, 'tipo_proceso_id');
    }

    /** Infima cuantia: mismo flujo que Abastecimiento Centralizado, pero el analista de Compras hace el estudio de mercado (sin comision). */
    public const TIPO_INFIMA_CUANTIA = 'INFIMA_CUANTIA';

    public function esInfimaCuantia(): bool
    {
        return $this->tipoProceso?->codigo === self::TIPO_INFIMA_CUANTIA;
    }

    public function ronda(): BelongsTo
    {
        return $this->belongsTo(Ronda::class, 'ronda_id');
    }

    public function estadoMacro(): BelongsTo
    {
        return $this->belongsTo(EstadoMacro::class, 'estado_macro_id');
    }

    public function estadoProceso(): BelongsTo
    {
        return $this->belongsTo(EstadoProceso::class, 'estado_proceso_id');
    }

    public function creador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function items(): HasMany
    {
        return $this->hasMany(ProcesoItem::class, 'proceso_id')->orderBy('numero_linea');
    }

    /** Orden de compra del proceso (se registra al suscribir y legalizar el contrato). */
    public function designaciones(): HasMany
    {
        return $this->hasMany(Designacion::class, 'proceso_id')->orderBy('id');
    }

    public function ordenesCompra(): HasMany
    {
        return $this->hasMany(OrdenCompra::class, 'proceso_id')->orderBy('id');
    }

    public function ordenCompra(): HasOne
    {
        return $this->hasOne(OrdenCompra::class, 'proceso_id')->latestOfMany();
    }

    /** Entregas por establecimiento y parcial (distribucion), con su estado. */
    public function parcialesEntrega(): HasMany
    {
        return $this->hasMany(DistribucionParcial::class, 'proceso_id')->orderBy('id');
    }

    /** Plan de entregas del contrato, en orden. */
    public function entregas(): HasMany
    {
        return $this->hasMany(Entrega::class, 'proceso_id')->orderBy('numero_entrega');
    }

    public function documentos(): HasMany
    {
        return $this->hasMany(Documento::class, 'proceso_id')->orderBy('id');
    }

    public function asignaciones(): HasMany
    {
        return $this->hasMany(AsignacionProceso::class, 'proceso_id');
    }

    public function solicitudesPublicacion(): HasMany
    {
        return $this->hasMany(SolicitudPublicacion::class, 'proceso_id')->orderByDesc('id');
    }

    /** Solicitud de publicacion remitida y vigente (la unidad ya remitio y nadie la devolvio). */
    public function solicitudRemitida(): ?SolicitudPublicacion
    {
        return $this->solicitudesPublicacion()->where('estado', 'remitida')->with(['detalle', 'memorando', 'remitente'])->first();
    }

    public function publicaciones(): HasMany
    {
        return $this->hasMany(Publicacion::class, 'proceso_id')->where('ciclo', $this->ciclo)->orderBy('secuencia');
    }

    /** Ofertas del ciclo actual (de todas las publicaciones). */
    public function ofertas(): HasMany
    {
        return $this->hasMany(Oferta::class, 'proceso_id')
            ->whereNull('deleted_at')
            ->whereIn('publicacion_id', Publicacion::query()->where('proceso_id', $this->id)->where('ciclo', $this->ciclo)->select('id'))
            ->orderBy('id');
    }

    public function historial(): HasMany
    {
        return $this->hasMany(HistorialEstadoProceso::class, 'proceso_id')->orderBy('id');
    }

    public function esEditable(): bool
    {
        return in_array($this->estadoProceso?->codigo, self::ESTADOS_EDITABLES, true);
    }

    /**
     * Visibilidad:
     * - Admin, Consulta, Jefe de Compras, Compras Estrategicas y Administrador de datos: todos.
     * - Analista de Compras y demas roles: solo donde tienen una asignacion activa.
     * - Unidad requirente: ademas, los que creo.
     */
    public function scopeVisiblesPara(Builder $consulta, User $usuario): Builder
    {
        if (! $usuario->activo) {
            return $consulta->whereRaw('false');
        }

        $roles = $usuario->roles()->where('roles.activo', true)->pluck('roles.codigo');

        if ($roles->intersect(self::ROLES_VEN_TODOS)->isNotEmpty()) {
            return $consulta;
        }

        return $consulta->where(function (Builder $q) use ($usuario, $roles) {
            $q->whereExists(fn ($s) => $s->select(DB::raw(1))
                ->from('asignaciones_proceso as a')
                ->whereColumn('a.proceso_id', 'procesos.id')
                ->where('a.user_id', $usuario->id)
                ->where('a.activo', true));

            if ($roles->contains('UNIDAD_REQUIRENTE')) {
                $q->orWhere('procesos.creado_por', $usuario->id);
            }

            // Contractual y Jefe de Administradores ven todos los procesos que estan (o pasaron) por la fase contractual
            if ($roles->intersect(self::ROLES_FASE_CONTRACTUAL)->isNotEmpty()) {
                $q->orWhereExists(fn ($s) => $s->select(DB::raw(1))
                    ->from('estados_proceso as ep')
                    ->whereColumn('ep.id', 'procesos.estado_proceso_id')
                    ->whereIn('ep.codigo', self::ESTADOS_FASE_CONTRACTUAL));
            }
        });
    }
}
