-- Actualizacion de una base EXISTENTE para la entrega 25b: plazo (en dias) de la orden de compra. Idempotente.
-- Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_16_25b_plazo_orden_compra.sql
BEGIN;

ALTER TABLE ordenes_compra ADD COLUMN IF NOT EXISTS plazo_dias smallint;

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'ordenes_compra_plazo_ck') THEN
        ALTER TABLE ordenes_compra ADD CONSTRAINT ordenes_compra_plazo_ck CHECK (plazo_dias BETWEEN 1 AND 9999);
    END IF;
END $$;

COMMIT;
