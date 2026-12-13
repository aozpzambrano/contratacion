-- Actualizacion de una base EXISTENTE para la entrega 18a: el Distributivo solo admite Excel (.xls, .xlsx).
-- Idempotente. No modifica los distributivos ya cargados (aunque sean PDF o Word); solo rige para los nuevos.
-- Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_11_18a_distributivo_excel.sql
BEGIN;

UPDATE tipos_documento
   SET extensiones_permitidas = 'xls,xlsx'
 WHERE codigo = 'DISTRIBUTIVO'
   AND extensiones_permitidas IS DISTINCT FROM 'xls,xlsx';

COMMIT;
