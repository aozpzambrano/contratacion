-- Entrega 20f: «En transito» -> «Entregado» automatico el dia de la fecha de entrega.
-- El historial de estados admite cambios sin usuario (los hace el sistema). Idempotente.
-- Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_15_20f_entrega_automatica.sql
BEGIN;
ALTER TABLE distribucion_estados_historial ALTER COLUMN user_id DROP NOT NULL;
COMMIT;
