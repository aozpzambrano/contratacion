-- Entrega 21c: el Administrador de datos (CARGA_DATOS) no debe tener permisos que habiliten botones del flujo.
--   * Se le quitan publicaciones.registrar (boton «Republicar»), ordenes_compra.registrar (boton «Generar orden de compra»),
--     ofertas.registrar, ejecucion.registrar («Registrar documento de la gestion») y entregas.registrar.
--   * Nuevo permiso ordenes_compra.editar para corregir la orden de compra fuera del flujo.
-- Requiere 21 y 21b. Idempotente. Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_16_21c_carga_datos_sin_flujo.sql
BEGIN;

INSERT INTO permisos (codigo, nombre, modulo, requiere_asignacion)
SELECT 'ordenes_compra.editar', 'Corregir ordenes de compra fuera del flujo (Administrador de datos)', 'ordenes_compra', false
 WHERE NOT EXISTS (SELECT 1 FROM permisos WHERE codigo = 'ordenes_compra.editar');

DELETE FROM rol_permiso
 WHERE rol_id = (SELECT id FROM roles WHERE codigo = 'CARGA_DATOS')
   AND permiso_id IN (SELECT id FROM permisos WHERE codigo IN
       ('publicaciones.registrar', 'ordenes_compra.registrar', 'ofertas.registrar', 'ejecucion.registrar', 'entregas.registrar'));

INSERT INTO rol_permiso (rol_id, permiso_id)
SELECT r.id, p.id
  FROM roles r JOIN permisos p ON p.codigo = 'ordenes_compra.editar'
 WHERE r.codigo = 'CARGA_DATOS'
   AND NOT EXISTS (SELECT 1 FROM rol_permiso x WHERE x.rol_id = r.id AND x.permiso_id = p.id);

COMMIT;
