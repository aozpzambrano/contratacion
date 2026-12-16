-- Entrega 20j: cantidad realmente entregada por entrega (parcial). Idempotente.
-- Uso: docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_15_20j_cantidad_entregada.sql
BEGIN;

ALTER TABLE distribucion_parciales ADD COLUMN IF NOT EXISTS cantidad_entregada bigint;
ALTER TABLE distribucion_parciales DROP CONSTRAINT IF EXISTS distribucion_parciales_cantidad_entregada_ck;
ALTER TABLE distribucion_parciales ADD CONSTRAINT distribucion_parciales_cantidad_entregada_ck
    CHECK (cantidad_entregada IS NULL OR cantidad_entregada >= 0);

-- La cantidad entregada de una entrega puede superar la programada en ese parcial (el Administrador confirma lo realmente
-- recibido, p. ej. el total del establecimiento en una sola entrega), pero lo entregado de todos los parciales de un
-- establecimiento no puede superar la cantidad requerida de ese establecimiento.
CREATE OR REPLACE FUNCTION fijar_cantidad_entregada() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    v_requerida bigint;
    v_otros     bigint;
BEGIN
    SELECT cantidad_requerida INTO v_requerida FROM distribucion_lineas WHERE id = NEW.linea_id;
    SELECT COALESCE(sum(cantidad_entregada), 0) INTO v_otros
      FROM distribucion_parciales WHERE linea_id = NEW.linea_id AND id IS DISTINCT FROM NEW.id;

    IF NEW.estado IN ('ENTREGADO','LIBERADO') THEN
        IF NEW.cantidad_entregada IS NULL THEN
            NEW.cantidad_entregada := GREATEST(0, LEAST(NEW.cantidad, v_requerida - v_otros));
        END IF;
    ELSIF NEW.estado IN ('POR_RECIBIR','EN_TRANSITO','RECHAZADO') THEN
        NEW.cantidad_entregada := NULL;   -- «Con novedad» conserva lo que ya se hubiera registrado
    END IF;

    IF NEW.cantidad_entregada IS NOT NULL AND NEW.cantidad_entregada > v_requerida - v_otros THEN
        RAISE EXCEPTION 'La cantidad entregada (%) supera lo que queda por entregar al establecimiento (%)', NEW.cantidad_entregada, v_requerida - v_otros
            USING ERRCODE = '23514';
    END IF;
    RETURN NEW;
END;
$$;
DROP TRIGGER IF EXISTS distribucion_parciales_cantidad_entregada ON distribucion_parciales;
CREATE TRIGGER distribucion_parciales_cantidad_entregada BEFORE INSERT OR UPDATE OF estado, cantidad, cantidad_entregada ON distribucion_parciales
    FOR EACH ROW EXECUTE FUNCTION fijar_cantidad_entregada();

-- las entregas que ya estan entregadas o liberadas se dan por recibidas completas
UPDATE distribucion_parciales SET cantidad_entregada = cantidad
 WHERE estado IN ('ENTREGADO','LIBERADO') AND cantidad_entregada IS NULL;

COMMIT;
