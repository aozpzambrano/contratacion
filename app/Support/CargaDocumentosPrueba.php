<?php

namespace App\Support;

use PDO;
use RuntimeException;

/**
 * Crea documentos (con su PDF de prueba) para los procesos cargados con
 * 03_carga_abastecimiento_med_bes.sql (observacion «CARGA PRUEBA%»).
 *
 * Es independiente de Laravel (recibe un PDO y la carpeta raiz del disco «documentos»)
 * para poder probarse sin levantar la aplicacion.  Respeta la maquina de estados
 * documental: cada documento nace en BORRADOR y avanza con las transiciones
 * registradas en historial_estados_documento.
 */
class CargaDocumentosPrueba
{
    public const MARCA = 'CARGA PRUEBA%';

    /** Orden de los estados de proceso (para decidir que documentos "ya existen"). */
    private const ESTADOS = [
        'INICIO', 'EN_REVISION', 'EN_CORRECCION', 'PARA_LEGALIZAR', 'LEGALIZADO', 'PARA_REVISION',
        'PARA_PUBLICAR', 'PUBLICADO', 'EN_DESIGNACION_COMISION', 'EN_COMISION', 'PARA_CERTIFICACIONES',
        'APROBADO', 'GENERACION_EXPEDIENTE', 'GENERACION_ORDEN_COMPRA', 'ASIGNACION_ADMINISTRADOR',
        'ADMINISTRACION_CONTRATO', 'FINALIZADO_ACTA_DEFINITIVA', 'TERMINADO', 'CIERRE',
        'PARA_REAPERTURA', 'PARA_REPUBLICAR',
    ];

    // Grupos de tipos de documento (los mismos que exigen las transiciones del proceso)
    private const A = ['INFORME_NECESIDAD', 'ESPECIFICACIONES_TECNICAS'];
    private const B = ['FICHAS_TECNICAS', 'CERTIFICADO_NO_CATALOGADO', 'VALIDACION_FIRMAS_ELECTRONICAS', 'AUTORIZACION_REQUERIMIENTO', 'DISTRIBUTIVO', 'DISTRIBUTIVO_LEGALIZADO'];
    private const C = ['NECESIDAD_CONTRATACION_FINALIZADA', 'MEMORANDO_SOLICITUD_DESIGNACION_COMISION'];
    private const D = ['MEMORANDO_DESIGNACION_COMISION', 'ACTA_RECEPCION_PROFORMAS'];
    private const E = ['INFORME_SELECCION_PROVEEDOR', 'MEMORANDO_REMISION_INFORME', 'VALIDACION_FIRMAS_INFORME'];
    private const F = ['PAC', 'CERTIFICACION_PRESUPUESTARIA', 'AUTORIZACION_GASTO', 'CERTIFICACION_POA', 'STOCK_BODEGA'];
    private const G = ['CHECKLIST', 'MEMORANDO_RESPUESTA_PUBLICACION', 'PUBLICACION_NECESIDAD'];
    private const H = ['CONTRATO_ORDEN_COMPRA_LEGALIZADA'];
    private const I = ['DESIGNACION_ADMINISTRADOR'];
    private const J = ['ACTA_ENTREGA_RECEPCION_DEFINITIVA'];
    private const K = ['TERMINACION_CONTRATO'];
    private const L = ['INFORME_DEVOLUCION_SIN_OFERTAS', 'MEMORANDO_DEVOLUCION'];
    private const M = ['INFORME_RECOMENDACION_DEVOLUCION', 'MEMORANDO_REMISION_INFORME', 'VALIDACION_FIRMAS_INFORME'];

    /** Quien genera cada grupo (clave de self::USUARIOS). */
    private const CREADOR = [
        'A' => 'unidad', 'B' => 'unidad', 'C' => 'analista', 'D' => 'analista', 'E' => 'comision',
        'F' => 'unidad', 'G' => 'analista', 'H' => 'contractual', 'I' => 'jefe_admin',
        'J' => 'admin_contrato', 'K' => 'admin_contrato', 'L' => 'analista', 'M' => 'comision',
    ];

    private const USUARIOS = [
        'unidad' => 'requirente@ailep.com',
        'jefe' => 'compras@ailep.com',
        'analista' => 'analista@ailep.com',
        'analista2' => 'analista2@ailep.com',
        'comision' => 'comision.2026.004@ailep.com',
        'contractual' => 'contractual@ailep.com',
        'jefe_admin' => 'jefecontrato@ailep.com',
        'admin_contrato' => 'contrato@ailep.com',
    ];

    private array $u = [];
    private array $tipos = [];
    private array $estDoc = [];
    private array $stats = ['procesos' => 0, 'omitidos' => 0, 'documentos' => 0, 'archivos' => 0, 'solicitudes_ronda' => 0, 'memorandos_ronda' => 0];

    public function __construct(private PDO $pdo, private string $raizDisco, private string $disco = 'documentos')
    {
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    public function ejecutar(?callable $log = null): array
    {
        $log ??= static function (string $m): void {};
        $this->cargarCatalogos();

        $procesos = $this->pdo->query(
            "SELECT p.id, p.codigo, p.ronda_id, p.tipo_proceso_id, p.ciclo, ep.codigo AS estado
               FROM procesos p JOIN estados_proceso ep ON ep.id = p.estado_proceso_id
              WHERE p.observacion LIKE '" . self::MARCA . "' ORDER BY p.id"
        )->fetchAll(PDO::FETCH_ASSOC);
        if (!$procesos) {
            throw new RuntimeException('No hay procesos de prueba. Cargue primero 03_carga_abastecimiento_med_bes.sql.');
        }

        $idxPorEstado = [];
        $this->pdo->beginTransaction();
        $escritos = [];
        try {
            foreach ($procesos as $p) {
                $idx = $idxPorEstado[$p['estado']] = ($idxPorEstado[$p['estado']] ?? -1) + 1;
                $existe = $this->pdo->prepare('SELECT 1 FROM documentos WHERE proceso_id = ? LIMIT 1');
                $existe->execute([$p['id']]);
                if ($existe->fetchColumn()) {
                    $this->stats['omitidos']++;
                    continue;
                }
                $plan = $this->plan($p['estado'], $idx);
                foreach ($plan as [$tipo, $final, $grupo]) {
                    $this->crearDocumento($p, $tipo, $final, $grupo, $escritos);
                }
                if ($plan) {
                    $this->stats['procesos']++;
                }
                $log(sprintf('%s [%s #%d]: %d documentos', $p['codigo'] ?? '(sin codigo)', $p['estado'], $idx, count($plan)));
            }
            $this->registrarRondas($procesos, $escritos, $log);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            foreach ($escritos as $f) {
                @unlink($f);
            }
            throw $e;
        }

        return $this->stats;
    }

    /** Elimina documentos, versiones y archivos de los procesos de prueba (y los PDF del disco). */
    public function limpiar(): array
    {
        $ids = $this->pdo->query("SELECT id FROM procesos WHERE observacion LIKE '" . self::MARCA . "'")->fetchAll(PDO::FETCH_COLUMN);
        if (!$ids) {
            return ['documentos' => 0, 'archivos' => 0];
        }
        $in = implode(',', array_map('intval', $ids));
        $vacias = [];
        $tablas = ['historial_estados_documento', 'documento_versiones', 'archivos', 'legalizaciones', 'revisiones', 'aprobaciones', 'observaciones', 'correcciones'];

        $this->pdo->beginTransaction();
        try {
            foreach ($tablas as $t) {
                $this->pdo->exec("ALTER TABLE {$t} DISABLE TRIGGER USER");
            }
            // Memorandos de ronda: antes que los documentos (solicitudes_publicacion los referencia)
            $this->pdo->exec("DELETE FROM solicitud_publicacion_detalle WHERE solicitud_id IN (SELECT id FROM solicitudes_publicacion WHERE proceso_id IN ({$in}))");
            $this->pdo->exec("DELETE FROM solicitudes_publicacion WHERE proceso_id IN ({$in})");
            $this->pdo->exec("DELETE FROM solicitud_ronda_procesos WHERE proceso_id IN ({$in})");
            $vacias = $this->pdo->query(
                "SELECT id, archivo_ruta FROM solicitudes_publicacion_ronda s
                  WHERE s.numero_memorando LIKE 'PRUEBA-%' AND NOT EXISTS (SELECT 1 FROM solicitud_ronda_procesos x WHERE x.solicitud_id = s.id)"
            )->fetchAll(PDO::FETCH_ASSOC);
            foreach ($vacias as $v) {
                $this->pdo->exec('DELETE FROM solicitud_ronda_detalle WHERE solicitud_id = ' . (int) $v['id']);
                $this->pdo->exec('DELETE FROM solicitudes_publicacion_ronda WHERE id = ' . (int) $v['id']);
            }
            $doc = "(SELECT id FROM documentos WHERE proceso_id IN ({$in}))";
            $ver = "(SELECT id FROM documento_versiones WHERE documento_id IN {$doc})";
            $rev = "(SELECT id FROM revisiones WHERE documento_version_id IN {$ver})";
            $arch = $this->pdo->query(
                "SELECT id, ruta FROM archivos WHERE id IN (SELECT archivo_id FROM documento_versiones WHERE documento_id IN {$doc})
                  UNION SELECT a.id, a.ruta FROM archivos a JOIN legalizaciones l ON l.archivo_id = a.id WHERE l.documento_version_id IN {$ver}"
            )->fetchAll(PDO::FETCH_ASSOC);

            $this->pdo->exec("DELETE FROM correcciones WHERE observacion_id IN (SELECT id FROM observaciones WHERE revision_id IN {$rev})");
            $this->pdo->exec("DELETE FROM observaciones WHERE revision_id IN {$rev}");
            $this->pdo->exec("DELETE FROM aprobaciones WHERE documento_version_id IN {$ver}");
            $this->pdo->exec("DELETE FROM legalizaciones WHERE documento_version_id IN {$ver}");
            $this->pdo->exec("DELETE FROM revisiones WHERE documento_version_id IN {$ver}");
            $this->pdo->exec("DELETE FROM asignaciones_documento WHERE documento_id IN {$doc}");
            $this->pdo->exec("UPDATE documentos SET version_actual_id = NULL WHERE proceso_id IN ({$in})");
            $this->pdo->exec("DELETE FROM documento_versiones WHERE documento_id IN {$doc}");
            $this->pdo->exec("DELETE FROM historial_estados_documento WHERE documento_id IN {$doc}");
            $n = $this->pdo->exec("DELETE FROM documentos WHERE proceso_id IN ({$in})");
            $m = 0;
            foreach ($arch as $a) {
                $m += $this->pdo->exec('DELETE FROM archivos WHERE id = ' . (int) $a['id']);
            }
            $this->pdo->exec('SET CONSTRAINTS ALL IMMEDIATE');   // dispara los eventos pendientes antes de reactivar
            foreach ($tablas as $t) {
                $this->pdo->exec("ALTER TABLE {$t} ENABLE TRIGGER USER");
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        foreach ($arch as $a) {
            @unlink(rtrim($this->raizDisco, '/') . '/' . $a['ruta']);
        }
        foreach ($vacias as $v) {
            if ($v['archivo_ruta'] !== null) {
                @unlink(rtrim($this->raizDisco, '/') . '/' . $v['archivo_ruta']);
            }
        }

        return ['documentos' => $n, 'archivos' => $m];
    }


    // ------------------------------------------------------------------ memorandos de ronda

    /** Estados desde los que un proceso ya pasó por el memorando de publicación de su ronda. */
    private function conMemorando(string $estado): bool
    {
        $i = array_search($estado, self::ESTADOS, true);

        return $i !== false && $i >= array_search('PARA_PUBLICAR', self::ESTADOS, true);
    }

    /**
     * Procesos desde «Para publicar» en adelante: su ronda ya tiene el memorando de solicitud de publicación (como si
     * el Jefe de Compras lo hubiera registrado: PDF, detalle de publicaciones/horas, documento por proceso y solicitud
     * remitida). Se reutiliza la solicitud existente de (ronda, tipo) o se crea una de prueba («PRUEBA-…»).
     */
    private function registrarRondas(array $procesos, array &$escritos, callable $log): void
    {
        $grupos = [];
        foreach ($procesos as $p) {
            if (!$this->conMemorando($p['estado'])) {
                continue;
            }
            $ya = $this->pdo->prepare('SELECT 1 FROM solicitud_ronda_procesos WHERE proceso_id = ?');
            $ya->execute([$p['id']]);
            if ($ya->fetchColumn()) {
                continue;
            }
            $grupos[$p['ronda_id'] . '|' . $p['tipo_proceso_id']][] = $p;
        }
        if (!$grupos) {
            return;
        }

        // El disparador exige estado «Legalizado» al insertar; la carga de prueba inserta con el proceso ya avanzado.
        $this->pdo->exec('ALTER TABLE solicitud_ronda_procesos DISABLE TRIGGER solicitud_ronda_procesos_validar');
        $jefe = $this->u['jefe'];
        $tipo = $this->tipos['MEMORANDO_SOLICITUD_PUBLICACION'] ?? throw new RuntimeException('Falta el tipo MEMORANDO_SOLICITUD_PUBLICACION.');

        foreach ($grupos as $clave => $lista) {
            [$rondaId, $tipoProceso] = array_map('intval', explode('|', $clave));
            $s = $this->pdo->prepare('SELECT id, numero_memorando FROM solicitudes_publicacion_ronda WHERE ronda_id = ? AND tipo_proceso_id = ? ORDER BY id LIMIT 1');
            $s->execute([$rondaId, $tipoProceso]);
            $sol = $s->fetch(PDO::FETCH_ASSOC);

            if (!$sol) {
                $nombre = $this->pdo->query('SELECT nombre FROM rondas_contratacion WHERE id = ' . $rondaId)->fetchColumn();
                $numero = 'PRUEBA-' . strtoupper(preg_replace('/[^A-Za-z0-9]+/', '', (string) $nombre)) . '-M';
                $uuid = self::uuid();
                $ruta = "rondas/{$rondaId}/solicitudes/{$uuid}.pdf";
                $bytes = PdfSimple::generar("Memorando de solicitud de publicacion N. {$numero}", [
                    'Ronda: ' . $nombre,
                    'Publicaciones solicitadas: 1 (48 horas) y 2 (24 horas)',
                    '',
                    'Este archivo fue generado automaticamente para pruebas de la aplicacion',
                    '(carga de prueba MED / BES). No tiene validez legal ni contiene datos reales.',
                    '',
                    'Fecha de generacion: ' . date('Y-m-d H:i'),
                ]);
                $destino = rtrim($this->raizDisco, '/') . '/' . $ruta;
                if (!is_dir(dirname($destino)) && !mkdir(dirname($destino), 0775, true) && !is_dir(dirname($destino))) {
                    throw new RuntimeException('No se pudo crear la carpeta ' . dirname($destino));
                }
                if (file_put_contents($destino, $bytes) === false) {
                    throw new RuntimeException('No se pudo escribir ' . $destino);
                }
                $escritos[] = $destino;
                $i = $this->pdo->prepare(
                    'INSERT INTO solicitudes_publicacion_ronda (ronda_id, tipo_proceso_id, numero_memorando, archivo_ruta, archivo_nombre, registrada_por)
                     VALUES (?, ?, ?, ?, ?, ?) RETURNING id'
                );
                $i->execute([$rondaId, $tipoProceso, $numero, $ruta, 'Memorando_' . $numero . '.pdf', $jefe]);
                $sol = ['id' => (int) $i->fetchColumn(), 'numero_memorando' => $numero];
                foreach ([[1, 48], [2, 24]] as [$n, $h]) {
                    $this->pdo->prepare('INSERT INTO solicitud_ronda_detalle (solicitud_id, numero_publicacion, horas) VALUES (?, ?, ?)')->execute([$sol['id'], $n, $h]);
                }
                $this->stats['solicitudes_ronda']++;
                $log("Solicitud de ronda creada: {$numero} (ronda {$nombre})");
            }

            $det = $this->pdo->prepare('SELECT numero_publicacion, horas FROM solicitud_ronda_detalle WHERE solicitud_id = ? ORDER BY numero_publicacion');
            $det->execute([$sol['id']]);
            $detalle = $det->fetchAll(PDO::FETCH_ASSOC);

            foreach ($lista as $p) {
                $this->pdo->prepare('INSERT INTO solicitud_ronda_procesos (solicitud_id, proceso_id) VALUES (?, ?)')->execute([$sol['id'], $p['id']]);

                $titulo = "Memorando N. {$sol['numero_memorando']} - " . ($p['codigo'] ?? 'proceso ' . $p['id']);
                $d = $this->pdo->prepare(
                    'INSERT INTO documentos (proceso_id, tipo_documento_id, etapa_id, estado_documento_id, titulo, creado_por)
                     VALUES (?, ?, ?, ?, ?, ?) RETURNING id'
                );
                $d->execute([$p['id'], $tipo['id'], $tipo['etapa_id'], $this->estDoc['BORRADOR'], $titulo, $jefe]);
                $docId = (int) $d->fetchColumn();
                $this->stats['documentos']++;
                $this->crearVersion($docId, (int) $p['id'], $jefe, $titulo, $p, $tipo['nombre'], 'APROBADO', $escritos);
                $this->mover($docId, 'registrar_memorando_ronda', 'BORRADOR', $jefe);

                $sp = $this->pdo->prepare(
                    'INSERT INTO solicitudes_publicacion (proceso_id, ciclo, numero_memorando, memorando_documento_id, remitida_por)
                     VALUES (?, ?, ?, ?, ?) RETURNING id'
                );
                $sp->execute([$p['id'], $p['ciclo'], $sol['numero_memorando'], $docId, $jefe]);
                $spId = (int) $sp->fetchColumn();
                foreach ($detalle as $x) {
                    $this->pdo->prepare('INSERT INTO solicitud_publicacion_detalle (solicitud_id, numero_publicacion, horas) VALUES (?, ?, ?)')
                        ->execute([$spId, $x['numero_publicacion'], $x['horas']]);
                }
                $this->stats['memorandos_ronda']++;
            }
        }

        $this->pdo->exec('SET CONSTRAINTS ALL IMMEDIATE');
        $this->pdo->exec('ALTER TABLE solicitud_ronda_procesos ENABLE TRIGGER solicitud_ronda_procesos_validar');
    }

    // ------------------------------------------------------------------ plan por estado

    /** @return array<int, array{0:string,1:string,2:string}> [tipo, estado final del documento, grupo] */
    private function plan(string $estado, int $idx): array
    {
        $r = array_search($estado, self::ESTADOS, true);
        if ($r === false) {
            return [];
        }
        $plan = [];
        $add = function (array $tipos, string $final, string $g) use (&$plan): void {
            foreach ($tipos as $t) {
                $plan[] = [$t, $final, $g];
            }
        };

        switch ($estado) {
            case 'INICIO':
                if ($idx === 0) {
                    $add(self::A, 'BORRADOR', 'A');
                }
                return $plan;
            case 'EN_REVISION':
                $add(self::A, $idx % 2 === 1 ? 'EN_REVISION' : 'PENDIENTE_REVISION', 'A');
                return $plan;
            case 'EN_CORRECCION':
                $add(self::A, 'EN_CORRECCION', 'A');
                return $plan;
            case 'PARA_LEGALIZAR':
                $add(self::A, 'APROBADO', 'A');
                $b = $idx % 3 === 1 ? array_values(array_diff(self::B, ['DISTRIBUTIVO'])) : self::B;
                $add($b, 'APROBADO', 'B');
                return $plan;
        }

        // LEGALIZADO en adelante: informe y especificaciones legalizados + documentos de la unidad aprobados
        $add(self::A, 'LEGALIZADO', 'A');
        $add(self::B, 'APROBADO', 'B');
        $i = $r;
        $e = fn (string $nombre) => $i >= array_search($nombre, self::ESTADOS, true);

        if (in_array($estado, ['PARA_REAPERTURA', 'CIERRE', 'PARA_REPUBLICAR'], true)) {
            $add(self::L, 'LEGALIZADO', 'L');
            return $plan;
        }
        if ($estado === 'PUBLICADO') {
            if ($idx === 0) {
                $add(self::C, 'LEGALIZADO', 'C');   // listo para solicitar la designacion de comision
            } elseif ($idx === 1) {
                $add(self::L, 'LEGALIZADO', 'L');   // listo para devolver el expediente
            }
        }
        if ($e('EN_DESIGNACION_COMISION')) {
            $add(self::C, 'LEGALIZADO', 'C');
        }
        if ($estado === 'EN_DESIGNACION_COMISION' && $idx === 0) {
            $add(self::D, 'LEGALIZADO', 'D');
        }
        if ($e('EN_COMISION')) {
            $add(self::D, 'LEGALIZADO', 'D');
        }
        if ($estado === 'EN_COMISION') {
            if ($idx === 0) {
                $add(self::E, 'LEGALIZADO', 'E');
            } elseif ($idx === 1) {
                $add(self::M, 'LEGALIZADO', 'M');
            }
        }
        if ($e('PARA_CERTIFICACIONES')) {
            $add(self::E, 'LEGALIZADO', 'E');
        }
        if ($estado === 'PARA_CERTIFICACIONES' && $idx === 0) {
            $add(self::F, 'LEGALIZADO', 'F');
        }
        if ($e('APROBADO')) {
            $add(self::F, 'LEGALIZADO', 'F');
        }
        if ($estado === 'APROBADO' && $idx === 0) {
            $add(self::G, 'LEGALIZADO', 'G');
        }
        if ($e('GENERACION_EXPEDIENTE')) {
            $add(self::G, 'LEGALIZADO', 'G');
        }
        if ($estado === 'GENERACION_ORDEN_COMPRA' && $idx === 0) {
            $add(self::H, 'LEGALIZADO', 'H');
        }
        if ($e('ASIGNACION_ADMINISTRADOR')) {
            $add(self::H, 'LEGALIZADO', 'H');
        }
        if ($estado === 'ASIGNACION_ADMINISTRADOR' && $idx === 0) {
            $add(self::I, 'LEGALIZADO', 'I');
        }
        if ($e('ADMINISTRACION_CONTRATO')) {
            $add(self::I, 'LEGALIZADO', 'I');
        }
        if ($estado === 'ADMINISTRACION_CONTRATO') {
            if ($idx === 0) {
                $add(self::J, 'LEGALIZADO', 'J');
            } elseif ($idx === 1) {
                $add(self::K, 'LEGALIZADO', 'K');
            }
        }
        if ($estado === 'FINALIZADO_ACTA_DEFINITIVA') {
            $add(self::J, 'LEGALIZADO', 'J');
        }
        if ($estado === 'TERMINADO') {
            $add(self::K, 'LEGALIZADO', 'K');
        }

        return $plan;
    }

    // ------------------------------------------------------------------ creacion

    private function crearDocumento(array $p, string $tipo, string $final, string $grupo, array &$escritos): void
    {
        if (!isset($this->tipos[$tipo])) {
            throw new RuntimeException("El tipo de documento {$tipo} no existe en la base de datos.");
        }
        $t = $this->tipos[$tipo];
        $creador = $this->u[self::CREADOR[$grupo]];
        $analista = $this->u['analista'];
        $titulo = $t['nombre'] . ' - ' . ($p['codigo'] ?? 'proceso ' . $p['id']);

        $st = $this->pdo->prepare(
            'INSERT INTO documentos (proceso_id, tipo_documento_id, etapa_id, estado_documento_id, titulo, creado_por)
             VALUES (?, ?, ?, ?, ?, ?) RETURNING id'
        );
        $st->execute([$p['id'], $t['id'], $t['etapa_id'], $this->estDoc['BORRADOR'], $titulo, $creador]);
        $docId = (int) $st->fetchColumn();
        $this->stats['documentos']++;

        // Version 1 con su PDF
        $versionId = $this->crearVersion($docId, (int) $p['id'], $creador, $titulo, $p, $t['nombre'], $final, $escritos, $tipo === 'DISTRIBUTIVO');

        $requiereRevision = (bool) $t['requiere_revision'];
        if ($requiereRevision) {
            if ($final === 'BORRADOR') {
                return;
            }
            $this->mover($docId, 'enviar_a_revision', 'BORRADOR', $creador);
            if ($final === 'PENDIENTE_REVISION') {
                return;
            }
            $this->mover($docId, 'iniciar_revision', 'PENDIENTE_REVISION', $analista);
            if ($final === 'EN_REVISION') {
                return;
            }
            if ($final === 'EN_CORRECCION') {
                $rev = $this->crearRevision($versionId, $analista, 'con_observaciones');
                $this->pdo->prepare("INSERT INTO observaciones (revision_id, tipo, texto, user_id) VALUES (?, 'observacion', ?, ?)")
                    ->execute([$rev, 'Revisar los datos del documento y volver a cargarlo (observacion de prueba).', $analista]);
                $this->mover($docId, 'registrar_observaciones', 'EN_REVISION', $analista);
                $this->mover($docId, 'iniciar_correccion', 'CON_OBSERVACIONES', $creador);
                return;
            }
            $this->crearRevision($versionId, $analista, 'aprobada');
            $this->mover($docId, 'aprobar', 'EN_REVISION', $analista);
            $this->pdo->prepare('INSERT INTO aprobaciones (documento_version_id, user_id) VALUES (?, ?)')->execute([$versionId, $analista]);
            if ($final === 'APROBADO') {
                return;
            }
            $this->mover($docId, 'legalizar', 'APROBADO', $creador);
            $this->legalizacion($versionId, $creador);
            return;
        }

        // Tipos sin revision: BORRADOR -> APROBADO -> (LEGALIZADO)
        if ($final === 'BORRADOR') {
            return;
        }
        $this->mover($docId, 'registrar_sin_revision', 'BORRADOR', $creador);
        if ($final === 'APROBADO') {
            return;
        }
        $this->mover($docId, 'registrar_legalizado', 'APROBADO', $creador);
        $this->legalizacion($versionId, $creador);
    }

    private function crearVersion(int $docId, int $procesoId, int $user, string $titulo, array $p, string $tipoNombre, string $final, array &$escritos, bool $excel = false): int
    {
        $uuid = self::uuid();
        $ext = $excel ? 'xlsx' : 'pdf';
        $mime = $excel ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' : 'application/pdf';
        $ruta = "procesos/{$procesoId}/documentos/{$docId}/{$uuid}.{$ext}";
        $bytes = $excel ? $this->distributivoXlsx((int) $p['id']) : PdfSimple::generar($titulo, [
            'Tipo de documento: ' . $tipoNombre,
            'Proceso: ' . ($p['codigo'] ?? '(sin codigo todavia)') . '  [estado del proceso: ' . $p['estado'] . ']',
            'Estado del documento al cargarse: ' . $final,
            '',
            'Este archivo fue generado automaticamente para pruebas de la aplicacion',
            '(carga de prueba MED / BES). No tiene validez legal ni contiene datos reales.',
            '',
            'Fecha de generacion: ' . date('Y-m-d H:i'),
        ]);
        $destino = rtrim($this->raizDisco, '/') . '/' . $ruta;
        if (!is_dir(dirname($destino)) && !mkdir(dirname($destino), 0775, true) && !is_dir(dirname($destino))) {
            throw new RuntimeException('No se pudo crear la carpeta ' . dirname($destino));
        }
        if (file_put_contents($destino, $bytes) === false) {
            throw new RuntimeException('No se pudo escribir ' . $destino);
        }
        $escritos[] = $destino;

        $nombre = preg_replace('/[^A-Za-z0-9_-]+/', '_', $tipoNombre) . '_' . ($p['codigo'] ?? $p['id']) . '.' . $ext;
        $a = $this->pdo->prepare(
            'INSERT INTO archivos (disco, ruta, nombre_original, nombre_interno, extension, mime, tamano_bytes, hash_sha256, user_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) RETURNING id'
        );
        $a->execute([$this->disco, $ruta, $nombre, $uuid . '.' . $ext, $ext, $mime, strlen($bytes), hash('sha256', $bytes), $user]);
        $archivoId = (int) $a->fetchColumn();
        $this->stats['archivos']++;

        $v = $this->pdo->prepare('INSERT INTO documento_versiones (documento_id, archivo_id, user_id, comentario) VALUES (?, ?, ?, ?) RETURNING id');
        $v->execute([$docId, $archivoId, $user, 'Version de prueba']);

        return (int) $v->fetchColumn();
    }

    /**
     * Distributivo de prueba en Excel (solo admite .xlsx) con el formato del distributivo real: una fila por
     * item del proceso y establecimiento, con la cantidad dividida en PARCIAL 1 y PARCIAL 2 (la suma es la cantidad requerida).
     * Los establecimientos son tres de la lista oficial, solo para pruebas.
     */
    private function distributivoXlsx(int $procesoId): string
    {
        $establecimientos = [
            ['000101', 'HOSPITAL GENERAL VICENTE CORRAL MOSCOSO', 'AZUAY', 'CUENCA', 'HUAYNA CAPAC', '2', 'HOSPITAL GENERAL'],
            ['000912', 'HOSPITAL DE ESPECIALIDADES ABEL GILBERT PONTON', 'GUAYAS', 'GUAYAQUIL', 'FEBRES CORDERO', '3', 'HOSPITAL DE ESPECIALIDADES'],
            ['001781', 'HOSPITAL DE ESPECIALIDADES EUGENIO ESPEJO', 'PICHINCHA', 'DISTRITO METROPOLITANO DE QUITO', 'ITCHIMBIA', '3', 'HOSPITAL DE ESPECIALIDADES'],
        ];
        $items = $this->pdo->prepare('SELECT i.cum, i.descripcion, i.cantidad, p.categoria_producto FROM proceso_items i JOIN procesos p ON p.id = i.proceso_id WHERE i.proceso_id = ? ORDER BY i.numero_linea');
        $items->execute([$procesoId]);

        $filas = [['CUM/CUDIM', 'DESCRIPCIÓN', 'MED/DM', 'UNICODIGO', 'ESTABLECIMIENTO', 'PROVINCIA', 'CANTON', 'PARROQUIA', 'NIVEL', '+TIPO_ENTIDAD',
            'CANTIDAD REQUERIDA', 'PARCIAL 1', 'PARCIAL 2', 'MODELO DE COMPRA', 'MODELO LOGÍSTICO', 'OBSERVACIONES (CPL)']];
        foreach ($items->fetchAll(PDO::FETCH_ASSOC) as $it) {
            $total = max(3, (int) $it['cantidad']);
            $base = intdiv($total, 3);
            $partes = [$base, $base, $total - 2 * $base];
            foreach ($establecimientos as $k => $e) {
                $p1 = (int) round($partes[$k] * 0.4);
                $filas[] = [$it['cum'], $it['descripcion'], $it['categoria_producto'] === 'BES' ? 'DM' : 'MED', $e[0], $e[1], $e[2], $e[3], $e[4], $e[5], $e[6],
                    $partes[$k], $p1, $partes[$k] - $p1, '', '', ''];
            }
        }

        $ruta = tempnam(sys_get_temp_dir(), 'dis') . '.xlsx';
        $writer = new \OpenSpout\Writer\XLSX\Writer();
        $writer->openToFile($ruta);
        $writer->getCurrentSheet()->setName('DISTRIBUTIVO');
        foreach ($filas as $fila) {
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues($fila));
        }
        $writer->close();
        $bytes = (string) file_get_contents($ruta);
        @unlink($ruta);

        return $bytes;
    }

    private function crearRevision(int $versionId, int $revisor, string $resultado): int
    {
        $s = $this->pdo->prepare('INSERT INTO revisiones (documento_version_id, revisor_id, resultado, fecha_fin) VALUES (?, ?, ?, now()) RETURNING id');
        $s->execute([$versionId, $revisor, $resultado]);

        return (int) $s->fetchColumn();
    }

    private function legalizacion(int $versionId, int $user): void
    {
        $arch = $this->pdo->prepare('SELECT archivo_id FROM documento_versiones WHERE id = ?');
        $arch->execute([$versionId]);
        $this->pdo->prepare('INSERT INTO legalizaciones (documento_version_id, user_id, archivo_id, observacion) VALUES (?, ?, ?, ?)')
            ->execute([$versionId, $user, $arch->fetchColumn(), 'Legalizado (prueba)']);
    }

    /** Aplica una transicion documental registrando el historial (misma tabla que usa la aplicacion). */
    private function mover(int $docId, string $codigo, string $origen, int $user): void
    {
        $s = $this->pdo->prepare(
            'SELECT t.id, t.estado_destino_id FROM transiciones_documento t
               JOIN estados_documento o ON o.id = t.estado_origen_id
              WHERE t.codigo = ? AND o.codigo = ? AND t.activo ORDER BY t.id LIMIT 1'
        );
        $s->execute([$codigo, $origen]);
        $t = $s->fetch(PDO::FETCH_ASSOC);
        if (!$t) {
            throw new RuntimeException("No existe la transicion documental {$codigo} desde {$origen}.");
        }
        $this->pdo->exec("SELECT set_config('app.transicion_en_curso', 'documentos', true)");
        $this->pdo->prepare('UPDATE documentos SET estado_documento_id = ?, updated_at = now() WHERE id = ?')->execute([$t['estado_destino_id'], $docId]);
        $this->pdo->exec("SELECT set_config('app.transicion_en_curso', '', true)");

        $orig = $this->estDoc[$origen];
        $this->pdo->prepare(
            'INSERT INTO historial_estados_documento (documento_id, transicion_id, estado_origen_id, estado_destino_id, user_id)
             VALUES (?, ?, ?, ?, ?)'
        )->execute([$docId, $t['id'], $orig, $t['estado_destino_id'], $user]);
    }

    private function cargarCatalogos(): void
    {
        foreach (self::USUARIOS as $clave => $email) {
            $s = $this->pdo->prepare('SELECT id FROM users WHERE email = ?');
            $s->execute([$email]);
            $id = $s->fetchColumn();
            if (!$id) {
                throw new RuntimeException("No existe el usuario {$email}.");
            }
            $this->u[$clave] = (int) $id;
        }
        foreach ($this->pdo->query('SELECT id, codigo, nombre, etapa_id, requiere_revision FROM tipos_documento')->fetchAll(PDO::FETCH_ASSOC) as $t) {
            $this->tipos[$t['codigo']] = $t;
        }
        foreach ($this->pdo->query('SELECT id, codigo FROM estados_documento')->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $this->estDoc[$e['codigo']] = (int) $e['id'];
        }
    }

    private static function uuid(): string
    {
        $d = random_bytes(16);
        $d[6] = chr(ord($d[6]) & 0x0f | 0x40);
        $d[8] = chr(ord($d[8]) & 0x3f | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }
}
