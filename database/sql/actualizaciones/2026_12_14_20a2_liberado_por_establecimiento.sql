-- Correccion de la entrega 20a:
--  * «Liberado» pasa a ser un estado de cada entrega (establecimiento + parcial), no una marca del item
--  * se eliminan las liberaciones por item (tabla liberaciones_item; el item pasa a ser «Liberado» cuando todas sus entregas lo estan)
--  * datos de cada entrega: lote, fecha de entrega, fecha de vencimiento del lote y fecha real de entrega
--  * el historial guarda los datos anteriores y nuevos cuando un cambio los modifica
-- Idempotente.
-- Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_14_20a2_liberado_por_establecimiento.sql
BEGIN;

-- la tabla solo pudo tener filas con la accion «acta de liberacion por item» de la 20a; se descarta junto con su disparador
DROP TABLE IF EXISTS liberaciones_item;

ALTER TABLE distribucion_parciales DROP CONSTRAINT IF EXISTS distribucion_parciales_estado_ck;
ALTER TABLE distribucion_parciales ADD CONSTRAINT distribucion_parciales_estado_ck
    CHECK (estado IN ('POR_RECIBIR','EN_TRANSITO','ENTREGADO','LIBERADO','CON_NOVEDAD','RECHAZADO'));

ALTER TABLE distribucion_parciales
    ADD COLUMN IF NOT EXISTS lote                   varchar(100),
    ADD COLUMN IF NOT EXISTS fecha_entrega          date,
    ADD COLUMN IF NOT EXISTS fecha_vencimiento_lote date,
    ADD COLUMN IF NOT EXISTS fecha_entrega_real     date;

ALTER TABLE distribucion_estados_historial ADD COLUMN IF NOT EXISTS datos jsonb;

COMMIT;
