-- =====================================================================
-- 30b: el Administrador de datos registra el memorando de la ronda (idempotente)
-- - Sus procesos pueden estar en cualquier estado (no solo Legalizado) y el memorando de una carga inicial puede no tener PDF
--   (solicitudes_publicacion_ronda.carga_datos).
-- - El rol CARGA_DATOS recibe el permiso rondas.registrar_memorando.
-- Uso: docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < este_archivo.sql
-- =====================================================================
BEGIN;

ALTER TABLE solicitudes_publicacion_ronda ADD COLUMN IF NOT EXISTS carga_datos boolean NOT NULL DEFAULT false;
ALTER TABLE solicitudes_publicacion_ronda ALTER COLUMN archivo_ruta DROP NOT NULL;
ALTER TABLE solicitudes_publicacion_ronda ALTER COLUMN archivo_nombre DROP NOT NULL;
ALTER TABLE solicitudes_publicacion_ronda DROP CONSTRAINT IF EXISTS solicitudes_publicacion_ronda_archivo_ck;
ALTER TABLE solicitudes_publicacion_ronda ADD CONSTRAINT solicitudes_publicacion_ronda_archivo_ck
    CHECK (carga_datos OR (archivo_ruta IS NOT NULL AND archivo_nombre IS NOT NULL));

CREATE OR REPLACE FUNCTION fn_solicitud_ronda_proceso_validar() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    v_s solicitudes_publicacion_ronda%ROWTYPE;
    v_p procesos%ROWTYPE;
    v_estado text;
BEGIN
    SELECT * INTO v_s FROM solicitudes_publicacion_ronda WHERE id = NEW.solicitud_id;
    SELECT * INTO v_p FROM procesos WHERE id = NEW.proceso_id;
    IF v_p.ronda_id IS DISTINCT FROM v_s.ronda_id THEN
        RAISE EXCEPTION 'El proceso % no pertenece a la ronda de la solicitud', v_p.id;
    END IF;
    IF v_p.tipo_proceso_id <> v_s.tipo_proceso_id THEN
        RAISE EXCEPTION 'El proceso % no es del tipo de proceso de la solicitud', v_p.id;
    END IF;
    SELECT codigo INTO v_estado FROM estados_proceso WHERE id = v_p.estado_proceso_id;
    IF v_estado <> 'LEGALIZADO' AND NOT v_s.carga_datos THEN
        RAISE EXCEPTION 'El proceso % debe estar Legalizado (la unidad ya remitio sus documentos) para incluirse en la solicitud', v_p.id;
    END IF;
    RETURN NEW;
END $$;

INSERT INTO rol_permiso (rol_id, permiso_id)
SELECT r.id, p.id FROM roles r JOIN permisos p ON p.codigo = 'rondas.registrar_memorando'
 WHERE r.codigo = 'CARGA_DATOS'
   AND NOT EXISTS (SELECT 1 FROM rol_permiso x WHERE x.rol_id = r.id AND x.permiso_id = p.id);

COMMIT;
