# Entrega 20a — Estados de entrega y Acta de liberación

## Qué cambia
- **Estado por entrega** (establecimiento + parcial): Por recibir, En tránsito, Entregado, Con novedad, Rechazado.
  Todas nacen «Por recibir». «Con novedad» y «Rechazado» exigen observación (mín. 5 caracteres). Se puede pasar de cualquier estado a otro distinto.
- **Pestaña «Estados de entrega»** del proceso: filtros por ítem, parcial y estado; el Administrador de Contrato asignado selecciona entregas y usa «Cambiar estado» (todo o nada). Cada cambio queda en un historial inmutable (quién, cuándo, de qué estado a cuál, observación) y en auditoría.
- **Acta de liberación**: acción por ítem en la pestaña «Distribución». Registra el PDF en el expediente y el ítem completo pasa a «Liberado» (un acta por ítem). «Liberado» no es un estado de la entrega.
- **Nuevos documentos** que registra el Administrador de Contrato (PDF): Informe de recepción técnica, Acta de recepción en centro logístico, Acta de recepción en origen, Acta de regularización, Acta parcial definitiva, Orden de distribución, Propuesta de entrega, Documento sanitario de lote, Factura, Informe de administración.
- Si alguna entrega de un ítem ya tuvo un cambio de estado, **no se puede reemplazar** su distributivo.
- Pestaña «Distribución»: columnas «Avance de entregas» y «Liberación».

## Base de datos
Ejecutar `database/sql/actualizaciones/2026_12_14_20a_estados_entrega.sql` (idempotente). Instalaciones nuevas: ya está en `01_esquema_contratacion.sql`.
Tabla nueva: `distribucion_estados_historial` (inmutable). `distribucion_parciales` gana `proceso_id`, `estado`, `estado_actualizado_at`.

## Pendiente (próximas entregas)
20b guías de remisión y actas de entrega-recepción por establecimiento (estados automáticos En tránsito / Entregado), 20c importación del cronograma de distribución (lote, fechas, novedad), destino «Bodegas AILEP».
