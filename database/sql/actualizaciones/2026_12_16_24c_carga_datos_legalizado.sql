-- Entrega 24c: lo que sube el Administrador de datos (CARGA_DATOS) queda LEGALIZADO.
--   * Nuevo permiso documentos.legalizar_datos (solo CARGA_DATOS) y transiciones legalizar_datos (a LEGALIZADO) y anular_datos (LEGALIZADO a ANULADO).
--   * Regulariza los documentos que ese rol ya habia cargado.
-- Requiere la entrega 21. Idempotente. Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_16_24c_carga_datos_legalizado.sql
BEGIN;

-- Permiso exclusivo del Administrador de datos: lo que el sube queda legalizado, y puede anular documentos legalizados
INSERT INTO permisos (codigo, nombre, modulo, requiere_asignacion)
SELECT 'documentos.legalizar_datos', 'Legalizar y anular documentos cargados por el Administrador de datos', 'documentos', false
 WHERE NOT EXISTS (SELECT 1 FROM permisos WHERE codigo = 'documentos.legalizar_datos');

INSERT INTO rol_permiso (rol_id, permiso_id)
SELECT r.id, p.id
  FROM roles r JOIN permisos p ON p.codigo = 'documentos.legalizar_datos'
 WHERE r.codigo = 'CARGA_DATOS'
   AND NOT EXISTS (SELECT 1 FROM rol_permiso x WHERE x.rol_id = r.id AND x.permiso_id = p.id);

-- Transiciones: cualquier estado vivo del documento -> LEGALIZADO; y LEGALIZADO -> ANULADO
INSERT INTO transiciones_documento (estado_origen_id, estado_destino_id, codigo, nombre, permiso_id, requiere_comentario, validaciones)
SELECT eo.id, (SELECT id FROM estados_documento WHERE codigo = 'LEGALIZADO'), 'legalizar_datos', 'Legalizar documento cargado por el Administrador de datos',
       (SELECT id FROM permisos WHERE codigo = 'documentos.legalizar_datos'), false, '{"requiere_version": true}'::jsonb
  FROM estados_documento eo
 WHERE eo.codigo IN ('BORRADOR','PENDIENTE_REVISION','EN_REVISION','CON_OBSERVACIONES','EN_CORRECCION','REVISADO','APROBADO')
   AND NOT EXISTS (SELECT 1 FROM transiciones_documento t WHERE t.estado_origen_id = eo.id AND t.codigo = 'legalizar_datos');

INSERT INTO transiciones_documento (estado_origen_id, estado_destino_id, codigo, nombre, permiso_id, requiere_comentario, validaciones)
SELECT (SELECT id FROM estados_documento WHERE codigo = 'LEGALIZADO'), (SELECT id FROM estados_documento WHERE codigo = 'ANULADO'), 'anular_datos',
       'Anular documento legalizado (Administrador de datos)', (SELECT id FROM permisos WHERE codigo = 'documentos.legalizar_datos'), true, '{}'::jsonb
 WHERE NOT EXISTS (SELECT 1 FROM transiciones_documento t
                    WHERE t.estado_origen_id = (SELECT id FROM estados_documento WHERE codigo = 'LEGALIZADO') AND t.codigo = 'anular_datos');

-- Documentos que el Administrador de datos ya cargo antes de este cambio: su version vigente pasa a ser la legalizada
DO $$
DECLARE d record;
BEGIN
    FOR d IN
        SELECT doc.id AS documento_id, dv.id AS version_id, dv.archivo_id, dv.user_id, e.codigo AS estado
          FROM documentos doc
          JOIN documento_versiones dv ON dv.id = doc.version_actual_id
          JOIN estados_documento e ON e.id = doc.estado_documento_id
         WHERE doc.deleted_at IS NULL AND e.codigo <> 'ANULADO'
           AND EXISTS (SELECT 1 FROM usuario_rol ur JOIN roles r ON r.id = ur.rol_id
                        WHERE ur.user_id = dv.user_id AND r.codigo = 'CARGA_DATOS')
           AND NOT EXISTS (SELECT 1 FROM legalizaciones l WHERE l.documento_version_id = dv.id AND l.archivo_id IS NOT NULL)
    LOOP
        BEGIN
            IF d.estado <> 'LEGALIZADO' THEN
                PERFORM aplicar_transicion_documento(d.documento_id, 'legalizar_datos', d.user_id, 'Documento cargado por el Administrador de datos');
            END IF;
            INSERT INTO legalizaciones (documento_version_id, user_id, archivo_id, observacion)
            VALUES (d.version_id, d.user_id, d.archivo_id, 'Documento cargado por el Administrador de datos');
        EXCEPTION WHEN OTHERS THEN
            RAISE NOTICE 'Documento % no se pudo legalizar: %', d.documento_id, SQLERRM;
        END;
    END LOOP;
END $$;

COMMIT;
