-- =====================================================================
-- 31b: asignar la unidad requirente a procesos existentes (idempotente)
-- Permiso procesos.asignar_unidad_requirente para el Administrador de datos (CARGA_DATOS) y el Administrador del sistema (ADMIN).
-- Uso: docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < este_archivo.sql
-- =====================================================================
BEGIN;

INSERT INTO permisos (codigo, nombre, modulo, requiere_asignacion)
SELECT 'procesos.asignar_unidad_requirente', 'Asignar la unidad requirente a procesos existentes', 'procesos', false
 WHERE NOT EXISTS (SELECT 1 FROM permisos WHERE codigo = 'procesos.asignar_unidad_requirente');

INSERT INTO rol_permiso (rol_id, permiso_id)
SELECT r.id, p.id FROM roles r JOIN permisos p ON p.codigo = 'procesos.asignar_unidad_requirente'
 WHERE r.codigo IN ('CARGA_DATOS', 'ADMIN')
   AND NOT EXISTS (SELECT 1 FROM rol_permiso x WHERE x.rol_id = r.id AND x.permiso_id = p.id);

COMMIT;
