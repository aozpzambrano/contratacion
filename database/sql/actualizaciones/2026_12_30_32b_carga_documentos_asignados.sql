-- 32b: rol CARGA_DOCUMENTOS (carga de documentos y datos solo en los procesos asignados; Rondas, Proveedores y Establecimientos no).
-- Se suma al rol del analista de forma temporal. La visibilidad (solo procesos asignados) la da la aplicacion. Idempotente.
BEGIN;

INSERT INTO roles (codigo, nombre, descripcion, es_sistema)
SELECT 'CARGA_DOCUMENTOS', 'Carga de documentos (procesos asignados)',
       'Carga documentos y datos en los procesos que tiene asignados, como el Administrador de datos pero sin Rondas, Proveedores ni Establecimientos (se suma al rol del analista de forma temporal)', false
 WHERE NOT EXISTS (SELECT 1 FROM roles WHERE codigo = 'CARGA_DOCUMENTOS');

INSERT INTO rol_permiso (rol_id, permiso_id)
SELECT r.id, p.id
  FROM roles r
  JOIN permisos p ON (p.codigo LIKE '%.ver' OR p.codigo LIKE 'reportes.%' OR p.codigo IN (
        'procesos.editar',
        'documentos.subir','documentos.descargar','documentos.corregir','documentos.anular',
        'documentos.legalizar_datos','documentos.registrar_legalizado','expedientes.descargar',
        'publicaciones.editar','ofertas.editar','designaciones.registrar','devoluciones.registrar',
        'distribucion.reemplazar','ordenes_compra.editar'))
 WHERE r.codigo = 'CARGA_DOCUMENTOS'
   AND p.modulo NOT IN ('usuarios','roles','permisos','catalogos','flujos','parametros','auditoria','rondas','proveedores','establecimientos')
   AND p.codigo NOT LIKE 'rondas.%' AND p.codigo NOT LIKE 'proveedores.%' AND p.codigo NOT LIKE 'establecimientos.%'
   AND NOT EXISTS (SELECT 1 FROM rol_permiso x WHERE x.rol_id = r.id AND x.permiso_id = p.id);

INSERT INTO rol_fase (rol_id, fase_id)
SELECT r.id, f.id
  FROM roles r CROSS JOIN fases f
 WHERE r.codigo = 'CARGA_DOCUMENTOS'
   AND NOT EXISTS (SELECT 1 FROM rol_fase x WHERE x.rol_id = r.id AND x.fase_id = f.id);

COMMIT;
