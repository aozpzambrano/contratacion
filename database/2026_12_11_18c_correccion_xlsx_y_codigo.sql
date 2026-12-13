-- Correccion de las entregas 18a y 18b en una base EXISTENTE. Idempotente.
--  1) El Distributivo solo admite .xlsx (antes xls,xlsx).
--  2) Se elimina el establecimiento duplicado con el codigo erroneo 0001008: el codigo correcto del
--     Hospital General San Vicente de Paul (Imbabura) es 001008. Si 001008 no existiera, se corrige el codigo.
-- Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_11_18c_correccion_xlsx_y_codigo.sql
BEGIN;

UPDATE tipos_documento
   SET extensiones_permitidas = 'xlsx'
 WHERE codigo = 'DISTRIBUTIVO'
   AND extensiones_permitidas IS DISTINCT FROM 'xlsx';

DELETE FROM establecimientos e
 WHERE e.codigo = '0001008'
   AND EXISTS (SELECT 1 FROM establecimientos o WHERE o.codigo = '001008');

UPDATE establecimientos SET codigo = '001008', updated_at = now()
 WHERE codigo = '0001008';

COMMIT;
