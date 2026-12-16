# Entrega 21 — Rol «Administrador de datos» (CARGA_DATOS)

Rol para la carga inicial de los procesos reales y sus correcciones posteriores. El usuario se crea desde la pantalla de usuarios.

## Qué puede hacer
- Ver todos los procesos (como Consulta y Jefe de Compras), sin estar asignado.
- Editar los datos del proceso en cualquier estado (las demás personas solo en Inicio / En corrección).
- Subir documentos, agregar versiones y eliminarlos en cualquier estado del proceso, incluso finalizado
  (se puede eliminar solo lo que la base permite anular: borrador, pendiente de revisión, con observaciones, en corrección, revisado y aprobado).
- Registrar documentos de la gestión del contrato sin plan de entregas ni asignación; gestionar estados de entrega y reemplazar el distributivo.
- Registrar ofertas, publicaciones, designaciones, devoluciones y órdenes de compra; crear/editar proveedores y establecimientos; ver y exportar reportes.

## Qué NO puede hacer
- Ejecutar botones del flujo (no tiene permisos de transición): el estado de un proceso cambia solo por el flujo o por la importación.
- Gestionar usuarios, roles, catálogos, flujos, parámetros ni auditoría; asignar responsables.

## Instalación
- Base nueva: ya viene en `01_esquema_contratacion.sql`.
- Base existente: `database/sql/actualizaciones/2026_12_16_21_rol_carga_datos.sql` (idempotente).

## Entrega 21b — dónde carga y corrige cada cosa
- **Documentos:** pestaña «Documentos» → «Subir documento» (también en Inicio). Ofrece todos los tipos activos en cualquier estado/fase. Un tipo que admite un solo
  documento y ya está cargado no se ofrece: se agrega una versión con «Nueva versión» (la base exige un documento vigente por tipo).
- **Publicaciones:** pestaña «Publicaciones» → «Registrar publicación» / «Editar» (necesidad, link, fechas, observación).
- **Ofertas:** pestaña «Ofertas» → «Registrar oferta» / «Editar» (publicación, RUC, razón social, fecha de entrega, observación y precio por ítem).
  No incluye los archivos de la oferta del proveedor: se cargan como documentos del proceso.
- **Rondas:** menú Rondas → crear y editar (permisos `rondas.crear` y `rondas.editar`).
- **Proceso e ítems:** botón «Editar». **Gestión del contrato:** «Registrar documento de la gestión».
- Cada cambio de publicaciones y ofertas queda en la auditoría (`datos.publicacion_*`, `datos.oferta_*`).
- SQL para bases existentes: `database/sql/actualizaciones/2026_12_16_21b_carga_datos_rondas.sql`.

## Entrega 21c — límite por estado y sin botones del flujo
- **Nada más allá del estado actual.** Documentos, publicaciones, ofertas, designaciones y orden de compra solo se registran/editan si el proceso ya llegó a ese estado:
  - Publicaciones y ofertas: desde «Publicado». Designaciones: desde «En designación de comisión». Orden de compra: desde «Suscripción y legalización de la orden de compra».
  - Tipos de documento: cada tipo hereda el estado de su etapa (`ServicioCorreccionDatos::MINIMO_POR_ETAPA`), con excepciones por tipo (`MINIMO_POR_TIPO`).
    Ej.: el Acta de Entrega Recepción Definitiva solo se ofrece desde «Administración de Contrato»; la Proforma, desde «Publicado».
  - Los procesos en «Para reapertura», «Para re-publicar» y «Cierre» cuentan como «Publicado».
  - Las pestañas Publicaciones, Ofertas, Designaciones y Orden de compra solo aparecen cuando el proceso ya llegó a ese estado.
- **Sin botones del flujo.** Se le quitaron `publicaciones.registrar` (Republicar), `ordenes_compra.registrar` (Generar orden de compra), `ofertas.registrar`,
  `ejecucion.registrar` («Registrar documento de la gestión») y `entregas.registrar`. Los documentos de la gestión los sube desde «Subir documento».
  Nuevo permiso `ordenes_compra.editar`.
- **Ofertas:** al registrar o editar una oferta se pueden agregar sus archivos (PDF, Word, Excel o ZIP).
- **Designaciones y Orden de compra** (datos de la orden, abogado, grupo, compromiso presupuestario, multas, suspensión y trámite de pago): pestañas nuevas.
- SQL para bases existentes: `database/sql/actualizaciones/2026_12_16_21c_carga_datos_sin_flujo.sql`.
