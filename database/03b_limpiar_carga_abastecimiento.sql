-- =====================================================================
-- 03b_limpiar_carga_abastecimiento.sql
-- Deshace la carga de prueba 03_carga_abastecimiento_med_bes.sql: borra los procesos con observacion
-- "CARGA PRUEBA ..." y todo lo que cuelga de ellos, y los proveedores creados por la carga (RUC 9999...).
-- Suspende un momento los disparadores que protegen el historial (solo dentro de esta transaccion).
-- No toca los procesos, usuarios ni documentos que usted creo por la aplicacion.
-- Uso: docker compose exec -T db psql -v ON_ERROR_STOP=1 -U contratacion -d contratacion < este_archivo.sql
-- =====================================================================
\set ON_ERROR_STOP on
BEGIN;

ALTER TABLE historial_estados_proceso DISABLE TRIGGER historial_estados_proceso_inmutable;
ALTER TABLE historial_estados_oferta  DISABLE TRIGGER historial_estados_oferta_inmutable;
ALTER TABLE devoluciones              DISABLE TRIGGER devoluciones_inmutable;

CREATE TEMP TABLE _borrar ON COMMIT DROP AS SELECT id FROM procesos WHERE observacion LIKE 'CARGA PRUEBA%';

DELETE FROM entregas WHERE proceso_id IN (SELECT id FROM _borrar);
DELETE FROM ordenes_compra WHERE proceso_id IN (SELECT id FROM _borrar);
DELETE FROM oferta_items WHERE proceso_id IN (SELECT id FROM _borrar);
DELETE FROM historial_estados_oferta WHERE oferta_id IN (SELECT id FROM ofertas WHERE proceso_id IN (SELECT id FROM _borrar));
DELETE FROM ofertas WHERE proceso_id IN (SELECT id FROM _borrar);
DELETE FROM devoluciones WHERE proceso_id IN (SELECT id FROM _borrar);
DELETE FROM publicaciones WHERE proceso_id IN (SELECT id FROM _borrar);
DELETE FROM asignaciones_proceso WHERE proceso_id IN (SELECT id FROM _borrar);
DELETE FROM historial_estados_proceso WHERE proceso_id IN (SELECT id FROM _borrar);
DELETE FROM proceso_items WHERE proceso_id IN (SELECT id FROM _borrar);
DELETE FROM procesos WHERE id IN (SELECT id FROM _borrar);
DELETE FROM proveedores p WHERE p.ruc LIKE '9999%'
   AND NOT EXISTS (SELECT 1 FROM ofertas o WHERE o.proveedor_id = p.id)
   AND NOT EXISTS (SELECT 1 FROM ordenes_compra oc WHERE oc.proveedor_id = p.id);

-- La secuencia de codigos vuelve al mayor codigo que queda
UPDATE secuencias_codigo_proceso s SET ultimo = COALESCE((
        SELECT max(substring(p.codigo from '[0-9]+$')::int) FROM procesos p
         WHERE p.tipo_proceso_id = s.tipo_proceso_id AND p.codigo LIKE 'PE-AILEP-' || s.anio || '-%'), 0),
    updated_at = now()
 WHERE s.anio = 2026;

ALTER TABLE historial_estados_proceso ENABLE TRIGGER historial_estados_proceso_inmutable;
ALTER TABLE historial_estados_oferta  ENABLE TRIGGER historial_estados_oferta_inmutable;
ALTER TABLE devoluciones              ENABLE TRIGGER devoluciones_inmutable;

SELECT (SELECT count(*) FROM procesos) AS procesos, (SELECT count(*) FROM proveedores) AS proveedores,
       (SELECT ultimo FROM secuencias_codigo_proceso WHERE anio = 2026) AS ultimo_codigo;
COMMIT;
