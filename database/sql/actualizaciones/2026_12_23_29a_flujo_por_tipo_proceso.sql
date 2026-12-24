-- =====================================================================
-- 29a: flujo parametrizado por tipo de proceso (idempotente)
-- transiciones_proceso.tipo_proceso_id: NULL = aplica a todos los tipos; con valor, solo a ese tipo y prevalece sobre la de
-- tipo NULL con el mismo estado de origen y codigo. No cambia ninguna transicion existente (todas quedan en NULL).
-- Uso: docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < este_archivo.sql
-- =====================================================================
BEGIN;

ALTER TABLE transiciones_proceso ADD COLUMN IF NOT EXISTS tipo_proceso_id bigint REFERENCES tipos_proceso(id);

DROP INDEX IF EXISTS transiciones_proceso_uq;
CREATE UNIQUE INDEX transiciones_proceso_uq
    ON transiciones_proceso (COALESCE(estado_origen_id, 0), codigo, COALESCE(tipo_proceso_id, 0));

CREATE OR REPLACE FUNCTION fn_hist_crear_proceso() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE v_t bigint;
BEGIN
    SELECT id INTO v_t FROM transiciones_proceso
     WHERE estado_origen_id IS NULL AND estado_destino_id = NEW.estado_proceso_id AND activo
       AND (tipo_proceso_id IS NULL OR tipo_proceso_id = NEW.tipo_proceso_id)
     ORDER BY (tipo_proceso_id IS NULL) LIMIT 1;
    IF v_t IS NULL THEN RAISE EXCEPTION 'El estado inicial del proceso no es valido'; END IF;
    INSERT INTO historial_estados_proceso
        (proceso_id, transicion_id, estado_origen_id, estado_destino_id, estado_macro_id, user_id)
    VALUES (NEW.id, v_t, NULL, NEW.estado_proceso_id, NEW.estado_macro_id, NEW.creado_por);
    RETURN NEW;
END $$;

CREATE OR REPLACE FUNCTION aplicar_transicion_proceso(
    p_proceso_id bigint, p_codigo text, p_user_id bigint, p_comentario text DEFAULT NULL
) RETURNS bigint
LANGUAGE plpgsql AS $$
DECLARE
    v_p procesos%ROWTYPE; v_t transiciones_proceso%ROWTYPE; v_perm permisos%ROWTYPE;
    v_fase bigint; v_err text; v_falta text; v_hist bigint;
BEGIN
    SELECT * INTO v_p FROM procesos WHERE id = p_proceso_id AND deleted_at IS NULL FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'El proceso % no existe', p_proceso_id; END IF;

    SELECT * INTO v_t FROM transiciones_proceso
     WHERE estado_origen_id = v_p.estado_proceso_id AND codigo = p_codigo AND activo
       AND (tipo_proceso_id IS NULL OR tipo_proceso_id = v_p.tipo_proceso_id)
     ORDER BY (tipo_proceso_id IS NULL) LIMIT 1;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'La transicion "%" no esta permitida desde el estado actual', p_codigo;
    END IF;

    SELECT * INTO v_perm FROM permisos WHERE id = v_t.permiso_id;
    SELECT fase_id INTO v_fase FROM estados_macro WHERE id = v_p.estado_macro_id;

    IF NOT usuario_puede(p_user_id, v_t.permiso_id, v_fase) THEN
        RAISE EXCEPTION 'El usuario no tiene el permiso % en esta fase', v_perm.codigo
            USING ERRCODE = 'insufficient_privilege';
    END IF;
    IF v_perm.requiere_asignacion AND NOT EXISTS (
        SELECT 1 FROM asignaciones_proceso a
         WHERE a.proceso_id = v_p.id AND a.user_id = p_user_id AND a.activo) THEN
        RAISE EXCEPTION 'El usuario no esta asignado a este proceso'
            USING ERRCODE = 'insufficient_privilege';
    END IF;
    IF v_t.requiere_comentario AND COALESCE(btrim(p_comentario), '') = '' THEN
        RAISE EXCEPTION 'La transicion "%" exige un comentario', p_codigo;
    END IF;

    SELECT string_agg(td.nombre, ', ') INTO v_falta
      FROM transicion_proceso_requisitos rq
      JOIN tipos_documento td   ON td.id = rq.tipo_documento_id
      JOIN estados_documento em ON em.id = rq.estado_documento_minimo_id
     WHERE rq.transicion_id = v_t.id
       AND NOT EXISTS (
            SELECT 1 FROM documentos d JOIN estados_documento ed ON ed.id = d.estado_documento_id
             WHERE d.proceso_id = v_p.id AND d.tipo_documento_id = rq.tipo_documento_id
               AND d.deleted_at IS NULL AND ed.grupo <> 'anulado' AND ed.orden >= em.orden
               AND EXISTS (SELECT 1 FROM documento_versiones dv WHERE dv.documento_id = d.id));
    IF v_falta IS NOT NULL THEN
        RAISE EXCEPTION 'Faltan documentos requeridos: %', v_falta;
    END IF;

    v_err := fn_validar_proceso(v_p.id, v_t.validaciones);
    IF v_err IS NOT NULL THEN RAISE EXCEPTION '%', v_err; END IF;

    PERFORM set_config('app.transicion_en_curso', 'procesos', true);
    UPDATE procesos
       SET estado_proceso_id = v_t.estado_destino_id,
           estado_macro_id   = COALESCE(v_t.estado_macro_destino_id, estado_macro_id),
           ciclo             = CASE WHEN COALESCE((v_t.validaciones->>'incrementa_ciclo')::boolean, false)
                                    THEN ciclo + 1 ELSE ciclo END,
           updated_at        = now()
     WHERE id = v_p.id;
    PERFORM set_config('app.transicion_en_curso', '', true);

    INSERT INTO historial_estados_proceso
        (proceso_id, transicion_id, estado_origen_id, estado_destino_id, estado_macro_id, user_id, comentario)
    SELECT v_p.id, v_t.id, v_p.estado_proceso_id, v_t.estado_destino_id, pr.estado_macro_id, p_user_id, p_comentario
      FROM procesos pr WHERE pr.id = v_p.id
    RETURNING id INTO v_hist;

    INSERT INTO auditoria (user_id, evento, entidad, entidad_id, valores_anteriores, valores_nuevos)
    VALUES (p_user_id, 'proceso.transicion', 'procesos', v_p.id,
            jsonb_build_object('estado_proceso_id', v_p.estado_proceso_id),
            jsonb_build_object('estado_proceso_id', v_t.estado_destino_id, 'transicion', v_t.codigo));
    RETURN v_hist;
END $$;

CREATE OR REPLACE FUNCTION aplicar_transicion_documento(
    p_documento_id bigint, p_codigo text, p_user_id bigint, p_comentario text DEFAULT NULL
) RETURNS bigint
LANGUAGE plpgsql AS $$
DECLARE
    v_d documentos%ROWTYPE; v_t transiciones_documento%ROWTYPE; v_perm permisos%ROWTYPE;
    v_fase bigint; v_hist bigint;
BEGIN
    SELECT * INTO v_d FROM documentos WHERE id = p_documento_id AND deleted_at IS NULL FOR UPDATE;
    IF NOT FOUND THEN RAISE EXCEPTION 'El documento % no existe', p_documento_id; END IF;

    SELECT * INTO v_t FROM transiciones_documento
     WHERE estado_origen_id = v_d.estado_documento_id AND codigo = p_codigo AND activo;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'La transicion "%" no esta permitida desde el estado actual del documento', p_codigo;
    END IF;

    SELECT * INTO v_perm FROM permisos WHERE id = v_t.permiso_id;
    SELECT em.fase_id INTO v_fase FROM procesos p JOIN estados_macro em ON em.id = p.estado_macro_id
     WHERE p.id = v_d.proceso_id;

    -- "Otros documentos": quien tiene "Subir documentos" puede eliminar los que cargo el mismo
    IF NOT usuario_puede(p_user_id, v_t.permiso_id, v_fase)
       AND NOT (p_codigo = 'anular' AND v_d.creado_por = p_user_id
                AND (SELECT codigo FROM tipos_documento WHERE id = v_d.tipo_documento_id) = 'OTROS'
                AND usuario_puede(p_user_id, (SELECT id FROM permisos WHERE codigo = 'documentos.subir'), v_fase)) THEN
        RAISE EXCEPTION 'El usuario no tiene el permiso % en esta fase', v_perm.codigo
            USING ERRCODE = 'insufficient_privilege';
    END IF;
    IF v_perm.requiere_asignacion AND NOT EXISTS (
        SELECT 1 FROM asignaciones_documento a
         WHERE a.documento_id = v_d.id AND a.user_id = p_user_id AND a.activo) THEN
        RAISE EXCEPTION 'El documento no esta asignado al usuario'
            USING ERRCODE = 'insufficient_privilege';
    END IF;
    IF v_t.requiere_comentario AND COALESCE(btrim(p_comentario), '') = '' THEN
        RAISE EXCEPTION 'La transicion "%" exige un comentario', p_codigo;
    END IF;
    IF COALESCE((v_t.validaciones->>'tipo_sin_revision')::boolean, false)
       AND (SELECT requiere_revision FROM tipos_documento WHERE id = v_d.tipo_documento_id) THEN
        RAISE EXCEPTION 'Este tipo de documento exige revision';
    END IF;
    IF COALESCE((v_t.validaciones->>'requiere_version')::boolean, false) AND v_d.version_actual_id IS NULL THEN
        RAISE EXCEPTION 'El documento no tiene ninguna version cargada';
    END IF;

    PERFORM set_config('app.transicion_en_curso', 'documentos', true);
    UPDATE documentos SET estado_documento_id = v_t.estado_destino_id, updated_at = now() WHERE id = v_d.id;
    PERFORM set_config('app.transicion_en_curso', '', true);

    INSERT INTO historial_estados_documento
        (documento_id, transicion_id, estado_origen_id, estado_destino_id, user_id, comentario)
    VALUES (v_d.id, v_t.id, v_d.estado_documento_id, v_t.estado_destino_id, p_user_id, p_comentario)
    RETURNING id INTO v_hist;

    -- Un documento eliminado (anulado) queda tambien en el historial de estados del proceso
    IF p_codigo = 'anular' THEN
        INSERT INTO historial_estados_proceso
            (proceso_id, transicion_id, estado_origen_id, estado_destino_id, estado_macro_id, user_id, comentario)
        SELECT p.id,
               (SELECT id FROM transiciones_proceso WHERE codigo = 'eliminar_documento' AND estado_origen_id IS NULL AND tipo_proceso_id IS NULL),
               p.estado_proceso_id, p.estado_proceso_id, p.estado_macro_id, p_user_id,
               format('Documento eliminado: %s (%s). Motivo: %s', v_d.titulo,
                      (SELECT nombre FROM tipos_documento WHERE id = v_d.tipo_documento_id), COALESCE(NULLIF(btrim(p_comentario), ''), '-'))
          FROM procesos p WHERE p.id = v_d.proceso_id;
    END IF;
    RETURN v_hist;
END $$;

COMMIT;
