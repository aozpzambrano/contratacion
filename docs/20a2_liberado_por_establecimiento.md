# Corrección 20a — «Liberado» por establecimiento

## Flujo de estados de cada entrega (ítem + establecimiento + parcial)
Por recibir → **En tránsito** (orden de distribución) → **Entregado** (fechas reales de entrega) → **Liberado** (acta de liberación).
«Con novedad» y «Rechazado» se mantienen (observación obligatoria). Los Excel de cada etapa llegan en entregas posteriores; mientras tanto el cambio se hace desde la pestaña «Estados de entrega» (útil también para correcciones).

## Qué cambia respecto a la 20a
- «Liberado» es un estado de la entrega, no una marca del ítem. Se elimina la acción «Registrar acta de liberación» por ítem y la tabla `liberaciones_item`.
- El estado del **ítem** se calcula: es «Liberado» (verde) solo cuando todas sus entregas lo están.
- «Acta de liberación» queda como un tipo de documento más (PDF de respaldo) que registra el Administrador de Contrato.
- Cada entrega guarda `lote`, `fecha_entrega`, `fecha_vencimiento_lote` y `fecha_entrega_real` (los llenarán los Excel).
- El historial de cambios puede guardar los datos anteriores y nuevos (`datos`).
- `ServicioEstadosEntrega::resumen()` y `textoResumen()` preparan el resumen del Tablero: «Entregas: 35 Liberados, 25 En tránsito, 30 Entregados. Total: 90», por entregas, unidades, establecimientos (por ítem) o ítems. La pestaña «Estados de entrega» ya lo muestra.

## Reglas acordadas para las cargas masivas (próximas entregas)
- Columnas fijas obligatorias en los tres Excel: CUM/CUDIM, DESCRIPCIÓN, MED/DM, UNICODIGO, ESTABLECIMIENTO, PROVINCIA, CANTON, PARROQUIA, NIVEL, TIPO_ENTIDAD, CANTIDAD REQUERIDA.
- CUM, UNICODIGO y CANTIDAD REQUERIDA deben coincidir exactamente con el distributivo (si no, se rechaza); las demás columnas descriptivas solo advierten.
- Filas que no correspondan a la etapa (otro estado, «por recibir», «pendiente», etc.) se saltan sin error con un aviso de pendientes; conservan su estado.
- El Excel actualiza los registros; el PDF legalizado queda solo como respaldo documental.
- Las fechas reales, con lote y vencimiento, reemplazan los datos anteriores (quedan en el historial).
- Varios parciales: una fila por parcial (a ajustar con los Excel reales).

## Base de datos
Ejecutar `database/sql/actualizaciones/2026_12_14_20a2_liberado_por_establecimiento.sql` (idempotente). Instalaciones nuevas: ya está en `01_esquema_contratacion.sql`.
