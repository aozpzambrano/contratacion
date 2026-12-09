-- Actualizacion de una base EXISTENTE (sin migrate:fresh) para la entrega 15: Fase Ejecucion Contractual.
-- Requiere haber aplicado antes 2026_12_08_14c_ejecucion_contractual.sql. Es idempotente y conserva los datos.
-- Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_08_15_ejecucion_contractual_actas.sql
BEGIN;

-- Permisos de la ejecucion contractual
INSERT INTO permisos (codigo, nombre, modulo, requiere_asignacion)
SELECT m.codigo, m.nombre, 'ejecucion', m.asig
  FROM (VALUES
    ('ejecucion.ver','Ver la ejecucion contractual',false),
    ('ejecucion.registrar','Registrar documentos y actas de la ejecucion contractual',false),
    ('ejecucion.finalizar','Finalizar el contrato (acta definitiva) o darlo por terminado',true)
  ) AS m(codigo, nombre, asig)
 WHERE NOT EXISTS (SELECT 1 FROM permisos p WHERE p.codigo = m.codigo);

INSERT INTO rol_permiso (rol_id, permiso_id)
SELECT r.id, p.id
  FROM (VALUES
    ('ADMIN','ejecucion.ver'),('ADMIN','ejecucion.registrar'),('ADMIN','ejecucion.finalizar'),
    ('COMPRAS_JEFE','ejecucion.ver'),('COMPRAS_ANALISTA','ejecucion.ver'),('CONSULTA','ejecucion.ver'),
    ('JEFE_ADMIN_CONTRATO','ejecucion.ver'),
    ('ADMIN_CONTRATO','ejecucion.ver'),('ADMIN_CONTRATO','ejecucion.registrar'),('ADMIN_CONTRATO','ejecucion.finalizar')
  ) AS m(rol, permiso)
  JOIN roles r ON r.codigo = m.rol
  JOIN permisos p ON p.codigo = m.permiso
 WHERE NOT EXISTS (SELECT 1 FROM rol_permiso x WHERE x.rol_id = r.id AND x.permiso_id = p.id);
-- «Cerrar» ya no existe en la ejecucion: el administrador finaliza con el acta definitiva o termina el contrato
DELETE FROM rol_permiso
 WHERE rol_id = (SELECT id FROM roles WHERE codigo = 'ADMIN_CONTRATO')
   AND permiso_id = (SELECT id FROM permisos WHERE codigo = 'procesos.cerrar');

-- Estados finales del contrato (el estado «Cierre» queda solo para el proceso que la unidad no reabre)
INSERT INTO estados_proceso (codigo, nombre, orden, es_inicial, es_final)
SELECT m.codigo, m.nombre, m.orden, false, true
  FROM (VALUES
    ('FINALIZADO_ACTA_DEFINITIVA','Finalizado por Acta Entrega Recepcion Definitiva',17),
    ('TERMINADO','Contrato terminado',18)
  ) AS m(codigo, nombre, orden)
 WHERE NOT EXISTS (SELECT 1 FROM estados_proceso e WHERE e.codigo = m.codigo);
UPDATE estados_proceso SET orden = CASE codigo WHEN 'CIERRE' THEN 19 WHEN 'PARA_REAPERTURA' THEN 20 WHEN 'PARA_REPUBLICAR' THEN 21 END, updated_at = now()
 WHERE codigo IN ('CIERRE','PARA_REAPERTURA','PARA_REPUBLICAR');

-- Etapas de la fase Ejecucion Contractual
UPDATE etapas SET fase_id = (SELECT id FROM fases WHERE codigo = 'EJECUCION_CONTRACTUAL'), updated_at = now()
 WHERE codigo IN ('ADMINISTRACION_CONTRATO','ENTREGAS','CIERRE');
UPDATE etapas SET nombre = m.nombre, orden = m.orden, updated_at = now()
  FROM (VALUES
    ('ADMINISTRACION_CONTRATO','Gestion del Administrador de Contrato',1),
    ('ENTREGAS','Entregas y solicitudes de pago',2),
    ('CIERRE','Finalizacion del contrato',4)
  ) AS m(codigo, nombre, orden)
 WHERE etapas.codigo = m.codigo;
INSERT INTO etapas (fase_id, codigo, nombre, orden)
SELECT f.id, 'ACTAS_ENTREGA_RECEPCION', 'Actas de entrega - recepcion', 3
  FROM fases f WHERE f.codigo = 'EJECUCION_CONTRACTUAL'
   AND NOT EXISTS (SELECT 1 FROM etapas e WHERE e.codigo = 'ACTAS_ENTREGA_RECEPCION');

-- Tipos de documento: el acta existente pasa a ser la definitiva; el documento de cierre se retira
UPDATE tipos_documento SET codigo = 'ACTA_ENTREGA_RECEPCION_DEFINITIVA', nombre = 'Acta entrega - recepcion definitiva', updated_at = now()
 WHERE codigo = 'ACTA_ENTREGA_RECEPCION'
   AND NOT EXISTS (SELECT 1 FROM tipos_documento WHERE codigo = 'ACTA_ENTREGA_RECEPCION_DEFINITIVA');
UPDATE tipos_documento SET activo = false, updated_at = now() WHERE codigo = 'DOCUMENTO_CIERRE';

INSERT INTO tipos_documento (codigo, nombre, fase_id, etapa_id, rol_generador_id, requiere_revision, requiere_aprobacion, requiere_legalizacion)
SELECT m.codigo, m.nombre, f.id, e.id, r.id, false, false, false
  FROM (VALUES
    ('ACTA_ENTREGA_RECEPCION_PROVISIONAL','Acta entrega - recepcion provisional','ACTAS_ENTREGA_RECEPCION'),
    ('ACTA_ENTREGA_RECEPCION_DEFINITIVA','Acta entrega - recepcion definitiva','ACTAS_ENTREGA_RECEPCION'),
    ('DOCUMENTO_ENTREGA','Documentos de entrega','ENTREGAS'),
    ('SOLICITUD_PAGO','Documentos de solicitud de pago','ENTREGAS'),
    ('DOCUMENTO_GESTION_CONTRATO','Otros documentos de la gestion del contrato','ADMINISTRACION_CONTRATO'),
    ('TERMINACION_CONTRATO','Documento de terminacion del contrato','CIERRE')
  ) AS m(codigo, nombre, etapa)
  JOIN fases f ON f.codigo = 'EJECUCION_CONTRACTUAL'
  JOIN etapas e ON e.codigo = m.etapa
  JOIN roles r ON r.codigo = 'ADMIN_CONTRATO'
 WHERE NOT EXISTS (SELECT 1 FROM tipos_documento t WHERE t.codigo = m.codigo);
UPDATE tipos_documento
   SET fase_id = (SELECT id FROM fases WHERE codigo = 'EJECUCION_CONTRACTUAL'),
       etapa_id = (SELECT id FROM etapas WHERE codigo = CASE codigo
                     WHEN 'ACTA_ENTREGA_RECEPCION_PROVISIONAL' THEN 'ACTAS_ENTREGA_RECEPCION'
                     WHEN 'ACTA_ENTREGA_RECEPCION_DEFINITIVA' THEN 'ACTAS_ENTREGA_RECEPCION'
                     WHEN 'TERMINACION_CONTRATO' THEN 'CIERRE'
                     WHEN 'DOCUMENTO_GESTION_CONTRATO' THEN 'ADMINISTRACION_CONTRATO'
                     ELSE 'ENTREGAS' END),
       extensiones_permitidas = 'pdf',
       permite_multiples = codigo IN ('ACTA_ENTREGA_RECEPCION_PROVISIONAL','DOCUMENTO_ENTREGA','SOLICITUD_PAGO','DOCUMENTO_GESTION_CONTRATO'),
       updated_at = now()
 WHERE codigo IN ('ACTA_ENTREGA_RECEPCION_PROVISIONAL','ACTA_ENTREGA_RECEPCION_DEFINITIVA','DOCUMENTO_ENTREGA','SOLICITUD_PAGO','DOCUMENTO_GESTION_CONTRATO','TERMINACION_CONTRATO');

-- Transiciones de documento (registrados sin revision y Legalizados)
INSERT INTO transiciones_documento (estado_origen_id, estado_destino_id, codigo, nombre, permiso_id, requiere_comentario, validaciones)
SELECT (SELECT id FROM estados_documento WHERE codigo = m.origen), (SELECT id FROM estados_documento WHERE codigo = m.destino),
       m.codigo, m.nombre, (SELECT id FROM permisos WHERE codigo = 'ejecucion.registrar'), false, m.reglas::jsonb
  FROM (VALUES
    ('BORRADOR','APROBADO','registrar_ejecucion','Registrar documento de la ejecucion contractual','{"tipo_sin_revision": true, "requiere_version": true}'),
    ('APROBADO','LEGALIZADO','legalizar_ejecucion','Legalizar documento de la ejecucion contractual','{}')
  ) AS m(origen, destino, codigo, nombre, reglas)
 WHERE NOT EXISTS (SELECT 1 FROM transiciones_documento x
                    WHERE x.codigo = m.codigo AND x.estado_origen_id = (SELECT id FROM estados_documento WHERE codigo = m.origen));

-- Transiciones del proceso: «cerrar» se reemplaza por finalizar con acta definitiva o terminar el contrato
UPDATE transiciones_proceso SET activo = false, updated_at = now()
 WHERE codigo = 'cerrar' AND estado_origen_id = (SELECT id FROM estados_proceso WHERE codigo = 'ADMINISTRACION_CONTRATO');

INSERT INTO transiciones_proceso (estado_origen_id, estado_destino_id, codigo, nombre, estado_macro_destino_id, permiso_id, requiere_comentario, validaciones)
SELECT (SELECT id FROM estados_proceso WHERE codigo = 'ADMINISTRACION_CONTRATO'), ed.id, m.codigo, m.nombre,
       (SELECT id FROM estados_macro WHERE codigo = 'FINALIZADO'), (SELECT id FROM permisos WHERE codigo = 'ejecucion.finalizar'), m.coment, '{}'::jsonb
  FROM (VALUES
    ('FINALIZADO_ACTA_DEFINITIVA','finalizar_acta_definitiva','Finalizar con Acta Entrega Recepcion Definitiva',false),
    ('TERMINADO','terminar_contrato','Terminar contrato',true)
  ) AS m(destino, codigo, nombre, coment)
  JOIN estados_proceso ed ON ed.codigo = m.destino
 WHERE NOT EXISTS (SELECT 1 FROM transiciones_proceso x
                    WHERE x.codigo = m.codigo AND x.estado_origen_id = (SELECT id FROM estados_proceso WHERE codigo = 'ADMINISTRACION_CONTRATO'));

INSERT INTO transicion_proceso_requisitos (transicion_id, tipo_documento_id, estado_documento_minimo_id)
SELECT t.id, td.id, (SELECT id FROM estados_documento WHERE codigo = 'LEGALIZADO')
  FROM transiciones_proceso t
  JOIN tipos_documento td ON (t.codigo = 'finalizar_acta_definitiva' AND td.codigo = 'ACTA_ENTREGA_RECEPCION_DEFINITIVA')
                          OR (t.codigo = 'terminar_contrato' AND td.codigo = 'TERMINACION_CONTRATO')
 WHERE NOT EXISTS (SELECT 1 FROM transicion_proceso_requisitos x WHERE x.transicion_id = t.id AND x.tipo_documento_id = td.id);

COMMIT;
