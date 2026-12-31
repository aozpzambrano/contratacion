-- =====================================================================
-- Pruebas funcionales del esquema (se ejecutan en una transaccion y se revierten)
-- Uso: psql -v ON_ERROR_STOP=1 -f 02_pruebas_esquema.sql
-- =====================================================================
BEGIN;

-- Todo proceso pertenece a una ronda: las pruebas usan esta ronda por defecto
INSERT INTO rondas_contratacion (nombre,anio) VALUES ('Ronda de pruebas',2026);

CREATE FUNCTION pg_temp.falla(p_sql text, p_frag text) RETURNS void LANGUAGE plpgsql AS $$
BEGIN
    EXECUTE p_sql;
    RAISE EXCEPTION 'SE_ESPERABA_ERROR "%" pero tuvo exito: %', p_frag, p_sql;
EXCEPTION WHEN OTHERS THEN
    IF SQLERRM LIKE 'SE_ESPERABA_ERROR%' THEN RAISE; END IF;
    IF position(p_frag IN SQLERRM) = 0 THEN
        RAISE EXCEPTION 'Error distinto del esperado. Esperado "%" y se obtuvo "%"', p_frag, SQLERRM;
    END IF;
END $$;

CREATE FUNCTION pg_temp.verifica(p_cond boolean, p_msg text) RETURNS void LANGUAGE plpgsql AS $$
BEGIN
    IF NOT COALESCE(p_cond, false) THEN RAISE EXCEPTION 'FALLO: %', p_msg; END IF;
    RAISE NOTICE 'OK: %', p_msg;
END $$;

-- Carga un documento con una version (archivo) para un proceso
CREATE FUNCTION pg_temp.cargar_documento(p_proceso bigint, p_tipo text, p_user bigint, p_con_version boolean DEFAULT true)
RETURNS bigint LANGUAGE plpgsql AS $$
DECLARE v_d bigint; v_a bigint;
BEGIN
    INSERT INTO documentos (proceso_id,tipo_documento_id,estado_documento_id,titulo,creado_por)
        VALUES (p_proceso,(SELECT id FROM tipos_documento WHERE codigo=p_tipo),
                (SELECT id FROM estados_documento WHERE codigo='BORRADOR'),p_tipo,p_user) RETURNING id INTO v_d;
    IF p_con_version THEN
        INSERT INTO archivos (disco,ruta,nombre_original,nombre_interno,extension,mime,tamano_bytes,hash_sha256,user_id)
            VALUES ('documentos','x/'||v_d||'.pdf',p_tipo||'.pdf',gen_random_uuid()||'.pdf','pdf','application/pdf',10,repeat('c',64),p_user)
            RETURNING id INTO v_a;
        INSERT INTO documento_versiones (documento_id,numero_version,archivo_id,user_id) VALUES (v_d,0,v_a,p_user);
    END IF;
    RETURN v_d;
END $$;

DO $prueba$
DECLARE
    u_ur bigint; u_cj bigint; u_ca bigint; u_ct bigint; u_ac bigint; u_cn bigint; u_ja bigint; u_x bigint;
    v_p bigint; v_p2 bigint; v_p3 bigint; v_p4 bigint; v_tmp bigint; v_d2 bigint; v_ver2 bigint; v_it1 bigint; v_it2 bigint;
    v_pub1 bigint; v_pub2 bigint; v_d bigint; v_arch bigint; v_ver bigint; v_rev bigint; v_obs bigint;
    v_prov bigint[]; v_of bigint[]; v_oc bigint; v_ent bigint; i int;
    f_prep bigint; f_pre bigint; f_con bigint;
    v_cod text; v_cod2 text; v_cod3 text;
    v_sol bigint; v_tp bigint; v_mac bigint; v_ini bigint; v_doc_tipo bigint; v_est_oferta bigint; v_td bigint;
BEGIN
    SELECT id INTO f_prep FROM fases WHERE codigo='PREPARATORIA';
    SELECT id INTO f_pre  FROM fases WHERE codigo='PRECONTRACTUAL';
    SELECT id INTO f_con  FROM fases WHERE codigo='CONTRACTUAL';

    -- Usuarios y roles
    INSERT INTO users (name,email) VALUES ('Unidad Req','ur@t.ec') RETURNING id INTO u_ur;
    INSERT INTO users (name,email) VALUES ('Jefe Compras','cj@t.ec') RETURNING id INTO u_cj;
    INSERT INTO users (name,email) VALUES ('Analista','ca@t.ec') RETURNING id INTO u_ca;
    INSERT INTO users (name,email) VALUES ('Comision','ct@t.ec') RETURNING id INTO u_ct;
    INSERT INTO users (name,email) VALUES ('Admin Contrato','ac@t.ec') RETURNING id INTO u_ac;
    INSERT INTO users (name,email) VALUES ('Contractual','cn@t.ec') RETURNING id INTO u_cn;
    INSERT INTO users (name,email) VALUES ('Jefe Administradores','ja@t.ec') RETURNING id INTO u_ja;
    INSERT INTO users (name,email) VALUES ('Sin Rol','x@t.ec') RETURNING id INTO u_x;
    INSERT INTO usuario_rol SELECT u, r.id FROM (VALUES (u_ur,'UNIDAD_REQUIRENTE'),(u_cj,'COMPRAS_JEFE'),
        (u_ca,'COMPRAS_ANALISTA'),(u_ct,'COMISION_TECNICA'),(u_ac,'ADMIN_CONTRATO'),
        (u_cn,'CONTRACTUAL'),(u_ja,'JEFE_ADMIN_CONTRATO')) m(u,rol)
        JOIN roles r ON r.codigo = m.rol;

    SELECT id INTO v_tp  FROM tipos_proceso LIMIT 1;
    SELECT id INTO v_mac FROM estados_macro WHERE codigo='PREPARATORIA';
    SELECT id INTO v_ini FROM estados_proceso WHERE codigo='INICIO';

    -- 1. Crear proceso: genera historial inicial
    INSERT INTO procesos (tipo_proceso_id, objeto_contratacion, estado_macro_id, estado_proceso_id, creado_por,ronda_id)
    VALUES (v_tp, 'Adquisicion de canulas', v_mac, v_ini, u_ur,(SELECT id FROM rondas_contratacion WHERE nombre='Ronda de pruebas')) RETURNING id INTO v_p;
    PERFORM pg_temp.verifica((SELECT count(*) FROM historial_estados_proceso WHERE proceso_id=v_p)=1,
        'crear proceso registra historial inicial');
    INSERT INTO proceso_items (proceso_id,numero_linea,cum,descripcion,cantidad) VALUES
        (v_p,1,'12-700-001','Canula adulto',100000) RETURNING id INTO v_it1;
    INSERT INTO proceso_items (proceso_id,numero_linea,cum,descripcion,cantidad) VALUES
        (v_p,2,'12-700-003','Canula neonatal',20000) RETURNING id INTO v_it2;

    -- 2. El estado no se puede cambiar por UPDATE directo
    PERFORM pg_temp.falla(format('UPDATE procesos SET estado_proceso_id=(SELECT id FROM estados_proceso WHERE codigo=%L) WHERE id=%s','PUBLICADO',v_p),
        'solo cambia mediante una transicion');
    PERFORM pg_temp.verifica(true,'UPDATE directo de estado bloqueado');

    -- 3. Autorizacion: permiso, fase y asignacion
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'enviar_a_revision',u_x),'no tiene el permiso');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'enviar_a_revision',u_ur),'no esta asignado');
    INSERT INTO asignaciones_proceso (proceso_id,user_id,rol_id,fase_id,asignado_por)
        SELECT v_p,m.u,r.id,m.f,u_cj FROM (VALUES
            (u_ur,'UNIDAD_REQUIRENTE',f_prep),(u_cj,'COMPRAS_JEFE',f_prep),(u_ca,'COMPRAS_ANALISTA',f_prep),
            (u_ct,'COMISION_TECNICA',f_pre)) m(u,rol,f)
        JOIN roles r ON r.codigo=m.rol;
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'publicar',u_ca),'no esta permitida');
    -- Documentos requeridos para enviar a revision: informe de necesidad y especificaciones tecnicas, con archivo
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'enviar_a_revision',u_ur),'Faltan documentos requeridos');
    v_tmp := pg_temp.cargar_documento(v_p,'INFORME_NECESIDAD',u_ur,false);
    v_tmp := pg_temp.cargar_documento(v_p,'ESPECIFICACIONES_TECNICAS',u_ur);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'enviar_a_revision',u_ur),'Informe de necesidad');
    INSERT INTO archivos (disco,ruta,nombre_original,nombre_interno,extension,mime,tamano_bytes,hash_sha256,user_id)
        VALUES ('documentos','x/inf.pdf','inf.pdf',gen_random_uuid()||'.pdf','pdf','application/pdf',10,repeat('d',64),u_ur) RETURNING id INTO v_arch;
    INSERT INTO documento_versiones (documento_id,numero_version,archivo_id,user_id)
        VALUES ((SELECT id FROM documentos WHERE proceso_id=v_p AND tipo_documento_id=(SELECT id FROM tipos_documento WHERE codigo='INFORME_NECESIDAD')),0,v_arch,u_ur);
    PERFORM pg_temp.verifica(true,'enviar a revision exige ambos documentos con archivo cargado');
    PERFORM aplicar_transicion_proceso(v_p,'enviar_a_revision',u_ur);
    PERFORM pg_temp.verifica((SELECT ep.codigo FROM procesos p JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p)='EN_REVISION',
        'enviar_a_revision -> EN_REVISION con permiso y asignacion');

    -- 4. Ciclo documental: version, revision, observacion, correccion
    -- tipo con revision y, solo para esta prueba, de documento unico por proceso
    UPDATE tipos_documento SET permite_multiples = false WHERE codigo='DOCUMENTACION_COMPLEMENTARIA';
    SELECT id INTO v_doc_tipo FROM tipos_documento WHERE codigo='DOCUMENTACION_COMPLEMENTARIA';
    INSERT INTO documentos (proceso_id,tipo_documento_id,estado_documento_id,titulo,creado_por)
        VALUES (v_p,v_doc_tipo,(SELECT id FROM estados_documento WHERE codigo='BORRADOR'),'Expediente',u_ur) RETURNING id INTO v_d;
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_documento(%s,%L,%s)',v_d,'enviar_a_revision',u_ur),'ninguna version');
    INSERT INTO archivos (disco,ruta,nombre_original,nombre_interno,extension,mime,tamano_bytes,hash_sha256,user_id)
        VALUES ('documentos','1/a.pdf','exp.pdf','uuid-1.pdf','pdf','application/pdf',10,repeat('a',64),u_ur) RETURNING id INTO v_arch;
    INSERT INTO documento_versiones (documento_id,numero_version,archivo_id,user_id) VALUES (v_d,0,v_arch,u_ur) RETURNING id INTO v_ver;
    PERFORM pg_temp.verifica((SELECT numero_version FROM documento_versiones WHERE id=v_ver)=1
        AND (SELECT version_actual_id FROM documentos WHERE id=v_d)=v_ver, 'version 1 numerada y marcada como actual');
    PERFORM aplicar_transicion_documento(v_d,'enviar_a_revision',u_ur);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_documento(%s,%L,%s)',v_d,'iniciar_revision',u_ca),'no esta asignado');
    INSERT INTO asignaciones_documento (documento_id,user_id,tarea,asignado_por) VALUES (v_d,u_ca,'revisar',u_cj);
    INSERT INTO asignaciones_documento (documento_id,user_id,tarea,asignado_por) VALUES (v_d,u_ur,'corregir',u_cj);
    PERFORM aplicar_transicion_documento(v_d,'iniciar_revision',u_ca);
    INSERT INTO revisiones (documento_version_id,numero_revision,revisor_id,resultado) VALUES (v_ver,0,u_ca,'con_observaciones') RETURNING id INTO v_rev;
    INSERT INTO observaciones (revision_id,tipo,texto,user_id) VALUES (v_rev,'observacion','Falta firma',u_ca) RETURNING id INTO v_obs;
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_documento(%s,%L,%s)',v_d,'registrar_observaciones',u_ca),'exige un comentario');
    PERFORM aplicar_transicion_documento(v_d,'registrar_observaciones',u_ca,'Falta firma');
    PERFORM aplicar_transicion_proceso(v_p,'solicitar_correcciones',u_ca,'Ver observaciones');
    PERFORM aplicar_transicion_documento(v_d,'iniciar_correccion',u_ur);
    INSERT INTO archivos (disco,ruta,nombre_original,nombre_interno,extension,mime,tamano_bytes,hash_sha256,user_id)
        VALUES ('documentos','1/b.pdf','exp2.pdf','uuid-2.pdf','pdf','application/pdf',12,repeat('b',64),u_ur) RETURNING id INTO v_arch;
    INSERT INTO documento_versiones (documento_id,numero_version,archivo_id,user_id) VALUES (v_d,0,v_arch,u_ur) RETURNING id INTO v_ver;
    PERFORM pg_temp.verifica((SELECT numero_version FROM documento_versiones WHERE id=v_ver)=2,
        'la correccion crea la version 2 sin sobrescribir la 1');
    PERFORM aplicar_transicion_documento(v_d,'reenviar',u_ur);
    PERFORM aplicar_transicion_proceso(v_p,'reenviar_a_revision',u_ur);
    PERFORM aplicar_transicion_documento(v_d,'iniciar_revision',u_ca);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'validar_documentacion',u_ca),'observaciones pendientes');
    INSERT INTO correcciones (observacion_id,documento_version_id,user_id,descripcion) VALUES (v_obs,v_ver,u_ur,'Se agrego la firma');
    INSERT INTO revisiones (documento_version_id,numero_revision,revisor_id,resultado) VALUES (v_ver,0,u_ca,'aprobada');
    INSERT INTO aprobaciones (documento_version_id,user_id) VALUES (v_ver,u_ca);
    PERFORM aplicar_transicion_documento(v_d,'aprobar',u_ca);
    PERFORM aplicar_transicion_proceso(v_p,'validar_documentacion',u_ca);
    PERFORM pg_temp.verifica((SELECT count(*) FROM v_historial_revisiones WHERE documento_id=v_d)=2
        AND (SELECT count(*) FROM v_historial_correcciones WHERE documento_id=v_d)=1,
        'historial de revisiones y correcciones consultable');

    -- 5. Tablas historicas inmutables
    PERFORM pg_temp.falla(format('UPDATE documento_versiones SET comentario=%L WHERE id=%s','x',v_ver),'es historica');
    PERFORM pg_temp.falla('DELETE FROM historial_estados_proceso','es historica');
    PERFORM pg_temp.verifica(true,'tablas historicas no admiten UPDATE ni DELETE');

    -- La version actual debe pertenecer al mismo documento
    SET CONSTRAINTS ALL IMMEDIATE;
    -- un solo documento por tipo y proceso (las correcciones son versiones); 'OTROS' admite varios
    PERFORM pg_temp.falla(format('INSERT INTO documentos (proceso_id,tipo_documento_id,estado_documento_id,titulo,creado_por) VALUES (%s,%s,(SELECT id FROM estados_documento WHERE codigo=%L),%L,%s)',
        v_p,v_doc_tipo,'BORRADOR','Duplicado',u_ur),'cargue una nueva version');
    UPDATE tipos_documento SET permite_multiples = true WHERE codigo='DOCUMENTACION_COMPLEMENTARIA';
    PERFORM pg_temp.verifica(
        (SELECT permite_multiples FROM tipos_documento WHERE codigo='OTROS')
        AND NOT (SELECT permite_multiples FROM tipos_documento WHERE codigo='INFORME_NECESIDAD')
        AND (SELECT extensiones_permitidas FROM tipos_documento WHERE codigo='MEMORANDO_SOLICITUD_PUBLICACION')='pdf',
        'unico por tipo; memorando de publicacion solo PDF y admite varios');
    v_doc_tipo := (SELECT id FROM tipos_documento WHERE codigo='OTROS');
    INSERT INTO documentos (proceso_id,tipo_documento_id,estado_documento_id,titulo,creado_por)
        VALUES (v_p,v_doc_tipo,(SELECT id FROM estados_documento WHERE codigo='BORRADOR'),'Otro',u_ur) RETURNING id INTO v_d2;
    INSERT INTO archivos (disco,ruta,nombre_original,nombre_interno,extension,mime,tamano_bytes,hash_sha256,user_id)
        VALUES ('documentos','1/c.pdf','otro.pdf','uuid-3.pdf','pdf','application/pdf',5,repeat('c',64),u_ur) RETURNING id INTO v_arch;
    INSERT INTO documento_versiones (documento_id,numero_version,archivo_id,user_id) VALUES (v_d2,0,v_arch,u_ur) RETURNING id INTO v_ver2;
    PERFORM pg_temp.falla(format('UPDATE documentos SET version_actual_id=%s WHERE id=%s',v_ver2,v_d),'documentos_version_actual_fk');
    PERFORM pg_temp.verifica(true,'version actual de otro documento rechazada');

    -- 6. Publicaciones y ofertas
    -- 8b. Codigo del proceso: solo en estados permitidos, por quien tiene el permiso y esta asignado
    PERFORM pg_temp.falla(format('SELECT asignar_codigo_proceso(%s,%s)',v_p,u_ca),'no se puede asignar el codigo');
    -- Legalizacion y solicitud de publicacion (E2b): sin ellas no se autoriza la publicacion
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'autorizar_publicacion',u_ca),'no esta permitida');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_legalizados',u_ur),'Faltan documentos requeridos');
    FOR v_tmp IN SELECT d.id FROM documentos d JOIN tipos_documento t ON t.id=d.tipo_documento_id
                  WHERE d.proceso_id=v_p AND t.requiere_legalizacion ORDER BY d.id LOOP
        INSERT INTO asignaciones_documento (documento_id,user_id,tarea,asignado_por) VALUES (v_tmp,u_ca,'revisar',u_cj) ON CONFLICT DO NOTHING;
        IF (SELECT e.codigo FROM documentos d JOIN estados_documento e ON e.id=d.estado_documento_id WHERE d.id=v_tmp)='BORRADOR' THEN
            PERFORM aplicar_transicion_documento(v_tmp,'enviar_a_revision',u_ur);
        END IF;
        IF (SELECT e.codigo FROM documentos d JOIN estados_documento e ON e.id=d.estado_documento_id WHERE d.id=v_tmp)='PENDIENTE_REVISION' THEN
            PERFORM aplicar_transicion_documento(v_tmp,'iniciar_revision',u_ca);
        END IF;
        IF (SELECT e.codigo FROM documentos d JOIN estados_documento e ON e.id=d.estado_documento_id WHERE d.id=v_tmp)='EN_REVISION' THEN
            PERFORM aplicar_transicion_documento(v_tmp,'aprobar',u_ca);
        END IF;
        PERFORM pg_temp.falla(format('SELECT aplicar_transicion_documento(%s,%L,%s)',v_tmp,'legalizar',u_ca),'documentos.legalizar');
        INSERT INTO legalizaciones (documento_version_id,user_id,archivo_id)
            SELECT version_actual_id,u_ur,(SELECT archivo_id FROM documento_versiones WHERE id=version_actual_id) FROM documentos WHERE id=v_tmp;
        PERFORM aplicar_transicion_documento(v_tmp,'legalizar',u_ur);
    END LOOP;
    PERFORM pg_temp.verifica(NOT EXISTS (SELECT 1 FROM documentos d JOIN tipos_documento t ON t.id=d.tipo_documento_id
        JOIN estados_documento e ON e.id=d.estado_documento_id WHERE d.proceso_id=v_p AND t.requiere_legalizacion AND e.codigo<>'LEGALIZADO'),
        'los documentos que requieren legalizacion quedan LEGALIZADO');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_legalizados',u_ur),'Faltan documentos requeridos');
    v_tmp := pg_temp.cargar_documento(v_p,'MEMORANDO_SOLICITUD_PUBLICACION',u_ur);
    PERFORM aplicar_transicion_documento(v_tmp,'registrar_sin_revision',u_ur);
    INSERT INTO solicitudes_publicacion (proceso_id,numero_memorando,memorando_documento_id,remitida_por)
        VALUES (v_p,'AIL-GER-2026-001-M',v_tmp,u_ur) RETURNING id INTO v_sol;
    PERFORM pg_temp.verifica((SELECT ciclo FROM solicitudes_publicacion WHERE id=v_sol)=(SELECT ciclo FROM procesos WHERE id=v_p),
        'la solicitud toma el ciclo vigente del proceso');
    PERFORM pg_temp.falla(format('INSERT INTO solicitudes_publicacion (proceso_id,numero_memorando,memorando_documento_id,remitida_por) VALUES (%s,%L,%s,%s)',
        v_p,'OTRO-2',v_tmp,u_ur),'solicitudes_publicacion_remitida_uq');
    PERFORM pg_temp.falla(format('INSERT INTO solicitud_publicacion_detalle (solicitud_id,numero_publicacion,horas) VALUES (%s,1,0)',v_sol),'horas');
    INSERT INTO solicitud_publicacion_detalle (solicitud_id,numero_publicacion,horas) VALUES (v_sol,1,24),(v_sol,2,48);
    PERFORM pg_temp.falla(format('INSERT INTO solicitud_publicacion_detalle (solicitud_id,numero_publicacion,horas) VALUES (%s,2,72)',v_sol),'duplicate key value');
    PERFORM pg_temp.verifica(proceso_tiene_solicitud_remitida(v_p),'solicitud remitida con sus publicaciones y horas');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_legalizados',u_ca),'no tiene el permiso');
    -- documentos que acompanan al memorando: sin ellos no se remite
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_legalizados',u_ur),'Fichas tecnicas');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_legalizados',u_ur),'Distributivo');
    FOREACH v_cod IN ARRAY ARRAY['DISTRIBUTIVO','DISTRIBUTIVO_LEGALIZADO','FICHAS_TECNICAS','CERTIFICADO_NO_CATALOGADO','VALIDACION_FIRMAS_ELECTRONICAS','AUTORIZACION_REQUERIMIENTO'] LOOP
        v_tmp := pg_temp.cargar_documento(v_p,v_cod,u_ur);
        PERFORM aplicar_transicion_documento(v_tmp,'registrar_sin_revision',u_ur);
    END LOOP;
    PERFORM pg_temp.verifica((SELECT count(*) FROM transiciones_proceso WHERE codigo='devolver_publicacion')=1,'existe la devolucion desde Para publicar');
    PERFORM aplicar_transicion_proceso(v_p,'remitir_legalizados',u_ur);
    PERFORM pg_temp.verifica((SELECT ep.codigo FROM procesos p JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p)='LEGALIZADO',
        'remitir_legalizados deja el proceso LEGALIZADO');
    -- Devolucion a la unidad (ya legalizado): Para revision; solo cambia lo que falte y vuelve a remitirse sin nuevo codigo
    PERFORM aplicar_transicion_proceso(v_p,'devolver_legalizacion',u_cj,'Falta corregir las fichas');
    PERFORM pg_temp.verifica((SELECT ep.codigo FROM procesos p JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p)='PARA_REVISION',
        'devolver deja el proceso en Para revision');
    PERFORM pg_temp.verifica(proceso_tiene_solicitud_remitida(v_p),'la solicitud y el memorando se conservan al devolver');
    PERFORM aplicar_transicion_documento((SELECT d.id FROM documentos d JOIN tipos_documento t ON t.id=d.tipo_documento_id WHERE d.proceso_id=v_p AND t.codigo='FICHAS_TECNICAS' LIMIT 1),'anular',u_ur,'Se reemplaza');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_correccion',u_ur),'Fichas tecnicas');
    v_tmp := pg_temp.cargar_documento(v_p,'FICHAS_TECNICAS',u_ur);
    PERFORM aplicar_transicion_documento(v_tmp,'registrar_sin_revision',u_ur);
    PERFORM aplicar_transicion_proceso(v_p,'remitir_correccion',u_ur);
    PERFORM pg_temp.verifica((SELECT ep.codigo FROM procesos p JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p)='LEGALIZADO',
        'remitir tras la devolucion vuelve a LEGALIZADO');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'devolver_legalizacion',u_ur),'no tiene el permiso');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'devolver_legalizacion',u_cj),'exige un comentario');
    -- devolver un documento legalizado lo regresa a APROBADO y puede legalizarse de nuevo
    v_tmp := (SELECT d.id FROM documentos d JOIN tipos_documento t ON t.id=d.tipo_documento_id WHERE d.proceso_id=v_p AND t.requiere_legalizacion ORDER BY d.id LIMIT 1);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_documento(%s,%L,%s)',v_tmp,'devolver_legalizacion',u_ur),'documentos.devolver_legalizacion');
    PERFORM aplicar_transicion_documento(v_tmp,'devolver_legalizacion',u_cj);
    PERFORM pg_temp.verifica((SELECT e.codigo FROM documentos d JOIN estados_documento e ON e.id=d.estado_documento_id WHERE d.id=v_tmp)='APROBADO',
        'devolver la legalizacion regresa el documento a APROBADO');
    PERFORM aplicar_transicion_documento(v_tmp,'legalizar',u_ur);
    -- el analista que valido no autoriza la publicacion hasta que el Jefe lo asigne de nuevo en esta etapa
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'autorizar_publicacion',u_ca),'asignar nuevamente al analista');
    UPDATE asignaciones_proceso SET activo=false, fecha_fin=GREATEST(now(),fecha_inicio)
     WHERE proceso_id=v_p AND activo AND rol_id=(SELECT id FROM roles WHERE codigo='COMPRAS_ANALISTA');
    INSERT INTO asignaciones_proceso (proceso_id,user_id,rol_id,fase_id,asignado_por)
        VALUES (v_p,u_ca,(SELECT id FROM roles WHERE codigo='COMPRAS_ANALISTA'),(SELECT id FROM fases WHERE codigo='PREPARATORIA'),u_cj);
    PERFORM pg_temp.verifica(proceso_tiene_asignacion_desde_estado(v_p,'COMPRAS_ANALISTA',u_ca),'nueva asignacion posterior a la entrada al estado');
    PERFORM aplicar_transicion_proceso(v_p,'autorizar_publicacion',u_ca);
    PERFORM pg_temp.verifica((SELECT em.codigo FROM procesos p JOIN estados_macro em ON em.id=p.estado_macro_id WHERE p.id=v_p)='PREPARATORIA',
        'autorizar_publicacion conserva la fase PREPARATORIA');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'publicar',u_ca),'debe tener codigo');
    PERFORM pg_temp.falla(format('SELECT asignar_codigo_proceso(%s,%s)',v_p,u_ur),'no tiene el permiso procesos.asignar_codigo');
    PERFORM pg_temp.falla(format('SELECT asignar_codigo_proceso(%s,%s)',v_p,u_cj),'no tiene el permiso procesos.asignar_codigo');
    PERFORM pg_temp.falla(format('UPDATE procesos SET codigo=%L WHERE id=%s','PE-AILEP-2026-777',v_p),'solo se asigna con asignar_codigo_proceso');
    v_cod := asignar_codigo_proceso(v_p,u_ca);
    PERFORM pg_temp.verifica(v_cod = 'PE-AILEP-' || to_char(now() AT TIME ZONE 'America/Guayaquil','YYYY') || '-001'
        AND (SELECT codigo FROM procesos WHERE id=v_p)=v_cod,'el codigo se genera con prefijos, anio actual y 3 digitos');
    PERFORM pg_temp.falla(format('SELECT asignar_codigo_proceso(%s,%s)',v_p,u_ca),'ya tiene codigo');
    PERFORM pg_temp.falla(format('UPDATE procesos SET codigo=%L WHERE id=%s','OTRO',v_p),'no puede modificarse');
    PERFORM pg_temp.verifica(EXISTS (SELECT 1 FROM auditoria WHERE evento='proceso.codigo_asignado' AND entidad_id=v_p),
        'la asignacion del codigo queda en auditoria');

    -- Segundo y tercer codigo: correlativo, parametros editables y sin truncar a 3 digitos
    FOR i IN 1..2 LOOP
        INSERT INTO procesos (tipo_proceso_id,objeto_contratacion,estado_macro_id,estado_proceso_id,creado_por,ronda_id)
            VALUES (v_tp,'Para codigo '||i,v_mac,v_ini,u_ur,(SELECT id FROM rondas_contratacion WHERE nombre='Ronda de pruebas')) RETURNING id INTO v_tmp;
        PERFORM set_config('app.transicion_en_curso','procesos',true);
        UPDATE procesos SET estado_macro_id=(SELECT id FROM estados_macro WHERE codigo='PRECONTRACTUAL'),
               estado_proceso_id=(SELECT id FROM estados_proceso WHERE codigo='PARA_PUBLICAR') WHERE id=v_tmp;
        PERFORM set_config('app.transicion_en_curso','',true);
        INSERT INTO asignaciones_proceso (proceso_id,user_id,rol_id,fase_id,asignado_por)
            VALUES (v_tmp,u_ca,(SELECT id FROM roles WHERE codigo='COMPRAS_ANALISTA'),f_pre,u_cj);
        IF i = 1 THEN
            v_cod2 := asignar_codigo_proceso(v_tmp,u_ca);
            PERFORM pg_temp.verifica(right(v_cod2,4)='-002','el segundo codigo es correlativo (002)');
            UPDATE secuencias_codigo_proceso SET ultimo = 999 WHERE tipo_proceso_id=v_tp;
            UPDATE parametros SET valor='XYZ' WHERE clave='prefijo_institucion';
        ELSE
            v_cod3 := asignar_codigo_proceso(v_tmp,u_ca);
            PERFORM pg_temp.verifica(v_cod3 LIKE 'PE-XYZ-%-1000','el prefijo es editable y 1000 no se trunca');
        END IF;
    END LOOP;
    -- El contador es por anio: otro anio tiene su propia fila y no se ve afectado
    INSERT INTO secuencias_codigo_proceso (tipo_proceso_id,anio,ultimo) VALUES (v_tp,2000,7);
    PERFORM pg_temp.verifica((SELECT count(*) FROM secuencias_codigo_proceso WHERE tipo_proceso_id=v_tp)=2
        AND (SELECT ultimo FROM secuencias_codigo_proceso WHERE tipo_proceso_id=v_tp AND anio=2000)=7,
        'el contador se lleva por tipo de proceso y anio');
    UPDATE parametros SET valor='AILEP' WHERE clave='prefijo_institucion';

    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'publicar',u_ca),'No existe una publicacion');
    INSERT INTO publicaciones (proceso_id,secuencia,codigo_nc,fecha_publicacion,fecha_limite)
        VALUES (v_p,1,'NC-1798194964001-2026-00001',now(),now()+interval '2 days') RETURNING id INTO v_pub1;
    PERFORM aplicar_transicion_proceso(v_p,'publicar',u_ca);
    FOR i IN 1..3 LOOP
        INSERT INTO proveedores (razon_social) VALUES ('Proveedor '||i) RETURNING id INTO v_tmp; v_prov[i] := v_tmp;
    END LOOP;
    SELECT id INTO v_est_oferta FROM estados_oferta WHERE codigo='RECIBIDA';
    INSERT INTO ofertas (proceso_id,publicacion_id,proveedor_id,estado_oferta_id,creado_por)
        VALUES (v_p,v_pub1,v_prov[1],v_est_oferta,u_ca) RETURNING id INTO v_tmp; v_of[1] := v_tmp;
    INSERT INTO oferta_items (proceso_id,oferta_id,proceso_item_id,precio_unitario) VALUES (v_p,v_of[1],v_it1,0.55),(v_p,v_of[1],v_it2,0.55);
    -- solicitar la designacion exige la Necesidad de contratacion finalizada y los dos memorandos de la comision, legalizados
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'solicitar_designacion_comision',u_ca),'Faltan documentos requeridos');
    FOR i IN 1..4 LOOP
        v_tmp := pg_temp.cargar_documento(v_p, CASE i WHEN 1 THEN 'NECESIDAD_CONTRATACION_FINALIZADA' WHEN 2 THEN 'MEMORANDO_SOLICITUD_DESIGNACION_COMISION' WHEN 3 THEN 'MEMORANDO_DESIGNACION_COMISION' ELSE 'ACTA_RECEPCION_PROFORMAS' END, u_ca);
        PERFORM aplicar_transicion_documento(v_tmp,'registrar_sin_revision',u_ca);
        IF i = 1 THEN
            PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'solicitar_designacion_comision',u_ca),'Faltan documentos requeridos');
        END IF;
        PERFORM aplicar_transicion_documento(v_tmp,'registrar_legalizado',u_ca);
    END LOOP;
    -- las decisiones del flujo solo existen despues de registrar las ofertas de la ultima publicacion
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'solicitar_designacion_comision',u_cj),'Aun no se registraron las ofertas');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'republicar',u_ca),'Aun no se registraron las ofertas');
    UPDATE publicaciones SET ofertas_registradas_en = now() WHERE id = v_pub1;
    PERFORM pg_temp.verifica(decision_ofertas_proceso(v_p)='republicar','1 oferta y 1 de 2 publicaciones: republicar');
    -- 2.a publicacion "solo si no se reciben ofertas": con 1 oferta en la 1.a ya no se republica, pasa a comision
    PERFORM pg_temp.falla(format('UPDATE solicitud_publicacion_detalle SET solo_si_sin_ofertas=true WHERE solicitud_id=%s AND numero_publicacion=1',v_sol),'condicion_ck');
    UPDATE solicitud_publicacion_detalle SET solo_si_sin_ofertas=true WHERE solicitud_id=v_sol AND numero_publicacion=2;
    PERFORM pg_temp.verifica(decision_ofertas_proceso(v_p)='remitir','1 oferta y la 2.a publicacion es solo si no hay ofertas: remitir');
    UPDATE solicitud_publicacion_detalle SET solo_si_sin_ofertas=false WHERE solicitud_id=v_sol AND numero_publicacion=2;
    PERFORM pg_temp.verifica(decision_ofertas_proceso(v_p)='republicar','sin la condicion vuelve a republicar');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'solicitar_designacion_comision',u_cj),'La decision del flujo de ofertas');
    PERFORM aplicar_transicion_proceso(v_p,'republicar',u_ca);
    INSERT INTO publicaciones (proceso_id,secuencia,codigo_nc,fecha_publicacion,fecha_limite)
        VALUES (v_p,2,'NC-1798194964001-2026-00002',now(),now()+interval '1 day') RETURNING id INTO v_pub2;
    PERFORM pg_temp.falla(format('INSERT INTO publicaciones (proceso_id,secuencia,codigo_nc,fecha_publicacion,fecha_limite) VALUES (%s,3,%L,%L,%L)',
        v_p,'NC-3','2026-01-01','2026-01-02'),'publicaciones solicitadas');
    PERFORM pg_temp.verifica((SELECT count(*) FROM documentos_fijos WHERE tipo_proceso_id=v_tp)=4 AND (SELECT count(*) FROM documentos_fijos WHERE tipo_proceso_id=v_tp AND es_plantilla)=1,
        'cuatro documentos fijos de Abastecimiento Centralizado, uno es plantilla');
    INSERT INTO ofertas (proceso_id,publicacion_id,proveedor_id,estado_oferta_id,creado_por)
        VALUES (v_p,v_pub2,v_prov[2],v_est_oferta,u_ca) RETURNING id INTO v_tmp; v_of[2] := v_tmp;
    INSERT INTO oferta_items (proceso_id,oferta_id,proceso_item_id,precio_unitario) VALUES (v_p,v_of[2],v_it1,0.35),(v_p,v_of[2],v_it2,0.35);
    INSERT INTO ofertas (proceso_id,publicacion_id,proveedor_id,estado_oferta_id,creado_por)
        VALUES (v_p,v_pub2,v_prov[3],v_est_oferta,u_ca) RETURNING id INTO v_tmp; v_of[3] := v_tmp;
    INSERT INTO oferta_items (proceso_id,oferta_id,proceso_item_id,precio_unitario) VALUES (v_p,v_of[3],v_it1,0.34),(v_p,v_of[3],v_it2,0.35);
    UPDATE publicaciones SET ofertas_registradas_en = now() WHERE id = v_pub2;
    PERFORM pg_temp.verifica(decision_ofertas_proceso(v_p)='remitir','3 ofertas en total: remitir');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'republicar',u_ca),'La decision del flujo de ofertas');
    PERFORM pg_temp.falla(format('INSERT INTO oferta_items (proceso_id,oferta_id,proceso_item_id,precio_unitario) VALUES (%s,%s,%s,1)',v_p,v_of[1],v_it1),'unique');
    -- primero se solicita la designacion (Memorando de solicitud ya legalizado) y luego se remite
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_ofertas',u_cj),'no esta permitida desde el estado actual');
    PERFORM aplicar_transicion_proceso(v_p,'solicitar_designacion_comision',u_cj);
    PERFORM pg_temp.verifica((SELECT ep.codigo FROM procesos p JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p)='EN_DESIGNACION_COMISION',
        'solicitar designacion deja el proceso En designacion de comision');
    PERFORM aplicar_transicion_proceso(v_p,'remitir_ofertas',u_cj);
    PERFORM pg_temp.verifica((SELECT ep.codigo||'/'||em.codigo FROM procesos p JOIN estados_proceso ep ON ep.id=p.estado_proceso_id
        JOIN estados_macro em ON em.id=p.estado_macro_id WHERE p.id=v_p)='EN_COMISION/PRECONTRACTUAL',
        'remitir ofertas pasa el proceso a la Comision Tecnica (Precontractual)');
    PERFORM pg_temp.verifica((SELECT total FROM v_ofertas_totales WHERE oferta_id=v_of[3])=41000.00
        AND (SELECT ofertas FROM v_procesos WHERE proceso_id=v_p)=3,'totales de ofertas calculados y 3 ofertas contadas');

    -- 7. Designacion y seleccion
    PERFORM pg_temp.verifica(tipo_designacion_sugerido(66000)=(SELECT id FROM tipos_designacion WHERE codigo='DELEGADO')
        AND tipo_designacion_sugerido(150000)=(SELECT id FROM tipos_designacion WHERE codigo='COMISION')
        AND tipo_designacion_sugerido(600000)=(SELECT id FROM tipos_designacion WHERE codigo='COMISION_FINANCIERO_JURIDICO'),
        'tipo de designacion sugerido segun umbrales (equivale a la formula del Excel)');
    PERFORM aplicar_transicion_oferta(v_of[3],'iniciar_evaluacion',u_ct);
    PERFORM aplicar_transicion_oferta(v_of[3],'marcar_seleccionable',u_ct);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_oferta(%s,%L,%s)',v_of[3],'seleccionar',u_ca),'no tiene el permiso');
    PERFORM aplicar_transicion_oferta(v_of[3],'seleccionar',u_ct);
    -- Una sola ganadora por proceso y queda fija
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_oferta(%s,%L,%s)',v_of[1],'seleccionar_ganadora',u_ct),'ya tiene una oferta seleccionada');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_oferta(%s,%L,%s)',v_of[1],'no_seleccionada',u_ca),'no tiene el permiso');
    PERFORM aplicar_transicion_oferta(v_of[1],'no_seleccionada',u_ct);
    PERFORM pg_temp.verifica((SELECT e.codigo FROM ofertas o JOIN estados_oferta e ON e.id=o.estado_oferta_id WHERE o.id=v_of[1])='NO_SELECCIONABLE',
        'las ofertas no ganadoras pasan a No seleccionable');
    PERFORM pg_temp.falla(format('UPDATE ofertas SET proveedor_id=%s WHERE id=%s',v_prov[1],v_of[3]),'no se puede modificar');
    PERFORM pg_temp.falla(format('UPDATE ofertas SET deleted_at=now() WHERE id=%s',v_of[3]),'no se puede eliminar');
    -- La Comision Tecnica remite su informe: solo ella, y con los tres documentos legalizados
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_informe_seleccion',u_ca),'no tiene el permiso');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_informe_seleccion',u_ct),'Faltan documentos requeridos');
    FOR i IN 1..3 LOOP
        v_tmp := pg_temp.cargar_documento(v_p, CASE i WHEN 1 THEN 'MEMORANDO_REMISION_INFORME' WHEN 2 THEN 'INFORME_SELECCION_PROVEEDOR'
                 ELSE 'VALIDACION_FIRMAS_INFORME' END, u_ct);
        PERFORM aplicar_transicion_documento(v_tmp,'registrar_sin_revision',u_ct);
        IF i < 3 THEN
            PERFORM aplicar_transicion_documento(v_tmp,'registrar_legalizado',u_ct);
            PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_informe_seleccion',u_ct),'Faltan documentos requeridos');
        END IF;
    END LOOP;
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_informe_seleccion',u_ct),'Faltan documentos requeridos');
    PERFORM aplicar_transicion_documento(v_tmp,'registrar_legalizado',u_ct);
    PERFORM aplicar_transicion_proceso(v_p,'remitir_informe_seleccion',u_ct);
    PERFORM pg_temp.verifica((SELECT ep.codigo FROM procesos p JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p)='PARA_CERTIFICACIONES',
        'el informe de seleccion pasa el proceso a la unidad (Para certificaciones)');
    -- La unidad registra Stock de bodega y las cuatro certificaciones (PDF legalizados); sin alguno, no avanza
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_certificaciones',u_ca),'no tiene el permiso');
    FOR i IN 1..5 LOOP
        v_tmp := pg_temp.cargar_documento(v_p, CASE i WHEN 1 THEN 'STOCK_BODEGA' WHEN 2 THEN 'CERTIFICACION_POA' WHEN 3 THEN 'PAC'
                 WHEN 4 THEN 'CERTIFICACION_PRESUPUESTARIA' ELSE 'AUTORIZACION_GASTO' END, u_ur);
        PERFORM aplicar_transicion_documento(v_tmp,'registrar_sin_revision',u_ur);
        PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_certificaciones',u_ur),'Faltan documentos requeridos');
        INSERT INTO legalizaciones (documento_version_id,user_id,archivo_id)
            SELECT version_actual_id,u_ur,(SELECT archivo_id FROM documento_versiones WHERE id=version_actual_id) FROM documentos WHERE id=v_tmp;
        PERFORM aplicar_transicion_documento(v_tmp,'legalizar',u_ur);
    END LOOP;
    PERFORM aplicar_transicion_proceso(v_p,'remitir_certificaciones',u_ur);
    PERFORM pg_temp.verifica((SELECT ep.codigo FROM procesos p JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p)='APROBADO',
        'con las cuatro certificaciones legalizadas el proceso queda Aprobado');

    -- 8. Orden de compra, entregas y cierre
    -- Agregar documentos (analista): sin Check List, Memorando de respuesta y Publicacion de la necesidad legalizados no avanza
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'agregar_documentos',u_ur),'no tiene el permiso');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'agregar_documentos',u_ca),'Faltan documentos requeridos');
    FOR i IN 1..3 LOOP
        v_tmp := pg_temp.cargar_documento(v_p, CASE i WHEN 1 THEN 'CHECKLIST' WHEN 2 THEN 'MEMORANDO_RESPUESTA_PUBLICACION'
                 ELSE 'PUBLICACION_NECESIDAD' END, u_ca);
        PERFORM aplicar_transicion_documento(v_tmp,'registrar_sin_revision',u_ca);
        IF i < 3 THEN
            PERFORM aplicar_transicion_documento(v_tmp,'registrar_legalizado',u_ca);
            PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'agregar_documentos',u_ca),'Faltan documentos requeridos');
        END IF;
    END LOOP;
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'agregar_documentos',u_ca),'Faltan documentos requeridos');
    PERFORM aplicar_transicion_documento(v_tmp,'registrar_legalizado',u_ca);
    PERFORM aplicar_transicion_proceso(v_p,'agregar_documentos',u_ca);
    PERFORM pg_temp.verifica((SELECT em.codigo||'/'||ep.codigo FROM procesos p JOIN estados_macro em ON em.id=p.estado_macro_id
        JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p)='PRECONTRACTUAL/GENERACION_EXPEDIENTE',
        'agregar documentos deja el proceso en Generacion del Expediente, aun en la fase Precontractual');
    PERFORM aplicar_transicion_proceso(v_p,'generar_orden_compra',u_ca);
    PERFORM pg_temp.verifica((SELECT em.codigo||'/'||ep.codigo FROM procesos p JOIN estados_macro em ON em.id=p.estado_macro_id
        JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p)='CONTRACTUAL/GENERACION_ORDEN_COMPRA',
        'generar orden de compra pasa a la fase Contractual (Legalizacion Orden de Compra)');
    -- Suscripcion y legalizacion (rol Contractual): sin el contrato firmado no se remite; Compras ya no legaliza
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_designacion_administrador',u_ca),'no tiene el permiso');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_designacion_administrador',u_cn),'Faltan documentos requeridos');
    v_tmp := pg_temp.cargar_documento(v_p,'CONTRATO_ORDEN_COMPRA_LEGALIZADA',u_cn);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_documento(%s,%L,%s)',v_tmp,'registrar_contrato',u_ja),'no tiene el permiso');
    PERFORM aplicar_transicion_documento(v_tmp,'registrar_contrato',u_cn);
    -- aprobado no basta: el contrato debe estar Legalizado
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_designacion_administrador',u_cn),'Faltan documentos requeridos');
    PERFORM aplicar_transicion_documento(v_tmp,'legalizar_contrato',u_cn);
    -- la orden de compra (numero y fecha) es obligatoria para remitir (aunque el contrato ya este legalizado)
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_designacion_administrador',u_cn),'No existe una orden de compra');
    PERFORM pg_temp.falla(format('INSERT INTO ordenes_compra (proceso_id,oferta_id,proveedor_id,numero,fecha_orden) VALUES (%s,%s,%s,%L,current_date)',v_p,v_of[3],v_prov[3],'  '),'ordenes_compra_numero_check');
    INSERT INTO ordenes_compra (proceso_id,oferta_id,proveedor_id,numero,fecha_orden)
        VALUES (v_p,v_of[3],v_prov[3],'OC-AILEP-2026-001',current_date) RETURNING id INTO v_oc;
    PERFORM pg_temp.verifica((SELECT numero FROM ordenes_compra WHERE id = v_oc) = 'OC-AILEP-2026-001', 'se registra el numero y la fecha de la orden de compra');
    PERFORM pg_temp.falla(format('INSERT INTO ordenes_compra (proceso_id,oferta_id,proveedor_id,numero,fecha_orden) VALUES (%s,%s,%s,%L,current_date)',v_p,v_of[3],v_prov[3],'OC-2'),'ordenes_compra_proceso_id_proveedor_id_key');
    PERFORM aplicar_transicion_proceso(v_p,'remitir_designacion_administrador',u_cn);
    PERFORM pg_temp.verifica((SELECT em.codigo||'/'||ep.codigo FROM procesos p JOIN estados_macro em ON em.id=p.estado_macro_id
        JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p)='CONTRACTUAL/ASIGNACION_ADMINISTRADOR',
        'el contrato firmado se remite a la designacion del administrador');
    -- Designacion (Jefe de Administradores): exige administrador asignado y el documento de designacion
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'asignar_administrador',u_cn),'no tiene el permiso');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'asignar_administrador',u_ja),'Faltan documentos requeridos');
    v_tmp := pg_temp.cargar_documento(v_p,'DESIGNACION_ADMINISTRADOR',u_ja);
    PERFORM aplicar_transicion_documento(v_tmp,'registrar_designacion',u_ja);
    PERFORM aplicar_transicion_documento(v_tmp,'legalizar_designacion',u_ja);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'asignar_administrador',u_ja),'no tiene responsable asignado');
    INSERT INTO asignaciones_proceso (proceso_id,user_id,rol_id,fase_id,asignado_por)
        VALUES (v_p,u_ac,(SELECT id FROM roles WHERE codigo='ADMIN_CONTRATO'),f_con,u_ja);
    PERFORM aplicar_transicion_proceso(v_p,'asignar_administrador',u_ja);
    PERFORM pg_temp.verifica((SELECT em.codigo||'/'||ep.codigo FROM procesos p JOIN estados_macro em ON em.id=p.estado_macro_id
        JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p)='EJECUCION_CONTRACTUAL/ADMINISTRACION_CONTRATO',
        'designado el administrador el proceso pasa a la fase Ejecucion Contractual (Administracion de Contrato)');
    UPDATE ordenes_compra SET administrador_nombre = 'Admin Contrato', administrador_user_id = u_ac WHERE id = v_oc;
    -- Plan de entregas (Administrador de Contrato): al menos una entrega y los porcentajes suman 100
    PERFORM pg_temp.verifica(fn_validar_proceso(v_p, '{"requiere_plan_entregas": true}') LIKE 'Debe registrar las entregas%', 'sin entregas no hay plan');
    PERFORM pg_temp.falla(format('INSERT INTO entregas (proceso_id,orden_compra_id,numero_entrega,porcentaje,fecha_maxima) VALUES (%s,%s,9,0,current_date)',v_p,v_oc),'entregas_porcentaje_check');
    PERFORM pg_temp.falla(format('INSERT INTO entregas (proceso_id,orden_compra_id,numero_entrega,porcentaje,fecha_maxima) VALUES (%s,%s,9,101,current_date)',v_p,v_oc),'entregas_porcentaje_check');
    PERFORM pg_temp.falla(format('INSERT INTO entregas (proceso_id,orden_compra_id,numero_entrega,porcentaje) VALUES (%s,%s,9,50)',v_p,v_oc),'fecha_maxima');
    -- la suma se verifica al final de la operacion (permite reemplazar el plan completo): aqui se difiere para cargarlo por partes
    SET CONSTRAINTS trg_plan_entregas DEFERRED;
    INSERT INTO entregas (proceso_id,orden_compra_id,numero_entrega,porcentaje,fecha_maxima,responsable_id)
        VALUES (v_p,v_oc,1,60,current_date+10,u_ac) RETURNING id INTO v_ent;
    PERFORM pg_temp.verifica(fn_validar_proceso(v_p, '{"requiere_plan_entregas": true}') LIKE 'Los porcentajes de las entregas deben sumar 100%', '60% no suma 100');
    INSERT INTO entregas (proceso_id,orden_compra_id,numero_entrega,porcentaje,fecha_maxima,responsable_id)
        VALUES (v_p,v_oc,2,40,current_date+20,u_ac);
    PERFORM pg_temp.verifica(fn_validar_proceso(v_p, '{"requiere_plan_entregas": true}') IS NULL, '60% + 40% es un plan valido');
    -- con la suma en 100 el disparador lo acepta; cambiar o quitar una entrega que rompa la suma se rechaza
    SET CONSTRAINTS trg_plan_entregas IMMEDIATE;
    PERFORM pg_temp.falla(format('UPDATE entregas SET porcentaje = 30 WHERE id = %s',v_ent),'deben sumar 100');
    PERFORM pg_temp.falla(format('DELETE FROM entregas WHERE id = %s',v_ent),'deben sumar 100');
    PERFORM pg_temp.verifica((SELECT fecha_entrega FROM entregas WHERE id = v_ent) IS NULL, 'la fecha real de entrega queda vacia hasta que se cumple');
    UPDATE entregas SET fecha_entrega = current_date WHERE id = v_ent;
    INSERT INTO entrega_items (proceso_id,entrega_id,proceso_item_id,cantidad) VALUES (v_p,v_ent,v_it1,60000);
    -- Ejecucion contractual: actas provisionales (varias) y definitiva; solo el administrador asignado finaliza
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'finalizar_acta_definitiva',u_ja),'no tiene el permiso');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'finalizar_acta_definitiva',u_ac),'Faltan documentos requeridos');
    FOR i IN 1..2 LOOP
        v_tmp := pg_temp.cargar_documento(v_p,'ACTA_ENTREGA_RECEPCION_PROVISIONAL',u_ac);
        PERFORM aplicar_transicion_documento(v_tmp,'registrar_ejecucion',u_ac);
        PERFORM aplicar_transicion_documento(v_tmp,'legalizar_ejecucion',u_ac);
    END LOOP;
    PERFORM pg_temp.verifica((SELECT count(*) FROM documentos d JOIN tipos_documento t ON t.id=d.tipo_documento_id
        WHERE d.proceso_id=v_p AND t.codigo='ACTA_ENTREGA_RECEPCION_PROVISIONAL')=2, 'puede haber varias actas provisionales');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'finalizar_acta_definitiva',u_ac),'Faltan documentos requeridos');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s,%L)',v_p,'terminar_contrato',u_ac,'   '),'exige un comentario');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s,%L)',v_p,'terminar_contrato',u_ac,'Incumplimiento'),'Faltan documentos requeridos');
    v_tmp := pg_temp.cargar_documento(v_p,'ACTA_ENTREGA_RECEPCION_DEFINITIVA',u_ac);
    PERFORM aplicar_transicion_documento(v_tmp,'registrar_ejecucion',u_ac);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'finalizar_acta_definitiva',u_ac),'Faltan documentos requeridos');
    PERFORM aplicar_transicion_documento(v_tmp,'legalizar_ejecucion',u_ac);
    PERFORM aplicar_transicion_proceso(v_p,'finalizar_acta_definitiva',u_ac);
    PERFORM pg_temp.verifica((SELECT em.codigo||'/'||ep.codigo FROM procesos p JOIN estados_macro em ON em.id=p.estado_macro_id
        JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p)='FINALIZADO/FINALIZADO_ACTA_DEFINITIVA',
        'flujo completo hasta FINALIZADO/Finalizado por Acta Entrega Recepcion Definitiva');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s,%L)',v_p,'terminar_contrato',u_ac,'Ya finalizado'),'no esta permitida');
    PERFORM pg_temp.verifica((SELECT count(*) FROM historial_estados_proceso WHERE proceso_id=v_p)=21,
        'historial del proceso con 19 movimientos y el documento eliminado');
    PERFORM pg_temp.verifica((SELECT count(*) FROM historial_estados_proceso h JOIN transiciones_proceso t ON t.id=h.transicion_id
        WHERE h.proceso_id=v_p AND t.codigo='eliminar_documento' AND h.comentario LIKE 'Documento eliminado:%Motivo: Se reemplaza')=1,
        'el documento eliminado queda en el historial del proceso');

    -- 9. Devolucion y reapertura (el analista decide segun el memorando)
    INSERT INTO procesos (tipo_proceso_id,objeto_contratacion,estado_macro_id,estado_proceso_id,creado_por,ronda_id)
        VALUES (v_tp,'Proceso devuelto',v_mac,v_ini,u_ur,(SELECT id FROM rondas_contratacion WHERE nombre='Ronda de pruebas')) RETURNING id INTO v_p2;
    -- "Otros documentos": solo quien los cargo puede eliminarlos (con "Subir documentos"); los de otro usuario, no
    v_tmp := pg_temp.cargar_documento(v_p2,'OTROS',u_ur);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_documento(%s,%L,%s,%L)',v_tmp,'anular',u_ca,'No es mio'),'no tiene el permiso');
    v_tmp := pg_temp.cargar_documento(v_p2,'OTROS',u_ca);
    PERFORM aplicar_transicion_documento(v_tmp,'anular',u_ca,'Lo cargue yo');
    PERFORM pg_temp.verifica((SELECT e.codigo FROM documentos d JOIN estados_documento e ON e.id=d.estado_documento_id WHERE d.id=v_tmp)='ANULADO',
        'el autor elimina su propio documento de Otros documentos');
    v_tmp := pg_temp.cargar_documento(v_p2,'INFORME_NECESIDAD',u_ca);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_documento(%s,%L,%s,%L)',v_tmp,'anular',u_ca,'Otro tipo'),'no tiene el permiso');
    INSERT INTO asignaciones_proceso (proceso_id,user_id,rol_id,fase_id,asignado_por)
        VALUES (v_p2,u_ca,(SELECT id FROM roles WHERE codigo='COMPRAS_ANALISTA'),f_pre,u_cj);
    PERFORM set_config('app.transicion_en_curso','procesos',true);   -- solo para preparar el escenario
    UPDATE procesos SET estado_proceso_id=(SELECT id FROM estados_proceso WHERE codigo='PUBLICADO'),
                        estado_macro_id=(SELECT id FROM estados_macro WHERE codigo='PRECONTRACTUAL') WHERE id=v_p2;
    PERFORM set_config('app.transicion_en_curso','',true);
    INSERT INTO publicaciones (proceso_id,secuencia,codigo_nc,fecha_publicacion,fecha_limite)
        VALUES (v_p2,1,'NC-REAB',now(),now()+interval '1 hour'),(v_p2,2,'NC-REAB',now(),now()+interval '1 hour');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s,%L)',v_p2,'devolver_expediente',u_ca,'Sin ofertas'),'Faltan documentos requeridos');
    FOR i IN 1..2 LOOP
        v_tmp := pg_temp.cargar_documento(v_p2, CASE i WHEN 1 THEN 'MEMORANDO_DEVOLUCION' ELSE 'INFORME_DEVOLUCION_SIN_OFERTAS' END, u_ca);
        PERFORM aplicar_transicion_documento(v_tmp,'registrar_sin_revision',u_ca);
        PERFORM pg_temp.falla(format('SELECT aplicar_transicion_documento(%s,%L,%s)',v_tmp,'legalizar',u_ca),'documentos.legalizar');
        PERFORM aplicar_transicion_documento(v_tmp,'registrar_legalizado',u_ca);
    END LOOP;
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s,%L)',v_p2,'devolver_expediente',u_ca,'Sin ofertas'),'Aun no se registraron las ofertas');
    UPDATE publicaciones SET ofertas_registradas_en = now() WHERE proceso_id = v_p2;
    PERFORM pg_temp.verifica(decision_ofertas_proceso(v_p2)='devolver','sin ofertas y publicaciones agotadas: devolver');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s,%L)',v_p2,'devolver_expediente',u_ca,'Sin ofertas'),'Debe registrar la devolucion');
    INSERT INTO devoluciones (proceso_id,motivo,reapertura_permitida,user_id) VALUES (v_p2,'Sin ofertas',true,u_ca);
    PERFORM aplicar_transicion_proceso(v_p2,'devolver_expediente',u_ca,'Memorando de devolucion');
    PERFORM aplicar_transicion_proceso(v_p2,'reabrir',u_ca,'Se reabre segun memorando');
    PERFORM pg_temp.verifica((SELECT ciclo FROM procesos WHERE id=v_p2)=2
        AND (SELECT ep.codigo FROM procesos p JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p2)='PARA_REPUBLICAR',
        'reabrir vuelve a Para Re-publicar e incrementa el ciclo');
    INSERT INTO publicaciones (proceso_id,secuencia,codigo_nc,fecha_publicacion,fecha_limite)
        VALUES (v_p2,1,'NC-REAB',now(),now()+interval '1 hour');
    PERFORM pg_temp.verifica((SELECT ciclo FROM publicaciones WHERE proceso_id=v_p2 ORDER BY id DESC LIMIT 1)=2,
        'nuevo ciclo permite otra publicacion secuencia 1 con el mismo NC');

    -- devolucion que no autoriza reapertura: solo se puede cerrar
    INSERT INTO procesos (tipo_proceso_id,objeto_contratacion,estado_macro_id,estado_proceso_id,creado_por,ronda_id)
        VALUES (v_tp,'Sin reapertura',v_mac,v_ini,u_ur,(SELECT id FROM rondas_contratacion WHERE nombre='Ronda de pruebas')) RETURNING id INTO v_p3;
    INSERT INTO asignaciones_proceso (proceso_id,user_id,rol_id,fase_id,asignado_por)
        VALUES (v_p3,u_ca,(SELECT id FROM roles WHERE codigo='COMPRAS_ANALISTA'),f_pre,u_cj);
    INSERT INTO asignaciones_proceso (proceso_id,user_id,rol_id,fase_id,asignado_por)
        VALUES (v_p3,u_ur,(SELECT id FROM roles WHERE codigo='UNIDAD_REQUIRENTE'),f_pre,u_cj);
    PERFORM set_config('app.transicion_en_curso','procesos',true);
    UPDATE procesos SET estado_proceso_id=(SELECT id FROM estados_proceso WHERE codigo='PARA_REAPERTURA'),
                        estado_macro_id=(SELECT id FROM estados_macro WHERE codigo='PRECONTRACTUAL') WHERE id=v_p3;
    PERFORM set_config('app.transicion_en_curso','',true);
    INSERT INTO devoluciones (proceso_id,motivo,reapertura_permitida,user_id) VALUES (v_p3,'Desierto',false,u_ca);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s,%L)',v_p3,'reabrir_unidad',u_ur,'x'),'no autoriza la reapertura');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s,%L)',v_p3,'cerrar_sin_reapertura',u_ca,'x'),'no tiene el permiso');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s,%L)',v_p3,'cerrar_sin_reapertura',u_ur,NULL),'exige un comentario');
    PERFORM aplicar_transicion_proceso(v_p3,'cerrar_sin_reapertura',u_ur,'Memorando sin reapertura');
    PERFORM pg_temp.verifica((SELECT ep.codigo FROM procesos p JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p3)='CIERRE',
        'la unidad cierra sin reapertura con comentario y el analista no puede');

    -- la unidad reabre una devolucion que lo permite: nuevo ciclo
    INSERT INTO procesos (tipo_proceso_id,objeto_contratacion,estado_macro_id,estado_proceso_id,creado_por,ronda_id)
        VALUES (v_tp,'Reapertura por la unidad',v_mac,v_ini,u_ur,(SELECT id FROM rondas_contratacion WHERE nombre='Ronda de pruebas')) RETURNING id INTO v_p4;
    INSERT INTO asignaciones_proceso (proceso_id,user_id,rol_id,fase_id,asignado_por)
        VALUES (v_p4,u_ur,(SELECT id FROM roles WHERE codigo='UNIDAD_REQUIRENTE'),f_pre,u_cj);
    PERFORM set_config('app.transicion_en_curso','procesos',true);
    UPDATE procesos SET estado_proceso_id=(SELECT id FROM estados_proceso WHERE codigo='PARA_REAPERTURA'),
                        estado_macro_id=(SELECT id FROM estados_macro WHERE codigo='PREPARATORIA') WHERE id=v_p4;
    PERFORM set_config('app.transicion_en_curso','',true);
    INSERT INTO devoluciones (proceso_id,motivo,reapertura_permitida,user_id) VALUES (v_p4,'Recomendacion de la comision',true,u_ca);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s,%L)',v_p4,'reabrir_unidad',u_ca,'x'),'no tiene el permiso');
    PERFORM aplicar_transicion_proceso(v_p4,'reabrir_unidad',u_ur,NULL);
    PERFORM pg_temp.verifica((SELECT ciclo FROM procesos WHERE id=v_p4)=2
        AND (SELECT ep.codigo FROM procesos p JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p4)='PARA_REPUBLICAR',
        'la unidad reabre: nuevo ciclo en Para Re-publicar');

    -- 10. Documentos requeridos configurables por transicion
    INSERT INTO procesos (tipo_proceso_id,objeto_contratacion,estado_macro_id,estado_proceso_id,creado_por,ronda_id)
        VALUES (v_tp,'Con requisitos',v_mac,v_ini,u_ur,(SELECT id FROM rondas_contratacion WHERE nombre='Ronda de pruebas')) RETURNING id INTO v_p3;
    INSERT INTO asignaciones_proceso (proceso_id,user_id,rol_id,fase_id,asignado_por)
        VALUES (v_p3,u_ur,(SELECT id FROM roles WHERE codigo='UNIDAD_REQUIRENTE'),f_prep,u_cj);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p3,'enviar_a_revision',u_ur),'Faltan documentos requeridos');
    v_tmp := pg_temp.cargar_documento(v_p3,'INFORME_NECESIDAD',u_ur);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p3,'enviar_a_revision',u_ur),'Especificaciones tecnicas');
    v_tmp := pg_temp.cargar_documento(v_p3,'ESPECIFICACIONES_TECNICAS',u_ur);
    PERFORM aplicar_transicion_proceso(v_p3,'enviar_a_revision',u_ur);
    PERFORM pg_temp.verifica(true,'documento requerido bloquea y luego habilita la transicion');

    -- Sin limite de publicaciones por ciclo
    FOR i IN 1..6 LOOP
        INSERT INTO publicaciones (proceso_id,secuencia,codigo_nc,fecha_publicacion,fecha_limite)
            VALUES (v_p3,i,'NC-LIB-'||i,now(),now()+interval '1 day');
    END LOOP;
    PERFORM pg_temp.verifica((SELECT count(*) FROM publicaciones WHERE proceso_id=v_p3)=6,'no hay limite de publicaciones por ciclo');

    -- 11. Todas las vistas se pueden consultar
    PERFORM pg_temp.verifica((SELECT count(*) FROM v_matriz_contratacion WHERE proceso_id=v_p)=2
        AND (SELECT pub2_nc FROM v_matriz_contratacion WHERE proceso_id=v_p AND numero_linea=1)='NC-1798194964001-2026-00002'
        AND (SELECT mejor_proveedor FROM v_matriz_contratacion WHERE proceso_id=v_p AND numero_linea=1)='Proveedor 3',
        'v_matriz_contratacion devuelve una fila por linea con publicaciones y mejor oferta');
    PERFORM pg_temp.verifica((SELECT count(*) FROM v_tiempos_revision)>=1
        AND (SELECT count(*) FROM v_documentos_aprobados)>=1
        AND (SELECT count(*) FROM v_ofertas_por_proveedor)=3,'vistas documentales y de proveedores operativas');
END $prueba$;

-- Rondas de contratacion y solicitud de publicacion compartida
DO $ronda$
DECLARE
    u_ur bigint; v_ronda bigint; v_ronda2 bigint; v_tp bigint; v_tp2 bigint; v_mac bigint; v_ini bigint;
    v_a bigint; v_b bigint; v_c bigint; v_sol bigint; i int;
BEGIN
    INSERT INTO users (name,email) VALUES ('Unidad Ronda','ronda@t.ec') RETURNING id INTO u_ur;
    SELECT id INTO v_tp FROM tipos_proceso ORDER BY id LIMIT 1;
    SELECT id INTO v_tp2 FROM tipos_proceso WHERE id <> v_tp ORDER BY id LIMIT 1;
    SELECT id INTO v_mac FROM estados_macro WHERE codigo='PREPARATORIA';
    SELECT id INTO v_ini FROM estados_proceso WHERE codigo='INICIO';

    INSERT INTO rondas_contratacion (nombre,anio,descripcion,creada_por) VALUES ('Ronda 1',2026,'Convenio de prueba',u_ur) RETURNING id INTO v_ronda;
    INSERT INTO rondas_contratacion (nombre,anio) VALUES ('Ronda 2',2026) RETURNING id INTO v_ronda2;
    PERFORM pg_temp.falla($f$INSERT INTO rondas_contratacion (nombre,anio) VALUES ('Ronda 1',2026)$f$,'rondas_contratacion_anio_nombre_key');
    PERFORM pg_temp.falla($f$INSERT INTO rondas_contratacion (nombre,anio) VALUES ('  ',2026)$f$,'rondas_contratacion_nombre_check');

    -- tres procesos de la ronda 1 y uno de la ronda por defecto
    FOR i IN 1..3 LOOP
        INSERT INTO procesos (tipo_proceso_id,objeto_contratacion,estado_macro_id,estado_proceso_id,creado_por,ronda_id)
            VALUES (v_tp,'Proceso de ronda '||i,v_mac,v_ini,u_ur,v_ronda) RETURNING id INTO v_a;
        IF i = 1 THEN v_b := v_a; ELSIF i = 2 THEN v_c := v_a; END IF;
    END LOOP;
    PERFORM pg_temp.verifica((SELECT count(*) FROM procesos WHERE ronda_id=v_ronda)=3,'los procesos se vinculan a una ronda');

    INSERT INTO solicitudes_publicacion_ronda (ronda_id,tipo_proceso_id,numero_memorando,archivo_ruta,archivo_nombre,registrada_por)
        VALUES (v_ronda,v_tp,'AIL-RONDA-001-M','rondas/1/x.pdf','memorando.pdf',u_ur) RETURNING id INTO v_sol;
    INSERT INTO solicitud_ronda_detalle (solicitud_id,numero_publicacion,horas) VALUES (v_sol,1,48);
    PERFORM pg_temp.falla(format('INSERT INTO solicitud_ronda_detalle (solicitud_id,numero_publicacion,horas) VALUES (%s,2,30)',v_sol),'solicitud_ronda_detalle_horas_check');

    -- solo procesos Legalizados
    PERFORM pg_temp.falla(format('INSERT INTO solicitud_ronda_procesos (solicitud_id,proceso_id) VALUES (%s,%s)',v_sol,v_b),'debe estar Legalizado');
    PERFORM set_config('app.transicion_en_curso','procesos',true);
    UPDATE procesos SET estado_proceso_id=(SELECT id FROM estados_proceso WHERE codigo='LEGALIZADO') WHERE id IN (v_b,v_c);
    PERFORM set_config('app.transicion_en_curso','',true);
    INSERT INTO solicitud_ronda_procesos (solicitud_id,proceso_id) VALUES (v_sol,v_b);
    PERFORM pg_temp.verifica((SELECT count(*) FROM solicitud_ronda_procesos WHERE solicitud_id=v_sol)=1,'un proceso Legalizado entra a la solicitud de la ronda');

    -- con el memorando registrado la ronda se cierra para ese tipo de proceso (no se crean mas procesos del tipo en la ronda)
    PERFORM pg_temp.falla(format('INSERT INTO procesos (tipo_proceso_id,objeto_contratacion,estado_macro_id,estado_proceso_id,creado_por,ronda_id) VALUES (%s,''Tardio'',%s,%s,%s,%s)',v_tp,v_mac,v_ini,u_ur,v_ronda),'ya tiene el memorando de solicitud de publicacion');
    PERFORM pg_temp.verifica((SELECT count(*) FROM procesos WHERE ronda_id=v_ronda)=3,'no se creo el proceso tardio');

    -- un proceso pertenece a una sola solicitud
    PERFORM pg_temp.falla(format('INSERT INTO solicitud_ronda_procesos (solicitud_id,proceso_id) VALUES (%s,%s)',v_sol,v_b),'solicitud_ronda_procesos_proceso_id_key');
    -- misma ronda y mismo tipo
    INSERT INTO procesos (tipo_proceso_id,objeto_contratacion,estado_macro_id,estado_proceso_id,creado_por,ronda_id) VALUES (v_tp,'De otra ronda',v_mac,v_ini,u_ur,(SELECT id FROM rondas_contratacion WHERE nombre='Ronda de pruebas')) RETURNING id INTO v_a;
    PERFORM set_config('app.transicion_en_curso','procesos',true);
    UPDATE procesos SET estado_proceso_id=(SELECT id FROM estados_proceso WHERE codigo='LEGALIZADO') WHERE id=v_a;
    PERFORM set_config('app.transicion_en_curso','',true);
    PERFORM pg_temp.falla(format('INSERT INTO solicitud_ronda_procesos (solicitud_id,proceso_id) VALUES (%s,%s)',v_sol,v_a),'no pertenece a la ronda de la solicitud');
    IF v_tp2 IS NOT NULL THEN
        UPDATE procesos SET ronda_id=v_ronda, tipo_proceso_id=v_tp2 WHERE id=v_a;
        PERFORM pg_temp.falla(format('INSERT INTO solicitud_ronda_procesos (solicitud_id,proceso_id) VALUES (%s,%s)',v_sol,v_a),'no es del tipo de proceso de la solicitud');
    END IF;

    -- la ronda de un proceso ya incluido no cambia
    PERFORM pg_temp.falla(format('UPDATE procesos SET ronda_id=%s WHERE id=%s',v_ronda2,v_b),'La ronda del proceso no puede cambiarse');
    UPDATE procesos SET ronda_id=v_ronda2 WHERE id=v_c;
    PERFORM pg_temp.verifica((SELECT ronda_id FROM procesos WHERE id=v_c)=v_ronda2,'la ronda de un proceso que aun no esta en una solicitud si puede cambiar');

    -- permisos
    PERFORM pg_temp.verifica((SELECT count(*) FROM rol_permiso rp JOIN roles r ON r.id=rp.rol_id JOIN permisos p ON p.id=rp.permiso_id
        WHERE r.codigo='COMPRAS_JEFE' AND p.codigo LIKE 'rondas.%')=4
        AND EXISTS (SELECT 1 FROM rol_permiso rp JOIN roles r ON r.id=rp.rol_id JOIN permisos p ON p.id=rp.permiso_id WHERE r.codigo='UNIDAD_REQUIRENTE' AND p.codigo='rondas.ver')
        AND NOT EXISTS (SELECT 1 FROM rol_permiso rp JOIN roles r ON r.id=rp.rol_id JOIN permisos p ON p.id=rp.permiso_id WHERE r.codigo='UNIDAD_REQUIRENTE' AND p.codigo IN ('rondas.crear','rondas.registrar_memorando')),
        'el jefe de Compras administra rondas y registra su memorando; la unidad solo las ve');
END $ronda$;

-- Flujo parametrizado por tipo de proceso (transiciones_proceso.tipo_proceso_id)
DO $tipo$
DECLARE
    u bigint; v_tpa bigint; v_tpb bigint; v_pa bigint; v_pb bigint; v_mac bigint; v_ini bigint; v_perm bigint;
    v_rev bigint; v_cor bigint; f_prep bigint; v_ronda bigint;
BEGIN
    INSERT INTO users (name,email) VALUES ('Unidad Tipo','tipo@t.ec') RETURNING id INTO u;
    INSERT INTO usuario_rol SELECT u, id FROM roles WHERE codigo='UNIDAD_REQUIRENTE';
    SELECT id INTO f_prep FROM fases WHERE codigo='PREPARATORIA';
    SELECT id INTO v_tpa FROM tipos_proceso ORDER BY id LIMIT 1;
    INSERT INTO tipos_proceso (codigo,nombre,prefijo) VALUES ('TIPO_PRUEBA_B','Tipo de prueba B','PB') RETURNING id INTO v_tpb;
    SELECT id INTO v_mac FROM estados_macro WHERE codigo='PREPARATORIA';
    SELECT id INTO v_ini FROM estados_proceso WHERE codigo='INICIO';
    SELECT id INTO v_rev FROM estados_proceso WHERE codigo='EN_REVISION';
    SELECT id INTO v_cor FROM estados_proceso WHERE codigo='EN_CORRECCION';
    SELECT permiso_id INTO v_perm FROM transiciones_proceso WHERE codigo='enviar_a_revision';
    SELECT id INTO v_ronda FROM rondas_contratacion WHERE nombre='Ronda de pruebas';

    PERFORM pg_temp.verifica((SELECT count(*) FROM transiciones_proceso t JOIN tipos_proceso tp ON tp.id=t.tipo_proceso_id WHERE tp.codigo<>'INFIMA_CUANTIA')=0,
        'las transiciones existentes aplican a todos los tipos (tipo_proceso_id NULL), salvo las de infima cuantia');

    -- generica (todos los tipos), especifica del tipo B con el mismo codigo y otra solo del tipo B
    INSERT INTO transiciones_proceso (estado_origen_id,estado_destino_id,codigo,nombre,permiso_id) VALUES (v_ini,v_rev,'zz_prueba','Prueba generica',v_perm);
    INSERT INTO transiciones_proceso (estado_origen_id,estado_destino_id,codigo,nombre,permiso_id,tipo_proceso_id) VALUES (v_ini,v_cor,'zz_prueba','Prueba tipo B',v_perm,v_tpb);
    INSERT INTO transiciones_proceso (estado_origen_id,estado_destino_id,codigo,nombre,permiso_id,tipo_proceso_id) VALUES (v_ini,v_cor,'zz_solo_b','Solo tipo B',v_perm,v_tpb);
    PERFORM pg_temp.falla(format($f$INSERT INTO transiciones_proceso (estado_origen_id,estado_destino_id,codigo,nombre,permiso_id,tipo_proceso_id) VALUES (%s,%s,'zz_prueba','Duplicada',%s,%s)$f$,v_ini,v_cor,v_perm,v_tpb),'transiciones_proceso_uq');

    INSERT INTO procesos (tipo_proceso_id,objeto_contratacion,estado_macro_id,estado_proceso_id,creado_por,ronda_id) VALUES (v_tpa,'Tipo A',v_mac,v_ini,u,v_ronda) RETURNING id INTO v_pa;
    INSERT INTO procesos (tipo_proceso_id,objeto_contratacion,estado_macro_id,estado_proceso_id,creado_por,ronda_id) VALUES (v_tpb,'Tipo B',v_mac,v_ini,u,v_ronda) RETURNING id INTO v_pb;
    PERFORM pg_temp.verifica((SELECT count(*) FROM historial_estados_proceso WHERE proceso_id IN (v_pa,v_pb))=2,
        'el historial inicial se crea para procesos de cualquier tipo');
    INSERT INTO asignaciones_proceso (proceso_id,user_id,rol_id,fase_id,asignado_por)
        SELECT p,u,(SELECT id FROM roles WHERE codigo='UNIDAD_REQUIRENTE'),f_prep,u FROM unnest(ARRAY[v_pa,v_pb]) p;

    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_pa,'zz_solo_b',u),'no esta permitida');
    PERFORM aplicar_transicion_proceso(v_pa,'zz_prueba',u);
    PERFORM aplicar_transicion_proceso(v_pb,'zz_prueba',u);
    PERFORM pg_temp.verifica((SELECT estado_proceso_id FROM procesos WHERE id=v_pa)=v_rev,
        'el proceso del tipo A usa la transicion generica');
    PERFORM pg_temp.verifica((SELECT estado_proceso_id FROM procesos WHERE id=v_pb)=v_cor,
        'la transicion del tipo B prevalece sobre la generica con el mismo codigo');
END $tipo$;

-- Memorando de ronda del Administrador de datos: procesos en cualquier estado y, en la carga inicial, sin PDF
DO $datos$
DECLARE
    u bigint; v_ronda bigint; v_tp bigint; v_mac bigint; v_ini bigint; v_p bigint; v_s1 bigint; v_s2 bigint;
BEGIN
    SELECT id INTO u FROM users WHERE email='tipo@t.ec';
    SELECT id INTO v_ronda FROM rondas_contratacion WHERE nombre='Ronda de pruebas';
    SELECT id INTO v_tp FROM tipos_proceso ORDER BY id LIMIT 1;
    SELECT id INTO v_mac FROM estados_macro WHERE codigo='PREPARATORIA';
    SELECT id INTO v_ini FROM estados_proceso WHERE codigo='INICIO';
    INSERT INTO procesos (tipo_proceso_id,objeto_contratacion,estado_macro_id,estado_proceso_id,creado_por,ronda_id)
        VALUES (v_tp,'Proceso en INICIO para memorando de datos',v_mac,v_ini,u,v_ronda) RETURNING id INTO v_p;

    -- el memorando normal exige PDF y proceso Legalizado
    PERFORM pg_temp.falla(format($f$INSERT INTO solicitudes_publicacion_ronda (ronda_id,tipo_proceso_id,numero_memorando,registrada_por) VALUES (%s,%s,'M-1',%s)$f$,v_ronda,v_tp,u),'archivo_ck');
    INSERT INTO solicitudes_publicacion_ronda (ronda_id,tipo_proceso_id,numero_memorando,archivo_ruta,archivo_nombre,registrada_por) VALUES (v_ronda,v_tp,'M-1','a.pdf','a.pdf',u) RETURNING id INTO v_s1;
    PERFORM pg_temp.falla(format('INSERT INTO solicitud_ronda_procesos (solicitud_id,proceso_id) VALUES (%s,%s)',v_s1,v_p),'debe estar Legalizado');

    -- el del Administrador de datos acepta cualquier estado y no necesita PDF
    INSERT INTO solicitudes_publicacion_ronda (ronda_id,tipo_proceso_id,numero_memorando,registrada_por,carga_datos) VALUES (v_ronda,v_tp,'M-2',u,true) RETURNING id INTO v_s2;
    INSERT INTO solicitud_ronda_procesos (solicitud_id,proceso_id) VALUES (v_s2,v_p);
    PERFORM pg_temp.verifica((SELECT count(*) FROM solicitud_ronda_procesos WHERE proceso_id=v_p)=1,
        'memorando de datos: el proceso en INICIO se incluye sin PDF');
END $datos$;

-- Infima cuantia: tipo IC, codigo propio y estudio de mercado del analista en lugar de la comision
DO $ic$
DECLARE
    u_ur bigint; u_ca bigint; v_ic bigint; v_p bigint; v_pub bigint; v_prov bigint; v_of bigint; v_d bigint; v_cod text;
    v_ronda bigint; v_mac bigint; v_pre bigint; v_ini bigint; v_rol bigint; v_n int;
BEGIN
    SELECT id INTO u_ur FROM users WHERE email='ur@t.ec';
    SELECT id INTO u_ca FROM users WHERE email='ca@t.ec';
    SELECT id INTO v_ic FROM tipos_proceso WHERE codigo='INFIMA_CUANTIA';
    SELECT id INTO v_ronda FROM rondas_contratacion WHERE nombre='Ronda de pruebas';
    SELECT id INTO v_mac FROM estados_macro WHERE codigo='PREPARATORIA';
    SELECT id INTO v_pre FROM estados_macro WHERE codigo='PRECONTRACTUAL';
    SELECT id INTO v_ini FROM estados_proceso WHERE codigo='INICIO';
    SELECT id INTO v_rol FROM roles WHERE codigo='COMPRAS_ANALISTA';
    PERFORM pg_temp.verifica(v_ic IS NOT NULL AND (SELECT prefijo FROM tipos_proceso WHERE id=v_ic)='IC','existe el tipo de proceso Infima Cuantia (prefijo IC)');

    INSERT INTO procesos (tipo_proceso_id,objeto_contratacion,estado_macro_id,estado_proceso_id,creado_por,ronda_id)
        VALUES (v_ic,'Proceso de infima cuantia',v_mac,v_ini,u_ur,v_ronda) RETURNING id INTO v_p;
    PERFORM set_config('app.transicion_en_curso','procesos',true);
    UPDATE procesos SET estado_macro_id=v_pre, estado_proceso_id=(SELECT id FROM estados_proceso WHERE codigo='PARA_PUBLICAR') WHERE id=v_p;
    PERFORM set_config('app.transicion_en_curso','',true);
    INSERT INTO asignaciones_proceso (proceso_id,user_id,rol_id,fase_id,asignado_por)
        VALUES (v_p,u_ca,v_rol,(SELECT id FROM fases WHERE codigo='PRECONTRACTUAL'),u_ca);
    v_cod := asignar_codigo_proceso(v_p,u_ca);
    PERFORM pg_temp.verifica(v_cod = 'IC-AILEP-' || to_char(now() AT TIME ZONE 'America/Guayaquil','YYYY') || '-001',
        'el codigo de infima cuantia usa su propio prefijo y contador (IC-AILEP-AAAA-001)');

    -- publicacion con una oferta y el proceso en estudio de mercado
    INSERT INTO publicaciones (proceso_id,secuencia,codigo_nc,fecha_publicacion,fecha_limite)
        VALUES (v_p,1,'NC-1798194964001-2026-09001',now(),now()+interval '2 days') RETURNING id INTO v_pub;
    INSERT INTO proveedores (razon_social) VALUES ('Proveedor IC') RETURNING id INTO v_prov;
    INSERT INTO ofertas (proceso_id,publicacion_id,proveedor_id,estado_oferta_id,creado_por)
        VALUES (v_p,v_pub,v_prov,(SELECT id FROM estados_oferta WHERE codigo='RECIBIDA'),u_ca) RETURNING id INTO v_of;
    PERFORM set_config('app.transicion_en_curso','procesos',true);
    UPDATE procesos SET estado_proceso_id=(SELECT id FROM estados_proceso WHERE codigo='ESTUDIO_MERCADO') WHERE id=v_p;
    PERFORM set_config('app.transicion_en_curso','',true);

    -- solo el analista asignado (permiso propio) remite el estudio; sin documentos no avanza
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_informe_seleccion',u_ur),'no tiene el permiso');
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_informe_seleccion',u_ca),'Estudio de mercado');
    -- memorando de remision, estudio y validacion de firmas: sin alguno no avanza
    v_d := pg_temp.cargar_documento(v_p,'ESTUDIO_MERCADO_SELECCION',u_ca);
    PERFORM aplicar_transicion_documento(v_d,'registrar_sin_revision',u_ca);
    PERFORM aplicar_transicion_documento(v_d,'registrar_legalizado',u_ca);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_informe_seleccion',u_ca),'Memorando de remision de informe');
    v_d := pg_temp.cargar_documento(v_p,'MEMORANDO_REMISION_INFORME',u_ca);
    PERFORM aplicar_transicion_documento(v_d,'registrar_sin_revision',u_ca);
    PERFORM aplicar_transicion_documento(v_d,'registrar_legalizado',u_ca);
    PERFORM pg_temp.falla(format('SELECT aplicar_transicion_proceso(%s,%L,%s)',v_p,'remitir_informe_seleccion',u_ca),'Validacion de firmas');
    v_d := pg_temp.cargar_documento(v_p,'VALIDACION_FIRMAS_INFORME',u_ca);
    PERFORM aplicar_transicion_documento(v_d,'registrar_sin_revision',u_ca);
    PERFORM aplicar_transicion_documento(v_d,'registrar_legalizado',u_ca);
    -- el analista elige la oferta ganadora (ofertas.seleccionar)
    PERFORM aplicar_transicion_oferta(v_of,'seleccionar_ganadora',u_ca);
    PERFORM aplicar_transicion_proceso(v_p,'remitir_informe_seleccion',u_ca);
    PERFORM pg_temp.verifica((SELECT ep.codigo FROM procesos p JOIN estados_proceso ep ON ep.id=p.estado_proceso_id WHERE p.id=v_p)='PARA_CERTIFICACIONES',
        'el estudio de mercado pasa el proceso a Para certificaciones (como el informe de la comision)');

    -- el tipo no usa la comision: sus transiciones propias reemplazan a las genericas con el mismo codigo
    PERFORM pg_temp.verifica((SELECT count(*) FROM transiciones_proceso t WHERE t.tipo_proceso_id=v_ic)=3,
        'infima cuantia define 3 transiciones propias');
    SELECT count(*) INTO v_n FROM transicion_proceso_requisitos r JOIN transiciones_proceso t ON t.id=r.transicion_id
     WHERE t.tipo_proceso_id=v_ic AND t.codigo='solicitar_designacion_comision';
    PERFORM pg_temp.verifica(v_n=2,'remitir a estudio de mercado exige Necesidad finalizada y Acta de proformas (sin memorandos de comision)');
END $ic$;

-- Distributivo (Excel + PDF legalizado) y Validacion de firmas (PDF o Word)
DO $dist$
BEGIN
    PERFORM pg_temp.verifica((SELECT extensiones_permitidas FROM tipos_documento WHERE codigo='DISTRIBUTIVO')='xlsx',
        'el Distributivo (genera la distribucion) es un Excel');
    PERFORM pg_temp.verifica((SELECT extensiones_permitidas FROM tipos_documento WHERE codigo='DISTRIBUTIVO_LEGALIZADO')='pdf'
        AND (SELECT permite_multiples FROM tipos_documento WHERE codigo='DISTRIBUTIVO_LEGALIZADO'),
        'el Distributivo legalizado es PDF y admite varios archivos');
    PERFORM pg_temp.verifica((SELECT extensiones_permitidas FROM tipos_documento WHERE codigo='VALIDACION_FIRMAS_ELECTRONICAS')='pdf,doc,docx'
        AND (SELECT permite_multiples FROM tipos_documento WHERE codigo='VALIDACION_FIRMAS_ELECTRONICAS'),
        'la Validacion de firmas admite PDF o Word y varios archivos');
    PERFORM pg_temp.verifica((SELECT count(*) FROM transicion_proceso_requisitos r JOIN transiciones_proceso t ON t.id=r.transicion_id
        JOIN tipos_documento td ON td.id=r.tipo_documento_id WHERE td.codigo='DISTRIBUTIVO_LEGALIZADO'
        AND t.codigo IN ('remitir_legalizados','remitir_correccion','remitir_republicacion'))=3,
        'remitir legalizados, corregir y re-publicar exigen el Distributivo legalizado');
END $dist$;

-- Entrega 31b: asignar la unidad requirente a procesos existentes
DO $uni$
BEGIN
    PERFORM pg_temp.verifica((SELECT count(*) FROM permisos WHERE codigo='procesos.asignar_unidad_requirente' AND NOT requiere_asignacion)=1,
        'existe el permiso procesos.asignar_unidad_requirente');
    PERFORM pg_temp.verifica((SELECT count(*) FROM rol_permiso rp JOIN roles r ON r.id=rp.rol_id JOIN permisos p ON p.id=rp.permiso_id
        WHERE p.codigo='procesos.asignar_unidad_requirente' AND r.codigo IN ('CARGA_DATOS','ADMIN'))=2
        AND NOT EXISTS (SELECT 1 FROM rol_permiso rp JOIN roles r ON r.id=rp.rol_id JOIN permisos p ON p.id=rp.permiso_id
        WHERE p.codigo='procesos.asignar_unidad_requirente' AND r.codigo NOT IN ('CARGA_DATOS','ADMIN')),
        'solo el Administrador de datos y el del sistema pueden asignar la unidad requirente');
END $uni$;

-- Entrega 31g: documentos fijos de Infima Cuantia
DO $fij$
DECLARE v_ic bigint := (SELECT id FROM tipos_proceso WHERE codigo='INFIMA_CUANTIA');
        v_ab bigint := (SELECT id FROM tipos_proceso WHERE codigo='ABASTECIMIENTO_CENTRALIZADO');
BEGIN
    PERFORM pg_temp.verifica((SELECT count(*) FROM documentos_fijos WHERE tipo_proceso_id=v_ic AND activo)=3
        AND NOT EXISTS (SELECT 1 FROM documentos_fijos WHERE tipo_proceso_id=v_ic AND activo AND codigo='ANEXO_VINCULACIONES'),
        'Infima Cuantia no usa el Anexo Vinculaciones');
    PERFORM pg_temp.verifica((SELECT count(*) FROM documentos_fijos WHERE tipo_proceso_id=v_ab AND activo)=4,
        'Abastecimiento Centralizado conserva sus 4 documentos fijos');
    PERFORM pg_temp.verifica((SELECT nombre FROM documentos_fijos WHERE tipo_proceso_id=v_ic AND codigo='PROYECTO_ORDEN_COMPRA')='Proyecto de Orden de Compra de Ínfima Cuantía',
        'el proyecto de orden de compra de Infima Cuantia tiene nombre propio');
END $fij$;

-- Entrega 32a: roles de tableros
DO $rol$
BEGIN
    PERFORM pg_temp.verifica((SELECT count(*) FROM roles WHERE codigo IN ('COMPRAS_ESTRATEGICAS','GERENTE_GENERAL'))=2,
        'existen los roles Compras Estrategicas y Gerente General');
    PERFORM pg_temp.verifica(EXISTS (SELECT 1 FROM rol_permiso rp JOIN roles r ON r.id=rp.rol_id JOIN permisos p ON p.id=rp.permiso_id
        WHERE r.codigo='COMPRAS_ESTRATEGICAS' AND p.codigo IN ('procesos.ver','rondas.ver')) ,
        'Compras Estrategicas ve procesos y rondas');
    PERFORM pg_temp.verifica(NOT EXISTS (SELECT 1 FROM rol_permiso rp JOIN roles r ON r.id=rp.rol_id JOIN permisos p ON p.id=rp.permiso_id
        WHERE r.codigo='COMPRAS_ESTRATEGICAS' AND (p.modulo IN ('usuarios','roles','permisos','catalogos','flujos','parametros','auditoria') OR p.codigo NOT LIKE '%.ver' AND p.codigo NOT LIKE 'reportes.%')),
        'Compras Estrategicas es de solo lectura');
    PERFORM pg_temp.verifica(NOT EXISTS (SELECT 1 FROM rol_permiso rp JOIN roles r ON r.id=rp.rol_id WHERE r.codigo='GERENTE_GENERAL'),
        'el Gerente General no tiene permisos sobre procesos ni rondas (solo su tablero)');
END $rol$;

-- Entrega 32b: rol de carga de documentos en procesos asignados
DO $carga$
BEGIN
    PERFORM pg_temp.verifica(EXISTS (SELECT 1 FROM roles WHERE codigo='CARGA_DOCUMENTOS'), 'existe el rol Carga de documentos');
    PERFORM pg_temp.verifica((SELECT count(*) FROM rol_fase rf JOIN roles r ON r.id=rf.rol_id WHERE r.codigo='CARGA_DOCUMENTOS')=4,
        'Carga de documentos tiene las cuatro fases');
    PERFORM pg_temp.verifica(NOT EXISTS (SELECT 1 FROM rol_permiso rp JOIN roles r ON r.id=rp.rol_id JOIN permisos p ON p.id=rp.permiso_id
        WHERE r.codigo='CARGA_DOCUMENTOS' AND (p.codigo LIKE 'rondas.%' OR p.codigo LIKE 'proveedores.%' OR p.codigo LIKE 'establecimientos.%')),
        'Carga de documentos no tiene permisos de rondas, proveedores ni establecimientos');
    PERFORM pg_temp.verifica((SELECT count(*) FROM rol_permiso rp JOIN roles r ON r.id=rp.rol_id JOIN permisos p ON p.id=rp.permiso_id
        WHERE r.codigo='CARGA_DOCUMENTOS' AND p.codigo IN ('documentos.subir','documentos.legalizar_datos','ordenes_compra.editar','publicaciones.editar','ofertas.editar','distribucion.reemplazar'))=6,
        'Carga de documentos carga documentos y datos como el Administrador de datos');
    PERFORM pg_temp.verifica(NOT EXISTS (SELECT 1 FROM rol_permiso rp JOIN roles r ON r.id=rp.rol_id JOIN permisos p ON p.id=rp.permiso_id
        WHERE r.codigo='CARGA_DOCUMENTOS' AND p.modulo IN ('usuarios','roles','permisos','catalogos','flujos','parametros','auditoria')),
        'Carga de documentos no administra el sistema');
END $carga$;

-- Consulta de todas las vistas (falla si alguna esta mal definida)
DO $$
DECLARE v text;
BEGIN
    FOR v IN SELECT table_name FROM information_schema.views WHERE table_schema='public' LOOP
        EXECUTE format('SELECT * FROM %I LIMIT 1', v);
    END LOOP;
    RAISE NOTICE 'OK: todas las vistas son consultables';
END $$;
ROLLBACK;
