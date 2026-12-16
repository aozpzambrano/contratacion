-- Entrega 21b: el Administrador de datos (CARGA_DATOS) tambien crea y edita rondas de contratacion.
-- Requiere 2026_12_16_21_rol_carga_datos.sql. Idempotente. Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_16_21b_carga_datos_rondas.sql
BEGIN;

INSERT INTO rol_permiso (rol_id, permiso_id)
SELECT r.id, p.id
  FROM roles r
  JOIN permisos p ON p.codigo IN ('rondas.crear', 'rondas.editar')
 WHERE r.codigo = 'CARGA_DATOS'
   AND NOT EXISTS (SELECT 1 FROM rol_permiso x WHERE x.rol_id = r.id AND x.permiso_id = p.id);

COMMIT;
