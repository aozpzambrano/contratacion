-- Entrega 27f: el rol Contractual puede exportar el expediente («Generar Expediente», seccion Documentos).
-- Idempotente. Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_18_27f_contractual_expediente.sql
BEGIN;
INSERT INTO rol_permiso (rol_id, permiso_id)
SELECT r.id, p.id
  FROM roles r JOIN permisos p ON p.codigo = 'expedientes.descargar'
 WHERE r.codigo = 'CONTRACTUAL'
   AND NOT EXISTS (SELECT 1 FROM rol_permiso x WHERE x.rol_id = r.id AND x.permiso_id = p.id);
COMMIT;
