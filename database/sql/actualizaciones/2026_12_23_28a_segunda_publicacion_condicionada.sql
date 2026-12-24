-- =====================================================================
-- 28a: segunda publicacion condicionada a "sin ofertas" (idempotente)
-- Una publicacion pedida en el memorando puede marcarse "solo si no se reciben ofertas" (desde la 2.a): si las publicaciones
-- anteriores recibieron al menos una oferta, el proceso pasa a comision en lugar de republicar.
-- Uso: docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < este_archivo.sql
-- =====================================================================
BEGIN;

ALTER TABLE solicitud_publicacion_detalle ADD COLUMN IF NOT EXISTS solo_si_sin_ofertas boolean NOT NULL DEFAULT false;
ALTER TABLE solicitud_ronda_detalle       ADD COLUMN IF NOT EXISTS solo_si_sin_ofertas boolean NOT NULL DEFAULT false;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'solicitud_publicacion_detalle_condicion_ck') THEN
        ALTER TABLE solicitud_publicacion_detalle
            ADD CONSTRAINT solicitud_publicacion_detalle_condicion_ck CHECK (numero_publicacion > 1 OR NOT solo_si_sin_ofertas);
    END IF;
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'solicitud_ronda_detalle_condicion_ck') THEN
        ALTER TABLE solicitud_ronda_detalle
            ADD CONSTRAINT solicitud_ronda_detalle_condicion_ck CHECK (numero_publicacion > 1 OR NOT solo_si_sin_ofertas);
    END IF;
END $$;

CREATE OR REPLACE FUNCTION decision_ofertas_proceso(p_id bigint) RETURNS text
LANGUAGE plpgsql STABLE AS $$
DECLARE
    v_p procesos%ROWTYPE; v_pubs int; v_sol int; v_ofs int; v_min int; v_reg boolean; v_cond boolean;
BEGIN
    SELECT * INTO v_p FROM procesos WHERE id = p_id;
    SELECT (ofertas_registradas_en IS NOT NULL) INTO v_reg FROM publicaciones
     WHERE proceso_id = p_id AND ciclo = v_p.ciclo ORDER BY secuencia DESC LIMIT 1;
    IF NOT COALESCE(v_reg, false) THEN RETURN NULL; END IF;

    SELECT count(*) INTO v_pubs FROM publicaciones WHERE proceso_id = p_id AND ciclo = v_p.ciclo;
    SELECT count(d.id) INTO v_sol
      FROM solicitudes_publicacion s JOIN solicitud_publicacion_detalle d ON d.solicitud_id = s.id
     WHERE s.proceso_id = p_id AND s.ciclo = v_p.ciclo AND s.estado = 'remitida';
    SELECT count(*) INTO v_ofs
      FROM ofertas o JOIN publicaciones pu ON pu.id = o.publicacion_id
     WHERE o.proceso_id = p_id AND pu.ciclo = v_p.ciclo AND o.deleted_at IS NULL;
    v_min := COALESCE(parametro_entero('minimo_proformas'), 3);

    IF v_ofs >= v_min THEN RETURN 'remitir'; END IF;
    IF v_pubs < v_sol THEN
        SELECT d.solo_si_sin_ofertas INTO v_cond
          FROM solicitudes_publicacion s JOIN solicitud_publicacion_detalle d ON d.solicitud_id = s.id
         WHERE s.proceso_id = p_id AND s.ciclo = v_p.ciclo AND s.estado = 'remitida' AND d.numero_publicacion = v_pubs + 1;
        IF COALESCE(v_cond, false) AND v_ofs > 0 THEN RETURN 'remitir'; END IF;
        RETURN 'republicar';
    END IF;
    IF v_ofs > 0 THEN RETURN 'remitir'; END IF;
    RETURN 'devolver';
END $$;

COMMIT;
