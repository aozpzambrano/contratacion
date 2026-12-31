# Entrega A — Arquitectura de datos (Etapa 3)

Sistema de Contratación Pública por Fases — AIL E.P.
Stack verificado: PHP 8.3 · Laravel 13.43 · Filament 4.16 · PostgreSQL 16.

> Estado: **v2, ajustada con tus respuestas**. El script SQL (`database/sql/01_esquema_contratacion.sql`) es ahora la fuente de verdad de columnas y restricciones; este documento explica las decisiones.
> Fuente principal: modelo Bizagi. El Excel es solo referencia de campos.

### Cambios de v2 respecto a v1

| # | Cambio | Motivo |
|---|---|---|
| 1 | Roles: `COMPRAS` se separa en `COMPRAS_JEFE` (recibe y asigna) y `COMPRAS_ANALISTA` (revisa y publica; puede ser otra persona distinta del revisor, por eso las asignaciones son por actividad). Total 10 roles. | Respuesta 7. |
| 2 | Fase Contractual limitada a: orden de compra, entregas (fecha, responsable, cantidades), administrador de contrato y documentos de cierre. El pago y el acta no se modelan como flujo; solo existen como **tipos de documento**. | Respuestas 2 y 6. |
| 3 | Nueva tabla `devoluciones` (memorando, motivo, `reapertura_permitida`). `reabrir` solo procede si la última devolución lo autoriza; si no, solo `cerrar_sin_reapertura`. El analista de Compras ejecuta estas transiciones. | Respuesta 3. |
| 4 | `procesos.proceso_origen_id` desaparece. Reabrir usa **el mismo proceso** con `procesos.ciclo` (+1) y `publicaciones.ciclo`. El código NC puede repetirse entre ciclos. | Respuestas 3 y 4. |
| 5 | `procesos.codigo` es **nullable**: lo asigna Compras antes de publicar (Bizagi: "Asignar responsable y número de proceso"). | Bizagi. |
| 6 | Nueva tabla `transicion_proceso_requisitos`: documentos requeridos por transición (tipo + estado mínimo). Hoy vacía; se llena desde la aplicación cuando definan los obligatorios. | Respuesta 5. |
| 7 | Permiso nuevo `expedientes.descargar` para el formulario de descarga masiva de documentos del proceso (los usuarios autorizados se definirán). | Respuesta 5. |
| 8 | `ofertas.publicacion_id` pasa a obligatorio. `estados_documento.grupo` y `estados_oferta.resultado` permiten reportes sin comparar códigos. | Diseño. |
| 9 | `entregas.responsable_id` (administrador de contrato que registra). | Respuesta 2. |
| 10 | Transiciones de proceso: 19 (se elimina `solicitar_reapertura` desde Cierre y se agrega `cerrar_sin_reapertura`). | Respuesta 3. |

**Total: 49 tablas nuevas**, más `users` y las de Laravel.

---

## 1. Convenciones

| Tema | Regla |
|---|---|
| Nombres | Tablas y columnas en español, minúsculas, `snake_case`, plural en tablas (`proveedores`, `publicaciones`). Sin prefijos de columna. |
| Excepción de framework | `users` (con `email`, `password`) y `created_at` / `updated_at` / `deleted_at` se mantienen por compatibilidad con Laravel. |
| Claves | `id` bigint identidad. Foráneas `<singular>_id`. Usuarios: `user_id`. |
| Fechas | `timestamptz`. Se guardan en UTC y se muestran en `America/Guayaquil`. |
| Dinero y cantidades | `numeric(14,4)` para precios unitarios, `numeric(16,2)` para totales, `integer`/`bigint` para cantidades. |
| Catálogos | Tablas configurables con `codigo` (estable, usado por el código) y `nombre` (editable). El código PHP nunca compara nombres. |
| Inmutabilidad | Tablas históricas son *append-only*: un trigger bloquea `UPDATE` y `DELETE` (ver §9). |
| Estados | Tres ámbitos independientes: **proceso**, **documento**, **oferta**. Cada uno con su catálogo, sus transiciones y su historial. |
| Permisos | `modulo.accion` en minúsculas, p. ej. `documentos.solicitar_correccion`. |

---

## 2. Diagramas entidad-relación

### 2.1 Seguridad

```mermaid
erDiagram
    users ||--o{ usuario_rol : "tiene"
    roles ||--o{ usuario_rol : "asignado a"
    roles ||--o{ rol_permiso : "agrupa"
    permisos ||--o{ rol_permiso : "otorgado en"
    roles ||--o{ rol_fase : "actúa en"
    fases ||--o{ rol_fase : "permite"
    users ||--o{ auditoria : "genera"
```

### 2.2 Flujo y procesos

```mermaid
erDiagram
    fases ||--o{ etapas : "contiene"
    etapas ||--o{ actividades : "contiene"
    roles ||--o{ actividades : "responsable"
    estados_macro ||--o{ estados_proceso : "agrupa (referencial)"
    estados_proceso ||--o{ transiciones_proceso : "origen"
    estados_proceso ||--o{ transiciones_proceso : "destino"
    permisos ||--o{ transiciones_proceso : "autoriza"
    tipos_proceso ||--o{ procesos : "clasifica"
    estados_macro ||--o{ procesos : "estado macro"
    estados_proceso ||--o{ procesos : "estado operativo"
    procesos ||--o{ procesos : "reproceso (origen)"
    procesos ||--o{ proceso_items : "líneas"
    procesos ||--o{ asignaciones_proceso : "intervienen"
    users ||--o{ asignaciones_proceso : "asignado"
    roles ||--o{ asignaciones_proceso : "como"
    procesos ||--o{ historial_estados_proceso : "historial"
    transiciones_proceso ||--o{ historial_estados_proceso : "aplicada"
```

### 2.3 Gestión documental

```mermaid
erDiagram
    tipos_documento ||--o{ documentos : "clasifica"
    procesos ||--o{ documentos : "pertenece"
    estados_documento ||--o{ documentos : "estado"
    documentos ||--o{ documento_versiones : "versiones"
    archivos ||--o{ documento_versiones : "contiene"
    documentos ||--o{ asignaciones_documento : "asignado"
    users ||--o{ asignaciones_documento : "revisor"
    documento_versiones ||--o{ revisiones : "se revisa"
    revisiones ||--o{ observaciones : "registra"
    observaciones ||--o{ correcciones : "se atiende"
    documento_versiones ||--o{ correcciones : "nueva versión"
    documento_versiones ||--o{ aprobaciones : "se aprueba"
    documento_versiones ||--o{ legalizaciones : "se legaliza"
    documentos ||--o{ historial_estados_documento : "historial"
```

### 2.4 Proveedores, ofertas y contratación

```mermaid
erDiagram
    procesos ||--o{ publicaciones : "publica (sin limite)"
    proveedores ||--o{ proveedor_alias : "alias"
    proveedores ||--o{ ofertas : "presenta"
    procesos ||--o{ ofertas : "recibe"
    publicaciones ||--o{ ofertas : "en"
    estados_oferta ||--o{ ofertas : "estado"
    ofertas ||--o{ oferta_items : "precios"
    proceso_items ||--o{ oferta_items : "línea"
    ofertas ||--o{ oferta_evaluaciones : "evaluada"
    proceso_items ||--o{ precios_referenciales : "referencia"
    tipos_designacion ||--o{ designaciones : "tipo"
    procesos ||--o{ designaciones : "designa"
    designaciones ||--o{ designacion_miembros : "integra"
    users ||--o{ designacion_miembros : "miembro"
    procesos ||--o{ ordenes_compra : "genera"
    ofertas ||--o{ ordenes_compra : "adjudicada"
    ordenes_compra ||--o{ entregas : "se entrega"
    entregas ||--o{ entrega_items : "detalle"
    proceso_items ||--o{ entrega_items : "línea"
```

---

## 3. Diccionario de datos

Notación: **PK**, *FK*, `U` único, `N` nullable. Se omiten `created_at`/`updated_at` salvo en tablas append-only (solo `created_at`).

### 3.1 Seguridad y administración

| Tabla | Columnas | Notas |
|---|---|---|
| `users` | `id`, `name`, `email` U, `password`, `cedula` U N, `cargo` N, `unidad` N, `activo` bool | Ya existe. Se conserva. |
| `roles` | `id`, `codigo` U, `nombre`, `descripcion` N, `es_sistema` bool, `activo` bool | `es_sistema` impide borrar roles base. |
| `permisos` | `id`, `codigo` U, `nombre`, `descripcion` N, `modulo`, `requiere_asignacion` bool, `activo` bool | `requiere_asignacion`: la Policy exige que el registro esté asignado al usuario (ver §7). |
| `rol_permiso` | *rol_id*, *permiso_id* — PK compuesta | |
| `usuario_rol` | *user_id*, *rol_id* — PK compuesta | Un usuario puede tener varios roles. |
| `rol_fase` | *rol_id*, *fase_id* — PK compuesta | Acceso por fase: un rol solo opera en las fases listadas. |
| `parametros` | `id`, `clave` U, `valor`, `tipo`, `descripcion` | Reglas numéricas configurables (§6). |
| `auditoria` | `id`, *user_id* N, `evento`, `entidad`, `entidad_id` N, `valores_anteriores` jsonb N, `valores_nuevos` jsonb N, `ip` N, `agente` N, `created_at` | Append-only. Incluye login, descargas y exportaciones (`evento` = `documento.descargado`, `reporte.exportado`…). |

### 3.2 Configuración de flujo

| Tabla | Columnas | Notas |
|---|---|---|
| `fases` | `id`, `codigo` U, `nombre`, `orden`, `activo` | Preparatoria, Precontractual, Contractual. |
| `estados_macro` | `id`, `codigo` U, `nombre`, `orden`, *fase_id* N | 4 filas: Preparatoria, Precontractual, Contractual, Finalizado. |
| `etapas` | `id`, *fase_id*, `codigo` U, `nombre`, `orden`, `activo` | Agrupan actividades. |
| `actividades` | `id`, *etapa_id*, `codigo` U, `nombre`, `tipo` (`tarea`/`subproceso`/`decision`), `orden`, *rol_id* N, `activo` | Traducción de Bizagi a datos. `rol_id` = carril responsable. |
| `estados_proceso` | `id`, `codigo` U, `nombre`, `orden`, `es_inicial`, `es_final`, `color` N, `activo` | Estados operativos configurables. |
| `transiciones_proceso` | `id`, *estado_origen_id* N, *estado_destino_id*, `codigo`, `nombre`, *estado_macro_destino_id* N, *permiso_id*, `requiere_comentario`, `requiere_documento_aprobado`, `validaciones` jsonb N, `activo` | U(`estado_origen_id`,`codigo`). `estado_origen_id` NULL = creación. `estado_macro_destino_id` NULL = no cambia el macro. |
| `historial_estados_proceso` | `id`, *proceso_id*, *transicion_id*, *estado_origen_id* N, *estado_destino_id*, *estado_macro_id*, *user_id*, `comentario` N, `created_at` | Append-only. |
| `estados_documento` | `id`, `codigo` U, `nombre`, `orden`, `es_inicial`, `es_final`, `activo` | |
| `transiciones_documento` | misma estructura que `transiciones_proceso`, sin macro | |
| `historial_estados_documento` | `id`, *documento_id*, *transicion_id*, origen, destino, *user_id*, `comentario` N, `created_at` | Append-only. |
| `estados_oferta` | `id`, `codigo` U, `nombre`, `orden`, `es_inicial`, `es_final`, `activo` | |
| `transiciones_oferta` | misma estructura | |
| `historial_estados_oferta` | `id`, *oferta_id*, *transicion_id*, origen, destino, *user_id*, `comentario` N, `created_at` | Append-only. |
| `tipos_proceso` | `id`, `codigo` U, `nombre`, `prefijo`, `activo` | Bizagi: "Seleccionar el tipo de proceso (Abastecimiento Centralizado)". |
| `tipos_designacion` | `id`, `codigo` U, `nombre`, `monto_minimo` numeric N, `orden`, `activo` | Reemplaza el `IF` del Excel (col. AD). Umbrales editables. |

### 3.3 Procesos y asignaciones

| Tabla | Columnas | Notas |
|---|---|---|
| `procesos` | `id`, `codigo` U, *tipo_proceso_id*, `objeto_contratacion`, `codigo_cpc` N, *estado_macro_id*, *estado_proceso_id*, `observacion` N, *creado_por* (user_id), `deleted_at` N | `proceso_origen_id`: reproceso/reapertura (006 → 070). |
| `proceso_items` | `id`, *proceso_id*, `numero_linea`, `cum`, `descripcion`, `cantidad` bigint | U(`proceso_id`,`numero_linea`). Líneas de producto. |
| `precios_referenciales` | `id`, *proceso_item_id*, *proveedor_id* N, `fuente`, `precio_unitario` | Excel "PRECIOS MSP" (K, L). `fuente` por confirmar. |
| `asignaciones_proceso` | `id`, *proceso_id*, *user_id*, *rol_id*, *fase_id*, *etapa_id* N, *actividad_id* N, *asignado_por*, `fecha_inicio`, `fecha_fin` N, `activo` | Quién interviene en cada fase/etapa del proceso. Base del control "por responsable". |

### 3.4 Gestión documental

| Tabla | Columnas | Notas |
|---|---|---|
| `tipos_documento` | `id`, `codigo` U, `nombre`, *fase_id* N, *etapa_id* N, *rol_generador_id* N, *rol_revisor_id* N, `requiere_revision`, `requiere_aprobacion`, `requiere_legalizacion`, `extensiones_permitidas`, `tamano_maximo_mb`, `activo` | Configurable sin tocar código. |
| `archivos` | `id`, `disco`, `ruta`, `nombre_original`, `nombre_interno` U, `extension`, `mime`, `tamano_bytes`, `hash_sha256`, *user_id*, `created_at` | Append-only. Sin binarios en BD. |
| `documentos` | `id`, *proceso_id*, *tipo_documento_id*, *etapa_id* N, *estado_documento_id*, *version_actual_id* N, `titulo`, `numero_documento` N, `fecha_documento` N, *oferta_id* N, *designacion_id* N, *creado_por*, `deleted_at` N | `numero_documento` = código institucional (p. ej. memorandos). `oferta_id`/`designacion_id` enlazan documentos a ofertas y designaciones. |
| `documento_versiones` | `id`, *documento_id*, `numero_version`, *archivo_id*, *user_id*, `comentario` N, `created_at` | U(`documento_id`,`numero_version`). Append-only: **nunca se sobrescribe**. |
| `asignaciones_documento` | `id`, *documento_id*, *user_id*, `tarea` (`revisar`/`corregir`), *asignado_por*, `fecha_asignacion`, `fecha_fin` N, `activo` | Base de "solo revisa lo que le asignaron". |
| `revisiones` | `id`, *documento_version_id*, `numero_revision`, *revisor_id* (user), `resultado` (`aprobada`/`con_observaciones`), `fecha_inicio`, `fecha_fin` N, `created_at` | Append-only. |
| `observaciones` | `id`, *revision_id*, `tipo` (`observacion`/`recomendacion`), `texto`, *user_id*, `created_at` | Append-only. |
| `correcciones` | `id`, *observacion_id*, *documento_version_id* (versión que corrige), *user_id*, `descripcion`, `created_at` | Append-only. |
| `aprobaciones` | `id`, *documento_version_id*, *user_id*, `comentario` N, `created_at` | Append-only. |
| `legalizaciones` | `id`, *documento_version_id*, *user_id*, *archivo_id* N (documento firmado), `observacion` N, `created_at` | Append-only. |

### 3.5 Proveedores, ofertas y contratación

| Tabla | Columnas | Notas |
|---|---|---|
| `proveedores` | `id`, `ruc` U N, `razon_social`, `activo`, `deleted_at` N | RUC nullable: el Excel solo tiene nombre hasta la OC. |
| `proveedor_alias` | `id`, *proveedor_id*, `alias` U | Mapea "PEZCAL" ↔ razón social para la importación. |
| `publicaciones` | `id`, *proceso_id*, `secuencia` smallint, `codigo_nc`, `enlace` N, `fecha_publicacion`, `fecha_limite`, `observacion` N | U(`proceso_id`,`secuencia`). Excel AG–AK y AL–AP. `codigo_nc` **no** es único global (006 y 070 lo comparten). |
| `ofertas` | `id`, *proceso_id*, *publicacion_id* N, *proveedor_id*, *estado_oferta_id*, `fecha_presentacion` N, `observacion` N, `deleted_at` N | U(`proceso_id`,`proveedor_id`,`publicacion_id`). Excel M–Z. |
| `oferta_items` | `id`, *oferta_id*, *proceso_item_id*, `precio_unitario` | U(`oferta_id`,`proceso_item_id`). Totales **calculados** en vistas. |
| `oferta_evaluaciones` | `id`, *oferta_id*, *evaluador_id* (user), `cumple` bool, `seleccionada` bool, `motivo` N, `created_at` | Append-only. |
| `designaciones` | `id`, *proceso_id*, *tipo_designacion_id*, `monto_referencia` N, `fecha` N, `observacion` N | Excel AD–AF. Memorandos = filas en `documentos` con `designacion_id`. |
| `designacion_miembros` | `id`, *designacion_id*, *user_id*, *rol_id* | Integrantes de la Comisión / delegado / financiero / jurídico. |
| `ordenes_compra` | `id`, *proceso_id*, *oferta_id*, *proveedor_id*, `numero` N, `fecha_orden`, `representante_legal` N, `administrador_nombre` N, `administrador_correo` N, *administrador_user_id* N | Excel AQ–AV. El administrador puede no ser usuario del sistema. |
| `entregas` | `id`, *orden_compra_id*, `numero_entrega`, `fecha_entrega`, `observacion` N | U(`orden_compra_id`,`numero_entrega`). Excel AW–BD. Normaliza "Entrega 1/2". |
| `entrega_items` | `id`, *entrega_id*, *proceso_item_id*, `cantidad`, `precio_unitario` | Total de entrega calculado. |

**Total: 47 tablas nuevas**, más `users` (existente) y las de Laravel (`sessions`, `cache`, `jobs`, etc.).

---

## 4. Cobertura del Excel (56 columnas)

| Columnas | Destino |
|---|---|
| A (Item) | Descartada: es un contador; el identificador es `procesos.codigo`. |
| B | `procesos.codigo` |
| C | `procesos.codigo_cpc` |
| D | `procesos.objeto_contratacion` |
| E | `proceso_items.descripcion` |
| F | `proceso_items.cum` |
| G | `proceso_items.cantidad` |
| H | `estados_proceso` (mapeo en §5) |
| I | `asignaciones_proceso` (rol analista responsable) |
| J | Descartada (el N.º de pedido no se necesita) |
| K, L | `precios_referenciales` |
| M–Z | `ofertas`, `oferta_items`, `proveedores`, `proveedor_alias` |
| O, P, S, T, W, X, AA, AB | Calculados en vistas (no se almacenan) |
| AC | Regla: `parametros.minimo_proformas` |
| AD | `tipos_designacion` + `designaciones` |
| AE, AF | `documentos.numero_documento` (memorandos) con `designacion_id` |
| AG–AJ, AL–AO | `publicaciones` (1..n por ciclo, sin límite) |
| AK, AP | Calculados: conteo de `ofertas` por publicación |
| AQ–AV | `ordenes_compra` |
| AW–BC | `entregas`, `entrega_items` |
| BD | `procesos.observacion` / `ordenes_compra` (por confirmar) |

---

## 5. Catálogo de estados (referencial, configurable)

### 5.1 Estados macro

`PREPARATORIA` · `PRECONTRACTUAL` · `CONTRACTUAL` · `FINALIZADO`

El macro **no se deduce del estado operativo**: cambia solo cuando una transición lo indica (`estado_macro_destino_id`). Esto resuelve que "En revisión" y "En corrección" ocurren en dos fases: la revisión del expediente la hace Compras (carril Precontractual en Bizagi) sobre un expediente generado en Preparatoria.

### 5.2 Estados operativos de proceso

| Orden | Código | Nombre | Inicial | Final |
|---|---|---|---|---|
| 1 | `INICIO` | Inicio | ✔ | |
| 2 | `EN_REVISION` | En revisión | | |
| 3 | `EN_CORRECCION` | En corrección | | |
| 4 | `PARA_LEGALIZAR` | Para legalizar | | |
| 5 | `PARA_PUBLICAR` | Para publicar | | |
| 6 | `PUBLICADO` | Publicado | | |
| 7 | `PARA_COMISION` | Para Comisión | | |
| 8 | `EN_COMISION` | En comisión | | |
| 9 | `APROBADO` | Aprobado | | |
| 10 | `GENERACION_EXPEDIENTE` | Generación del Expediente (fase Precontractual) | | |
| 11 | `GENERACION_ORDEN_COMPRA` | Legalización Orden de Compra (fase Contractual) | | |
| 12 | `ADMINISTRACION_CONTRATO` | Administración de Contrato | | |
| 13 | `CIERRE` | Cierre | | ✔ |
| 14 | `PARA_REAPERTURA` | Para reapertura | | |

Mapeo del Excel: `EN PROCESO` → según avance real del proceso; `PROCESO DEVUELTO` → `PARA_REAPERTURA`.

### 5.3 Transiciones de proceso (semilla inicial)

| # | Origen → Destino | Código | Permiso | Macro destino | Origen en Bizagi / validación |
|---|---|---|---|---|---|
| 1 | ∅ → INICIO | `crear` | `procesos.crear` | Preparatoria | Evento inicio + "Seleccionar tipo de proceso". |
| 2 | INICIO → EN_REVISION | `enviar_a_revision` | `procesos.enviar_a_revision` | — | Genera expediente preparatorio. Exige documentos del expediente cargados. |
| 3 | EN_REVISION → EN_CORRECCION | `solicitar_correcciones` | `documentos.solicitar_correccion` | — | Se rotula "Remitir observaciones". Comentario opcional. |
| 4 | EN_CORRECCION → EN_REVISION | `reenviar_a_revision` | `procesos.enviar_a_revision` | — | Ciclo de corrección. Exige nueva versión de documentos observados. |
| 5 | EN_REVISION → PARA_LEGALIZAR | `validar_documentacion` | `documentos.aprobar` | — | "¿Correcto y completo?" = sí. Sin observaciones pendientes. |
| 6 | PARA_LEGALIZAR → PARA_PUBLICAR | `autorizar_publicacion` | `procesos.autorizar_transicion` | (sin cambio: sigue Preparatoria) | "Solicitar publicación". Documentos legalizados. |
| 7 | PARA_PUBLICAR → PUBLICADO | `publicar` | `publicaciones.registrar` | — | Exige responsable asignado y publicación registrada (NC). |
| 8 | PUBLICADO → PUBLICADO | `republicar` | `publicaciones.registrar` | — | Decisión `republicar` (ver §24): total de ofertas del ciclo < mínimo y quedan publicaciones por hacer. |
| 9 | PUBLICADO → PARA_DOCUMENTACION | `remitir_ofertas` | `procesos.autorizar_transicion` | — | Decisión `remitir` (ver §24). Reemplaza a `enviar_a_comision`. |
| 10 | PUBLICADO → PARA_REAPERTURA | `devolver_expediente` | `procesos.autorizar_transicion` | — | Decisión `devolver` (publicaciones agotadas y 0 ofertas) con Memorando e Informe de devolución legalizados (ver §24). |
| 11 | PARA_COMISION → EN_COMISION | `iniciar_comision` | `designaciones.registrar` | — | Designación registrada (tipo según monto). |
| 12 | EN_COMISION → APROBADO | `aprobar_seleccion` | `ofertas.seleccionar` | — | Oferta seleccionada y informe aprobado. |
| 13 | EN_COMISION → PARA_REAPERTURA | `recomendar_devolucion` | `ofertas.evaluar` | — | "No existe proforma seleccionable". |
| 14 | APROBADO → GENERACION_EXPEDIENTE | `agregar_documentos` | `procesos.autorizar_transicion` | — | El analista descarga el Check List y carga el Check List legalizado y los documentos de la publicación/informe (sección 51). El proceso sigue en la fase Precontractual. |
| 15 | GENERACION_EXPEDIENTE → GENERACION_ORDEN_COMPRA | `generar_orden_compra` | `ordenes_compra.registrar` (Analista y Jefe de Compras) | Contractual | Botón «Generar Orden de Compra»: pasa a la fase Contractual (el formulario de la orden es una etapa posterior). |
| 16 | GENERACION_ORDEN_COMPRA → ADMINISTRACION_CONTRATO | `iniciar_administracion` | `ordenes_compra.registrar` | — | OC registrada y administrador asignado. |
| 17 | ADMINISTRACION_CONTRATO → CIERRE | `cerrar` | `procesos.cerrar` | Finalizado | Entregas y acta registradas. |
| 18 | CIERRE → PARA_REAPERTURA | `solicitar_reapertura` | `procesos.reabrir` | — | Comentario obligatorio. |
| 19 | PARA_REAPERTURA → INICIO | `reabrir` | `procesos.reabrir` | Preparatoria | Ver pregunta 3. |

Las validaciones de la columna final se guardan como reglas declarativas en `transiciones_proceso.validaciones` (jsonb), p. ej. `{"minimo_ofertas": "parametro:minimo_proformas"}`. Cambiar un flujo es editar filas, no código.

### 5.4 Estados de documento

`BORRADOR` → `PENDIENTE_REVISION` → `EN_REVISION` → (`CON_OBSERVACIONES` → `EN_CORRECCION` → `PENDIENTE_REVISION`)* → `APROBADO` → `LEGALIZADO` · `ANULADO`

Transiciones: `cargar_version`, `asignar_revisor`, `iniciar_revision`, `registrar_observaciones`, `cargar_correccion`, `aprobar`, `legalizar`, `anular`. Se repite el ciclo tantas veces como haga falta; cada vuelta crea una `revision` y una `documento_version` nuevas.

### 5.5 Estados de oferta

`RECIBIDA` → `EN_EVALUACION` → `ACLARACION_SOLICITADA` → `SELECCIONABLE` / `NO_SELECCIONABLE` → `SELECCIONADA` → `ADJUDICADA`

---

## 6. Parámetros iniciales (`parametros`)

| Clave | Valor | Origen |
|---|---|---|
| `minimo_proformas` | 3 | Excel AC. Bizagi: "número de ofertas solicitado". |
| `tamano_maximo_documento_mb` | 20 | Propuesto. |

Umbrales de designación (100.000 y 500.000) viven en `tipos_designacion.monto_minimo`: `DELEGADO` (0), `COMISION` (100.000), `COMISION_FINANCIERO_JURIDICO` (500.000).

---

## 7. Roles y matriz de permisos

### 7.1 Roles iniciales (referenciales)

`ADMIN` Administrador del sistema · `UNIDAD_REQUIRENTE` · `COMPRAS` · `COMISION_TECNICA` · `ADMIN_CONTRATO` · `CONSULTA`

Derivados de los carriles de Bizagi (Unidad Requirente, Compras, Comisión Técnica) y de la columna AD del Excel (delegado, financiero, jurídico). Son ajustables.

### 7.2 Autorización: tres capas

1. **Permiso por rol** (`rol_permiso`): ¿puede hacer esta acción?
2. **Fase** (`rol_fase`): ¿su rol opera en esta fase?
3. **Asignación**: si `permisos.requiere_asignacion = true`, la Policy exige una fila activa en `asignaciones_proceso` o `asignaciones_documento` para ese usuario y registro.

Ejemplo: `documentos.revisar` tiene `requiere_asignacion = true`. Un usuario con ese permiso solo revisa documentos que le asignaron.

El **acceso a un módulo** es el permiso `*.ver`. La **ejecución de acciones** son permisos distintos (`documentos.aprobar`, etc.).

### 7.3 Catálogo de permisos

| Módulo | Permisos | Con asignación |
|---|---|---|
| `usuarios` | `ver`, `crear`, `editar`, `eliminar` | |
| `roles` | `ver`, `crear`, `editar`, `eliminar` | |
| `permisos` | `ver` | |
| `catalogos` | `ver`, `editar` | |
| `flujos` | `ver`, `editar` | |
| `parametros` | `ver`, `editar` | |
| `auditoria` | `ver` | |
| `procesos` | `ver`, `crear`, `editar`, `asignar_responsables`, `enviar_a_revision`, `autorizar_transicion`, `cerrar`, `reabrir` | `editar`, `enviar_a_revision` |
| `documentos` | `ver`, `subir`, `descargar`, `revisar`, `aprobar`, `solicitar_correccion`, `corregir`, `legalizar`, `asignar_revisor`, `anular` | `revisar`, `aprobar`, `solicitar_correccion`, `corregir` |
| `publicaciones` | `ver`, `registrar`, `editar` | |
| `proveedores` | `ver`, `crear`, `editar` | |
| `ofertas` | `ver`, `registrar`, `editar`, `evaluar`, `seleccionar` | `evaluar`, `seleccionar` |
| `designaciones` | `ver`, `registrar` | |
| `ordenes_compra` | `ver`, `registrar` | |
| `entregas` | `ver`, `registrar` | `registrar` |
| `reportes` | `ver`, `exportar` | |

### 7.4 Matriz por rol (propuesta inicial)

V = ver · C = crear/registrar · E = editar · A = acciones de flujo (aprobar, autorizar…) · X = exportar

| Módulo | ADMIN | UNIDAD_REQ. | COMPRAS | COMISION / AFIN | FINANC. / JURID. | ADMIN_CONTRATO | CONSULTA |
|---|---|---|---|---|---|---|---|
| Administración (usuarios, roles, catálogos, flujos, parámetros) | V C E | — | — | — | — | — | — |
| Auditoría | V | — | — | — | — | — | V |
| Procesos | V C E A | V C E | V E A | V | V | V | V |
| Documentos: subir/descargar | V C | V C (propios) | V C | V C | V | V C | V |
| Documentos: revisar/aprobar/solicitar corrección | — | — | A (asignados) | A (asignados) | A (asignados) | — | — |
| Documentos: corregir/legalizar | — | C (asignados) | A | — | A (jurídico) | — | — |
| Publicaciones | V | V | V C E | V | — | — | V |
| Proveedores | V C E | V | V C E | V | — | V | V |
| Ofertas: registrar | — | — | V C E | V | — | — | V |
| Ofertas: evaluar/seleccionar | — | — | — | A (asignados) | — | — | — |
| Designaciones | V | — | V C | V | V | — | V |
| Órdenes de compra / entregas | V | — | V C | — | — | V C E | V |
| Reportes | V X | V | V X | V | V | V | V X |

El `ADMIN` gestiona el sistema, no ejecuta decisiones de contratación. Es una decisión consciente para separar funciones; ajustable.

---

## 8. Estrategia de almacenamiento documental

- Disco Laravel dedicado `documentos` (privado), configurable por `.env` (`DOCUMENTOS_DISCO`), raíz `storage/app/private/documentos` (ya persistente por el volumen `docs_data`).
- Ruta: `procesos/{proceso_id}/{fase}/{etapa}/{tipo_documento}/{uuid}.{ext}` (se usa el `id` porque el código del proceso se asigna después)
- Nombre interno = UUID. El nombre original se conserva solo en BD.
- Validación: extensión y MIME contra `tipos_documento.extensiones_permitidas`, tamaño contra `tamano_maximo_mb`, hash SHA-256 para detectar duplicados e integridad.
- Descarga: controlador con autorización (`documentos.descargar` + fase + asignación) y registro en `auditoria`. Sin enlaces públicos.
- Cambiar a S3 o a un servidor documental = cambiar `archivos.disco`; las relaciones no cambian.

---

## 9. Integridad y trazabilidad

- **Append-only** (trigger `UPDATE`/`DELETE` → excepción): `historial_estados_*`, `auditoria`, `archivos`, `documento_versiones`, `revisiones`, `observaciones`, `correcciones`, `aprobaciones`, `legalizaciones`, `oferta_evaluaciones`.
- **Integridad referencial**: todas las FK con `ON DELETE RESTRICT`. Los registros de negocio se anulan o se marcan (`deleted_at`), no se borran.
- **Consistencia**: `documentos.version_actual_id` debe pertenecer al mismo documento (FK compuesta). `estado_proceso`/`estado_macro` solo cambian a través de la transición (función SQL `aplicar_transicion_proceso`, que también inserta el historial).
- **Índices**: FK, `procesos(estado_proceso_id)`, `procesos(estado_macro_id)`, `asignaciones_proceso(user_id, activo)`, `documentos(proceso_id, estado_documento_id)`, `auditoria(entidad, entidad_id)`, `proveedores(ruc)`.

## 10. Vistas de reportes (se definen en la Entrega B)

`v_matriz_contratacion` (equivalente al Excel) · `v_procesos_por_fase` · `v_procesos_por_estado` · `v_procesos_por_responsable` · `v_ofertas_por_proceso` · `v_ofertas_por_proveedor` · `v_documentos` · `v_documentos_pendientes` · `v_documentos_en_correccion` · `v_documentos_aprobados` · `v_historial_revisiones` · `v_historial_observaciones` · `v_historial_correcciones` · `v_tiempos_revision`

Los reportes de procesos publicados, en comisión, aprobados, contractuales y finalizados son filtros de `v_procesos_por_estado`. La exportación a Excel/CSV respeta `reportes.exportar` y las asignaciones del usuario.

---

## 11. Decisiones resueltas y pendientes

**Ajuste de Entrega C a la matriz de permisos:** el patrón `%.ver` ya no concede los módulos de administración (`usuarios`, `roles`, `permisos`, `catalogos`, `flujos`, `parametros`, `auditoria`) a roles distintos de `ADMIN`. Las fechas se guardan en UTC (`timestamptz`) y el panel las muestra en `America/Guayaquil`.


**Resueltas con tus respuestas:** el macro cambia por transición; la fase Contractual empieza al recibir la orden de compra; la reapertura reutiliza el mismo proceso y depende del memorando de devolución; el NC puede repetirse al reabrir; los tipos de documento son una tabla editable con requisitos configurables; el pago queda fuera; Compras se divide en jefe y analista.

**Pendientes (no bloquean el esquema):**
1. **Resuelta (Entrega C):** `expedientes.descargar` queda para `COMPRAS_ANALISTA`, `UNIDAD_REQUIRENTE` y `ADMIN_CONTRATO`. Pendiente: qué tipos de documento ve cada rol dentro del expediente (unos son para la unidad requirente, otros para Compras y todos para el administrador de contrato). Se resolverá con una tabla `tipo_documento_rol` cuando se definan los tipos de documento; mientras tanto el permiso es por rol, no por tipo.
2. En la descarga del expediente, ¿se incluye solo la última versión de cada documento o también las anteriores? Propuesta: última versión por defecto, con opción de incluir todas.
3. Actividades sin carril claro en Bizagi (`rol` vacío en el script): consolidación de la documentación, solicitar designación, designar y convocar, reasignar expediente para orden de compra y recibir orden de compra.
4. ¿El `ADMIN` también debe poder ver documentos? Hoy tiene `documentos.ver` pero no `descargar`.

---

## 12. Visibilidad de procesos (Entrega D1)

Capa 3 de autorización (asignación al registro), implementada en `Proceso::scopeVisiblesPara()`:

| Rol | Procesos que ve |
|---|---|
| `COMPRAS_JEFE` | Todos |
| `COMPRAS_ANALISTA` | Solo donde tiene una asignación activa (`asignaciones_proceso`) |
| `UNIDAD_REQUIRENTE` | Los que creó y su documentación |
| `ADMIN`, `CONSULTA` | Todos (supuesto, por sus funciones de administración y consulta) |
| Comisión, Administrador de contrato | Solo donde tienen una asignación activa (supuesto) |

Al crear un proceso, quien lo crea queda asignado como `UNIDAD_REQUIRENTE` en la fase Preparatoria; así puede ejercer permisos que exigen asignación (p. ej. enviar a revisión).
Los datos del proceso solo se editan en los estados `INICIO` y `EN_CORRECCION` (supuesto, constante `Proceso::ESTADOS_EDITABLES`).


---

## 13. Código del proceso (Entrega D, correcciones)

Formato: `<prefijo del tipo>-<prefijo institucional>-<año>-<número>`, p. ej. `PE-AILEP-2026-001`.

| Pieza | Dónde se configura |
|---|---|
| `PE` | `tipos_proceso.prefijo` (uno por tipo de proceso) |
| `AILEP` | `parametros.prefijo_institucion` |
| Año | El del momento de generar el código, en la zona horaria `parametros.zona_horaria` (`America/Guayaquil`) |
| Número | Contador en `secuencias_codigo_proceso` por tipo de proceso y año; reinicia en 001 cada año. Dígitos: `parametros.digitos_codigo_proceso` (3) |

- Lo genera el analista de Compras asignado con la función `asignar_codigo_proceso(proceso_id, user_id)` (permiso `procesos.asignar_codigo`, exige asignación), solo en estados con `estados_proceso.permite_asignar_codigo` (hoy `PARA_PUBLICAR`: documentos aprobados y legalizados, publicación solicitada).
- La transición `publicar` exige que el proceso ya tenga código (regla `requiere_codigo`).
- El código no se puede escribir ni cambiar a mano (trigger); al reabrir el proceso se conserva. La asignación queda en `auditoria`.
- Se eliminan `procesos.anio` y `procesos.numero_pedido`. Las vistas calculan `anio_creacion` desde `created_at`.


---

## 14. Documentos requeridos y publicaciones (Entrega D2, definiciones)

- **Enviar a revisión** (`enviar_a_revision` y `reenviar_a_revision`) exige dos documentos con al menos una versión cargada (archivo): **Informe de necesidad** y **Especificaciones técnicas**. Son documentos distintos y siguen el mismo flujo: revisión, aprobación y legalización. La legalización consiste en subir el PDF con firma electrónica. Los requisitos están en `transicion_proceso_requisitos` y se editan como dato. Los demás documentos del gráfico de Bizagi se incorporarán al avanzar en los flujos.
- **Publicaciones:** no hay límite por ciclo (se elimina el parámetro `maximo_publicaciones`). Un proceso se republica mientras las ofertas sean menos que `minimo_proformas`.
- **Pendiente (se retomará antes de la fase contractual):** si el proceso solo puede reabrirse dentro del año en curso y pasar a "Finalizado" al cambiar el año.

---

## 15. Acciones sobre el proceso (Entrega D2)

En el detalle del proceso (`/admin/procesos/{id}`) el usuario ve solo los botones que le corresponden:

| Botón | Quién lo ve | Regla |
|---|---|---|
| Transiciones del flujo (Enviar a revisión, Remitir observaciones, Validar documentación, Autorizar publicación…) | Quien tiene el permiso de la transición, opera en la fase actual con su rol y, si el permiso lo exige, está asignado al proceso | Se ejecuta con `aplicar_transicion_proceso()`. Si la transición exige comentario, el formulario lo pide. Los errores de la base (documentos faltantes, observaciones pendientes, etc.) se muestran tal cual. |
| Generar código del proceso | Analista asignado, con `procesos.asignar_codigo` | Solo si el proceso no tiene código y está en un estado con `permite_asignar_codigo`. |
| Asignar analista | Jefe de Compras (`procesos.asignar_responsables`), solo después de que la unidad requirente envíe el proceso a revisión (estados que no son inicial ni final) | Elige un analista activo. Hay un único analista responsable por proceso: asignar a otro reemplaza al actual. Queda en `auditoria` (`proceso.analista_asignado`). |

La lógica está en `App\Services\ServicioProceso`; las pantallas solo la invocan. Las transiciones que dependen de módulos aún no construidos (publicaciones, ofertas, designaciones, órdenes de compra) aparecen con su permiso, pero la base responde con el requisito que falta hasta que existan esos módulos.

## 16. Documentos (Etapa 7 - Entrega E1)

- Los archivos se guardan en el disco privado `documentos` (`storage/app/private/documentos`), nunca con URL publica.
  Ruta final: `procesos/{proceso}/documentos/{documento}/{uuid}.{ext}`; el nombre original solo vive en `archivos`.
- Formatos: PDF, Word y Excel (`tipos_documento.extensiones_permitidas`, por defecto `pdf,doc,docx,xls,xlsx`).
  La version legalizada (E2) debe ser PDF. Los PDF se verifican por su cabecera `%PDF-`.
- Tamano maximo: el menor entre el parametro `tamano_maximo_documento_mb` (20) y `tipos_documento.tamano_maximo_mb`.
  `docker/php/uploads.ini` sube los limites de PHP a 25 MB para que el parametro sea el que decida.
- Cada carga crea un documento en BORRADOR con su version 1; cada nueva version la numera la BD (`fn_numerar_version`)
  y pasa a ser la vigente. Solo se agregan versiones en BORRADOR o EN_CORRECCION.
- Quien carga: la unidad requirente mientras el proceso es editable (INICIO / EN_CORRECCION); despues, solo el
  analista asignado. Tipos disponibles: los de la fase actual cuyo rol generador tiene el usuario.
- Al aplicar `enviar_a_revision` o `reenviar_a_revision` al proceso, en la misma transaccion los documentos en
  BORRADOR (con version y que exigen revision) pasan a PENDIENTE_REVISION (`aplicar_transicion_documento`).
- Descarga: ruta `documentos.descargar`, exige `documentos.descargar` y que el proceso sea visible para el usuario;
  siempre como adjunto y con evento `documento.descargado` en `auditoria`.
- Pendiente (E2): asignar revisor, observaciones, correcciones, aprobacion y legalizacion (PDF firmado).

## 17. Ajustes a documentos (Entrega E1.1)

- **Un documento por tipo y proceso.** El trigger `documentos_unico_por_tipo` rechaza un segundo documento vigente (no anulado) del mismo tipo salvo que `tipos_documento.permite_multiples` sea `true` (memorando de solicitud de publicacion, documentacion complementaria, proformas, solicitud de pago, otros). Las correcciones son versiones del mismo documento; al legalizar (E2) el PDF firmado quedara como la version legalizada del mismo registro.
- **Descarga.** Solo la ultima version (la vigente) se descarga; las anteriores se listan en "Versiones" como registro de respaldo.
- **Quien sube versiones.**
  - Unidad requirente: documento en BORRADOR, CON_OBSERVACIONES o EN_CORRECCION y proceso editable.
  - Analista de Compras asignado: documento en PENDIENTE_REVISION, EN_REVISION, CON_OBSERVACIONES o EN_CORRECCION; el estado del documento se conserva. La accion se rotula "Subir documento" para el analista y "Nueva version" para la unidad.
- **Analista y proceso.** El analista ya no tiene `procesos.editar`: no modifica los datos del proceso ni sus items (solo la unidad requirente). Ve los documentos al abrir el proceso ("Ver").
- **Reenvio.** La transicion `reenviar_a_revision` se rotula "Enviar a revision". Al aplicarla, los documentos CON_OBSERVACIONES / EN_CORRECCION vuelven a PENDIENTE_REVISION (la asignacion de correccion se crea y cierra automaticamente hasta que E2 registre observaciones con su propio flujo).
- **Tipo nuevo.** `MEMORANDO_SOLICITUD_PUBLICACION` (PREPARATORIA, rol generador UNIDAD_REQUIRENTE, solo PDF, admite varios: uno por cada solicitud de publicacion).
- **Administracion (solo ADMIN, grupo "Administracion").**
  - `Tipos de documento` (`/admin/tipos-documento`, permiso `catalogos.editar`): crear/editar tipos, formatos, tamano, roles, flujo. No se eliminan, se desactivan.
  - `Documentos obligatorios` (`/admin/documentos-obligatorios`, permiso `flujos.editar`): que documentos exige cada transicion del proceso (tabla `transicion_proceso_requisitos`). La BD los valida en `aplicar_transicion_proceso()`.
  - Las politicas exigen `*.editar` incluso para listar, porque otros roles tienen `catalogos.ver` / `flujos.ver`.
- **Pendiente para E2:** revision, observaciones, validacion ("Para legalizar"), legalizacion con PDF firmado, solicitud de publicacion (numero de memorando manual y horas de cada publicacion) y la reasignacion del analista antes de autorizar la publicacion.

## 18. Revision y validacion de la documentacion (Entrega E2a)

Las acciones del proceso arrastran a sus documentos en la misma transaccion (`ServicioProceso::aplicarTransicion` + `ServicioDocumento`):

| Accion del proceso | Quien | Efecto en los documentos |
|---|---|---|
| Enviar / Reenviar a revision | Unidad requirente | BORRADOR -> PENDIENTE_REVISION. En el reenvio, los documentos CON_OBSERVACIONES exigen una version posterior a la observada; se registra la `correccion` y vuelven a PENDIENTE_REVISION. |
| Remitir observaciones (`solicitar_correcciones`) | Analista asignado | Elige los documentos que la unidad debe corregir (por defecto todos los que estan en revision); los no marcados se consideran correctos y siguen en revision. Por cada elegido se crea `revisiones` (con_observaciones) + `observaciones` y pasa a CON_OBSERVACIONES; la unidad debe cargar una version nueva de cada uno para reenviar. El comentario es opcional; sin el se registra un texto generico. |
| Validar documentacion | Analista asignado | Los documentos en revision pasan a APROBADO (`revisiones` aprobada + `aprobaciones`). El proceso pasa a PARA_LEGALIZAR. La regla `sin_observaciones_pendientes` impide validar con observaciones sin corregir. |

- Las asignaciones de documento (`revisar` / `corregir`) que exige la BD se crean y se cierran automaticamente por el servicio.
- **Reasignacion antes de autorizar la publicacion.** `asignaciones_proceso.desde_historial_id` (lo fija un trigger) indica en que punto del historial de estados se hizo la asignacion. La regla `asignacion_desde_estado_actual` de `autorizar_publicacion` exige una asignacion del analista posterior a la entrada del proceso en PARA_LEGALIZAR. Tras validar, el analista conserva el acceso de consulta, pero la accion "Autorizar publicacion" aparece solo cuando el Jefe de Compras lo asigna de nuevo (el mismo u otro). Reasignar al mismo analista en la misma etapa no duplica la asignacion.
- En PARA_LEGALIZAR el analista no puede subir versiones (los documentos estan APROBADOS) ni editar el proceso.
- La legalizacion y la solicitud de publicacion se describen en la seccion 19 (E2b).

### Ajustes posteriores a E2a

- Con el proceso EN_CORRECCION solo la unidad requirente carga versiones; el analista no (tampoco con el proceso editable).
- Al cargar un documento o una version desde la seccion Documentos se recarga la pagina del proceso, para que los botones superiores ("Enviar a revision", "Editar") se recalculen al instante.

## 19. Legalizacion y solicitud de publicacion (Entrega E2b)

En PARA_LEGALIZAR la unidad requirente ve **"Remitir documentos legalizados"**, un unico formulario con:
los PDF firmados electronicamente de cada documento que exige legalizacion (Informe de necesidad y Especificaciones tecnicas), el memorando de solicitud de publicacion (PDF), el **numero del memorando** (manual) y el **numero de publicaciones** con la **duracion en HORAS de cada una** (24 h = 1 dia). Maximo 5 publicaciones, 1 a 8760 horas cada una.

**Tablas nuevas**
- `solicitudes_publicacion`: una por remision (`ciclo` lo fija un trigger), `numero_memorando`, `memorando_documento_id`, `estado` (`remitida` | `devuelta`), quien y cuando remitio / devolvio y el motivo. Indice unico parcial: solo una `remitida` por proceso.
- `solicitud_publicacion_detalle`: `numero_publicacion` y `horas`. La cantidad de filas es el tope que se valida en la fase contractual ("el numero de publicacion es menor o igual al solicitado").
- `legalizaciones` (ya existia) guarda el PDF firmado (`archivo_id`) sobre la version vigente del documento.

**Transiciones y reglas**
- `remitir_legalizados` (PARA_LEGALIZAR -> PARA_LEGALIZAR, `procesos.remitir_legalizados`, unidad requirente asignada). Reglas `requiere_documentos_legalizados` y `requiere_solicitud_publicacion`. Es una auto-transicion: escribe un movimiento de historial que invalida la asignacion previa del analista, por lo que el Jefe debe asignarlo de nuevo.
- `devolver_legalizacion` (mismo estado, `procesos.devolver_legalizacion`, Jefe y analista, comentario obligatorio): la solicitud queda `devuelta` y los documentos vuelven de LEGALIZADO a APROBADO (transicion de documento `devolver_legalizacion`) para que la unidad cargue de nuevo la documentacion. El analista solo la ve cuando el Jefe lo asigno de nuevo en la etapa (regla de pantalla en `ServicioProceso`).
- `autorizar_publicacion` ahora exige documentos legalizados + solicitud remitida + reasignacion del analista.
- Las acciones `devolver_legalizacion` y `autorizar_publicacion` se ocultan mientras no exista una solicitud remitida; `remitir_legalizados` se oculta cuando ya existe una.

**Servicios**: `ServicioLegalizacion::remitir()` ejecuta todo en una transaccion (legaliza, crea el memorando como documento, registra solicitud y horas, aplica la transicion) y, si algo falla, no queda nada a medias ni archivos huerfanos. Solo la ultima version legalizada se descarga (`documentos.descargar_legalizado`); las anteriores quedan como respaldo.

**Nueva ronda (re-publicacion)**: el Informe y las Especificaciones siguen LEGALIZADOS y no se piden de nuevo; se registra un nuevo memorando y sus datos (nueva solicitud con otro ciclo). La reapertura se construye en una entrega posterior.

**Supuestos**: tope de 5 publicaciones en el formulario; el memorando de una solicitud devuelta queda como historial (la nueva remision crea otro); el Expediente preparatorio ya no exige legalizacion.

## 20. Ajustes posteriores a E2b (E2c)

- **Nombres:** `procesos.descripcion_producto` -> `procesos.objeto_contratacion` ("Objeto de contratacion") y `proceso_items.detalle` -> `proceso_items.descripcion` ("Descripcion"), en esquema, vistas, codigo y pruebas.
- **Flujo de publicacion:** la unidad remite (el proceso sigue en Para legalizar) y el Jefe asigna al analista; al asignarlo, el proceso pasa **solo** a *Para publicar* y se genera el numero `PE-AILEP-AAAA-NNN` (`ServicioProceso::publicarAlAsignar`). "Autorizar publicacion" deja de ser un boton; la transicion sigue existiendo y queda registrada a nombre del analista con el comentario "Automatico: ...". Si el proceso ya tiene numero (reproceso por devolucion), se conserva.
- **Devolver:** `devolver_legalizacion` (Para legalizar, Jefe/analista reasignado) y `devolver_publicacion` (Para publicar -> Para legalizar, Jefe/analista, comentario obligatorio). Ambas dejan la solicitud `devuelta` y los documentos legalizados vuelven a APROBADO.
- **Documentos que acompanan al memorando** (nuevos tipos, PDF, varios por tipo, sin revision): Fichas tecnicas, Certificado de no catalogado, Validacion de firmas electronicas, Autorizacion del requerimiento. Se cargan en el mismo formulario de "Remitir documentos legalizados" (solo los que el proceso aun no tiene) y son *Documentos obligatorios* de la transicion `remitir_legalizados` (editables por el administrador); si falta alguno la base informa cuales.
- Maximo 5 publicaciones en el formulario.

## 21. Flujo de legalizacion y devolucion (Entrega E2d)

Estados nuevos: **LEGALIZADO** y **PARA_REVISION**. Flujo:

1. `PARA_LEGALIZAR` -> la unidad pulsa **Remitir documentos legalizados** (`remitir_legalizados`) -> `LEGALIZADO`.
2. El Jefe asigna al analista -> pasa solo a `PARA_PUBLICAR` (`autorizar_publicacion`, automatica) y se genera el numero `PE-AILEP-AAAA-NNN`.
3. **Devolver a la unidad requirente** (`devolver_legalizacion` desde LEGALIZADO por el Jefe; `devolver_publicacion` desde PARA_PUBLICAR por Jefe o analista; comentario obligatorio) -> `PARA_REVISION`.
4. En `PARA_REVISION` la unidad solo puede cargar, versionar o eliminar documentos de los tipos con `tipos_documento.editable_tras_devolucion` (por defecto Fichas tecnicas, Certificado de no catalogado y Autorizacion del requerimiento; el administrador lo configura en *Tipos de documento*). No modifica el proceso, los items, los PDF legalizados, el memorando ni los datos de la solicitud.
5. La unidad pulsa **Remitir** (`remitir_correccion`) -> `LEGALIZADO`; la base vuelve a exigir los documentos obligatorios. El numero del proceso se conserva y no se pide un memorando nuevo.

La solicitud de publicacion (memorando y horas) permanece `remitida` durante las devoluciones. El tipo "Expediente preparatorio" se elimino del catalogo de tipos de documento.


## 22. Documentos fijos, expediente de publicación y publicación (Entrega E3)

**Documentos fijos por tipo de proceso** (`documentos_fijos`, `documentos_fijos_versiones`): Reglamento Interno (PDF), Proyecto Orden de Compra (Word), Anexo Vinculaciones (Word) y Anexo I Formulario Perfil Integridad Proveedor (Word, **plantilla**). El administrador (permiso `catalogos.editar`) los reemplaza en *Administración → Documentos fijos del proceso → Editar → Nuevo archivo*. Cada reemplazo crea una versión nueva (el archivo anterior queda como respaldo y se puede descargar desde el historial). La plantilla debe conservar `{{objeto_contratacion}}` y `{{numero_proceso}}`; si falta alguno el sistema rechaza el archivo. `migrate:fresh --seed` carga los archivos iniciales (`database/seeders/documentos_fijos/`) con `DocumentosFijosSeeder`, sin pisar lo que el administrador ya haya reemplazado.

**Visibilidad**: los ven el Jefe y el analista de Compras (permiso `expedientes.generar_publicacion`) cuando el proceso está en *Legalizado*, *Para publicar* o posterior; no la unidad requirente y no mientras el proceso está devuelto (*Para revisión*). En la pantalla del proceso, botón *Documentos fijos*; la plantilla se descarga en Word con el objeto de contratación y el número del proceso.

**Generar Expediente Publicación** (`ServicioExpedientePublicacion`): botón junto a *Subir documento*. Lista los documentos vigentes del proceso (el PDF legalizado si lo tienen) y los fijos; vienen marcados todos salvo *Validación de firmas electrónicas* y *Autorización del requerimiento*. Descarga un `.zip` numerado.

**Publicación** (`ServicioPublicacion`, tabla `publicaciones`): el analista asignado, en *Para publicar*, pulsa *Publicar* y registra Necesidad de Contratación Publicación (obligatoria, hasta 60 caracteres; es el código de la necesidad, `publicaciones.codigo_nc`), Link de Publicación y Fecha de Publicación / Fecha Límite (fecha y hora, `timestamptz`; la límite ≥ la de publicación). El proceso pasa a *Publicado*. El tope de publicaciones es el número que pidió la unidad en la solicitud; lo impone el disparador `publicaciones_limite`.

**Pendiente para la siguiente entrega**: botón *Ofertas*, decisión «¿Se cumplió el número de ofertas?» (≥ 3) y «¿El número de publicación es menor o igual que el solicitado?» (vuelve a habilitar *Publicar*).

## 23. Ofertas (Entrega E3b)

Tras publicar, el analista asignado ve el botón **Ofertas** (permiso `ofertas.registrar`). Indica el número de ofertas (1–20) y, por cada una, RUC/cédula, razón social y el **precio unitario de todos los ítems** del proceso; el total del ítem (cantidad × precio) y el total del proceso se calculan en pantalla y se muestran en la sección *Ofertas*. Las ofertas quedan asociadas a la última publicación y se registran una sola vez por publicación (`ofertas`, `oferta_items`, estado inicial *Recibida*; se admite registrar 0 ofertas y queda constancia en `publicaciones.ofertas_registradas_en`). `proveedores.ruc` acepta ahora 10 dígitos (cédula) o 13 (RUC); un proveedor ya registrado se reutiliza.

Decisiones tras registrar las ofertas (parámetro `minimo_proformas` = 3):
Tras publicar solo aparece **Ofertas**; los botones de decisión se habilitan **después** de registrarlas.
- Con **3 o más** ofertas en el ciclo se muestra **Remitir ofertas** (transición `remitir_ofertas`; la fase sigue siendo Preparatoria hasta la comisión técnica; ver §24) y no *Publicar*.
- Con **menos de 3**, si las publicaciones hechas son **menos** que las que solicitó la unidad (filas de `solicitud_publicacion_detalle`), *Publicar* se habilita otra vez (transición `republicar`, los datos de la nueva publicación se guardan con su secuencia). Si ya se hicieron todas, no se habilita.

`publicaciones.codigo_nc` ("Necesidad de Contratación Publicación") es un código de hasta 60 caracteres.

**Actualización E4:** el mínimo cuenta el total de ofertas de todas las publicaciones del ciclo y el caso de publicaciones agotadas se define en §24.

## 24. Decisiones tras las ofertas, documentación y re-publicación (Entrega E4)

**Decisión del flujo** (función `decision_ofertas_proceso`, regla `decision_ofertas` de las transiciones). Se calcula solo cuando las ofertas de la **última publicación** del ciclo ya se registraron, con el **total de ofertas de todas las publicaciones del ciclo** y el mínimo `minimo_proformas` (3):

1. total ≥ mínimo → `remitir` ("Remitir ofertas").
2. si no, publicaciones hechas < solicitadas por la unidad → `republicar` ("Publicar" otra vez, con todos los datos de la publicación).
3. si no, total > 0 → `remitir`.
4. si no (0 ofertas) → `devolver`.

**Remitir ofertas** (`remitir_ofertas`) pasa el proceso a **Para documentación** (unidad requirente). La unidad carga **Estudio de Mercado** y **Certificación POA** (un PDF legalizado cada uno) y los remite (`remitir_documentacion`) a **Para comisión** (Compras). La fase **Precontractual** empieza en la designación y convocatoria de la Comisión Técnica (`iniciar_comision`).

**Devolución sin ofertas.** El analista asignado sube el **Memorando de devolución** y el **Informe de devolución por falta de ofertas** (PDF ya legalizados; permiso nuevo `documentos.registrar_legalizado`, transición de documento `registrar_legalizado` APROBADO → LEGALIZADO). Una sola acción registra la devolución, aplica `devolver_expediente` y `reabrir`, cierra el ciclo (ciclo + 1) y marca la solicitud de publicación como *devuelta*. El proceso queda en **Para Re-publicar** (`PARA_REPUBLICAR`), que funciona igual que *Para legalizar* con otra etiqueta: la unidad remite (`remitir_republicacion`) nuevo memorando, horas y número de publicaciones; los documentos ya legalizados y el código PE-AILEP se conservan. `reabrir` ahora termina siempre en Para Re-publicar (también para la devolución recomendada por la comisión).

**Documentos fijos.** Se ocultan mientras el proceso está en la unidad (Inicio, En revisión, En corrección, Para revisión, Para legalizar, Para Re-publicar, Para reapertura); el resto de estados los muestra.

## 25. Distributivo y expediente de publicación en carpetas (Entrega E4b)

**Distributivo.** Nuevo tipo de documento (`DISTRIBUTIVO`, PDF, Word o Excel, admite varios por proceso, sin revisión ni legalización). La unidad lo adjunta —uno o varios archivos, **obligatorio** (E4c)— en el modal de *Remitir documentos legalizados* (también al remitir en Para Re-publicar). Es requisito de `remitir_legalizados`, `remitir_correccion` y `remitir_republicacion`; si el proceso ya tiene uno (p. ej. en Para Re-publicar) el campo queda opcional para agregar más.

**Generar Expediente Publicación.** El zip agrupa los documentos del proceso en carpetas por tipo: `01. Informe de Necesidad`, `02. Especificaciones Técnicas`, `03. Distributivo`, `04. Fichas`, `05. Certificado de no catalogado`, `06. Validación de Firmas`, `07. Autorización del Requerimiento`. El memorando de solicitud de publicación, los demás documentos y los documentos fijos van sueltos, sin numeración y sin carpeta. El mapa está en `ServicioExpedientePublicacion::CARPETAS`.

**Orden de los documentos (E4c).** Informe de necesidad, Especificaciones técnicas, Distributivo, Fichas, Certificado de no catalogado, Validación de firmas electrónicas, Autorización del requerimiento y Memorando de solicitud de publicación (`ServicioExpedientePublicacion::ORDEN_TIPOS`). Es el orden de los campos del modal de la unidad, de la tabla de Documentos y de la lista para descargar el expediente. En el zip, todos los archivos de un mismo tipo quedan dentro de su carpeta (el sufijo `_2`, `_3` de los nombres repetidos conserva la carpeta).

**Título de los documentos y botón de devolución (E4c).** Al cargar un documento nuevo, su título es el que el usuario haya digitado (solo existe ese campo al subir de uno en uno); si no, el **nombre del archivo** sin extensión (cada archivo de una carga múltiple toma el suyo, sin pedir nombres); y si el nombre no sirve (vacío o mal codificado), el nombre del tipo de documento (`ServicioDocumento::tituloDelDocumento`). En el zip, dentro de su carpeta el archivo se llama como el archivo cargado. "Devolver a la unidad requirente" se muestra al final de la fila de acciones del proceso.

## 26. Archivos de la oferta y valor unitario en la ficha (Entrega E4d)

Al registrar las ofertas, al final de cada oferta el analista **carga los archivos del proveedor** (obligatorio, hasta 50 por oferta; PDF, Word, Excel, imágenes o ZIP). Una carpeta se arrastra completa al cargador (cada archivo queda cargado, con su nombre original) o se sube comprimida en un ZIP. Se guardan en `archivos` (ruta `procesos/{proceso}/ofertas/{oferta}/`) y se enlazan en la tabla nueva `oferta_archivos`. Si algo falla se revierte todo y no quedan archivos huérfanos. Los archivos **no se descargan de uno en uno**: solo existe la descarga de la oferta completa en ZIP (`ofertas.descargar_zip`), que exige `ofertas.ver` u `ofertas.registrar` y que el usuario vea el proceso.

En la ficha del proceso, cada oferta muestra: Publicación N.°, RUC/Cédula y Razón Social; el *Detalle por ítem* (Ítem, Cantidad, **Valor unitario registrado**, Total del ítem); el *Total del proceso*; y *Oferta del proveedor* con el botón de descarga en ZIP.

Cada oferta tiene el botón **Descargar oferta (ZIP)** (`ofertas.descargar_zip`): reúne todos sus archivos con su nombre original (los repetidos reciben sufijo `_2`, `_3`) y deja auditoría (`oferta.zip_descargado`). Mismo permiso y visibilidad que la descarga individual.

## 27. Remitir ofertas con dos PDF obligatorios (Entrega E5)

El botón **Remitir ofertas** (Publicado → Para documentación) abre un formulario con tres PDF obligatorios: **Necesidad de Contratación Finalizada**, **Memorando de Solicitud de la Designación de la Comisión** y **Memorando de Designación de la Comisión**. Los registra `ServicioRemisionOfertas` como documentos ya legalizados (tipos `NECESIDAD_CONTRATACION_FINALIZADA`, `MEMORANDO_SOLICITUD_DESIGNACION_COMISION` y `MEMORANDO_DESIGNACION_COMISION`, solo PDF, varios por proceso para los siguientes ciclos) y aplica la transición. La base lo exige: `transicion_proceso_requisitos` pide los tres tipos en estado LEGALIZADO para `remitir_ofertas`, de modo que la transición ya no puede aplicarse sin ellos. Lo remite el analista asignado (permisos `procesos.autorizar_transicion` y `documentos.registrar_legalizado`). Si falta un archivo o algo falla, el proceso no cambia y no quedan temporales.

## 28. Ajustes de la devolución, el expediente y la ficha (Entrega E5b)

- **Tipos editables tras la devolución:** Distributivo, Fichas técnicas, Certificado de no catalogado, Validación de firmas electrónicas y Autorización del requerimiento (`tipos_documento.editable_tras_devolucion`). Con el proceso en *Para revisión*, la unidad requirente puede en la sección Documentos subir **nueva versión**, **eliminar** (anular, con motivo) y **añadir más documentos** de esos cinco tipos; Informe de necesidad, Especificaciones técnicas y el Memorando no se tocan.
- **Generar Expediente:** el botón (antes "Generar Expediente Publicación") ahora también lo tiene la **unidad requirente** cuando el proceso está **Legalizado** (permiso `expedientes.descargar`); su zip lleva solo los documentos del proceso, sin los documentos fijos (esos son de Compras). En el modal **todos los documentos vienen marcados** por defecto.
- **Ficha:** se retiró el enlace "Ampliar a todo el ancho" de la sección Ítems; "Asignar analista" usa el color del tema.

## 29. Documentos eliminados, formatos por tipo y fechas de publicación (Entrega E5c)

- **Eliminar documento:** el documento anulado deja de listarse en *Documentos* (la fila se conserva en la base como respaldo). `aplicar_transicion_documento('anular')` registra además un movimiento en el *Historial de estados* del proceso (transición no operable `eliminar_documento`, `activo = false`) con el tipo, el título y el motivo; no cambia el estado del proceso.
- **Formatos por tipo:** en *Subir documento* y *Nueva versión*, el selector de archivos acepta solo los formatos del tipo elegido (`TipoDocumento::mimesPermitidos()`), y la etiqueta los indica; antes se podía elegir cualquier PDF/Word/Excel y el rechazo llegaba al guardar. La validación del servidor se mantiene.
- **Publicar:** la Fecha de Publicación y la Fecha Límite usan el selector nativo del navegador, que permite escribir con el teclado además de elegir en el calendario. El cálculo automático de la fecha límite no se implementó (requiere un calendario de feriados).

## 30. Roles retirados y aviso de designación (Entrega E5g)

- **Roles:** se eliminan `SERVIDOR_AFIN`, `FINANCIERO` y `JURIDICO` (con sus permisos y fases). Quedan 7 roles. La tarea del flujo `SERVIDOR_AFIN_DELEGADO` queda sin rol responsable. Los tipos de designación (`DELEGADO`, `COMISION`, `COMISION_FINANCIERO_JURIDICO`) se conservan como catálogo.
- **Aviso informativo:** con las ofertas registradas y antes de remitirlas, el Jefe/Analista de Compras ve, sobre *Proceso* e *Ítems*, la sección *Designación sugerida*, según el mayor monto total entre las ofertas recibidas del ciclo (`tipo_designacion_sugerido`): menor a 100.000 → Servidor Afín; desde 100.000 y menor a 500.000 → Comisión Técnica; desde 500.000 → Comisión Técnica + Financiero + Jurídico. Un monto exactamente igual a 500.000 se clasifica en esta última (regla `monto_minimo <= monto`).
- **Remitir ofertas:** pide tres PDF (ver sección 27); el tipo `ACTA_RECEPCION_OFERTAS` se reemplaza por los dos memorandos.

## 31. Comisión Técnica por proceso e informes (Entrega E5h)

- **Horas de publicación:** solo 24 o múltiplos de 24 (no existen días de 25 horas). Lo valida el formulario, `ServicioLegalizacion` y un CHECK en `solicitud_publicacion_detalle` (`horas % 24 = 0`).
- **Remitir ofertas** (Publicado → *En comisión técnica*, fase Precontractual): se cargan los tres PDF (sección 30) y, al grabarlos, `ServicioRemisionOfertas` crea el usuario de la comisión (`comision.<año>.<número del proceso>@ailep.com`, p. ej. `comision.2026.001@ailep.com`; si ese correo ya es de otro proceso se usa el código completo; nombre «Comisión Técnica <código>»), con rol `COMISION_TECNICA`, asignado al proceso y con clave inicial igual al usuario (`comision.2026.001`), que se guarda cifrada y se muestra al remitir. La columna `users.debe_cambiar_clave` obliga a cambiarla en el primer ingreso (middleware `ExigirCambioClave` y página *Cambiar clave*). Si el proceso se vuelve a remitir tras una devolución, se reutiliza y reactiva el usuario con una clave nueva. **Ya no pasa por la Unidad Requirente:** desaparecen los estados *Para documentación* y *Para comisión* y las transiciones `remitir_documentacion` e `iniciar_comision`.
- **Qué ve la comisión:** Proceso, Ítems, Ofertas y Documentos, con *Generar Expediente*; no ve solicitud de publicación, publicaciones ni historial. Permisos nuevos del rol: `procesos.remitir_informe`, `expedientes.descargar`, `documentos.registrar_legalizado`.
- **Remitir Informe** (`ServicioInformeComision`, un PDF por documento, todos legalizados):
  - *Informe de Recomendación de Devolución de Expediente* → Memorando de remisión de informe + Informe de devolución; registra la devolución y el proceso pasa a *Para reapertura* (`remitir_informe_devolucion`).
  - *Informe de Recomendación de Selección de Proveedor* → Memorando de remisión + Informe + Acta de Constancia de Recepción de Ofertas + Validación de firmas; el proceso pasa a *Aprobado* (`remitir_informe_seleccion`).
  - Los requisitos están en `transicion_proceso_requisitos`. Al terminar, el usuario de la comisión sigue activo y asignado, pero en solo lectura: ya no remite informes ni carga documentos.
- Tipos de documento nuevos: `MEMORANDO_REMISION_INFORME`, `ACTA_RECEPCION_OFERTAS`, `VALIDACION_FIRMAS_INFORME`; los dos informes dejan de requerir revisión.

## 32. «Subir documento»: tipos por botón y «Otros documentos» (Entrega E5n)

- **Tipos que solo se cargan desde su botón** (no salen en *Subir documento*): Informe de devolución por falta de ofertas, Necesidad de contratación finalizada, Memorando de solicitud de la designación de la comisión, Memorando de designación de la comisión (y los memorandos de designación anteriores), los documentos del informe de la comisión y, hasta definir su botón, Orden de compra, Memorando de devolución de expediente y Proforma. Lista en `ServicioDocumento::TIPOS_SOLO_POR_ACCION`; se aplica en todos los estados.
- **Comisión Técnica:** ve el botón *Subir documento* mientras el proceso está en comisión y solo con el tipo *Otros documentos*.
- **Otros documentos:** quien puede subir documentos puede *Eliminar* y *Nueva versión* únicamente de los que él mismo cargó (la BD, en `aplicar_transicion_documento`, lo permite para `anular` solo si `creado_por` es el usuario, el tipo es `OTROS` y tiene `documentos.subir`). Siguen entrando al expediente y marcados por defecto.


## 33. Certificaciones de la unidad requirente (Entrega E5q)

- Tras `remitir_informe_seleccion` el proceso queda en el estado **Para certificaciones** (`PARA_CERTIFICACIONES`, orden 11).
- La Unidad Requirente usa el botón **Remitir certificaciones**: cuatro PDF legalizados obligatorios (Certificación POA, Certificación PAC, Certificación Presupuestaria, Autorización de Gasto). La transición `remitir_certificaciones` (→ `APROBADO`) exige en BD los cuatro documentos en LEGALIZADO.
- Los cuatro tipos son de la unidad, sin revisión, solo PDF, y no aparecen en «Subir documento» (`TIPOS_SOLO_POR_ACCION`).
- Servicio: `ServicioRemisionCertificaciones`; auditoría `proceso.certificaciones_remitidas`.

## 34. Zip «Fase Preparatoria» para Compras (Entrega E5r) — retirado en la entrega 11

> El botón **Fase Preparatoria** se eliminó: «Generar Expediente» ya agrupa por fases y permite marcar solo la Fase Preparatoria (sección 51).

- Botón **Fase Preparatoria** en Documentos para Jefe/Analista de Compras, visible cuando el proceso ya salió de la fase Preparatoria (p. ej. Precontractual tras «Remitir ofertas»).
- Genera `FasePreparatoria-<código>.zip` con los documentos de esa fase en las mismas carpetas del expediente (01 Informe de necesidad … 07 Autorización del requerimiento), el memorando de solicitud de publicación, los documentos fijos (Anexo de vinculaciones, Anexo I, Proyecto de orden de compra, Reglamento interno) y los «Otros documentos» que no sean de la Comisión Técnica. No incluye documentos de la comisión ni de fases posteriores.
- Servicio: `ServicioExpedientePublicacion::generarFasePreparatoria`; auditoría `expediente.fase_preparatoria_generado`. No requiere migración.

## 35. «Enviar a revisión» con carga de documentos (Entrega E5s)

- En **Inicio**, «Subir documento» ya no aparece: la unidad requirente carga el Informe de necesidad y las Especificaciones técnicas en el formulario de **Enviar a revisión** (los dos obligatorios en el primer envío; si ya hay uno cargado de antes, solo se reemplaza al adjuntar otro archivo).
- En **En corrección**, el botón **Enviar a revisión** (`reenviar_a_revision`) pide una versión nueva de cada documento observado. La acción «Nueva versión» deja de mostrarse a la unidad para documentos sujetos a revisión (sigue para «Otros documentos»).
- Servicio: `ServicioEnvioRevision` (documentos + transición en una transacción; si falta algo no se crea nada y se limpian los temporales). Sin cambios de esquema.

## 36. Estado de documento «Revisado» (Entrega E5v)

- Nuevo estado `REVISADO` (orden 6; Aprobado, Legalizado y Anulado pasan a 7, 8 y 9). Transiciones: `EN_REVISION → REVISADO` (`marcar_revisado`), `REVISADO → APROBADO` (`aprobar`), `REVISADO → ANULADO`.
- Al **Remitir observaciones**, los documentos en revisión que no se observan quedan **Revisados** (con su revisión favorable) en lugar de seguir «Pendiente de revisión». Al reenviar la unidad solo los observados vuelven a revisión; al **Validar documentación** los Revisados pasan a Aprobado junto con los demás.
- «Nueva versión» del analista: solo mientras el documento está Pendiente de revisión o En revisión. En Revisado o con observaciones no se muestra (el revisado ya está conforme; el observado lo corrige la unidad desde «Enviar a revisión»).
- Requiere `migrate:fresh --seed` (cambia el catálogo de estados).

## 37. Informe de devolución de la comisión vuelve a la unidad (Entrega E5w)

- `remitir_informe_devolucion` (EN_COMISION → PARA_REAPERTURA) cambia además la fase del proceso de **Precontractual** a **Preparatoria**: el expediente vuelve a la Unidad Requirente y el estado se mantiene en «Para reapertura».
- La Comisión Técnica sigue activa y asignada en solo lectura (la visibilidad depende de la asignación, no de la fase).
- Requiere `migrate:fresh --seed` (cambia la transición en el esquema SQL).

## 38. Reapertura por la unidad, retiro del analista, certificaciones múltiples y ofertas sin imágenes (Entrega E5x)

- **Retiro del analista:** al «Validar documentación» (→ Para legalizar) se cierra la asignación del analista; deja de ver el proceso. El Jefe asigna analista de nuevo cuando está Legalizado (se genera el número y continúa).
- **Ofertas:** ya no admiten imágenes (`jpg`, `jpeg`, `png`); quedan PDF, Word, Excel y ZIP.
- **Remitir certificaciones:** cada documento (POA, PAC, Presupuestaria, Autorización de gasto) admite varios PDF; al menos uno por documento.
- **Para reapertura → unidad requirente:** nueva transición `reabrir_unidad` (permiso `procesos.reabrir_unidad`) y `cerrar_sin_reapertura` pasa al permiso `procesos.cerrar_sin_reapertura` (ambos de la unidad). «Reabrir proceso» abre un nuevo ciclo repitiendo el flujo del ciclo 1: memorando de solicitud de publicación (PDF, queda en Documentos), número del memorando, número de publicaciones y horas; la solicitud del ciclo anterior queda «devuelta» (historial) y el proceso pasa a Legalizado, donde el Jefe asigna al analista. «Cerrar sin reapertura» exige comentario y deja el proceso solo de lectura. `reabrir` (analista) queda solo para la devolución sin ofertas.
- Requiere `migrate:fresh --seed`.

## 39. Correcciones remitidas con analista ya asignado (Entrega E5y)

- Si un proceso con número y analista asignado se devuelve a la unidad (`devolver_publicacion` o `devolver_legalizacion`) y la unidad remite las correcciones (`remitir_correccion`), el sistema renueva la asignación del mismo analista y ejecuta `autorizar_publicacion`: el proceso pasa a **Para publicar** sin que el Jefe lo asigne de nuevo y conserva su número.
- Si no hay analista asignado (p. ej. el Jefe devolvió desde Legalizado antes de asignar), el Jefe asigna como siempre.
- La reapertura (`reabrir_unidad`/`remitir_republicacion`) sigue pasando por la asignación del Jefe.
- Auditoría `proceso.analista_habilitado_tras_correccion`. Sin cambios de esquema.

## 40. No. SERCOP, reapertura desde el Memorando y ofertas con fecha de entrega y Necesidad por publicación (Entrega E5z)

- **Usuarios:** nueva columna `users.no_sercop` (varchar(15), opcional, `CHECK` de 10 a 15 caracteres; migración `2026_11_30_000001_agregar_no_sercop_a_users`). Se digita en el formulario de usuarios y se ve (oculta por defecto) en el listado.
- **Reabrir proceso (unidad):** el formulario empieza por el Memorando (PDF, número, publicaciones y horas) y después pide solo los documentos que el proceso aún no tiene (Distributivo, fichas, certificados, etc.); como se cargaron en el ciclo 1, normalmente no aparece ninguno.
- **Ofertas:** `ofertas.fecha_entrega` (timestamptz) — «Fecha y hora de entrega de ofertas», obligatoria por oferta y digitada como la fecha de publicación. Al registrar las ofertas de una publicación (también con 0 ofertas) se carga, al final del formulario, la **Necesidad de Contratación Finalizada** (PDF legalizado); queda en `publicaciones.necesidad_finalizada_documento_id`. «Remitir ofertas» ya solo pide los dos memorandos de la comisión (el requisito de la BD sigue satisfecho con las Necesidades cargadas).
- **Descargar ofertas (ZIP):** botón general del proceso (permiso `ofertas.ver`/`ofertas.registrar` y acceso al proceso; lo ve también la unidad requirente). `Ofertas-<código>.zip` contiene por publicación una carpeta `Publicación N` (con `Ciclo C/` por delante si hubo más de un ciclo) con `Necesidad_de_Contratacion_Finalizada.pdf` en la raíz y una carpeta `oferta_<ruc>_<razón social>` por oferta con sus documentos. Una publicación sin ofertas solo exporta su Necesidad. Auditoría `proceso.ofertas_zip_descargado`.
- Requiere `php artisan migrate:fresh --seed` (cambia el esquema SQL y la migración de usuarios).

## 41. Designación de comisión en dos pasos y Validación de firmas en la devolución (Entrega E6a)

- **No. SERCOP:** el campo del formulario de usuarios queda sin leyenda ni texto de ayuda (siguen vigentes el mínimo de 10 y el máximo de 15 caracteres).
- **Nuevo estado `EN_DESIGNACION_COMISION`** («En designación de comisión»). Antes de remitir a la comisión el analista asignado hace dos pasos:
  1. **Solicitar designación de comisión** (`solicitar_designacion_comision`, Publicado → En designación de comisión): registra solo el *Memorando de Solicitud de la Designación de la Comisión* (PDF legalizado). Requiere la decisión de ofertas «remitir» y la Necesidad finalizada de las publicaciones.
  2. **Remitir ofertas** (`remitir_ofertas`, ahora En designación de comisión → En comisión técnica, fase Precontractual): registra el *Memorando de Designación de la Comisión* y continúa el flujo de siempre (se crea el usuario de la comisión). Solo cuando la designación sugerida es **Comisión Técnica + Financiero + Jurídico** se pueden adjuntar **varios** memorandos de designación; en los demás casos, uno.
  Auditoría: `proceso.designacion_comision_solicitada` y `proceso.ofertas_remitidas` (con el número de memorandos). El aviso de designación sugerida se muestra también en el nuevo estado.
- **Comisión Técnica, informe de devolución:** ahora pide tres PDF: Memorando de remisión de informe, Informe de Recomendación de Devolución de Expediente y **Validación de firmas** (`VALIDACION_FIRMAS_INFORME`, ya usado en el informe de selección). La base lo exige en `remitir_informe_devolucion`.
- Requiere `php artisan migrate:fresh --seed` (cambia el esquema SQL; no hay migración nueva).

## 42. Ajustes de Comisión Técnica, validación de fechas de entrega y vista de ofertas para la unidad (Entrega E6b)

- **Comisión Técnica sin cambio de clave obligatorio:** el usuario creado al remitir las ofertas conserva la clave generada (`debe_cambiar_clave = false`). La pantalla «Cambiar clave» y su middleware se mantienen para quien tenga la marca activa.
- **Orden de botones:** en la vista de la Comisión, «Remitir Informe» aparece primero y, a su derecha, «Descargar ofertas (ZIP)».
- **Remitir Informe:** en ambos tipos de informe hay un campo opcional «Otros documentos» (varios PDF); se guardan como documentos de tipo `OTROS` creados por la comisión (no entran en el ZIP de la Fase Preparatoria).
- **Fecha y hora de entrega de ofertas:** debe ser **mayor o igual** a la fecha de publicación y **menor o igual** a la fecha límite de la publicación (extremos válidos). El formulario muestra el rango permitido.
- **Unidad requirente:** al registrarse las ofertas solo ve RUC/Cédula, Razón Social y Fecha y hora de entrega; no ve precios, detalle ni total, y no puede descargar ofertas (ni por oferta ni «Descargar ofertas (ZIP)»; las rutas responden 403). Regla: rol `UNIDAD_REQUIRENTE` sin rol de Compras, Comisión ni Admin (`ServicioOferta::esSoloUnidad`).
- No hay cambios de esquema ni migraciones.

## 43. Módulo Proveedores, búsqueda en ofertas y fusión de duplicados (Entrega E7a)

- **Módulo Proveedores** (menú «Contratación»): listado (RUC/cédula, razón social, n.° de ofertas, activo), alta y edición. Solo **Jefe de Compras y Administrador** (`proveedores.crear` / `proveedores.editar`; se retiraron del analista). El analista y la unidad siguen registrando ofertas sin administrar proveedores. Toda corrección queda en auditoría (`proveedor.creado`, `proveedor.actualizado`) y el nombre anterior se guarda como alias.
- **Registro de ofertas:** el RUC/cédula completo (10 o 13 dígitos) de un proveedor registrado completa la razón social, que queda de solo lectura; además hay un buscador «Buscar proveedor registrado» (por RUC/cédula o razón social) que carga ambos datos. Un proveedor nuevo se digita como antes. Si el proveedor ya existe, la razón social guardada manda aunque se digite otra.
- **Duplicidad:** al crear o corregir un RUC/cédula que ya pertenece a otro proveedor no se guarda: se muestra un aviso con el proveedor existente y el camino «Fusionar proveedor».
- **Fusionar proveedor** (edición): se elige el otro registro y se muestra qué se fusionará. Se conserva el **registro más antiguo**; sus ofertas, órdenes de compra, precios referenciales y alias pasan a él; el otro queda inactivo y eliminado lógicamente (su RUC se libera). Se eligen el RUC/cédula y la razón social definitivos y se confirma con una casilla. Se **bloquea** si ambos tienen oferta en la misma publicación (o orden de compra en el mismo proceso). Auditoría `proveedor.fusionado`.
- Requiere `php artisan migrate:fresh --seed` (cambia la matriz de permisos del esquema SQL; no hay migración nueva).

## 44. Oferta seleccionada en el informe de selección

- Al elegir **Informe de Recomendación de Selección de Proveedor** en *Remitir Informe*, la Comisión Técnica debe elegir **una sola oferta seleccionada** en un combo (obligatorio, sin valor por defecto) con el formato `Publicación N — Razón social — RUC — $ total`, que lista todas las ofertas de todas las publicaciones del ciclo actual. Antes de remitir confirma marcando «Confirmo que la oferta seleccionada es: …».
- Al remitir, en la misma transacción: la ganadora pasa a **SELECCIONADA** (transición `seleccionar_ganadora`) y las demás a **NO_SELECCIONABLE** (`no_seleccionada`), con historial en `historial_estados_oferta`; la auditoría `proceso.informe_comision_remitido` guarda `oferta_ganadora_id`.
- La base garantiza que es **una sola** ganadora por proceso y que **queda fija**: trigger `ofertas_ganadora_unica` (no se acepta una segunda oferta favorable, y la ganadora no se elimina ni cambia de proveedor/publicación); el estado final de las no seleccionadas no tiene transiciones de salida.
- Visibilidad: la oferta seleccionada se muestra en la pantalla del proceso a Compras, comisión y administración; la unidad requirente sigue viendo solo RUC/Cédula, razón social y fecha de entrega.
- Requiere `php artisan migrate:fresh --seed` (cambia el esquema SQL).

## 45. Ajustes de ofertas: proveedor, fecha de entrega y ganadora

- Se retiró el buscador «Buscar proveedor registrado»: al digitar el RUC/Cédula de un proveedor registrado se completa su razón social (solo lectura).
- La fecha y hora de entrega se valida en el mismo modal (al salir del campo y al enviar) contra la fecha de publicación y la fecha límite; el servicio repite la validación.
- Zona horaria: la BD guarda en UTC (`app.timezone`). Lo que el usuario digita y ve (helper, mensajes, listados) usa `config('app.zona_usuario')`, definida por `APP_ZONA_USUARIO` en `.env` (por defecto `America/Guayaquil`). Antes estaba fija en el código y el helper mostraba la hora en UTC (+5 h).
- La oferta seleccionada se muestra en su propia tarjeta «Oferta seleccionada» (como «Designación sugerida») con el formato `Publicación N.° N | Razón social — RUC | Total: $ total`, el mismo del combo y del check de confirmación.

## 46. Terminología y autodesactivación

- En pantalla y mensajes se usa «Oferta seleccionada» (los códigos internos de transición conservan `seleccionar_ganadora`). Formato: `Publicación N.° 2 | Razón social — RUC | Total: $ 1,234.00`.
- Un usuario no puede desactivarse a sí mismo: el interruptor «Activo» se bloquea al editar la propia cuenta y el guardado ignora cualquier cambio de ese campo.

## 47. Designación sugerida, Personal para Designación y Stock de Bodega

- La tarjeta «Designación sugerida» se muestra solo cuando corresponde **Solicitar designación de comisión** (proceso Publicado, ofertas registradas y decisión «remitir»). No aparece antes (faltan ofertas o publicaciones) ni después de solicitarla.
- Nuevo tipo de documento `PERSONAL_DESIGNACION` («Personal para designación»): en **Remitir documentos legalizados** la unidad debe adjuntar **un solo archivo** PDF, Word o Excel (obligatorio). Al reabrir el proceso se vuelve a pedir uno nuevo, igual que el Memorando de solicitud de publicación (un documento por ciclo).
- Nuevo tipo `STOCK_BODEGA` («Stock de bodega»): **Remitir certificaciones** pide ahora cinco documentos (Stock de Bodega, Certificación POA, PAC, Presupuestaria y Autorización de Gasto), cada uno con uno o varios PDF legalizados; la base exige los cinco legalizados para pasar a Aprobado.
- Requiere `php artisan migrate:fresh --seed` (cambia el SQL).

## 48. Rondas de contratación (antes «grupos») — ver §52

Implementado en la sección 52 (rondas y memorando de solicitud de publicación compartido).

## 49. Orden del modal «Remitir documentos legalizados» y terminología de la oferta

- «Personal para Designación» va justo antes del «Memorando de solicitud de publicación» (al reabrir el proceso: Personal, Memorando y luego el resto de documentos).
- En pantalla y mensajes la oferta elegida por la comisión se llama «Oferta seleccionada». «Adjudicada» queda solo como el estado posterior `ADJUDICADA` de la oferta.

## 50. Acta de Constancia de Recepción de Proformas

- Nuevo tipo de documento `ACTA_RECEPCION_PROFORMAS` (reemplaza a `ACTA_RECEPCION_OFERTAS`, que se retiró del informe de selección de la comisión: ese informe ahora pide memorando de remisión + informe + validación de firmas).
- **Orden de los botones del analista:** en *Publicado*, con las ofertas ya registradas, solo ve **Descargar Acta de Recepción de Proformas** (color del tema). Al descargarla (auditoría posterior a la última publicación y al último cambio en las ofertas) aparece **Solicitar designación de comisión** al inicio y la descarga queda a la derecha, transparente. En *En designación de comisión* ve **Remitir ofertas** (con el acta legalizada y el memorando obligatorios) y la descarga sigue disponible. El control es de pantalla (`ServicioActaProformas::descargadaEnCiclo`). El botón **Descargar Acta de Recepción de Proformas**: PDF A4 generado con `dompdf/dompdf` (`ServicioActaProformas`, vista `resources/views/pdf/acta_recepcion_proformas.blade.php`) con una fila por publicación del ciclo actual (código NC, fechas, ofertas con número de proveedor 1..n que reinicia por publicación, RUC/cédula, fecha de entrega y «Se reciben N archivos.»; «Sin ofertas» si no hay), la fecha de descarga («Quito, 02 de diciembre de 2026») y el firmante (nombre, cargo y No. SERCOP del usuario que descarga).
- Nombre del archivo: `Acta_constancia_recepcion_proformas_<código del proceso>.pdf`. Cada descarga queda en la auditoría (`proceso.acta_proformas_descargada`).
- Si el usuario no tiene **cargo** o **No. SERCOP**, la descarga se bloquea con el aviso de contactar al administrador (solo él edita usuarios).
- **Remitir ofertas** pide ahora, junto al Memorando de Designación de la Comisión, el **Acta de Constancia de Recepción de Proformas (PDF legalizado)**, obligatoria; la base la exige legalizada para pasar a En comisión técnica (se pide de nuevo en cada ciclo).
- Las imágenes del encabezado y pie son JPEG (`resources/pdf/`) para que dompdf las incruste sin la extensión GD.
- Requiere `composer require dompdf/dompdf` (v3.1.6 al momento de implementarlo) y `php artisan migrate:fresh --seed`.

## 51. Check List, «Agregar documentos», flujo de fases y expediente por fases

- **Transición:** `generar_expediente` pasa a ser `agregar_documentos` (Aprobado → Generación del Expediente; el proceso **sigue en Precontractual**). Requisitos en la BD (legalizados): `CHECKLIST`, `MEMORANDO_RESPUESTA_PUBLICACION` y `PUBLICACION_NECESIDAD`.
- **Tipos nuevos** (solo PDF; se cargan únicamente desde el botón): `CHECKLIST` (uno solo), `HOJA_RUTA_SOLICITUD_PUBLICACION`, `MEMORANDO_RESPUESTA_PUBLICACION`, `PUBLICACION_NECESIDAD`, `NOTIFICACION_CORREO` y `HOJA_RUTA_INFORME_SELECCION` (uno o varios PDF cada uno; opcionales: las dos hojas de ruta y la notificación).
- **Botones del analista asignado en *Aprobado*:** primero solo **Descargar Check List** (color del tema). Al descargarlo (`proceso.checklist_descargado` posterior a la entrada a Aprobado) la pantalla se refresca, aparece **Agregar documentos** al inicio y la descarga queda a su derecha, transparente. `ServicioCheck List::agregar` exige la descarga previa, el Check List firmado (un solo PDF) y los obligatorios.
- **Check List:** plantilla `resources/docx/plantilla_check_list.docx` (marcadores `{{anio}}`, `{{mes}}`, `{{dia}}` en la zona del usuario, `{{objeto_contratacion}}`, `{{unidad_requirente}}` = unidad del usuario que creó el proceso (si no la tiene registrada no se bloquea: se imprime en cursiva y resaltada en amarillo «<<Colocar el nombre de la Unidad Requirente>>»), `{{analista_nombre}}`, `{{analista_cargo}}`). Archivo `Check_List_<código>.docx`. Si el analista no tiene cargo, la descarga se bloquea con el aviso de contactar al administrador.
- **Generar Expediente por fases** (`ServicioExpedientePublicacion::UBICACION`): el .zip y la ventana de selección agrupan por fase y carpeta.
  - *Fase Preparatoria:* 01 Informe de Necesidad, 02 Especificaciones Técnicas, 03 Distributivo, 04 Fichas, 05 Certificado de no catalogado, 06 Validación de Firmas, 07 Autorización del Requerimiento, 08 Stock de Bodega; en la raíz de la fase el Memorando de solicitud de publicación y los documentos fijos; carpeta «Otros documentos».
  - *Fase Precontractual:* 09 Publicación para la recepción de ofertas (Ofertas como «Descargar ofertas (ZIP)» en `Ofertas/Publicación N/`, Personal para la designación, Memorando de solicitud de publicación, Hoja de ruta, Memorando de respuesta, Publicación de la necesidad, Notificación por correo), 10 Revisión y recomendación de selección (memorandos de solicitud y de designación de la comisión, memorando e informe de recomendación, Acta de constancia de recepción de proformas, Validación de firmas del informe, Hoja de ruta del informe), 11 POA, 12 PAC, 13 Certificación Presupuestaria, 14 Autorización del gasto e inicio del procedimiento (tipo `AUTORIZACION_GASTO`); el Check List en la raíz de la fase; carpeta «Otros documentos».
  - «Otros documentos» es de la fase Precontractual si lo cargó la Comisión Técnica o se cargó después de iniciada esa fase; los tipos sin carpeta propia van a «Otros documentos» de su fase. La Necesidad finalizada va dentro de las ofertas (no se repite). 
- **Selección en la ventana de «Generar Expediente»:** cada fase tiene un check «Seleccionar todos los documentos de la Fase…» que marca o desmarca todas sus carpetas; si se desmarca una casilla individual, el check de la fase se desactiva. Se retiró el botón «Fase Preparatoria».
- **Flujo (solo cambian nombres y la fase):**

| Fase | Estado | Botón que lo mueve al siguiente |
|---|---|---|
| Precontractual | Aprobado | Agregar documentos |
| Precontractual | Generación del Expediente (`GENERACION_EXPEDIENTE`) | Generar Orden de Compra (Analista o Jefe de Compras; `ordenes_compra.registrar`) |
| Contractual | Suscripción y legalización del contrato / orden de compra (`GENERACION_ORDEN_COMPRA`) | ver §53 |

  La fase Contractual se detalla en §53.
- **Documentos para publicar:** los antes llamados «documentos fijos» (botón del proceso y menú de Administración) pasan a llamarse «Documentos para publicar». Solo cambia el texto visible; tablas, rutas (`/admin/documentos-fijos`) y servicios conservan su nombre.

## 52. Rondas y Memorando de Solicitud de Publicación compartido

- **Rondas** (`rondas_contratacion`: nombre, año, descripción/convenio, activa; único por año y nombre) y `procesos.ronda_id` **obligatorio** (todo proceso pertenece a una ronda/convenio). Las crean y editan el Administrador y el Jefe de Compras (`rondas.crear|editar`); la unidad requirente solo las ve (`rondas.ver`) y elige la ronda (solo activas) al crear el proceso. Una vez que el proceso entra en un memorando de ronda ya no se le puede cambiar la ronda (trigger `procesos_ronda_bloquear`). Menú Contratación → Rondas.
- **Flujo:** 1) El analista valida (Para legalizar). 2) La unidad remite sus documentos legalizados **sin** memorando, número ni publicaciones (el modal «Remitir documentos legalizados» ya no los muestra) y el proceso queda **Legalizado**. 3) El Jefe de Compras registra el **memorando compartido** desde la ronda («Registrar memorando de la ronda»): el PDF, su número y las publicaciones con sus horas, una sola vez para un **tipo de proceso** y los procesos que elija. 4) El Jefe asigna al analista y el proceso pasa a Para publicar (`autorizar_publicacion` exige la solicitud: «Compras aún no registra el memorando…»).
- **Ronda cerrada:** una vez registrado el memorando de un tipo en la ronda, ya no se crean (ni se mueven) procesos de ese tipo a esa ronda (trigger `procesos_ronda_cerrada`); el campo Ronda del proceso deja de ofrecer esa ronda para ese tipo y muestra el error si se fuerza. Al abrir «Registrar memorando de la ronda» el primer tipo y todos sus procesos Legalizados salen marcados (se pueden desmarcar).
- **Procesos pendientes (Entrega 16u):** el memorando ya **no** exige que todos los procesos del tipo estén «Legalizado». El Jefe de Compras marca los procesos que corresponden al memorando (solo pueden incluirse los «Legalizado»). Si quedan procesos de esa ronda y tipo sin incluir (en cualquier estado: Para legalizar, En corrección, Legalizado no marcado, etc.), el formulario muestra «Atención: Quedan N proceso(s) de esta ronda y tipo sin incluir en este memorando: N.° … (estado). Seguirán pendientes y se podrán incluir en otro memorando cuando estén «Legalizado»» y exige marcar «Confirmo que quedan procesos pendientes…» antes de registrar. `ServicioRonda::registrarSolicitud(…, $confirmaPendientes)` rechaza el registro sin confirmación («Confirme para registrar el memorando»); la confirmación queda en la auditoría (`confirmo_pendientes`). Los pendientes se incluyen después en otro memorando de la misma ronda y tipo.
- **Orden indistinto:** si el Jefe asignó al analista antes de que Compras registrara el memorando, el proceso sigue Legalizado sin número (y el sistema avisa); al registrarse el memorando pasa solo a Para publicar y recibe su número (`ServicioProceso::publicarSiYaTieneAnalista`). Si el memorando ya estaba, asignar al analista lo publica como siempre.
- **Quién:** permiso `rondas.registrar_memorando` (Jefe de Compras y Administrador). El memorando de cada proceso se guarda con la transición de documento `registrar_memorando_ronda` (mismo efecto que «registrar sin revisión», pero con ese permiso), de modo que el Jefe de Compras **no** necesita `documentos.subir`.
- **Qué se puede incluir:** procesos de esa ronda y tipo, visibles para el usuario, en estado **Legalizado** y sin solicitud de publicación vigente (`solicitudes_publicacion_ronda`, `solicitud_ronda_detalle`, `solicitud_ronda_procesos` con `proceso_id` único; trigger `solicitud_ronda_procesos_validar`). Puede haber varios memorandos por tipo y ronda. Queda en la auditoría (`ronda.solicitud_registrada`).
- **Por proceso:** al registrar, cada proceso recibe su propio documento «Memorando de solicitud de publicación» y su propia `solicitudes_publicacion` con esos datos, de modo que las reglas posteriores (tope de publicaciones, expediente) no cambian. Reapertura, re-publicación y corrección siguen siendo individuales (con memorando, número y horas por proceso). `remitir_legalizados` ya no exige `requiere_solicitud_publicacion`; si el servicio recibe un memorando propio lo registra como antes.
- Comisión, ofertas y demás pasos siguen por proceso. Textos nuevos usan «proceso» y «ronda».
- **Pantallas:** Rondas (lista, crear/editar, ver con avance por tipo y estado, memorandos registrados y procesos de la ronda según la visibilidad del usuario); la unidad ve los memorandos que incluyen alguno de sus procesos. El avance se muestra por tipo con los grupos Inicio, En revisión/en corrección, Legalización (Para legalizar, Legalizado, Para revisión, Para re-publicar, Para reapertura), Publicado (Para publicar, Publicado) y «Posteriores» si hay procesos en etapas siguientes (`ServicioRonda::GRUPOS_AVANCE`).
- **Pruebas:** `database/sql/02_pruebas_esquema.sql` (bloque rondas) y `tests/Feature/RondasTest.php`.
- Requiere `php artisan migrate:fresh --seed`.

## 53. Fase Contractual: suscripción, legalización y designación del administrador (Entrega 14)

- **Roles nuevos:** `CONTRACTUAL` («Contractual») y `JEFE_ADMIN_CONTRATO` («Jefe de Administradores de Contrato»), ambos con fase Contractual. Permisos nuevos (módulo `contratos`): `contratos.ver`, `contratos.legalizar` (Contractual) y `contratos.designar_administrador` (Jefe de Administradores); el Administrador del sistema los tiene todos. Ninguno recibe `documentos.subir` ni `expedientes.descargar`: cada documento se registra con su propia transición de documento.
- **Flujo:** Generación del Expediente –*Generar Orden de Compra* (Analista/Jefe de Compras)→ **Suscripción y legalización del contrato / orden de compra** (`GENERACION_ORDEN_COMPRA`) –*Remitir para designación de administrador* (`remitir_designacion_administrador`, rol Contractual)→ **Designación de Administrador de Contrato** (`ASIGNACION_ADMINISTRADOR`, estado nuevo) –*Designar administrador de contrato* (`asignar_administrador`, Jefe de Administradores)→ Administración de Contrato (`ADMINISTRACION_CONTRATO`), que ya pertenece a la **fase «Ejecución Contractual»** (nueva fase y estado macro `EJECUCION_CONTRACTUAL`; opera el Administrador de Contrato, el Jefe de Administradores, Compras y Consulta). Se retiró `iniciar_administracion`: Compras ya no legaliza la orden.
- **Documentos (tipos nuevos, fase Contractual, sin revisión):** «Contrato u orden de compra legalizada» (`CONTRATO_ORDEN_COMPRA_LEGALIZADA`, transiciones de documento `registrar_contrato` y `legalizar_contrato`, requisito —en estado Legalizado— de `remitir_designacion_administrador`) y «Designación del administrador» (`DESIGNACION_ADMINISTRADOR`, `registrar_designacion` y `legalizar_designacion`, requisito Legalizado de `asignar_administrador`). Se cargan PDF ya legalizados: el documento queda en estado Legalizado, igual que los demás documentos legalizados del sistema. La lista podrá ampliarse como dato (requisitos por transición).
- **Orden de compra (14d, reemplazado en la entrega 17):** al «Suscribir y legalizar el contrato / orden de compra» el rol Contractual registra el **número** y la **fecha** de la orden de compra (obligatorios; la fecha no puede ser posterior a hoy). Se guardan en `ordenes_compra` (una por proceso y proveedor), que se crea con la oferta seleccionada del proceso; la BD la exige con la regla `requiere_orden_compra` de `remitir_designacion_administrador`. Se muestran en el bloque «Proceso». La columna `procesos.fecha_orden_compra` y su regla ya no existen.
- **Designación:** el Jefe elige al administrador (lista con su carga de procesos) y carga el PDF de designación; `ServicioContrato::designar` crea la asignación vigente del rol `ADMIN_CONTRATO` (una sola por proceso; la anterior se cierra), actualiza `ordenes_compra.administrador_*` si ya existe la orden y aplica la transición. La BD exige un responsable con rol `ADMIN_CONTRATO` (regla `requiere_responsable`) y el documento.
- **Visibilidad:** Contractual y Jefe de Administradores ven todos los procesos en los estados `GENERACION_ORDEN_COMPRA`, `ASIGNACION_ADMINISTRADOR`, `ADMINISTRACION_CONTRATO` y `CIERRE` (`Proceso::ESTADOS_FASE_CONTRACTUAL`); el Administrador de Contrato solo los que se le asignan.
- **Supuestos:** no existe aún pantalla para registrar `ordenes_compra`, por eso ya no se exige (`requiere_orden_compra` queda como regla disponible). «Administración de Contrato» y la finalización se detallan en §54.
- **Pruebas:** `database/sql/02_pruebas_esquema.sql` (flujo completo con los dos roles nuevos) y `tests/Feature/ContratoTest.php`. Requiere `php artisan migrate:fresh --seed`.
- **Actualizar una base existente sin `migrate:fresh` (14c):** `database/sql/actualizaciones/2026_12_08_14c_ejecucion_contractual.sql` es idempotente y conserva los datos: crea la fase y el estado macro, renombra el tipo de documento, agrega las transiciones de documento, deja Legalizados los documentos ya cargados y mueve a «Ejecución Contractual» los procesos que estaban en «Administración de Contrato». Las próximas entregas con cambios de catálogo traerán su propio script en esa carpeta.

## 54. Fase Ejecución Contractual: gestión del Administrador, actas y finalización (Entrega 15)

- **Quién:** solo el Administrador de Contrato **asignado** al proceso (permisos `ejecucion.registrar` y `ejecucion.finalizar`; este último exige asignación activa en la BD). El Jefe de Administradores, Compras, Consulta y el Administrador del sistema ven el proceso (`ejecucion.ver`) pero no lo gestionan. Se retira `procesos.cerrar` del Administrador de Contrato y la transición `cerrar`.
- **Documentos (PDF legalizados, sin revisión, un archivo = un documento, etapa y fase Ejecución Contractual):** «Acta entrega - recepción provisional» (una o varias según el proceso), «Documentos de entrega», «Documentos de solicitud de pago» y «Otros documentos de la gestión del contrato» (botón **Registrar documento de la gestión**, mientras el proceso está en Administración de Contrato). Transiciones de documento `registrar_ejecucion` y `legalizar_ejecucion`. El tipo «Acta entrega - recepción» anterior pasa a ser la definitiva y «Documento de cierre del expediente» se desactiva.
- **Finalización (estados finales, macro «Finalizado»; el proceso ya no se edita ni recibe documentos):**
  - **Finalizar con Acta Definitiva** (`finalizar_acta_definitiva`): carga el «Acta entrega - recepción definitiva» legalizada → **Finalizado por Acta Entrega Recepción Definitiva** (`FINALIZADO_ACTA_DEFINITIVA`). Puede haber actas provisionales antes o ninguna (solo la definitiva).
  - **Terminar contrato** (`terminar_contrato`): motivo en texto libre (obligatorio, queda como comentario del historial) y «Documento de terminación del contrato» legalizado → **Contrato terminado** (`TERMINADO`).
  - Son excluyentes. El estado «Cierre» queda solo para el cierre sin reapertura que hace la unidad.
- **Visibilidad:** Contractual y Jefe de Administradores ven también los procesos finalizados o terminados (`Proceso::ESTADOS_FASE_CONTRACTUAL`); el administrador conserva los suyos.
- **Supuestos / pendientes:** las **entregas** (tabla `entregas` con ítems y cantidades) aún no tienen pantalla: por ahora se documentan con «Documentos de entrega». La BD no impide que un administrador no asignado registre documentos (las transiciones de documento no verifican asignación al proceso); lo valida `ServicioEjecucion`. No hay anulación ni nueva versión de estos documentos. «Finalizado por año» y los reportes quedan para una entrega posterior.
- **Base existente:** `database/sql/actualizaciones/2026_12_08_15_ejecucion_contractual_actas.sql` (idempotente, tras el script 14c). Instalación nueva: `migrate:fresh --seed`.
- **Pruebas:** `database/sql/02_pruebas_esquema.sql` (flujo completo hasta «Finalizado por Acta Definitiva») y `tests/Feature/EjecucionTest.php`.
- **Pantalla del Administrador de Contrato (15b):** ve Proceso, Ítems, Solicitud de publicación y Publicaciones, además de Documentos e Historial; no ve la sección «Ofertas» ni el aviso «Oferta seleccionada» (`ProcesoInfolist::esAdministradorContrato`). En Documentos tiene **Generar Expediente** (zip) mientras es el administrador asignado y el proceso está en Administración de Contrato, Finalizado por Acta Definitiva o Terminado; la generación del expediente es completa para quien la tiene habilitada: el zip incluye los documentos del proceso, las ofertas recibidas y los documentos fijos de Compras, aunque el administrador no vea la sección «Ofertas» en pantalla (`ServicioExpedientePublicacion::puedeGenerar` y `opciones`).

## 55. Idioma y mensajes de validación (Entrega 14g)

- Los mensajes de reglas de Laravel (`required`, `before_or_equal`, etc.) salían como «validation.required» porque no existía `lang/es/validation.php`. Se agrega ese archivo (texto propio, sin dependencias nuevas) y `config/app.php` usa `es` como idioma y respaldo por defecto (`.env.example` ya lo tenía).
- Los mensajes del navegador (globos «Rellena este campo», `max` de fechas nativas) no dependen de este archivo; quedan como están.
- **Pruebas:** `tests/Feature/IdiomaTest.php`. No requiere cambios de BD.

## 56. Escritorio: bienvenida y pendientes de asignación de analista (Entregas 16a)

- **Bienvenida (todo usuario autenticado):** primer bloque del Escritorio (`App\Filament\Widgets\BienvenidaWidget`), tres tarjetas del mismo tamaño que los recuadros de pendientes: «Bienvenida/o» con el nombre del usuario, **Actualizar contraseña** (página `CambiarClave`, voluntaria salvo que tenga la clave inicial) y **Salir**. Se retiraron los widgets de Filament (cuenta, documentación y GitHub).
- **Recuadros** (`ProcesosSinAnalistaWidget`, debajo de la bienvenida): «En revisión sin analista» (estado `EN_REVISION`; los de `INICIO` no cuentan porque la unidad aún no envía la documentación) y «Legalizados sin analista» (`LEGALIZADO`). Un proceso «sin analista» es el que no tiene asignación vigente del rol `COMPRAS_ANALISTA`. Los ve quien tiene el permiso `procesos.asignar_responsables` (Jefe de Compras y Administrador del sistema) y cuentan solo los procesos que el usuario puede ver. 
- **Lista:** el clic abre la lista de procesos en la pestaña correspondiente (`?tab=revision_sin_analista` o `?tab=legalizados_sin_analista`; en Filament la propiedad `activeTab` viaja en la URL como `tab`). Las pestañas («Todos» y las dos de pendientes, con su contador) solo aparecen para quienes asignan analistas. **La asignación del analista se hace desde la pantalla del proceso, no desde la lista.**
- Los criterios están en un solo lugar (`ServicioEscritorio`) para que el número del recuadro coincida con la lista.
- **Pruebas:** `tests/Feature/EscritorioTest.php`. No requiere cambios de BD.
- **Siguiente (propuesta):** embudo por tipo de proceso y etapa; carga por analista y tiempos; vista del Gerente. Orden de compra y entregas: ver el diseño propuesto en la conversación (entrega 17).

## 57. Orden de compra y entregas del contrato (Entrega 17)

- **Orden de compra** (`ordenes_compra`, modelo `OrdenCompra`): `numero` obligatorio (no vacío) y `fecha_orden` (fecha). La crea `ServicioContrato::legalizar` con la oferta seleccionada (estado favorable) y su proveedor; sin oferta seleccionada no se puede suscribir. Al designar al administrador, este queda también en la orden.
- **Entregas** (`entregas`, modelo `Entrega`): cada una con `porcentaje` (mayor que 0 y hasta 100), `fecha_maxima` (plazo, obligatoria) y `fecha_entrega` (fecha real; vacía hasta que se cumple). Los porcentajes de las entregas de una orden **suman 100**: lo exige un disparador diferido (`trg_plan_entregas`, se evalúa al cerrar la operación para poder reemplazar el plan completo) y la función `fn_error_plan_entregas`.
- **Registrar entregas** (Administrador de Contrato asignado, estado «Administración de Contrato»; `ServicioEntregas`): indica cuántas son (1 a 10). Con una sola es el 100 %; con varias, porcentaje y fecha máxima de cada una. Se muestra en la sección «Entregas del contrato» del proceso.
- **Habilitación:** mientras no estén registradas no se habilitan «Registrar documento de la gestión», «Finalizar con Acta Definitiva» ni «Terminar contrato». La BD lo exige en `finalizar_acta_definitiva` y `terminar_contrato` con la regla `requiere_plan_entregas`; el registro de documentos lo valida `ServicioEjecucion`.
- **Corregir el plan:** «Modificar entregas» mientras no haya documentos de entrega ni actas (provisionales o definitiva) registrados ni entregas cumplidas (`ServicioEntregas::bloqueado`). Las solicitudes de pago y otros documentos no cierran el plan.
- **Fecha real:** «Registrar entrega realizada» (no posterior a hoy) guarda `fecha_entrega` de la entrega elegida; con ella el plan ya no se corrige.
- **Instalación:** esquema nuevo (`migrate:fresh --seed`); no hay script de actualización. El script `2026_12_08_16_fecha_orden_compra.sql` se retiró (la columna del proceso ya no existe); los scripts 14c y 15 solo sirven para bases creadas antes de la entrega 14c.
- **Pruebas:** `database/sql/02_pruebas_esquema.sql` (orden de compra, plan de entregas y disparador), `tests/Feature/EntregasTest.php`, `ContratoTest.php` y `EjecucionTest.php`.
- **Escritorio:** la bienvenida es una sola tarjeta con el nombre, «Actualizar contraseña» y «Salir».

## 58. Embudo por tipo de proceso y etapa (Entrega 16b)

- **Widget** `EmbudoProcesosWidget` en el Escritorio: botones por tipo de proceso (con su total) y, del tipo elegido, barras horizontales con la cantidad de procesos por etapa. Lo ven los roles que ven todos los procesos (Administrador, Consulta, Jefe de Compras); los demás roles no lo ven.
- **Etapas** (`ServicioEscritorio::ETAPAS`): Revisión (en revisión, en corrección), Legalización (para legalizar, legalizado, para re-publicar, para reapertura), Publicación (para revisión, para publicar, publicado), Comisión (designación, en comisión), Certificaciones (para certificaciones, aprobado), Orden de compra (expediente, suscripción y legalización), Ejecución (designación de administrador, administración de contrato) y Finalizados (acta definitiva, terminado, cierre). Inicio no cuenta.
- Cada tipo de proceso activo (o con procesos) aparece aunque tenga 0. El recuento respeta `Proceso::visiblesPara`.
- **Pruebas:** `tests/Feature/EscritorioTest.php`. No requiere cambios de BD.

## 59. Carga por analista, detenidos y tiempos (Entrega 16c)

- **Widget** `CargaYTiemposWidget` (lo ve quien asigna analistas: Jefe de Compras y Administrador): carga por analista, tiempo promedio por etapa y lista de procesos detenidos. Se elige el umbral de días (5, 10, 15 o 30; por defecto 10, `ServicioEscritorio::DIAS_DETENIDO`).
- **Carga por analista:** procesos en curso (ni finales ni en Inicio) con asignación vigente de analista de Compras, y cuántos están detenidos.
- **Detenido:** proceso en curso sin movimiento de estado hace más de N días (fecha del último registro de `historial_estados_proceso`; si no hay, la de creación). La lista muestra los 15 más antiguos con enlace al proceso.
- **Tiempo por etapa:** promedio de días de los periodos ya cerrados del historial (entre un cambio de estado y el siguiente), agrupados con las mismas etapas del embudo; sin periodos cerrados se muestra «—».
- **Pruebas:** `tests/Feature/DashboardTest.php`. No requiere cambios de BD.

## 60. Reporte Gerencial (Entrega 16d)

- **Página** «Reporte Gerencial» (`VistaGerente`; antes «Vista del Gerente», `ServicioGerente`), solo lectura, para los roles que ven todos los procesos (Consulta, Administrador, Jefe de Compras). Los demás reciben 403.
- **Contenido:** procesos que ya tienen orden de compra, una tarjeta por proceso: objeto de la contratación, número y fecha de la orden, proveedor, administrador de contrato, estado y total, con la tabla de items (CUM, descripción, cantidad, precio unitario, total).
- **Precio y total:** precio unitario de la oferta de la orden (`oferta_items`) y total = cantidad × precio; el total del proceso es la suma de sus items.
- **Cifras globales** (de lo filtrado): procesos, proveedores y monto total. **Filtros:** texto (objeto, código u orden), tipo, estado, proveedor y año de la orden.
- **Exportar a CSV:** una fila por item, separador `;` y codificación UTF-8 con BOM (Excel).
- **Paginación:** 10 tarjetas por página. Consultas directas (sin vista materializada); si el volumen lo exige, se revisa más adelante.
- **Pruebas:** `tests/Feature/DashboardTest.php`. No requiere cambios de BD.

## 61. Tarjetas por rol en el Escritorio (Entrega 16e)

- **Widget** `MisProcesosWidget`: tarjetas «Para actuar» (procesos que esperan una acción del rol, resaltadas si hay alguno) y «En seguimiento» (procesos que ya siguen su curso en otra área). Cada tarjeta enlaza a la lista de procesos con la pestaña del mismo nombre; el número coincide con la lista porque ambos usan `ServicioEscritorio::enEstados`.
- **Analista de Compras:** actuar → Por revisión (`EN_REVISION`), Para publicación (`PARA_PUBLICAR`), Publicados (`PUBLICADO`: ofertas y decisión), En designación de comisión (memorandos y remisión), Aprobados (`APROBADO`: check list y documentos complementarios), Generación del expediente (generar la orden de compra); seguimiento → En comisión técnica (`EN_COMISION`). Solo cuenta los procesos con asignación vigente.
- **Unidad Requirente:** actuar → Por corregir (`EN_CORRECCION` y `PARA_REVISION`, devueltos), Para legalizar o re-publicar (`PARA_LEGALIZAR`, `PARA_REPUBLICAR`, `PARA_REAPERTURA`), Para certificaciones (`PARA_CERTIFICACIONES`: la unidad carga las certificaciones); seguimiento → En revisión en Compras, Para publicación (`LEGALIZADO` y `PARA_PUBLICAR`), Publicados, En comisión. Solo cuenta los procesos que creó o en los que está asignada.
- **Contractual:** actuar → Por suscribir y legalizar (`GENERACION_ORDEN_COMPRA`); seguimiento → Por designar administrador, En administración de contrato, Finalizados (acta definitiva y terminado).
- **Jefe de Administradores de Contrato:** actuar → Por designar administrador (`ASIGNACION_ADMINISTRADOR`); seguimiento → Por suscribir y legalizar, En administración de contrato, Finalizados.
- **Administrador de Contrato:** actuar → En administración de contrato (registrar entregas, documentos y finalizar o terminar); seguimiento → Finalizados. Solo cuenta los procesos que tiene asignados; Contractual y el Jefe ven los de la fase contractual (`Proceso::ESTADOS_FASE_CONTRACTUAL`).
- Se definen en `ServicioEscritorio::TARJETAS` y `TARJETAS_POR_ROL`. Quien tiene varios roles ve la unión; si una tarjeta está en ambos grupos queda en «Para actuar». Los roles sin tarjetas (Consulta, etc.) no ven este widget ni pestañas en la lista.
- **Pruebas:** `tests/Feature/DashboardTest.php`. No requiere cambios de BD.

## 62. Reporte Gerencial: procesos en trámite (Entrega 16f)

- Selector **«Con orden de compra»** (anterior) y **«En trámite (sin orden de compra)»**.
- **En trámite:** procesos en curso (ni Inicio ni finalizados) sin orden de compra. Cada tarjeta: objeto, código, estado, días en el estado, analista, proveedor seleccionado (si ya hay oferta seleccionada) y tabla de ítems con CUM, descripción y cantidad. **Sin precios ni totales**: antes de la adjudicación no existen.
- Cifras: procesos en trámite y cuántos ya tienen proveedor seleccionado. Filtros: texto, tipo y estado (proveedor y año solo aplican a las órdenes). La exportación CSV tiene una fila por ítem con estado, días, analista y proveedor.
- Los procesos cerrados sin adjudicar (Cierre) quedan fuera por ahora.
- **Pruebas:** `tests/Feature/DashboardTest.php`. No requiere cambios de BD.

## 63. Documentos y PDF de prueba (Entrega 17a)

- **Comando** `php artisan prueba:documentos` (solo fuera de producción). Para cada proceso de la carga de prueba MED/BES (`observacion LIKE 'CARGA PRUEBA%'`) crea los documentos que corresponden a su estado, con un PDF por documento en el disco `documentos` (`procesos/{proceso}/documentos/{documento}/{uuid}.pdf`, con hash SHA-256 y tamaño reales). `--limpiar` elimina esos documentos, sus archivos y los PDF del disco.
- **Coherencia con la máquina de estados:** cada documento nace en BORRADOR y avanza por las transiciones de `transiciones_documento`, dejando `historial_estados_documento`, revisiones, aprobaciones y legalizaciones (los tipos con revisión: Informe de necesidad y Especificaciones técnicas; el resto pasa por «registrar sin revisión» y «registrar legalizado»).
- **Qué se carga por estado:** los procesos ya avanzados traen los documentos que exigieron las transiciones anteriores. El **primer** proceso de cada estado trae además los de la siguiente transición (listo para avanzar); los demás quedan incompletos para probar los mensajes de validación (p. ej. en «Para legalizar» uno de cada tres sin Distributivo).
- **Idempotente:** un proceso que ya tiene documentos se omite. No toca los procesos 1–4 de la base original.
- **Código:** `App\Support\CargaDocumentosPrueba` (sin dependencias de Laravel, recibe un PDO y la carpeta del disco), `App\Support\PdfSimple` (PDF mínimo sin librerías) y `App\Console\Commands\CargarDocumentosPrueba`. Pruebas: `tests/Unit/PdfSimpleTest.php`.
- **Limitaciones:** no crea documentos de ejecución (entregas, solicitudes de pago) (los memorandos de ronda se crean desde 17b, §64); las observaciones de «En corrección» no tienen correcciones registradas (se resuelven desde la interfaz). Para borrar la carga completa: primero `php artisan prueba:documentos --limpiar` y después `03b_limpiar_carga_abastecimiento.sql`.

## 64. Carga de prueba MED / BES en tres rondas (Entrega 17b)
- **Categoría:** hoja `MED` del Excel → `procesos.categoria_producto = 'MEDICAMENTO'`; hoja `BES` → `'BES'` (Dispositivos). Requiere haber aplicado `2026_12_09_16p_categoria_producto.sql`.
- **Reparto (≈33 % por ronda):** 69 procesos (47 MED, 22 BES). Ronda 1: 23 (16 MED + 7 BES); Ronda 2: 23 (15 + 8); Ronda 3: 23 (16 + 7). La carga crea la «Ronda 3» de 2026 si no existe.
- **Reglas por ronda:** Rondas 1 y 3 → todos los procesos están desde «Para publicar» en adelante (nunca en revisión, corrección u otros estados previos) y llevan el memorando de ronda. Ronda 2 → ninguno pasa de la fase Legalizados (Inicio, En revisión, En corrección, Para legalizar, Legalizado, Para revisión) y no tiene memorando.
- **Memorandos de ronda:** `php artisan prueba:documentos` registra, para los procesos desde «Para publicar», lo mismo que `ServicioRonda::registrarSolicitud`: solicitud de ronda (se reutiliza la existente de la ronda/tipo, p. ej. la de la Ronda 1; si no existe se crea `PRUEBA-RONDA3-M` con 48 h y 24 h y su PDF), `solicitud_ronda_procesos`, un documento `MEMORANDO_SOLICITUD_PUBLICACION` con PDF por proceso (transición `registrar_memorando_ronda`), `solicitudes_publicacion` remitida y su detalle. Suspende solo durante la carga el disparador que exige estado «Legalizado» al insertar en `solicitud_ronda_procesos`.
- **Limpieza:** `php artisan prueba:documentos --limpiar` quita también esas filas (y la solicitud `PRUEBA-…` si queda vacía); la solicitud original de la Ronda 1 se conserva con sus procesos. Luego `03b_limpiar_carga_abastecimiento.sql` borra los procesos.
- **Orden completo para cargar de nuevo:** (1) `prueba:documentos --limpiar`; (2) `03b_limpiar_carga_abastecimiento.sql`; (3) `03_carga_med_bes_tres_rondas.sql`; (4) `prueba:documentos`.

## Entrega 28a: segunda publicación condicionada a «sin ofertas»
- **Necesidad:** el memorando de solicitud puede decir «Una vez efectuada la primera publicación de la necesidad y de no haber recibido ofertas, se solicita realizar una segunda publicación, a fin de continuar con el proceso correspondiente». Si la primera publicación recibe al menos una oferta, el proceso pasa a comisión; solo si no recibe ninguna se hace la segunda.
- **Datos:** columna `solo_si_sin_ofertas boolean NOT NULL DEFAULT false` en `solicitud_publicacion_detalle` y `solicitud_ronda_detalle`, con `CHECK (numero_publicacion > 1 OR NOT solo_si_sin_ofertas)` (la 1.ª publicación nunca es condicionada).
- **Regla (BD):** `decision_ofertas_proceso` devuelve `remitir` si hay ≥ `minimo_proformas` ofertas; si faltan publicaciones y la **siguiente** es condicionada y ya hay ≥ 1 oferta, devuelve `remitir`; si no, `republicar`; agotadas las publicaciones, `remitir` con ≥ 1 oferta y `devolver` sin ofertas. Sin la condición todo funciona como antes.
- **Pantallas:** al registrar el memorando (por ronda o el de la unidad) aparece, desde la publicación 2, la casilla «solo si las publicaciones anteriores no reciben ofertas», **marcada por defecto**, con el texto del memorando. Se guarda por publicación; el resumen y el PDF «Publicación de Necesidad» lo indican.
- **Actualizar una base existente:** `database/sql/actualizaciones/2026_12_23_28a_segunda_publicacion_condicionada.sql` (idempotente). Las solicitudes ya registradas quedan sin condición.
- **Pruebas:** `02_pruebas_esquema.sql` (bloque del flujo de ofertas) y `tests/Feature/OfertasTest.php`.

## Entrega 29a: flujo parametrizado por tipo de proceso
- **Objetivo:** permitir que cada tipo de proceso (Abastecimiento Centralizado, Ínfima Cuantía, Catálogo Electrónico…) tenga su propio flujo, sin duplicar el de los demás. Esta entrega solo prepara la base; el flujo de ínfima cuantía va en la 29b.
- **Dato:** `transiciones_proceso.tipo_proceso_id` (nullable). **NULL = aplica a todos los tipos** (todas las transiciones actuales quedan así, por lo que Abastecimiento Centralizado no cambia). Con valor, solo aplica a los procesos de ese tipo y, para el mismo estado de origen y código, **prevalece** sobre la de tipo NULL. Para que un tipo no tenga una transición general, esta se asigna al tipo(s) que sí la usan (se hará en la 29b).
- **Unicidad:** `transiciones_proceso_uq` pasa a `(estado_origen, código, tipo_proceso)`.
- **Base de datos:** `aplicar_transicion_proceso` y `fn_hist_crear_proceso` filtran por el tipo del proceso; `aplicar_transicion_documento` busca la transición genérica «eliminar_documento» (tipo NULL).
- **Aplicación:** `TransicionProceso::scopeParaProceso` y `TransicionProceso::prevalecientes()`; los usan `ServicioProceso::transicionesDisponibles`, la autorización de publicación y los documentos obligatorios de la remisión (`ServicioLegalizacion::tiposAdicionalesPendientes`). Los requisitos documentales siguen siendo por transición, así que cada tipo puede exigir documentos distintos. En «Documentos obligatorios» el selector muestra el tipo cuando la transición es específica.
- **Actualizar una base existente:** `database/sql/actualizaciones/2026_12_23_29a_flujo_por_tipo_proceso.sql` (idempotente).
- **Pruebas:** `02_pruebas_esquema.sql` (bloque «Flujo parametrizado por tipo») y `tests/Feature/TransicionesProcesoTest.php`.

## Entrega 30a: Administrador de datos — Necesidad finalizada por publicación y distribuciones
- **Necesidad de Contratación Finalizada:** en la pestaña «Publicaciones» el Administrador de datos puede cargar (o reemplazar) por publicación el PDF de la Necesidad finalizada. Queda como documento legalizado, enlazado en `publicaciones.necesidad_finalizada_documento_id`, y por eso sale en la carpeta de cada publicación del .zip de las ofertas. Si se reemplaza, el documento anterior queda anulado. Requiere que el proceso haya llegado a «Publicado» y el permiso `publicaciones.editar`.
- **Distribuciones:** el Distributivo ya no se ofrece como documento suelto al Administrador de datos (así no quedaba la distribución por establecimiento). Se carga por ítem desde la pestaña «Distribución» (acción «Cargar distribución»): el Excel se valida completo, igual que al remitir, y genera la distribución. La pestaña la ve siempre que el proceso tenga ítems y muestra por ítem «Registrada» o «Sin distribución». Para un ítem que ya tiene distribución se usa «Reemplazar distribución».
- **Pruebas:** `tests/Feature/CargaDatosTest.php`.

## Entrega 30b: el Administrador de datos registra el memorando de la ronda
- **Qué cambia:** en la ronda, «Registrar memorando de la ronda» también lo tiene el Administrador de datos (permiso `rondas.registrar_memorando` para el rol `CARGA_DATOS`). Elige el tipo de proceso y marca, uno a uno (con búsqueda y «marcar todos»), los procesos de la ronda **en cualquier estado** que aún no tienen memorando; se registra el memorando (PDF, número, publicaciones con sus horas y la condición «solo si no hay ofertas») y cada proceso queda con su propia solicitud de publicación y su documento «Memorando de solicitud de publicación» (legalizado), igual que cuando lo registra el Jefe de Compras.
- **Sin mover el flujo:** el Administrador de datos no cambia el estado de ningún proceso (no se hace «Para publicar» aunque ya tenga analista) y no ve el aviso de procesos pendientes.
- **Datos:** `solicitudes_publicacion_ronda.carga_datos boolean` (verdadero cuando la registra el Administrador de datos); `archivo_ruta` y `archivo_nombre` pasan a ser opcionales solo si `carga_datos` (la carga inicial desde SQL registra el memorando de la ronda sin PDF). El trigger `fn_solicitud_ronda_proceso_validar` exige proceso «Legalizado» salvo en estas solicitudes.
- **Actualizar una base existente:** `database/sql/actualizaciones/2026_12_24_30b_datos_memorando_ronda.sql` (idempotente).
- **Pruebas:** `02_pruebas_esquema.sql` (bloque «Memorando de ronda del Administrador de datos») y `tests/Feature/RondasTest.php`.

## Entrega 29b: Ínfima Cuantía (estudio de mercado en lugar de comisión)
- **Tipo de proceso:** `INFIMA_CUANTIA` (prefijo `IC`; código `IC-AILEP-AAAA-NNN` con contador propio por año). Sigue el mismo flujo que Abastecimiento Centralizado (necesidad, memorando de ronda, publicaciones y ofertas, certificaciones, orden de compra, contractual y ejecución); copia los documentos fijos del tipo de Abastecimiento (el archivo lo carga el administrador).
- **Sin comisión:** tras registrar las ofertas, el analista asignado registra el Acta de recepción de proformas y pasa a **«En estudio de mercado»** (estado nuevo, orden 10 como «En comisión técnica»). Con transiciones propias del tipo (entrega 29a), que prevalecen sobre las genéricas del mismo código: `solicitar_designacion_comision` (Publicado → En estudio de mercado; exige Necesidad finalizada y Acta de proformas), `remitir_informe_seleccion` (→ Para certificaciones) y `remitir_informe_devolucion` (→ Para reapertura).
- **Estudio de mercado:** lo remite el analista asignado (permiso nuevo `procesos.remitir_estudio_mercado`, solo `COMPRAS_ANALISTA`) con tres PDF legalizados, en selección y en devolución: el memorando de remisión del informe (`MEMORANDO_REMISION_INFORME`), el estudio (`ESTUDIO_MERCADO_SELECCION` o, en devolución, `INFORME_RECOMENDACION_DEVOLUCION`) y la validación de firmas. Elige la oferta ganadora (el estudio de mercado que carga la unidad en Preparatoria sigue siendo el tipo `ESTUDIO_MERCADO`).
- **Ganadora:** `aplicar_transicion_oferta` acepta, en «En estudio de mercado», el permiso del analista para `seleccionar_ganadora` y `no_seleccionada`; el analista no recibe `ofertas.seleccionar` en general.
- **Actualizar una base existente:** `database/sql/actualizaciones/2026_12_28_29b_infima_cuantia.sql` (idempotente).
- **Pruebas:** `02_pruebas_esquema.sql` (bloque «Infima cuantia»), `tests/Feature/InfimaCuantiaTest.php`.

## Entrega 31a: Distributivo en dos documentos y Validación de firmas en PDF o Word (todos los tipos de proceso)
- **Distributivo:** al remitir los documentos legalizados la unidad carga dos cosas: el **Excel** (`DISTRIBUTIVO`, uno por ítem; genera la distribución por establecimiento) y el **PDF legalizado** (`DISTRIBUTIVO_LEGALIZADO`, nuevo tipo; admite varios archivos). El PDF es requisito de `remitir_legalizados`, `remitir_correccion` y `remitir_republicacion` y se guarda en la carpeta «03. Distributivo» del expediente. El Administrador de datos lo carga como cualquier documento (el Excel sigue cargándose desde la pestaña «Distribución»).
- **Validación de firmas:** `VALIDACION_FIRMAS_ELECTRONICAS` admite PDF, Word (.doc/.docx) y varios archivos. Los campos de documentos adicionales del formulario toman sus formatos del tipo de documento.
- **Actualizar una base existente:** `database/sql/actualizaciones/2026_12_28_31a_distributivo_pdf_y_firmas.sql` (idempotente). Los procesos que ya pasaron «Legalizado» no se ven afectados; los que estén en revisión o devueltos deberán cargar el PDF al remitir.
- **Pruebas:** `02_pruebas_esquema.sql` (bloque «Distributivo»), `LegalizacionTest` y `PublicacionTest`.

## Entrega 31b: asignar la unidad requirente a procesos existentes
- **Problema:** los procesos de la carga histórica los creó el Administrador de datos y no tienen unidad requirente asignada, así que ningún usuario de la unidad los ve (la unidad ve un proceso si lo creó o si tiene una asignación activa).
- **Permiso nuevo:** `procesos.asignar_unidad_requirente` (sin asignación) para `CARGA_DATOS` y `ADMIN`.
- **Acción «Asignar unidad requirente»:** masiva en la lista de procesos (selección múltiple) e individual en la vista del proceso. Se elige un usuario activo con rol `UNIDAD_REQUIRENTE`; un usuario puede tener varios procesos y un proceso puede tener más de una persona de la unidad. La opción «Reemplazar a la unidad ya asignada» cierra las asignaciones anteriores (quedan en el historial). Es todo o nada, no duplica y queda en la auditoría (`proceso.unidad_asignada`).
- **Servicio:** `ServicioAsignacionUnidad`. La asignación se crea con rol `UNIDAD_REQUIRENTE` y fase Preparatoria, igual que cuando la unidad crea el proceso.
- **Actualizar una base existente:** `database/sql/actualizaciones/2026_12_28_31b_asignar_unidad_requirente.sql` (idempotente).
- **Pendiente a futuro:** una carga por Excel con la unidad o el responsable de cada proceso (hoy no hay ese dato).
- **Pruebas:** `02_pruebas_esquema.sql` (bloque «31b») y `tests/Feature/AsignacionUnidadTest.php`.

## Entrega 31c: el tipo de procedimiento a la vista
- **Lista de procesos:** columna «Tipo de procedimiento» y filtro por tipo (Abastecimiento Centralizado, Ínfima Cuantía y los que se agreguen).
- **Lista de rondas:** columna «Procesos por tipo» (por ejemplo «Abastecimiento Centralizado: 69» y «Ínfima Cuantía: 1»), solo con los procesos que ve el usuario.
- **Vista del proceso:** el tipo aparece como etiqueta en la sección Proceso y, junto con la ronda, bajo el título de la página.
- **Ronda:** la sección del avance se llama «Avance por tipo de procedimiento».
- **Pruebas:** `tests/Feature/TipoProcedimientoVistasTest.php`.

## Entrega 31d: textos sin espacios en los extremos y ajuste de texto
- **Textos de formularios:** todos los `TextInput` y `Textarea` usan `trim()` (se configura una sola vez en `AppServiceProvider`). Se limpian espacios, tabulaciones y saltos de línea al inicio y al final, antes de validar (un texto solo con espacios no cumple «obligatorio»); lo que está dentro del texto se respeta. Los campos de clave usan `trim(false)`.
- **Red de seguridad:** al guardar cualquier modelo se limpian los extremos de sus textos (servicios, acciones, importaciones), excepto `password` y `remember_token`. Las importaciones de usuarios y de establecimientos ya limpiaban sus celdas.
- **Texto de «Remitir a estudio de mercado»:** sin la frase sobre la comisión.
- **No cubre:** inserciones directas con `DB::table` (p. ej. la auditoría) y la carga SQL histórica, que ya se genera limpia.
- **Pruebas:** `tests/Feature/TextosSinEspaciosTest.php`.

## Entrega 31f: documentos fijos de Ínfima Cuantía y texto del expediente
- **Expediente:** los documentos fijos se listan solo con su nombre (se quitó «(se completa con los datos del proceso)»).
- **Documentos fijos de Ínfima Cuantía:** el script 29b los creó sin archivo (`archivo_id` NULL = aún no cargado) y un documento fijo sin archivo no se descarga ni va en el expediente. `2026_12_28_31f_documentos_fijos_infima.sql` asigna a cada uno el archivo vigente del documento de igual código de Abastecimiento Centralizado y lo registra como versión 1. Solo toca los que no tienen archivo; es idempotente. Si luego se reemplaza desde «Documentos fijos», se crea una versión nueva y el de Abastecimiento no cambia.

## Entrega 31g: documentos fijos de Ínfima Cuantía (ajuste)
- Ínfima Cuantía deja de usar el «Anexo Vinculaciones» (queda inactivo: no va en el expediente ni se descarga) y su «Proyecto Orden de Compra» pasa a llamarse «Proyecto de Orden de Compra de Ínfima Cuantía». El archivo de ese documento (formato propio) se carga desde «Documentos fijos» eligiendo Ínfima Cuantía.
- `2026_12_29_31g_documentos_fijos_infima_ajuste.sql` (idempotente; también en `01`). Abastecimiento Centralizado no cambia.

## Entrega 32a: acceso por tablero, roles nuevos, botón «Todos», publicaciones y enlace al proceso
- **Quién ve cada tablero** (`ServicioAccesoTableros`; ya no depende de «ver todos los procesos»):

| Rol | Precontractual | Contractual | Compras Estratégicas | Gerente General |
|---|---|---|---|---|
| Administrador del sistema, Consulta | sí | sí | sí | sí |
| Compras - Jefe | sí | no | no | no |
| Jefe de Administradores de Contrato | no | sí | no | no |
| Compras Estratégicas (nuevo) | no | no | sí | no |
| Gerente General (nuevo) | no | no | no | sí |
| Administrador de datos y demás roles | no | no | no | no |

- **Roles nuevos** (`2026_12_30_32a_roles_tableros.sql`, también en `01`; idempotente): `COMPRAS_ESTRATEGICAS` (permisos de solo lectura como Consulta: ve Procesos y Rondas; entra en `Proceso::ROLES_VEN_TODOS`) y `GERENTE_GENERAL` (sin permisos sobre procesos ni rondas; en su tablero ve todos los ítems).
- **Botón «Todos»** (primero en Precontractual, Contractual y Compras Estratégicas): todos los procesos visibles para el usuario salvo los que siguen en Inicio, con o sin orden de compra. El botón por defecto sigue siendo «Con orden de compra».
- **Publicaciones:** cada proceso muestra su número de publicaciones (también en las exportaciones, como última columna o en las propias del Precontractual/Contractual).
- **Enlace «Ver proceso completo»:** abre la ficha del proceso para quien tiene `procesos.ver`. No cambia ningún permiso: la ficha sigue exigiendo `procesos.ver` y la visibilidad del proceso. El Tablero Gerente General no lleva enlace.
- **Alcance de la visibilidad:** el Jefe de Administradores de Contrato sigue viendo, en «Todos», los procesos que ya puede ver (fase contractual y los asignados); el Jefe de Compras, Consulta, Compras Estratégicas y Administrador del sistema ven todos.
- **Pruebas:** `tests/Feature/TablerosAccesoTest.php`; SQL en `02` (bloque «Entrega 32a»).

## Entrega 32b: rol «Carga de documentos (procesos asignados)»
- Rol `CARGA_DOCUMENTOS` (`2026_12_30_32b_carga_documentos_asignados.sql`, también en `01`; idempotente). Se **suma** al rol del analista (un usuario puede tener varios roles) y se quita cuando ya no se necesita.
- Hace lo mismo que el Administrador de datos (`CARGA_DATOS`): sube, versiona, legaliza y anula documentos en cualquier estado del proceso, y registra/corrige publicaciones, ofertas, designaciones, devoluciones, orden de compra y distributivo.
- **Alcance:** solo los procesos que el usuario tiene asignados (no está en `Proceso::ROLES_VEN_TODOS`; la visibilidad la sigue dando `Proceso::visiblesPara`).
- **Sin** Rondas (ni memorandos), Proveedores, Establecimientos, administración del sistema ni «Asignar unidad requirente».
- En el código, «es rol de carga» pasa a ser `User::esCargaDatos()` (cualquiera de `Proceso::ROLES_CARGA`); el módulo de Rondas sigue usando solo `CARGA_DATOS`.
- Pruebas: `tests/Feature/CargaDocumentosAsignadosTest.php`.

### Ajuste 32b: carga de varios documentos y distributivo (Excel) para los roles de carga
- En «Subir documento», los roles `CARGA_DATOS` y `CARGA_DOCUMENTOS` seleccionan o arrastran **varios archivos a la vez** (hasta 50) cuando el tipo admite varios documentos por proceso; se crea un documento por archivo y, si alguno falla, se informa cuál y por qué (los demás se guardan). Con un solo archivo se mantiene el título opcional.
- El tipo **Distributivo (Excel)** vuelve a ofrecerse a esos roles. No se guarda como documento suelto: cada Excel se asocia al ítem por su CUM, se valida todo (si un archivo no cuadra no se guarda ninguno) y se genera la distribución por establecimiento (`ServicioDistribucion::cargarVariosDatos`); el Excel queda como documento legalizado. La acción «Cargar distribución» de cada ítem sigue disponible.
- Las correcciones de datos y el distributivo comprueban que el proceso sea visible para el usuario: el rol `CARGA_DOCUMENTOS` solo actúa en sus procesos asignados.
