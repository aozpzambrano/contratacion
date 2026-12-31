-- 32a: roles COMPRAS_ESTRATEGICAS y GERENTE_GENERAL (acceso por tablero). Idempotente.
--  - COMPRAS_ESTRATEGICAS: Tablero Compras Estrategicas, Procesos y Rondas (solo lectura: mismos permisos que Consulta).
--  - GERENTE_GENERAL: solo el Tablero Gerente General (sin permisos sobre procesos ni rondas).
-- El acceso a cada tablero se decide en la aplicacion (ServicioAccesoTableros); aqui solo se crean los roles.
BEGIN;

INSERT INTO roles (codigo, nombre, descripcion, es_sistema)
SELECT v.codigo, v.nombre, v.descripcion, false
  FROM (VALUES
    ('COMPRAS_ESTRATEGICAS', 'Compras Estratégicas', 'Ve el Tablero Compras Estratégicas, los procesos y las rondas (solo lectura)'),
    ('GERENTE_GENERAL',      'Gerente General',      'Ve el Tablero Gerente General (solo lectura)')
  ) AS v(codigo, nombre, descripcion)
 WHERE NOT EXISTS (SELECT 1 FROM roles r WHERE r.codigo = v.codigo);

INSERT INTO rol_permiso (rol_id, permiso_id)
SELECT r.id, p.id
  FROM roles r
  JOIN permisos p ON (p.codigo LIKE '%.ver' OR p.codigo LIKE 'reportes.%')
 WHERE r.codigo = 'COMPRAS_ESTRATEGICAS'
   AND p.modulo NOT IN ('usuarios','roles','permisos','catalogos','flujos','parametros','auditoria')
   AND NOT EXISTS (SELECT 1 FROM rol_permiso x WHERE x.rol_id = r.id AND x.permiso_id = p.id);

INSERT INTO rol_fase (rol_id, fase_id)
SELECT r.id, f.id
  FROM roles r CROSS JOIN fases f
 WHERE r.codigo = 'COMPRAS_ESTRATEGICAS'
   AND NOT EXISTS (SELECT 1 FROM rol_fase x WHERE x.rol_id = r.id AND x.fase_id = f.id);

COMMIT;
