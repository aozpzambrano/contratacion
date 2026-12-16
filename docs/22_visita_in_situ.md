# Entrega 22 — Visita in situ por establecimiento

- Tabla `visitas_in_situ` (una por proceso y establecimiento; `UNIQUE (proceso_id, establecimiento_id)`): fecha (obligatoria; **puede ser futura**, porque la visita se programa) y observación (opcional, máx. 2000).
- La registra el **Administrador de Contrato asignado** (proceso en Administración de Contrato y con distribución cargada).
- Dos vías, **sin botones nuevos de cabecera**:
  1. Excel de la **orden de distribución**: la plantilla y la carga traen dos columnas más, `FECHA VISITA IN SITU` y `OBSERVACION VISITA IN SITU` (la plantilla las prellena con lo ya registrado). La visita es por establecimiento: todas las filas del mismo establecimiento deben traer los mismos datos; observación sin fecha es error. Un archivo que solo trae visitas (sin lote ni fechas de la orden) registra las visitas, no cambia estados y no exige el PDF.
  2. Pestaña «Estados de entrega»: acción por fila «Visita in situ» (aplica a todo el establecimiento; permite corregir).
- Cada registro/corrección queda en `auditoria` (`ejecucion.visita_in_situ_registrada` / `_corregida`).
- Se ve en la pestaña (columna, descripción del grupo y resumen) y en el reporte Excel de entregas (hoja Entregas: fecha y observación; hoja Resumen: visitados / pendientes).
- Actualización SQL: `database/sql/actualizaciones/2026_12_16_22_visitas_in_situ.sql` (idempotente).
