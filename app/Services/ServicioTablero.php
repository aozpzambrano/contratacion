<?php

namespace App\Services;

use App\Models\Proceso;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Tablero Gerente General (solo lectura): cada ITEM de los procesos en curso se ubica en una de cuatro columnas
 * segun el estado de su proceso.  La asignacion de estados a columnas esta en COLUMNAS y es el unico lugar
 * a cambiar si Gerencia modifica el criterio.
 */
class ServicioTablero
{
    /**
     * clave => [titulo, subtitulo, color, codigos de estado].
     * - En contratacion: desde «En revision» hasta antes de «Para certificaciones».  Aprobado y Generacion del expediente
     *   (preparacion del expediente, aun sin orden de compra) se incluyen aqui: Gerencia no los asigno a otra columna.
     * - Certificacion: «Para certificaciones».
     * - Comprado: fase contractual (orden de compra, designacion de administrador), ejecucion y finalizacion.
     * - Devuelto: procesos sin ofertas tras publicarse, devueltos a la Unidad Requirente.
     * «Inicio» no entra: la Unidad aun no ha enviado nada.
     */
    public const COLUMNAS = [
        'contratacion' => ['En contratación', 'Proceso de contratación en curso', '#64748b', [
            'EN_REVISION', 'EN_CORRECCION', 'PARA_LEGALIZAR', 'LEGALIZADO', 'PARA_REVISION', 'PARA_PUBLICAR', 'PUBLICADO',
            'EN_DESIGNACION_COMISION', 'EN_COMISION', 'ESTUDIO_MERCADO', 'APROBADO', 'GENERACION_EXPEDIENTE',
        ]],
        'certificacion' => ['Certificación', 'En certificación', '#2563eb', ['PARA_CERTIFICACIONES']],
        'devuelto' => ['Devuelto', 'Sin ofertas: devuelto a la Unidad Requirente', '#f97316', ['PARA_REAPERTURA', 'PARA_REPUBLICAR', 'CIERRE']],
        'comprado' => ['Comprado', 'Compra realizada', '#16a34a', [
            'GENERACION_ORDEN_COMPRA', 'ASIGNACION_ADMINISTRADOR', 'ADMINISTRACION_CONTRATO',
            'PENDIENTE_CIERRE_SOCE', 'CERRADO_SOCE', 'FINALIZADO_ACTA_DEFINITIVA', 'TERMINADO',
        ]],
    ];

    /** Estados devueltos que ya no esperan ninguna accion (no se marcan como detenidos). */
    private const SIN_ALERTA_DE_TIEMPO = ['CIERRE'];

    /** Criterios de orden del servicio (la pantalla usa siempre 'ranking'). */
    public const ORDENES = [
        'ranking' => 'Orden: ranking',
        'recientes' => 'Más recientes',
        'antiguos' => 'Más tiempo sin movimiento',
        'nombre' => 'Nombre A–Z',
    ];

    private const RESPONSABLE_ID = "(select a.user_id from asignaciones_proceso a join roles ro on ro.id = a.rol_id
        where a.proceso_id = p.id and a.activo and ro.codigo = 'COMPRAS_ANALISTA' order by a.id desc limit 1)";

    /** Ids de los procesos del tablero: el Gerente General los ve todos; los demas, los que su rol permite ver. */
    private function procesosVisibles(User $usuario)
    {
        $consulta = app(ServicioAccesoTableros::class)->veTodosLosProcesosEnSuTablero($usuario)
            ? Proceso::query()
            : Proceso::query()->visiblesPara($usuario);

        return $consulta->select('procesos.id');
    }

    public function puedeVer(?User $usuario): bool
    {
        return app(ServicioAccesoTableros::class)->puede($usuario, ServicioAccesoTableros::GERENTE_GENERAL);
    }

    /** @return array<string, string> codigo de estado => clave de columna */
    public static function columnaPorEstado(): array
    {
        $mapa = [];
        foreach (self::COLUMNAS as $clave => [, , , $codigos]) {
            foreach ($codigos as $codigo) {
                $mapa[$codigo] = $clave;
            }
        }

        return $mapa;
    }

    private function base(User $usuario): Builder
    {
        return DB::table('proceso_items as pi')
            ->join('procesos as p', 'p.id', '=', 'pi.proceso_id')
            ->join('estados_proceso as e', 'e.id', '=', 'p.estado_proceso_id')
            ->leftJoin('rondas_contratacion as r', 'r.id', '=', 'p.ronda_id')
            ->whereNull('p.deleted_at')
            ->whereIn('e.codigo', array_keys(self::columnaPorEstado()))
            ->whereIn('p.id', $this->procesosVisibles($usuario));
    }

    /**
     * Filtros: ronda (id), texto, tipo (id), categoria (MEDICAMENTO|BES), responsable (id de usuario o 'sin'), solo_alertas (bool), orden.
     *
     * @return array{total:int, comprados:int, en_tramite:int, devueltos:int, alertas:int, sin_iniciar:int, columnas:array}
     */
    public function tablero(User $usuario, array $filtros = [], int $dias = ServicioEscritorio::DIAS_DETENIDO): array
    {
        $consulta = $this->base($usuario);

        if (! empty($filtros['ronda'])) {
            $consulta->where('p.ronda_id', (int) $filtros['ronda']);
        }
        if (! empty($filtros['tipo'])) {
            $consulta->where('p.tipo_proceso_id', (int) $filtros['tipo']);
        }
        if (! empty($filtros['categoria'])) {
            $consulta->where('p.categoria_producto', $filtros['categoria']);
        }
        if (! empty($filtros['responsable'])) {
            if ($filtros['responsable'] === 'sin') {
                $consulta->whereRaw(self::RESPONSABLE_ID.' is null');
            } else {
                $consulta->whereRaw(self::RESPONSABLE_ID.' = ?', [(int) $filtros['responsable']]);
            }
        }
        $texto = trim((string) ($filtros['texto'] ?? ''));
        if ($texto !== '') {
            $like = '%'.$texto.'%';
            $consulta->where(fn ($q) => $q->where('pi.descripcion', 'ilike', $like)
                ->orWhere('pi.cum', 'ilike', $like)
                ->orWhere('p.codigo', 'ilike', $like)
                ->orWhereRaw('(select u.name from users u where u.id = '.self::RESPONSABLE_ID.') ilike ?', [$like])
                ->orWhereRaw('(select d.motivo from devoluciones d where d.proceso_id = p.id order by d.id desc limit 1) ilike ?', [$like]));
        }

        $filas = $consulta->selectRaw(
            'pi.id, pi.numero_linea, pi.cum, pi.descripcion, pi.cantidad,
             p.id as proceso_id, p.codigo as proceso_codigo, p.ronda_id, p.categoria_producto as categoria, r.nombre as ronda,
             e.codigo as estado_codigo, e.nombre as estado,
             (select u.name from users u where u.id = '.self::RESPONSABLE_ID.') as responsable,
             (select d.motivo from devoluciones d where d.proceso_id = p.id order by d.id desc limit 1) as motivo,
             (select oc.administrador_nombre from ordenes_compra oc join oferta_items oi on oi.oferta_id = oc.oferta_id
               where oc.proceso_id = p.id and oi.proceso_item_id = pi.id order by oc.id limit 1) as administrador,
             coalesce((select max(h.created_at) from historial_estados_proceso h where h.proceso_id = p.id), p.created_at) as entro_en_estado'
        )->get();

        $ahora = now();
        $orden = $filtros['orden'] ?? 'ranking';
        $mapa = self::columnaPorEstado();
        $tarjetas = [];
        foreach ($filas as $f) {
            $columna = $mapa[$f->estado_codigo];
            $diasSin = (int) floor(\Carbon\Carbon::parse($f->entro_en_estado)->diffInDays($ahora, true));
            $alerta = null;
            if ($columna === 'devuelto' && trim((string) $f->motivo) === '') {
                $alerta = 'Falta describir el nudo crítico';
            } elseif ($columna !== 'comprado' && ! in_array($f->estado_codigo, self::SIN_ALERTA_DE_TIEMPO, true) && $diasSin >= $dias) {
                $alerta = "Sin movimiento hace {$diasSin} días";
            }
            [$nombre, $detalle] = self::separarNombre((string) $f->descripcion);
            $tarjetas[$columna][] = [
                'id' => (int) $f->id,
                'numero' => (int) $f->numero_linea,
                'nombre' => $nombre,
                'detalle' => $detalle,
                'cantidad' => (int) $f->cantidad,
                'proceso' => $f->proceso_codigo,
                'proceso_id' => (int) $f->proceso_id,
                'ronda' => $f->ronda,
                'categoria' => $f->categoria,
                'estado' => $f->estado,
                'responsable' => $f->responsable,
                'motivo' => $columna === 'devuelto' ? $f->motivo : null,
                'administrador' => $columna === 'comprado' ? ($f->administrador ?: null) : null,
                'dias' => $diasSin,
                'alerta' => $alerta,
                'columna' => $columna,
            ];
        }

        $total = 0;
        $alertas = 0;
        foreach ($tarjetas as $lista) {
            $total += count($lista);
        }
        $columnas = [];
        foreach (self::COLUMNAS as $clave => [$titulo, $subtitulo, $color]) {
            $todas = $tarjetas[$clave] ?? [];
            $lista = ! empty($filtros['solo_alertas']) ? array_values(array_filter($todas, fn ($t) => $t['alerta'] !== null)) : $todas;
            $alertas += count(array_filter($todas, fn ($t) => $t['alerta'] !== null));
            $lista = $this->ordenar($lista, $orden);
            $columnas[$clave] = [
                'titulo' => $titulo,
                'subtitulo' => $subtitulo,
                'color' => $color,
                'total' => count($todas),
                'visibles' => count($lista),
                'porcentaje' => $total > 0 ? (int) round(100 * count($todas) / $total) : 0,
                'tarjetas' => $lista,   // todas; la pagina las pagina por columna
            ];
        }

        return [
            'total' => $total,
            'comprados' => $columnas['comprado']['total'],
            'en_tramite' => $columnas['contratacion']['total'] + $columnas['certificacion']['total'],
            'devueltos' => $columnas['devuelto']['total'],
            'alertas' => $alertas,
            'sin_iniciar' => $this->sinIniciar($usuario),
            'columnas' => $columnas,
        ];
    }

    /** Items de procesos aun en «Inicio» (la Unidad no los ha enviado): no entran en el tablero. */
    public function sinIniciar(User $usuario): int
    {
        return DB::table('proceso_items as pi')
            ->join('procesos as p', 'p.id', '=', 'pi.proceso_id')
            ->join('estados_proceso as e', 'e.id', '=', 'p.estado_proceso_id')
            ->whereNull('p.deleted_at')->where('e.codigo', 'INICIO')
            ->whereIn('p.id', $this->procesosVisibles($usuario))
            ->count();
    }

    /** Opciones de los filtros. */
    public function opciones(User $usuario): array
    {
        $rondas = DB::table('rondas_contratacion')->orderBy('id')->pluck('nombre', 'id')->all();
        $tipos = DB::table('tipos_proceso')->orderBy('nombre')->pluck('nombre', 'id')->all();
        $responsables = DB::table('asignaciones_proceso as a')
            ->join('roles as ro', 'ro.id', '=', 'a.rol_id')
            ->join('users as u', 'u.id', '=', 'a.user_id')
            ->where('a.activo', true)->where('ro.codigo', 'COMPRAS_ANALISTA')
            ->orderBy('u.name')->distinct()->pluck('u.name', 'u.id')->all();

        return ['rondas' => $rondas, 'tipos' => $tipos, 'responsables' => $responsables, 'categorias' => Proceso::CATEGORIAS];
    }

    /** Una fila por item del tablero (con los filtros aplicados) para exportar. */
    public function filasExportacion(User $usuario, array $filtros = []): array
    {
        $datos = $this->tablero($usuario, $filtros + ['orden' => 'ranking']);
        $filas = [['Columna', 'Estado', 'Proceso', 'Ronda', 'Categoría', 'N.º', 'Ítem', 'Cantidad', 'Responsable', 'Días en el estado', 'Alerta', 'Motivo de devolución']];
        foreach ($datos['columnas'] as $c) {
            foreach ($c['tarjetas'] as $t) {
                $filas[] = [
                    $c['titulo'], $t['estado'], $t['proceso'] ?? '', $t['ronda'] ?? '', Proceso::CATEGORIAS[$t['categoria']] ?? '', $t['numero'],
                    trim($t['nombre'].' '.$t['detalle']), $t['cantidad'], $t['responsable'] ?? '', $t['dias'], $t['alerta'] ?? '', $t['motivo'] ?? '',
                ];
            }
        }

        return $filas;
    }

    private function ordenar(array $lista, string $orden): array
    {
        usort($lista, match ($orden) {
            'recientes' => fn ($a, $b) => $a['dias'] <=> $b['dias'] ?: $a['id'] <=> $b['id'],
            'antiguos' => fn ($a, $b) => $b['dias'] <=> $a['dias'] ?: $a['id'] <=> $b['id'],
            'nombre' => fn ($a, $b) => strcasecmp($a['nombre'], $b['nombre']) ?: $a['id'] <=> $b['id'],
            default => fn ($a, $b) => $a['numero'] <=> $b['numero'] ?: $a['id'] <=> $b['id'],
        });

        return $lista;
    }

    /** «Adquisición de Paracetamol Sólido oral 500 mg…» => ['Paracetamol', 'Sólido oral 500 mg…']. */
    public static function separarNombre(string $descripcion): array
    {
        $d = trim(preg_replace('/^\s*Adquisici[oó]n de\s+/iu', '', $descripcion));
        if (preg_match('/^(.+?)\s+((?:S[oó]lido|L[ií]quido|Semis[oó]lido|Gas|Polvo)\b.*)$/isu', $d, $m)) {
            return [trim($m[1]), trim($m[2])];
        }

        return [$d, ''];
    }
}
