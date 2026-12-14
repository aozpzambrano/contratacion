# Entrega 19a — Reemplazo del distributivo y ubicación del establecimiento

## Reemplazo del distributivo
- Quién: el **Analista de compras del proceso** (el último analista asignado, aunque su asignación ya se haya cerrado al cambiar de etapa; permiso `distribucion.reemplazar`).
- Cuándo: mientras el proceso no esté en un estado final y el ítem ya tenga distribución cargada.
  (Cuando el Administrador de Contrato empiece a registrar lotes y estados de entrega, el reemplazo se bloqueará.)
- Dónde: pestaña **Distribución** del proceso → «Reemplazar distribución» en la fila del ítem.
- Cómo: se sube el Excel (.xlsx) corregido del ítem y se registra una **novedad obligatoria** (mínimo 10 caracteres).
  El archivo se valida completo como en la carga inicial (mismas reglas); si algo no cuadra no cambia nada.
  El archivo debe ser del CUM del ítem.
- Resultado: la distribución anterior se sustituye por la nueva. El documento anterior se conserva y el nuevo se titula
  «Distributivo CUM (reemplazo n)». Queda el registro en `distribucion_reemplazos` (novedad, usuario, fecha, documentos,
  totales antes/después; tabla inmutable) y en `auditoria` (`distribucion.reemplazada`). El historial se ve en el detalle de la distribución.

## Ubicación del establecimiento
- Columna `establecimientos.ubicacion` (texto, hasta 500 caracteres, opcional).
- Se edita en el panel de Establecimientos (campo «Ubicación»), se muestra en la tabla, en el detalle de la distribución y en el Excel exportado.
- La importación acepta la columna opcional `UBICACION` (o `DIRECCION`): si el archivo no la trae, o la celda está vacía, **no** se borra la ubicación existente.

## Base de datos
Para bases existentes: `database/sql/actualizaciones/2026_12_14_19a_reemplazo_distributivo.sql` (idempotente).
Instalaciones nuevas: ya está en `01_esquema_contratacion.sql`.
