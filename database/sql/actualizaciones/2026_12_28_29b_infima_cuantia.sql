-- Entrega 29b: tipo de proceso «Infima Cuantia» (mismo flujo que Abastecimiento Centralizado, sin comision).
-- - Tipo de proceso IC (codigo IC-AILEP-AAAA-NNN, contador propio por anio).
-- - Estado nuevo «En estudio de mercado»: reemplaza a «En designacion de comision» y «En comision tecnica».
-- - Transiciones propias del tipo (29a): Publicado -> En estudio de mercado -> Para certificaciones / Para reapertura.
--   Despues de la seleccion el flujo es el mismo (certificaciones, check list, orden de compra, contractual).
-- - El analista de Compras asignado registra el estudio de mercado (informe de seleccion o de devolucion) y elige la oferta ganadora.
-- Idempotente.
BEGIN;

-- La ganadora la elige el analista en «En estudio de mercado» (antes solo la comision tecnica)
CREATE OR REPLACE FUNCTION aplicar_transicion_oferta(
    p_oferta_id bigint, p_codigo text, p_user_id bigint, p_comentario text DEFAULT NULL
) RETURNS bigint
LANGUAGE plpgsql AS $$
DECLARE
    v_o ofertas%ROWTYPE; v_t transiciones_oferta%ROWTYPE; v_perm permisos%ROWTYPE;
    v_fase bigint; v_hist bigint; v_ok boolean;
BEGIN
    SELECT * INTO v_o FROM ofertas WHERE id = p_oferta_id AND deleted_at IS NULL FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'La oferta % no existe', p_oferta_id; END IF;

    SELECT * INTO v_t FROM transiciones_oferta
     WHERE estado_origen_id = v_o.estado_oferta_id AND codigo = p_codigo AND activo;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'La transicion "%" no esta permitida desde el estado actual de la oferta', p_codigo;
    END IF;

    SELECT * INTO v_perm FROM permisos WHERE id = v_t.permiso_id;
    SELECT em.fase_id INTO v_fase FROM procesos p JOIN estados_macro em ON em.id = p.estado_macro_id
     WHERE p.id = v_o.proceso_id;

    -- Infima cuantia: en «En estudio de mercado» el analista asignado (permiso procesos.remitir_estudio_mercado) elige la
    -- ganadora en lugar de la comision tecnica
    v_ok := usuario_puede(p_user_id, v_t.permiso_id, v_fase);
    IF NOT v_ok AND p_codigo IN ('seleccionar_ganadora', 'no_seleccionada') AND EXISTS (
        SELECT 1 FROM procesos p JOIN estados_proceso ep ON ep.id = p.estado_proceso_id
         WHERE p.id = v_o.proceso_id AND ep.codigo = 'ESTUDIO_MERCADO') THEN
        v_ok := usuario_puede(p_user_id, (SELECT id FROM permisos WHERE codigo = 'procesos.remitir_estudio_mercado'), v_fase);
    END IF;
    IF NOT v_ok THEN
        RAISE EXCEPTION 'El usuario no tiene el permiso % en esta fase', v_perm.codigo
            USING ERRCODE = 'insufficient_privilege';
    END IF;
    IF v_perm.requiere_asignacion AND NOT EXISTS (
        SELECT 1 FROM asignaciones_proceso a
         WHERE a.proceso_id = v_o.proceso_id AND a.user_id = p_user_id AND a.activo) THEN
        RAISE EXCEPTION 'El usuario no esta asignado al proceso de esta oferta'
            USING ERRCODE = 'insufficient_privilege';
    END IF;
    IF v_t.requiere_comentario AND COALESCE(btrim(p_comentario), '') = '' THEN
        RAISE EXCEPTION 'La transicion "%" exige un comentario', p_codigo;
    END IF;

    PERFORM set_config('app.transicion_en_curso', 'ofertas', true);
    UPDATE ofertas SET estado_oferta_id = v_t.estado_destino_id, updated_at = now() WHERE id = v_o.id;
    PERFORM set_config('app.transicion_en_curso', '', true);

    INSERT INTO historial_estados_oferta
        (oferta_id, transicion_id, estado_origen_id, estado_destino_id, user_id, comentario)
    VALUES (v_o.id, v_t.id, v_o.estado_oferta_id, v_t.estado_destino_id, p_user_id, p_comentario)
    RETURNING id INTO v_hist;
    RETURN v_hist;
END $$;

INSERT INTO estados_proceso (codigo, nombre, orden, es_inicial, es_final)
SELECT 'ESTUDIO_MERCADO', 'En estudio de mercado', 10, false, false
 WHERE NOT EXISTS (SELECT 1 FROM estados_proceso WHERE codigo = 'ESTUDIO_MERCADO');

INSERT INTO tipos_proceso (codigo, nombre, prefijo)
SELECT 'INFIMA_CUANTIA', 'Ínfima Cuantía', 'IC'
 WHERE NOT EXISTS (SELECT 1 FROM tipos_proceso WHERE codigo = 'INFIMA_CUANTIA');

-- Documentos fijos del tipo (los mismos de Abastecimiento Centralizado; el archivo lo carga el administrador)
INSERT INTO documentos_fijos (tipo_proceso_id, codigo, nombre, extensiones_permitidas, es_plantilla, orden)
SELECT ic.id, d.codigo, d.nombre, d.extensiones_permitidas, d.es_plantilla, d.orden
  FROM tipos_proceso ic
  JOIN tipos_proceso ab ON ab.codigo = 'ABASTECIMIENTO_CENTRALIZADO'
  JOIN documentos_fijos d ON d.tipo_proceso_id = ab.id
 WHERE ic.codigo = 'INFIMA_CUANTIA'
   AND NOT EXISTS (SELECT 1 FROM documentos_fijos x WHERE x.tipo_proceso_id = ic.id AND x.codigo = d.codigo);

INSERT INTO permisos (codigo, nombre, modulo, requiere_asignacion)
SELECT 'procesos.remitir_estudio_mercado', 'Remitir el estudio de mercado (informe de seleccion o devolucion de infima cuantia)', 'procesos', true
 WHERE NOT EXISTS (SELECT 1 FROM permisos WHERE codigo = 'procesos.remitir_estudio_mercado');

INSERT INTO rol_permiso (rol_id, permiso_id)
SELECT r.id, p.id FROM roles r JOIN permisos p ON p.codigo = 'procesos.remitir_estudio_mercado'
 WHERE r.codigo = 'COMPRAS_ANALISTA'
   AND NOT EXISTS (SELECT 1 FROM rol_permiso x WHERE x.rol_id = r.id AND x.permiso_id = p.id);

-- Informe del analista (en este tipo la seleccion de proveedor se conoce como «estudio de mercado»).
-- No se reutiliza ESTUDIO_MERCADO: ese es el documento que carga la unidad requirente en la fase Preparatoria.
INSERT INTO tipos_documento (codigo, nombre, fase_id, etapa_id, rol_generador_id, rol_revisor_id, requiere_revision, requiere_aprobacion, requiere_legalizacion, extensiones_permitidas)
SELECT 'ESTUDIO_MERCADO_SELECCION', 'Estudio de mercado (informe de seleccion de proveedor)', f.id, e.id, rg.id, NULL, false, false, false, 'pdf'
  FROM fases f
  JOIN etapas e ON e.fase_id = f.id AND e.codigo = 'EVALUACION'
  JOIN roles rg ON rg.codigo = 'COMPRAS_ANALISTA'
 WHERE f.codigo = 'PRECONTRACTUAL'
   AND NOT EXISTS (SELECT 1 FROM tipos_documento WHERE codigo = 'ESTUDIO_MERCADO_SELECCION');

-- Transiciones del tipo (prevalecen sobre las genericas del mismo codigo y origen)
INSERT INTO transiciones_proceso
  (estado_origen_id, estado_destino_id, codigo, nombre, estado_macro_destino_id, permiso_id, requiere_comentario, validaciones, tipo_proceso_id)
SELECT eo.id, ed.id, m.codigo, m.nombre, em.id, p.id, false, m.reglas::jsonb, tp.id
  FROM (VALUES
    -- reemplaza a «Solicitar designacion de comision»: sin comision, pasa directo a estudio de mercado
    ('PUBLICADO','ESTUDIO_MERCADO','solicitar_designacion_comision','Remitir a estudio de mercado','PRECONTRACTUAL','procesos.autorizar_transicion','{"decision_ofertas": "remitir"}'),
    ('ESTUDIO_MERCADO','PARA_REAPERTURA','remitir_informe_devolucion','Remitir estudio de mercado (devolucion)','PREPARATORIA','procesos.remitir_estudio_mercado','{"requiere_devolucion_registrada": true}'),
    ('ESTUDIO_MERCADO','PARA_CERTIFICACIONES','remitir_informe_seleccion','Remitir estudio de mercado (seleccion de proveedor)',NULL,'procesos.remitir_estudio_mercado','{}')
  ) AS m(origen, destino, codigo, nombre, macro, permiso, reglas)
  JOIN tipos_proceso tp        ON tp.codigo = 'INFIMA_CUANTIA'
  JOIN estados_proceso eo      ON eo.codigo = m.origen
  JOIN estados_proceso ed      ON ed.codigo = m.destino
  LEFT JOIN estados_macro em   ON em.codigo = m.macro
  JOIN permisos p              ON p.codigo = m.permiso
 WHERE NOT EXISTS (SELECT 1 FROM transiciones_proceso x
                    WHERE x.estado_origen_id = eo.id AND x.codigo = m.codigo AND x.tipo_proceso_id = tp.id);

-- Documentos exigidos (PDF legalizados)
INSERT INTO transicion_proceso_requisitos (transicion_id, tipo_documento_id, estado_documento_minimo_id)
SELECT t.id, td.id, (SELECT id FROM estados_documento WHERE codigo = 'LEGALIZADO')
  FROM transiciones_proceso t
  JOIN tipos_proceso tp ON tp.id = t.tipo_proceso_id AND tp.codigo = 'INFIMA_CUANTIA'
  CROSS JOIN tipos_documento td
 WHERE ((t.codigo = 'solicitar_designacion_comision' AND td.codigo IN ('NECESIDAD_CONTRATACION_FINALIZADA','ACTA_RECEPCION_PROFORMAS'))
     OR (t.codigo = 'remitir_informe_devolucion' AND td.codigo IN ('MEMORANDO_REMISION_INFORME','INFORME_RECOMENDACION_DEVOLUCION','VALIDACION_FIRMAS_INFORME'))
     OR (t.codigo = 'remitir_informe_seleccion' AND td.codigo IN ('MEMORANDO_REMISION_INFORME','ESTUDIO_MERCADO_SELECCION','VALIDACION_FIRMAS_INFORME')))
   AND NOT EXISTS (SELECT 1 FROM transicion_proceso_requisitos x WHERE x.transicion_id = t.id AND x.tipo_documento_id = td.id);

COMMIT;
