-- Entrega 20i: cierre de la ejecucion en el sistema SOCE.
--   * Administrador de Contrato: «Cerrar en el sistema SOCE» (ADMINISTRACION_CONTRATO -> PENDIENTE_CIERRE_SOCE); exige el plan de
--     entregas y al menos un documento de su gestion. Desde ese estado ya no puede registrar nada.
--   * Analista de Compras asignado: «Cierre en el sistema SOCE» (PENDIENTE_CIERRE_SOCE -> CERRADO_SOCE, fase Finalizado), con observacion.
--   «Finalizar con Acta Definitiva» y «Terminar contrato» quedan sin boton (las transiciones se conservan para los procesos ya cerrados).
-- Idempotente. Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_15_20i_cierre_soce.sql
BEGIN;

-- Regla de validacion nueva: requiere_documento_gestion
CREATE OR REPLACE FUNCTION fn_validar_proceso(p_id bigint, p_reglas jsonb) RETURNS text
LANGUAGE plpgsql STABLE AS $$
DECLARE
    v_p procesos%ROWTYPE; r record;
    v_pubs int; v_ofs int; v_min int; v_dec text; v_msg text;
BEGIN
    SELECT * INTO v_p FROM procesos WHERE id = p_id;
    SELECT count(*) INTO v_pubs FROM publicaciones WHERE proceso_id = p_id AND ciclo = v_p.ciclo;
    SELECT count(*) INTO v_ofs
      FROM ofertas o JOIN publicaciones pu ON pu.id = o.publicacion_id
     WHERE o.proceso_id = p_id AND pu.ciclo = v_p.ciclo AND o.deleted_at IS NULL;
    v_min := COALESCE(parametro_entero('minimo_proformas'), 3);

    FOR r IN SELECT key, value FROM jsonb_each(p_reglas) LOOP
        CASE r.key
        WHEN 'incrementa_ciclo' THEN NULL;
        WHEN 'sin_observaciones_pendientes' THEN
            IF EXISTS (SELECT 1 FROM observaciones ob
                        JOIN revisiones rv ON rv.id = ob.revision_id
                        JOIN documento_versiones dv ON dv.id = rv.documento_version_id
                        JOIN documentos d ON d.id = dv.documento_id
                       WHERE d.proceso_id = p_id AND d.deleted_at IS NULL AND ob.tipo = 'observacion'
                         AND NOT EXISTS (SELECT 1 FROM correcciones c WHERE c.observacion_id = ob.id)) THEN
                RETURN 'Existen observaciones pendientes de correccion';
            END IF;
        WHEN 'requiere_codigo' THEN
            IF v_p.codigo IS NULL THEN RETURN 'El proceso debe tener codigo antes de esta transicion'; END IF;
        WHEN 'requiere_responsable' THEN
            IF NOT EXISTS (SELECT 1 FROM asignaciones_proceso a JOIN roles ro ON ro.id = a.rol_id
                            WHERE a.proceso_id = p_id AND a.activo AND ro.codigo = r.value #>> '{}') THEN
                RETURN format('El proceso no tiene responsable asignado con el rol %s', r.value #>> '{}');
            END IF;
        WHEN 'requiere_documentos_legalizados' THEN
            IF EXISTS (SELECT 1 FROM documentos d
                         JOIN tipos_documento t ON t.id = d.tipo_documento_id
                         JOIN estados_documento e ON e.id = d.estado_documento_id
                        WHERE d.proceso_id = p_id AND d.deleted_at IS NULL AND t.requiere_legalizacion
                          AND e.codigo NOT IN ('LEGALIZADO','ANULADO')) THEN
                RETURN 'Hay documentos pendientes de legalizar'; END IF;
            IF NOT EXISTS (SELECT 1 FROM documentos d
                             JOIN estados_documento e ON e.id = d.estado_documento_id
                            WHERE d.proceso_id = p_id AND d.deleted_at IS NULL AND e.codigo = 'LEGALIZADO') THEN
                RETURN 'No hay documentos legalizados'; END IF;
        WHEN 'requiere_solicitud_publicacion' THEN
            IF NOT proceso_tiene_solicitud_remitida(p_id) THEN
                RETURN 'Compras aun no registra el memorando de solicitud de publicacion de la ronda de este proceso'; END IF;
        WHEN 'asignacion_desde_estado_actual' THEN
            IF NOT proceso_tiene_asignacion_desde_estado(p_id, r.value #>> '{}') THEN
                RETURN 'El Jefe de Compras debe asignar nuevamente al analista para esta etapa'; END IF;
        WHEN 'requiere_publicacion' THEN
            IF v_pubs = 0 THEN RETURN 'No existe una publicacion registrada en el ciclo actual'; END IF;
        WHEN 'decision_ofertas' THEN
            v_dec := decision_ofertas_proceso(p_id);
            IF v_dec IS NULL THEN RETURN 'Aun no se registraron las ofertas de la ultima publicacion'; END IF;
            IF v_dec <> r.value #>> '{}' THEN
                RETURN format('La decision del flujo de ofertas es "%s", no "%s"', v_dec, r.value #>> '{}'); END IF;
        WHEN 'ofertas_menor_a' THEN
            IF v_ofs >= COALESCE(parametro_entero(r.value #>> '{}'), v_min) THEN
                RETURN 'Ya se alcanzo el numero de ofertas requerido'; END IF;
        WHEN 'ofertas_para_comision' THEN
            IF v_ofs < v_min THEN
                RETURN 'No se cumple el numero de ofertas para enviar a comision'; END IF;
        WHEN 'requiere_devolucion_registrada' THEN
            IF NOT EXISTS (SELECT 1 FROM devoluciones WHERE proceso_id = p_id AND ciclo = v_p.ciclo) THEN
                RETURN 'Debe registrar la devolucion (memorando) antes de la transicion'; END IF;
        WHEN 'devolucion_permite_reapertura' THEN
            IF NOT COALESCE((SELECT reapertura_permitida FROM devoluciones
                              WHERE proceso_id = p_id AND ciclo = v_p.ciclo
                              ORDER BY id DESC LIMIT 1), false) THEN
                RETURN 'La devolucion no autoriza la reapertura del proceso'; END IF;
        WHEN 'requiere_designacion' THEN
            IF NOT EXISTS (SELECT 1 FROM designaciones WHERE proceso_id = p_id) THEN
                RETURN 'No existe una designacion registrada'; END IF;
        WHEN 'requiere_oferta_seleccionada' THEN
            IF NOT EXISTS (SELECT 1 FROM ofertas o JOIN estados_oferta eo ON eo.id = o.estado_oferta_id
                            WHERE o.proceso_id = p_id AND o.deleted_at IS NULL AND eo.resultado = 'favorable') THEN
                RETURN 'No existe una oferta seleccionada'; END IF;
        WHEN 'requiere_orden_compra' THEN
            IF NOT EXISTS (SELECT 1 FROM ordenes_compra WHERE proceso_id = p_id) THEN
                RETURN 'No existe una orden de compra registrada (numero y fecha)'; END IF;
        WHEN 'requiere_documento_gestion' THEN
            -- el Administrador de Contrato debe haber cargado al menos un documento de su gestion antes de cerrar en SOCE
            IF NOT EXISTS (SELECT 1 FROM documentos d JOIN tipos_documento td ON td.id = d.tipo_documento_id
                            WHERE d.proceso_id = p_id AND d.deleted_at IS NULL
                              AND td.codigo IN ('ACTA_ENTREGA_RECEPCION_PROVISIONAL','ACTA_LIBERACION','DOCUMENTO_ENTREGA','SOLICITUD_PAGO','DOCUMENTO_GESTION_CONTRATO','RECEPCION_TECNICA','ACTA_RECEPCION_CENTRO_LOGISTICO','ACTA_RECEPCION_ORIGEN','ACTA_REGULARIZACION','ACTA_PARCIAL_DEFINITIVA','ORDEN_DISTRIBUCION','PROPUESTA_ENTREGA','DOCUMENTO_SANITARIO_LOTE','FACTURA','INFORME_ADMINISTRACION')) THEN
                RETURN 'Registre al menos un documento de la gestion del contrato antes de cerrar en el sistema SOCE'; END IF;
        WHEN 'requiere_plan_entregas' THEN
            v_msg := fn_error_plan_entregas((SELECT id FROM ordenes_compra WHERE proceso_id = p_id ORDER BY id DESC LIMIT 1));
            IF v_msg IS NOT NULL THEN RETURN v_msg; END IF;
        ELSE
            RETURN format('Regla de validacion desconocida: %s', r.key);
        END CASE;
    END LOOP;
    RETURN NULL;
END $$;

-- Estados nuevos
INSERT INTO estados_proceso (codigo, nombre, orden, es_inicial, es_final)
SELECT m.codigo, m.nombre, m.orden, false, m.final
  FROM (VALUES ('PENDIENTE_CIERRE_SOCE','Pendiente cierre en SOCE',22,false), ('CERRADO_SOCE','Cerrado en SOCE',23,true)) AS m(codigo, nombre, orden, final)
 WHERE NOT EXISTS (SELECT 1 FROM estados_proceso e WHERE e.codigo = m.codigo);

-- Permiso del analista y descripcion del permiso del Administrador
INSERT INTO permisos (codigo, nombre, modulo, requiere_asignacion)
SELECT 'ejecucion.cierre_soce', 'Cierre en el sistema SOCE (analista de Compras asignado)', 'ejecucion', true
 WHERE NOT EXISTS (SELECT 1 FROM permisos WHERE codigo = 'ejecucion.cierre_soce');
UPDATE permisos SET nombre = 'Cerrar la gestion del contrato en el sistema SOCE (Administrador de Contrato)', updated_at = now()
 WHERE codigo = 'ejecucion.finalizar';

INSERT INTO rol_permiso (rol_id, permiso_id)
SELECT r.id, p.id FROM roles r, permisos p
 WHERE r.codigo IN ('COMPRAS_ANALISTA', 'ADMIN') AND p.codigo = 'ejecucion.cierre_soce'
ON CONFLICT DO NOTHING;

-- Transiciones nuevas
INSERT INTO transiciones_proceso (estado_origen_id, estado_destino_id, codigo, nombre, estado_macro_destino_id, permiso_id, requiere_comentario, validaciones)
SELECT eo.id, ed.id, m.codigo, m.nombre, (SELECT id FROM estados_macro WHERE codigo = m.macro), p.id, m.coment, m.reglas::jsonb
  FROM (VALUES
    ('ADMINISTRACION_CONTRATO','PENDIENTE_CIERRE_SOCE','cerrar_en_soce','Cerrar en el sistema SOCE',NULL,'ejecucion.finalizar',false,'{"requiere_plan_entregas": true, "requiere_documento_gestion": true}'),
    ('PENDIENTE_CIERRE_SOCE','CERRADO_SOCE','cierre_soce','Cierre en el sistema SOCE','FINALIZADO','ejecucion.cierre_soce',true,'{}')
  ) AS m(origen, destino, codigo, nombre, macro, permiso, coment, reglas)
  JOIN estados_proceso eo ON eo.codigo = m.origen
  JOIN estados_proceso ed ON ed.codigo = m.destino
  JOIN permisos p ON p.codigo = m.permiso
 WHERE NOT EXISTS (SELECT 1 FROM transiciones_proceso x WHERE x.codigo = m.codigo AND x.estado_origen_id = eo.id);

COMMIT;
