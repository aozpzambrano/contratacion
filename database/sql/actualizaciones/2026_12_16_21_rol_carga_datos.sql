-- Entrega 21: rol «Administrador de datos» (CARGA_DATOS) para la carga inicial y la correccion de procesos.
--   * Ve todos los procesos y puede editarlos y cargar su documentacion en cualquier estado.
--   * NO tiene permisos de transicion (no cambia el estado de un proceso por el flujo) ni de usuarios, roles o catalogos.
-- Idempotente. Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_16_21_rol_carga_datos.sql
BEGIN;

INSERT INTO roles (codigo, nombre, descripcion, es_sistema)
SELECT 'CARGA_DATOS', 'Administrador de datos',
       'Ve y edita todos los procesos en cualquier estado y carga su documentacion (carga inicial y correcciones)', false
 WHERE NOT EXISTS (SELECT 1 FROM roles WHERE codigo = 'CARGA_DATOS');

INSERT INTO rol_permiso (rol_id, permiso_id)
SELECT DISTINCT r.id, p.id
  FROM (VALUES
    ('%.ver'),('procesos.editar'),
    ('documentos.subir'),('documentos.descargar'),('documentos.corregir'),('documentos.anular'),
    ('documentos.registrar_legalizado'),('expedientes.descargar'),
    ('publicaciones.registrar'),('publicaciones.editar'),
    ('ofertas.registrar'),('ofertas.editar'),
    ('designaciones.registrar'),('devoluciones.registrar'),
    ('distribucion.reemplazar'),('ordenes_compra.registrar'),
    ('entregas.registrar'),('ejecucion.registrar'),
    ('proveedores.crear'),('proveedores.editar'),
    ('establecimientos.crear'),('establecimientos.editar'),
    ('reportes.%')
  ) AS m(patron)
  JOIN roles r    ON r.codigo = 'CARGA_DATOS'
  JOIN permisos p ON p.codigo LIKE m.patron
 WHERE p.modulo NOT IN ('usuarios','roles','permisos','catalogos','flujos','parametros','auditoria')
   AND NOT EXISTS (SELECT 1 FROM rol_permiso x WHERE x.rol_id = r.id AND x.permiso_id = p.id);

INSERT INTO rol_fase (rol_id, fase_id)
SELECT r.id, f.id
  FROM roles r CROSS JOIN fases f
 WHERE r.codigo = 'CARGA_DATOS'
   AND NOT EXISTS (SELECT 1 FROM rol_fase x WHERE x.rol_id = r.id AND x.fase_id = f.id);

COMMIT;
