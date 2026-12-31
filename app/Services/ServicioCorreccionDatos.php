<?php

namespace App\Services;

use App\Models\Documento;
use App\Models\Oferta;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\Publicacion;
use App\Models\TipoDocumento;
use App\Models\User;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Registro y correccion de publicaciones y ofertas por el Administrador de datos (rol CARGA_DATOS), en cualquier estado
 * del proceso y sin pasar por las transiciones del flujo. Cada cambio queda en la auditoria.
 */
class ServicioCorreccionDatos
{
    /** Estado a partir del cual existe cada etapa del expediente (los tipos de documento heredan el de su etapa). */
    public const MINIMO_POR_ETAPA = [
        'ELABORACION_EXPEDIENTE' => 'INICIO',
        'DOCUMENTACION_COMPLEMENTARIA' => 'INICIO',
        'RECEPCION_OFERTAS' => 'PUBLICADO',
        'DESIGNACION' => 'EN_DESIGNACION_COMISION',
        'EVALUACION' => 'EN_COMISION',
        'ORDEN_COMPRA' => 'GENERACION_ORDEN_COMPRA',
        'SUSCRIPCION_LEGALIZACION' => 'GENERACION_ORDEN_COMPRA',
        'DESIGNACION_ADMINISTRADOR' => 'ASIGNACION_ADMINISTRADOR',
        'ADMINISTRACION_CONTRATO' => 'ADMINISTRACION_CONTRATO',
        'ENTREGAS' => 'ADMINISTRACION_CONTRATO',
        'ACTAS_ENTREGA_RECEPCION' => 'ADMINISTRACION_CONTRATO',
        'CIERRE' => 'ADMINISTRACION_CONTRATO',
    ];

    /** Excepciones por tipo de documento (codigo => estado minimo). */
    public const MINIMO_POR_TIPO = [
        'MEMORANDO_SOLICITUD_PUBLICACION' => 'LEGALIZADO',
        'HOJA_RUTA_SOLICITUD_PUBLICACION' => 'PARA_PUBLICAR',
        'MEMORANDO_RESPUESTA_PUBLICACION' => 'PARA_PUBLICAR',
        'INFORME_DEVOLUCION_SIN_OFERTAS' => 'PUBLICADO',
        'MEMORANDO_DEVOLUCION' => 'PUBLICADO',
        'NECESIDAD_CONTRATACION_FINALIZADA' => 'PUBLICADO',
        'MEMORANDO_SOLICITUD_DESIGNACION_COMISION' => 'EN_DESIGNACION_COMISION',
        'MEMORANDO_DESIGNACION_COMISION' => 'EN_DESIGNACION_COMISION',
        'ACTA_RECEPCION_PROFORMAS' => 'EN_COMISION',
        'PERSONAL_DESIGNACION' => 'PARA_LEGALIZAR',
        'STOCK_BODEGA' => 'PARA_CERTIFICACIONES',
        'CERTIFICACION_POA' => 'PARA_CERTIFICACIONES',
        'PAC' => 'PARA_CERTIFICACIONES',
        'CERTIFICACION_PRESUPUESTARIA' => 'PARA_CERTIFICACIONES',
        'AUTORIZACION_GASTO' => 'PARA_CERTIFICACIONES',
        'CHECKLIST' => 'APROBADO',
    ];

    /** Estados laterales: el proceso volvio atras (reapertura) o se cerro sin llegar mas lejos que la publicacion. */
    private const ESTADOS_COMO_PUBLICADO = ['PARA_REAPERTURA', 'PARA_REPUBLICAR', 'CIERRE'];

    /** @var array<string, int>|null orden de cada estado del proceso */
    private ?array $ordenes = null;

    /** @var array<int, string>|null codigo de cada etapa */
    private ?array $etapas = null;

    public function puede(User $usuario): bool
    {
        return $usuario->activo && $usuario->esCargaDatos();
    }

    // ------------------------------------------------------------ hasta donde llego el proceso

    private function orden(string $estado): int
    {
        $this->ordenes ??= DB::table('estados_proceso')->pluck('orden', 'codigo')->map(fn ($o) => (int) $o)->all();

        return $this->ordenes[$estado] ?? PHP_INT_MAX;
    }

    /** Orden del estado hasta el que avanzo el proceso (los estados laterales cuentan como «Publicado»). */
    public function avance(Proceso $proceso): int
    {
        $proceso->loadMissing('estadoProceso');
        $codigo = (string) $proceso->estadoProceso?->codigo;

        return $this->orden(in_array($codigo, self::ESTADOS_COMO_PUBLICADO, true) ? 'PUBLICADO' : $codigo);
    }

    /** ¿El proceso ya llego (o paso) al estado indicado? Nada se carga ni se edita mas alla del estado actual. */
    public function alcanzado(Proceso $proceso, string $estadoMinimo): bool
    {
        return $this->avance($proceso) >= $this->orden($estadoMinimo);
    }

    public function estadoMinimoDelTipo(TipoDocumento $tipo): string
    {
        $this->etapas ??= DB::table('etapas')->pluck('codigo', 'id')->all();

        return self::MINIMO_POR_TIPO[$tipo->codigo]
            ?? self::MINIMO_POR_ETAPA[$this->etapas[$tipo->etapa_id] ?? ''] ?? 'INICIO';
    }

    /** El rol de carga de procesos asignados solo corrige los procesos que ve (los asignados); el Administrador de datos ve todos. */
    private function exigirAlcance(Proceso $proceso, User $usuario): void
    {
        if (! app(ServicioDocumento::class)->puedeVerProceso($proceso, $usuario)) {
            throw new DomainException('No tiene acceso a este proceso.');
        }
    }

    private function exigirEstado(Proceso $proceso, string $estadoMinimo, string $que): void
    {
        if (! $this->alcanzado($proceso, $estadoMinimo)) {
            $nombre = DB::table('estados_proceso')->where('codigo', $estadoMinimo)->value('nombre') ?? $estadoMinimo;
            throw new DomainException("No puede registrar {$que}: el proceso todavía no llegó al estado «{$nombre}».");
        }
    }

    public function puedePublicaciones(User $usuario): bool
    {
        return $this->puede($usuario) && $usuario->tienePermiso('publicaciones.editar');
    }

    public function puedeOfertas(User $usuario): bool
    {
        return $this->puede($usuario) && $usuario->tienePermiso('ofertas.editar');
    }

    public function puedeDesignaciones(User $usuario): bool
    {
        return $this->puede($usuario) && $usuario->tienePermiso('designaciones.registrar');
    }

    public function puedeOrdenCompra(User $usuario): bool
    {
        return $this->puede($usuario) && $usuario->tienePermiso('ordenes_compra.editar');
    }

    /** Pestaña visible: permiso del rol y el proceso ya llego a ese estado. */
    public function visible(Proceso $proceso, User $usuario, string $pestana): bool
    {
        [$puede, $estado] = match ($pestana) {
            'publicaciones' => [$this->puedePublicaciones($usuario), 'PUBLICADO'],
            'ofertas' => [$this->puedeOfertas($usuario), 'PUBLICADO'],
            'designaciones' => [$this->puedeDesignaciones($usuario), 'EN_DESIGNACION_COMISION'],
            'orden_compra' => [$this->puedeOrdenCompra($usuario), 'GENERACION_ORDEN_COMPRA'],
            default => [false, 'INICIO'],
        };

        return $puede && $this->alcanzado($proceso, $estado);
    }

    // ------------------------------------------------------------ publicaciones

    /** @param array{necesidad: mixed, enlace?: mixed, fecha_publicacion: mixed, fecha_limite: mixed, observacion?: mixed} $d */
    public function guardarPublicacion(Proceso $proceso, User $usuario, ?int $publicacionId, array $d): Publicacion
    {
        if (! $this->puedePublicaciones($usuario)) {
            throw new DomainException('No tiene permiso para registrar o corregir publicaciones.');
        }
        $this->exigirAlcance($proceso, $usuario);
        $this->exigirEstado($proceso, 'PUBLICADO', 'publicaciones');

        $necesidad = trim((string) ($d['necesidad'] ?? ''));
        if ($necesidad === '' || mb_strlen($necesidad) > ServicioPublicacion::MAX_NECESIDAD) {
            throw new DomainException('Ingrese la Necesidad de Contratación (máximo '.ServicioPublicacion::MAX_NECESIDAD.' caracteres).');
        }
        $enlace = trim((string) ($d['enlace'] ?? ''));
        if ($enlace !== '' && (! filter_var($enlace, FILTER_VALIDATE_URL) || ! preg_match('#^https?://#i', $enlace))) {
            throw new DomainException('Ingrese un link de publicación válido (http:// o https://).');
        }
        $desde = $this->fecha($d['fecha_publicacion'] ?? null, 'la Fecha y hora de Publicación');
        $hasta = $this->fecha($d['fecha_limite'] ?? null, 'la Fecha y hora Límite');
        if ($hasta->lte($desde)) {
            throw new DomainException('La Fecha Límite debe ser posterior a la Fecha de Publicación.');
        }
        $observacion = trim((string) ($d['observacion'] ?? '')) ?: null;

        $campos = [
            'codigo_nc' => $necesidad, 'enlace' => $enlace !== '' ? $enlace : null,
            'fecha_publicacion' => $desde->toIso8601String(), 'fecha_limite' => $hasta->toIso8601String(), 'observacion' => $observacion,
        ];

        try {
            return DB::transaction(function () use ($proceso, $usuario, $publicacionId, $campos) {
                if ($publicacionId === null) {
                    $secuencia = (int) DB::table('publicaciones')->where('proceso_id', $proceso->id)->where('ciclo', $proceso->ciclo)->max('secuencia') + 1;
                    $id = DB::table('publicaciones')->insertGetId($campos + ['proceso_id' => $proceso->id, 'ciclo' => $proceso->ciclo, 'secuencia' => $secuencia]);
                    $evento = 'datos.publicacion_registrada';
                } else {
                    $id = $publicacionId;
                    $existe = DB::table('publicaciones')->where('id', $id)->where('proceso_id', $proceso->id)->exists();
                    if (! $existe) {
                        throw new DomainException('La publicación no pertenece a este proceso.');
                    }
                    DB::table('publicaciones')->where('id', $id)->update($campos + ['updated_at' => DB::raw('now()')]);
                    $evento = 'datos.publicacion_corregida';
                }
                $this->auditar($usuario, $evento, 'publicaciones', $id, ['proceso_id' => $proceso->id] + $campos);

                return Publicacion::findOrFail($id);
            });
        } catch (QueryException $e) {
            throw new DomainException($this->mensaje($e, 'No se pudo guardar la publicación.'), 0, $e);
        }
    }

    /**
     * Carga (o reemplaza) la «Necesidad de Contratación Finalizada» de una publicación: PDF legalizado enlazado a la publicación,
     * para que salga en el .zip de las ofertas. Si la publicación ya tenía una, queda anulada con el motivo del reemplazo.
     *
     * @param  array{0: string, 1: string}  $archivo  [ruta temporal, nombre original]
     */
    public function cargarNecesidadFinalizada(Proceso $proceso, User $usuario, int $publicacionId, array $archivo): Documento
    {
        if (! $this->puedePublicaciones($usuario)) {
            throw new DomainException('No tiene permiso para registrar o corregir publicaciones.');
        }
        $this->exigirAlcance($proceso, $usuario);
        $this->exigirEstado($proceso, 'PUBLICADO', 'la necesidad de contratación finalizada');

        $publicacion = DB::table('publicaciones')->where('id', $publicacionId)->where('proceso_id', $proceso->id)->first()
            ?? throw new DomainException('La publicación no pertenece a este proceso.');
        $tipo = TipoDocumento::where('codigo', ServicioOferta::TIPO_NECESIDAD)->where('activo', true)->first()
            ?? throw new DomainException('El tipo de documento «Necesidad de contratación finalizada» no está disponible.');
        if (blank($archivo[0] ?? null)) {
            throw new DomainException('Seleccione el PDF de la Necesidad de Contratación Finalizada.');
        }

        try {
            return DB::transaction(function () use ($proceso, $usuario, $publicacion, $tipo, $archivo) {
                $anterior = $publicacion->necesidad_finalizada_documento_id ? Documento::find($publicacion->necesidad_finalizada_documento_id) : null;

                $documento = app(ServicioDocumento::class)->registrarLegalizadoDirecto(
                    $proceso, $tipo, 'Necesidad de Contratación Finalizada — Publicación N.° '.$publicacion->secuencia,
                    $archivo[0], $archivo[1] ?? basename($archivo[0]), $usuario, 'registrar_legalizado'
                );
                DB::table('publicaciones')->where('id', $publicacion->id)->update([
                    'necesidad_finalizada_documento_id' => $documento->id, 'updated_at' => DB::raw('now()'),
                ]);
                if ($anterior !== null && $anterior->estadoDocumento?->grupo !== 'anulado') {
                    app(ServicioDocumento::class)->anularDocumento(
                        $anterior->load('estadoDocumento'), $usuario, 'Reemplazada por una nueva Necesidad de Contratación Finalizada de la publicación N.° '.$publicacion->secuencia
                    );
                }
                $this->auditar($usuario, 'datos.necesidad_finalizada_cargada', 'publicaciones', (int) $publicacion->id, [
                    'proceso_id' => $proceso->id, 'documento_id' => $documento->id, 'reemplaza' => $anterior?->id,
                ]);

                return $documento;
            });
        } catch (QueryException $e) {
            throw new DomainException($this->mensaje($e, 'No se pudo cargar la necesidad de contratación finalizada.'), 0, $e);
        }
    }

    // ------------------------------------------------------------ ofertas

    /**
     * @param  array{publicacion_id: mixed, identificacion: mixed, razon_social: mixed, fecha_entrega?: mixed, observacion?: mixed, precios?: array<int, mixed>, archivos?: array<int, array{0: string, 1: string}>}  $d
     *                                                                                                                                                              precios: [proceso_item_id => precio unitario]; un precio vacio omite el item
     */
    public function guardarOferta(Proceso $proceso, User $usuario, ?int $ofertaId, array $d): Oferta
    {
        if (! $this->puedeOfertas($usuario)) {
            throw new DomainException('No tiene permiso para registrar o corregir ofertas.');
        }
        $this->exigirAlcance($proceso, $usuario);
        $this->exigirEstado($proceso, 'PUBLICADO', 'ofertas');

        $publicacionId = (int) ($d['publicacion_id'] ?? 0);
        if (! DB::table('publicaciones')->where('id', $publicacionId)->where('proceso_id', $proceso->id)->exists()) {
            throw new DomainException('Seleccione la publicación a la que pertenece la oferta.');
        }
        $ruc = preg_replace('/\s+/', '', (string) ($d['identificacion'] ?? ''));
        if (! preg_match('/^\d{10}(\d{3})?$/', $ruc)) {
            throw new DomainException('El RUC debe tener 13 dígitos o la cédula 10 dígitos.');
        }
        $razon = trim((string) ($d['razon_social'] ?? ''));
        if ($razon === '' || mb_strlen($razon) > 250) {
            throw new DomainException('Ingrese la razón social (máximo 250 caracteres).');
        }
        $entrega = filled($d['fecha_entrega'] ?? null) ? $this->fecha($d['fecha_entrega'], 'la fecha y hora de entrega de la oferta') : null;

        $itemsDelProceso = DB::table('proceso_items')->where('proceso_id', $proceso->id)->pluck('id')->map(fn ($i) => (int) $i)->all();
        $precios = [];
        foreach ((array) ($d['precios'] ?? []) as $itemId => $valor) {
            if (! filled($valor)) {
                continue;
            }
            if (! in_array((int) $itemId, $itemsDelProceso, true)) {
                throw new DomainException('Hay un precio de un ítem que no pertenece al proceso.');
            }
            if (! is_numeric($valor) || (float) $valor < 0 || (float) $valor >= 1e10) {
                throw new DomainException('Los precios unitarios deben ser números mayores o iguales a 0.');
            }
            $precios[(int) $itemId] = round((float) $valor, 4);
        }
        $observacion = trim((string) ($d['observacion'] ?? '')) ?: null;
        $archivos = array_values(array_filter((array) ($d['archivos'] ?? []), fn ($a) => ! empty($a[0])));
        $temporales = array_column($archivos, 0);

        try {
            return DB::transaction(function () use ($proceso, $usuario, $ofertaId, $publicacionId, $ruc, $razon, $entrega, $precios, $observacion, $archivos) {
                $proveedor = Proveedor::withTrashed()->where('ruc', $ruc)->first() ?? Proveedor::create(['ruc' => $ruc, 'razon_social' => $razon]);

                $campos = [
                    'publicacion_id' => $publicacionId, 'proveedor_id' => $proveedor->id,
                    'fecha_entrega' => $entrega?->toIso8601String(), 'observacion' => $observacion,
                ];

                if ($ofertaId === null) {
                    $id = DB::table('ofertas')->insertGetId($campos + [
                        'proceso_id' => $proceso->id,
                        'estado_oferta_id' => DB::table('estados_oferta')->where('codigo', 'RECIBIDA')->value('id'),
                        'fecha_presentacion' => DB::raw('now()'),
                        'creado_por' => $usuario->id,
                    ]);
                    $evento = 'datos.oferta_registrada';
                } else {
                    $id = $ofertaId;
                    if (! DB::table('ofertas')->where('id', $id)->where('proceso_id', $proceso->id)->whereNull('deleted_at')->exists()) {
                        throw new DomainException('La oferta no pertenece a este proceso.');
                    }
                    DB::table('ofertas')->where('id', $id)->update($campos + ['updated_at' => DB::raw('now()')]);
                    $evento = 'datos.oferta_corregida';
                }

                foreach ($precios as $itemId => $precio) {
                    DB::table('oferta_items')->updateOrInsert(
                        ['oferta_id' => $id, 'proceso_item_id' => $itemId],
                        ['proceso_id' => $proceso->id, 'precio_unitario' => $precio, 'updated_at' => DB::raw('now()')]
                    );
                }
                // los items sin precio se quitan de la oferta
                DB::table('oferta_items')->where('oferta_id', $id)->whereNotIn('proceso_item_id', array_keys($precios) ?: [0])->delete();

                $cargados = app(ServicioOferta::class)->agregarArchivos($proceso, (int) $id, $usuario, $archivos);

                $this->auditar($usuario, $evento, 'ofertas', $id, [
                    'proceso_id' => $proceso->id, 'publicacion_id' => $publicacionId, 'proveedor_id' => $proveedor->id,
                    'items_con_precio' => count($precios), 'archivos_agregados' => $cargados,
                ]);

                return Oferta::findOrFail($id);
            });
        } catch (\Throwable $e) {
            // la operacion se revirtio: no quedan archivos temporales ni definitivos huerfanos
            \Illuminate\Support\Facades\Storage::disk(ServicioDocumento::DISCO)->delete($temporales);
            app(ServicioOferta::class)->descartarArchivosNuevos();

            throw $e instanceof QueryException ? new DomainException($this->mensaje($e, 'No se pudo guardar la oferta.'), 0, $e) : $e;
        }
    }

    /** Precios actuales de una oferta: [proceso_item_id => precio]. */
    public function preciosDeOferta(int $ofertaId): array
    {
        return DB::table('oferta_items')->where('oferta_id', $ofertaId)->pluck('precio_unitario', 'proceso_item_id')->map(fn ($p) => (float) $p)->all();
    }

    // ------------------------------------------------------------ designaciones

    /** @param array{tipo_designacion_id: mixed, monto_referencia?: mixed, fecha?: mixed, observacion?: mixed} $d */
    public function guardarDesignacion(Proceso $proceso, User $usuario, ?int $designacionId, array $d): int
    {
        if (! $this->puedeDesignaciones($usuario)) {
            throw new DomainException('No tiene permiso para registrar o corregir designaciones.');
        }
        $this->exigirAlcance($proceso, $usuario);
        $this->exigirEstado($proceso, 'EN_DESIGNACION_COMISION', 'la designación de la comisión');

        $tipo = (int) ($d['tipo_designacion_id'] ?? 0);
        if (! DB::table('tipos_designacion')->where('id', $tipo)->exists()) {
            throw new DomainException('Seleccione el tipo de designación.');
        }
        $monto = $d['monto_referencia'] ?? null;
        if (filled($monto) && (! is_numeric($monto) || (float) $monto < 0 || (float) $monto >= 1e14)) {
            throw new DomainException('El monto de referencia debe ser un número mayor o igual a 0.');
        }
        $campos = [
            'tipo_designacion_id' => $tipo,
            'monto_referencia' => filled($monto) ? round((float) $monto, 2) : null,
            'fecha' => filled($d['fecha'] ?? null) ? $this->fecha($d['fecha'], 'la fecha de la designación')->toIso8601String() : null,
            'observacion' => trim((string) ($d['observacion'] ?? '')) ?: null,
        ];

        try {
            return DB::transaction(function () use ($proceso, $usuario, $designacionId, $campos) {
                if ($designacionId === null) {
                    $id = (int) DB::table('designaciones')->insertGetId($campos + ['proceso_id' => $proceso->id]);
                    $evento = 'datos.designacion_registrada';
                } else {
                    $id = $designacionId;
                    if (! DB::table('designaciones')->where('id', $id)->where('proceso_id', $proceso->id)->exists()) {
                        throw new DomainException('La designación no pertenece a este proceso.');
                    }
                    DB::table('designaciones')->where('id', $id)->update($campos + ['updated_at' => DB::raw('now()')]);
                    $evento = 'datos.designacion_corregida';
                }
                $this->auditar($usuario, $evento, 'designaciones', $id, ['proceso_id' => $proceso->id] + $campos);

                return $id;
            });
        } catch (QueryException $e) {
            throw new DomainException($this->mensaje($e, 'No se pudo guardar la designación.'), 0, $e);
        }
    }

    // ------------------------------------------------------------ orden de compra

    public function ordenDeCompra(Proceso $proceso): ?object
    {
        return DB::table('ordenes_compra')->where('proceso_id', $proceso->id)->orderByDesc('id')->first();
    }

    /**
     * Registra o corrige la orden de compra del proceso (una por proceso) con sus datos y el seguimiento del contrato.
     *
     * @param  array<string, mixed>  $d  oferta_id, numero, fecha_orden (Y-m-d), representante_legal, administrador_nombre, administrador_correo,
     *                                   grupo, abogado_id, compromiso_presupuestario, multas|suspension|tramite_pago => [estado, observacion]
     */
    public function guardarOrdenCompra(Proceso $proceso, User $usuario, array $d): int
    {
        if (! $this->puedeOrdenCompra($usuario)) {
            throw new DomainException('No tiene permiso para registrar o corregir la orden de compra.');
        }
        $this->exigirAlcance($proceso, $usuario);
        $this->exigirEstado($proceso, 'GENERACION_ORDEN_COMPRA', 'la orden de compra');

        $oferta = DB::table('ofertas')->where('id', (int) ($d['oferta_id'] ?? 0))->where('proceso_id', $proceso->id)->whereNull('deleted_at')->first()
            ?? throw new DomainException('Seleccione la oferta (proveedor) de la orden de compra.');
        $numero = trim((string) ($d['numero'] ?? ''));
        if ($numero === '' || mb_strlen($numero) > 60) {
            throw new DomainException('Registre el número de la orden de compra (máximo 60 caracteres).');
        }
        $fecha = $this->fecha(trim((string) ($d['fecha_orden'] ?? '')).' 00:00:00', 'la fecha de la orden de compra')->toDateString();
        $correo = trim((string) ($d['administrador_correo'] ?? ''));
        if ($correo !== '' && ! filter_var($correo, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('El correo del administrador no es válido.');
        }
        $campos = [
            'oferta_id' => $oferta->id, 'proveedor_id' => $oferta->proveedor_id, 'numero' => $numero, 'fecha_orden' => $fecha,
            'representante_legal' => trim((string) ($d['representante_legal'] ?? '')) ?: null,
            'administrador_nombre' => trim((string) ($d['administrador_nombre'] ?? '')) ?: null,
            'administrador_correo' => $correo !== '' ? $correo : null,
        ];

        // grupo, abogado y compromiso presupuestario: mismas reglas que en la suscripcion de la orden
        // (los tres son opcionales: pueden quedar sin registrar y completarse despues)
        $campos += app(ServicioDatosOrden::class)->validarDatos($d);
        $campos['plazo_dias'] = app(ServicioDatosOrden::class)->validarPlazo($d['plazo_dias'] ?? null);

        // seguimiento: multas, suspension y tramite de pago
        foreach (ServicioDatosOrden::SEGUIMIENTO as $campo => [$titulo, $inicial, $estados]) {
            $estado = (string) ($d[$campo]['estado'] ?? $inicial);
            if (! array_key_exists($estado, $estados)) {
                throw new DomainException("Elija el estado de {$titulo}.");
            }
            $observacion = trim((string) preg_replace('/\s+/u', ' ', (string) ($d[$campo]['observacion'] ?? '')));
            if ($estado !== $inicial && mb_strlen($observacion) < ServicioDatosOrden::MIN_OBSERVACION) {
                throw new DomainException("{$titulo}: registre la observación (al menos ".ServicioDatosOrden::MIN_OBSERVACION.' caracteres).');
            }
            $campos["{$campo}_estado"] = $estado;
            $campos["{$campo}_observacion"] = $observacion === '' ? null : $observacion;
        }

        try {
            return DB::transaction(function () use ($proceso, $usuario, $campos) {
                $existente = $this->ordenDeCompra($proceso);
                if ($existente === null) {
                    $id = (int) DB::table('ordenes_compra')->insertGetId($campos + ['proceso_id' => $proceso->id]);
                    $evento = 'datos.orden_compra_registrada';
                } else {
                    $id = (int) $existente->id;
                    DB::table('ordenes_compra')->where('id', $id)->update($campos + ['updated_at' => DB::raw('now()')]);
                    $evento = 'datos.orden_compra_corregida';
                }
                $this->auditar($usuario, $evento, 'ordenes_compra', $id, ['proceso_id' => $proceso->id] + $campos);

                return $id;
            });
        } catch (QueryException $e) {
            throw new DomainException($this->mensaje($e, 'No se pudo guardar la orden de compra.'), 0, $e);
        }
    }

    // ------------------------------------------------------------ utilidades

    private function fecha(mixed $valor, string $nombre): Carbon
    {
        $texto = str_replace('T', ' ', trim((string) $valor));
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/', $texto)) {
            $texto .= ':00';
        }
        $fecha = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $texto) ? Carbon::createFromFormat('Y-m-d H:i:s', $texto) : false;
        if (! $fecha || $fecha->format('Y-m-d H:i:s') !== $texto) {
            throw new DomainException("Ingrese {$nombre} (fecha y hora válidas).");
        }

        return $fecha;
    }

    private function auditar(User $usuario, string $evento, string $entidad, int $id, array $valores): void
    {
        DB::table('auditoria')->insert([
            'user_id' => $usuario->id, 'evento' => $evento, 'entidad' => $entidad, 'entidad_id' => $id,
            'valores_nuevos' => json_encode($valores),
        ]);
    }

    private function mensaje(QueryException $e, string $porDefecto): string
    {
        $texto = ($e->getPrevious() ?? $e)->getMessage();

        return preg_match('/ERROR:\s+(.+?)(?:\R|$)/s', $texto, $m) ? trim($m[1]) : $porDefecto;
    }
}
