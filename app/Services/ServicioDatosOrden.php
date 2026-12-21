<?php

namespace App\Services;

use App\Models\OrdenCompra;
use App\Models\Proceso;
use App\Models\User;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Datos de la orden de compra / contrato que se siguen en la administracion del contrato.
 *
 *  - Grupo (numero 1, 2, 3...), Plazo (dias, opcional), Abogado (usuario con el rol ABOGADO) y Compromiso presupuestario (Si / No): los registra el
 *    rol Contractual al suscribir y legalizar; el Administrador de Contrato asignado puede corregirlos mientras el proceso
 *    esta en Administracion de Contrato.
 *  - Seguimiento: estado de Multas, Suspension y Tramite de pago, cada uno con su observacion (obligatoria salvo en el estado inicial).
 *    Los registra el Administrador de Contrato asignado.
 */
class ServicioDatosOrden
{
    public const ROL_ABOGADO = 'ABOGADO';

    public const MAX_GRUPO = 99;

    public const MIN_OBSERVACION = 5;

    public const MAX_PLAZO = 9999;

    /** Seguimiento: campo => [titulo, estado inicial (sin observacion), [codigo => nombre]]. */
    public const SEGUIMIENTO = [
        'multas' => ['Multas', 'NO_APLICA', ['NO_APLICA' => 'No aplica', 'EN_ANALISIS' => 'En análisis', 'APLICADA' => 'Aplicada', 'PAGADA' => 'Pagada']],
        'suspension' => ['Suspensión', 'NO_APLICA', ['NO_APLICA' => 'No aplica', 'SUSPENDIDO' => 'Suspendido', 'REANUDADO' => 'Reanudado']],
        'tramite_pago' => ['Trámite de pago', 'PENDIENTE', ['PENDIENTE' => 'Pendiente', 'EN_TRAMITE' => 'En trámite', 'PAGADO' => 'Pagado']],
    ];

    public function __construct(private readonly ServicioEntregas $entregas) {}

    /** @return Collection<int, string> id => nombre de los abogados activos */
    public function abogados(): Collection
    {
        return User::query()
            ->where('activo', true)
            ->whereHas('roles', fn ($q) => $q->where('roles.codigo', self::ROL_ABOGADO)->where('roles.activo', true))
            ->orderBy('name')
            ->pluck('name', 'id');
    }

    /** @return array<string, string> codigo => nombre del estado */
    public function opciones(string $campo): array
    {
        return self::SEGUIMIENTO[$campo][2];
    }

    public function nombreEstado(string $campo, ?string $codigo): string
    {
        return self::SEGUIMIENTO[$campo][2][$codigo] ?? '-';
    }

    /**
     * Valida y normaliza grupo, abogado y compromiso presupuestario (se usa al suscribir la orden y al corregirla).
     * Los tres son opcionales (se pueden completar despues); si se registran, deben ser validos.
     *
     * @return array{grupo: ?int, abogado_id: ?int, compromiso_presupuestario: ?bool}
     */
    public function validarDatos(array $datos): array
    {
        $grupo = $datos['grupo'] ?? null;
        if ($grupo === null || trim((string) $grupo) === '') {
            $grupo = null;
        } elseif (! preg_match('/^[0-9]+$/', trim((string) $grupo)) || (int) $grupo < 1 || (int) $grupo > self::MAX_GRUPO) {
            throw new DomainException('El grupo debe ser un número entero entre 1 y '.self::MAX_GRUPO.'.');
        }

        $abogadoId = (int) ($datos['abogado_id'] ?? 0);
        if ($abogadoId === 0) {
            $abogadoId = null;
        } elseif (! $this->abogados()->has($abogadoId)) {
            throw new DomainException('El abogado elegido no es un usuario activo con el rol Abogado.');
        }

        $compromiso = $datos['compromiso_presupuestario'] ?? null;
        $compromiso = match (true) {
            $compromiso === null, $compromiso === '' => null,
            $compromiso === true, $compromiso === 1, $compromiso === '1', $compromiso === 'SI' => true,
            $compromiso === false, $compromiso === 0, $compromiso === '0', $compromiso === 'NO' => false,
            default => throw new DomainException('Indique si la orden de compra tiene compromiso presupuestario (Sí / No).'),
        };

        return ['grupo' => $grupo === null ? null : (int) $grupo, 'abogado_id' => $abogadoId, 'compromiso_presupuestario' => $compromiso];
    }

    /** Plazo del contrato en dias: opcional; si se registra debe ser un entero entre 1 y MAX_PLAZO. */
    public function validarPlazo(mixed $plazo): ?int
    {
        if ($plazo === null || trim((string) $plazo) === '') {
            return null;
        }
        if (! preg_match('/^[0-9]+$/', trim((string) $plazo)) || (int) $plazo < 1 || (int) $plazo > self::MAX_PLAZO) {
            throw new DomainException('El plazo debe ser un número entero de días entre 1 y '.self::MAX_PLAZO.'.');
        }

        return (int) $plazo;
    }

    /** El Administrador de Contrato asignado, en Administracion de Contrato y con la orden de compra registrada. */
    public function puedeEditar(Proceso $proceso, User $usuario): bool
    {
        return $this->entregas->puedeGestionar($proceso, $usuario) && $this->entregas->orden($proceso) !== null;
    }

    /**
     * Grupo, abogado, compromiso presupuestario y plazo: los edita el Administrador de Contrato asignado (en Administracion de
     * Contrato) y, mientras se asigna el administrador, el Contractual y el Jefe de Administradores de Contrato.
     */
    public function puedeEditarDatos(Proceso $proceso, User $usuario): bool
    {
        if ($this->puedeEditar($proceso, $usuario)) {
            return true;
        }
        $proceso->loadMissing('estadoProceso');

        return $usuario->activo
            && ($usuario->tieneRol('CONTRACTUAL') || $usuario->tieneRol('JEFE_ADMIN_CONTRATO'))
            && $proceso->estadoProceso?->codigo === 'ASIGNACION_ADMINISTRADOR'
            && $this->entregas->orden($proceso) !== null;
    }

    /** Registro o correccion de grupo, abogado, compromiso presupuestario y plazo. */
    public function guardarDatos(Proceso $proceso, User $usuario, array $datos): void
    {
        if (! $this->puedeEditarDatos($proceso, $usuario)) {
            throw new DomainException('No puede modificar los datos de la orden de compra de este proceso.');
        }
        $nuevos = $this->validarDatos($datos) + ['plazo_dias' => $this->validarPlazo($datos['plazo_dias'] ?? null)];
        $orden = $this->entregas->orden($proceso);
        $antes = $orden->only(array_keys($nuevos));

        DB::transaction(function () use ($orden, $nuevos, $antes, $usuario) {
            DB::table('ordenes_compra')->where('id', $orden->id)->update($nuevos + ['updated_at' => DB::raw('now()')]);
            $this->auditar($usuario, 'orden_compra.datos_actualizados', $orden, $antes, $nuevos);
        });
    }

    /**
     * Estado y observacion de Multas, Suspension y Tramite de pago.
     *
     * @param  array<string, array{estado?: ?string, observacion?: ?string}>  $datos  clave = multas | suspension | tramite_pago
     */
    public function guardarSeguimiento(Proceso $proceso, User $usuario, array $datos): void
    {
        if (! $this->puedeEditar($proceso, $usuario)) {
            throw new DomainException('No puede registrar el seguimiento de este contrato.');
        }
        $orden = $this->entregas->orden($proceso);
        $cambios = [];
        foreach (self::SEGUIMIENTO as $campo => [$titulo, $inicial, $estados]) {
            $estado = (string) ($datos[$campo]['estado'] ?? '');
            if (! array_key_exists($estado, $estados)) {
                throw new DomainException("Elija el estado de {$titulo}.");
            }
            $observacion = trim((string) preg_replace('/\s+/u', ' ', (string) ($datos[$campo]['observacion'] ?? '')));
            if ($estado !== $inicial && mb_strlen($observacion) < self::MIN_OBSERVACION) {
                throw new DomainException("{$titulo}: registre la observación (al menos ".self::MIN_OBSERVACION.' caracteres) para el estado «'.$estados[$estado].'».');
            }
            $cambios["{$campo}_estado"] = $estado;
            $cambios["{$campo}_observacion"] = $observacion === '' ? null : $observacion;
        }
        $antes = $orden->only(array_keys($cambios));

        try {
            DB::transaction(function () use ($orden, $cambios, $antes, $usuario) {
                DB::table('ordenes_compra')->where('id', $orden->id)->update($cambios + ['updated_at' => DB::raw('now()')]);
                $this->auditar($usuario, 'orden_compra.seguimiento_actualizado', $orden, $antes, $cambios);
            });
        } catch (QueryException $e) {
            throw new DomainException('No se pudo guardar el seguimiento: revise los estados y las observaciones.', 0, $e);
        }
    }

    /** @return array<string, mixed> valores del formulario de seguimiento */
    public function datosSeguimiento(Proceso $proceso): array
    {
        $orden = $this->entregas->orden($proceso);
        $datos = [];
        foreach (self::SEGUIMIENTO as $campo => [, $inicial]) {
            $datos[$campo] = [
                'estado' => $orden?->{"{$campo}_estado"} ?? $inicial,
                'observacion' => $orden?->{"{$campo}_observacion"},
            ];
        }

        return $datos;
    }

    private function auditar(User $usuario, string $evento, OrdenCompra $orden, array $antes, array $despues): void
    {
        DB::table('auditoria')->insert([
            'user_id' => $usuario->id,
            'evento' => $evento,
            'entidad' => 'ordenes_compra',
            'entidad_id' => $orden->id,
            'valores_anteriores' => json_encode($antes),
            'valores_nuevos' => json_encode($despues),
        ]);
    }
}
