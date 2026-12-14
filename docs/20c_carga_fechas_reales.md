# Entrega 20c — Carga masiva de fechas reales de entrega

Misma pantalla y mismo motor de la 20b (pestaña «Estados de entrega», solo el Administrador de Contrato asignado):

- **Descargar plantilla de fechas reales:** una fila por entrega «En tránsito», con el lote y el vencimiento ya registrados como punto de partida y FECHA REAL DE ENTREGA en blanco.
- **Cargar fechas reales de entrega:** Excel (.xlsx); el PDF de respaldo es **opcional** (si se adjunta, queda en el expediente como «Documento de entrega»).

## Qué hace
- Entregas «En tránsito» → **Entregado**.
- Guarda `fecha_entrega_real` y **reemplaza** el lote y la fecha de vencimiento del lote. La fecha de entrega programada de la orden no se toca. Los valores anteriores quedan en el historial de cada entrega.

## Reglas (las mismas de la 20b)
- Columnas fijas obligatorias + LOTE, FECHA REAL DE ENTREGA y FECHA DE VENCIMIENTO DEL LOTE (PARCIAL si el establecimiento tiene varias entregas).
- Se rechaza todo el archivo si el CUM/UNICODIGO no está en el distributivo, la cantidad no coincide exactamente, el parcial no existe o se repite, hay fechas inválidas o filas incompletas, o el vencimiento no es posterior a la fecha real.
- Solo advierten las diferencias en las columnas descriptivas.
- Se saltan, conservando su estado: filas sin datos y entregas que no están «En tránsito» (p. ej. «Por recibir» o ya «Entregado»). Se avisa cuántas siguen «En tránsito».

## Decisión pendiente de confirmar
El PDF de respaldo es opcional porque no se definió un documento obligatorio para esta etapa. Si debe ser obligatorio (p. ej. guía de remisión o acta de entrega), se cambia con una línea.

Sin cambios en la base de datos.
