-- Actualizacion de una base EXISTENTE (sin migrate:fresh) para la entrega 14c:
--   * documentos de la fase contractual «legalizados» (no «firmados»)
--   * fase y estado macro «Ejecucion Contractual» al designar al administrador
-- Es idempotente: se puede ejecutar mas de una vez. Conserva los datos; corrige los procesos y documentos ya creados.
-- Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_08_14c_ejecucion_contractual.sql
BEGIN;

-- Fase y estado macro nuevos
INSERT INTO fases (codigo, nombre, orden)
SELECT 'EJECUCION_CONTRACTUAL', 'Fase Ejecucion Contractual', 4
 WHERE NOT EXISTS (SELECT 1 FROM fases WHERE codigo = 'EJECUCION_CONTRACTUAL');

INSERT INTO estados_macro (codigo, nombre, orden, fase_id)
SELECT 'EJECUCION_CONTRACTUAL', 'Ejecucion Contractual', 4, (SELECT id FROM fases WHERE codigo = 'EJECUCION_CONTRACTUAL')
 WHERE NOT EXISTS (SELECT 1 FROM estados_macro WHERE codigo = 'EJECUCION_CONTRACTUAL');
UPDATE estados_macro SET orden = 5, updated_at = now() WHERE codigo = 'FINALIZADO' AND orden <> 5;

-- Roles que operan en la fase nueva
INSERT INTO rol_fase (rol_id, fase_id)
SELECT r.id, f.id
  FROM roles r JOIN fases f ON f.codigo = 'EJECUCION_CONTRACTUAL'
 WHERE r.codigo IN ('ADMIN','CONSULTA','COMPRAS_JEFE','COMPRAS_ANALISTA','JEFE_ADMIN_CONTRATO','ADMIN_CONTRATO')
   AND NOT EXISTS (SELECT 1 FROM rol_fase x WHERE x.rol_id = r.id AND x.fase_id = f.id);

-- Documento: «legalizada»
UPDATE tipos_documento
   SET codigo = 'CONTRATO_ORDEN_COMPRA_LEGALIZADA', nombre = 'Contrato u orden de compra legalizada', updated_at = now()
 WHERE codigo = 'CONTRATO_ORDEN_COMPRA_FIRMADA';
UPDATE transiciones_documento
   SET nombre = 'Registrar contrato u orden de compra legalizada', updated_at = now()
 WHERE codigo = 'registrar_contrato';

-- Transiciones de documento para dejarlos Legalizados
INSERT INTO transiciones_documento (estado_origen_id, estado_destino_id, codigo, nombre, permiso_id, requiere_comentario, validaciones)
SELECT (SELECT id FROM estados_documento WHERE codigo = 'APROBADO'), (SELECT id FROM estados_documento WHERE codigo = 'LEGALIZADO'),
       m.codigo, m.nombre, (SELECT id FROM permisos WHERE codigo = m.permiso), false, '{}'::jsonb
  FROM (VALUES
    ('legalizar_contrato',    'Legalizar contrato u orden de compra',    'contratos.legalizar'),
    ('legalizar_designacion', 'Legalizar designacion del administrador', 'contratos.designar_administrador')
  ) AS m(codigo, nombre, permiso)
 WHERE NOT EXISTS (SELECT 1 FROM transiciones_documento x
                    WHERE x.codigo = m.codigo
                      AND x.estado_origen_id = (SELECT id FROM estados_documento WHERE codigo = 'APROBADO'));

-- «Designar administrador» lleva el proceso a la fase Ejecucion Contractual; los dos pasos exigen documentos Legalizados
UPDATE transiciones_proceso
   SET estado_macro_destino_id = (SELECT id FROM estados_macro WHERE codigo = 'EJECUCION_CONTRACTUAL'), updated_at = now()
 WHERE codigo = 'asignar_administrador';
UPDATE transicion_proceso_requisitos rq
   SET estado_documento_minimo_id = (SELECT id FROM estados_documento WHERE codigo = 'LEGALIZADO')
  FROM transiciones_proceso t
 WHERE t.id = rq.transicion_id AND t.codigo IN ('remitir_designacion_administrador', 'asignar_administrador');

-- Datos existentes: contrato y designacion ya cargados (Aprobados) pasan a Legalizados
SELECT set_config('app.transicion_en_curso', 'documentos', true);
WITH aprobados AS (
    SELECT d.id, d.version_actual_id, d.creado_por, td.codigo AS tipo
      FROM documentos d
      JOIN tipos_documento td ON td.id = d.tipo_documento_id
     WHERE td.codigo IN ('CONTRATO_ORDEN_COMPRA_LEGALIZADA', 'DESIGNACION_ADMINISTRADOR')
       AND d.deleted_at IS NULL AND d.version_actual_id IS NOT NULL
       AND d.estado_documento_id = (SELECT id FROM estados_documento WHERE codigo = 'APROBADO')
), legalizados AS (
    UPDATE documentos d SET estado_documento_id = (SELECT id FROM estados_documento WHERE codigo = 'LEGALIZADO'), updated_at = now()
      FROM aprobados a WHERE a.id = d.id
    RETURNING d.id
), leg AS (
    INSERT INTO legalizaciones (documento_version_id, user_id, archivo_id)
    SELECT a.version_actual_id, a.creado_por, dv.archivo_id
      FROM aprobados a JOIN documento_versiones dv ON dv.id = a.version_actual_id
     WHERE NOT EXISTS (SELECT 1 FROM legalizaciones l WHERE l.documento_version_id = a.version_actual_id)
    RETURNING id
)
INSERT INTO historial_estados_documento (documento_id, transicion_id, estado_origen_id, estado_destino_id, user_id, comentario)
SELECT a.id,
       (SELECT id FROM transiciones_documento WHERE codigo = CASE a.tipo WHEN 'DESIGNACION_ADMINISTRADOR' THEN 'legalizar_designacion' ELSE 'legalizar_contrato' END
           AND estado_origen_id = (SELECT id FROM estados_documento WHERE codigo = 'APROBADO')),
       (SELECT id FROM estados_documento WHERE codigo = 'APROBADO'), (SELECT id FROM estados_documento WHERE codigo = 'LEGALIZADO'),
       a.creado_por, 'Actualizacion 14c: el documento se registra como legalizado'
  FROM aprobados a JOIN legalizados l ON l.id = a.id;
SELECT set_config('app.transicion_en_curso', '', true);

-- Datos existentes: los procesos ya en «Administracion de Contrato» pasan a la fase Ejecucion Contractual
SELECT set_config('app.transicion_en_curso', 'procesos', true);
UPDATE procesos
   SET estado_macro_id = (SELECT id FROM estados_macro WHERE codigo = 'EJECUCION_CONTRACTUAL'), updated_at = now()
 WHERE estado_proceso_id = (SELECT id FROM estados_proceso WHERE codigo = 'ADMINISTRACION_CONTRATO')
   AND estado_macro_id = (SELECT id FROM estados_macro WHERE codigo = 'CONTRACTUAL');
SELECT set_config('app.transicion_en_curso', '', true);

COMMIT;
