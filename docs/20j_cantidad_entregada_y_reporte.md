# Entrega 20j — Cantidad entregada y reporte de entregas

- Columna `distribucion_parciales.cantidad_entregada` (puede superar la programada del parcial, p. ej. si se entregó todo el establecimiento de una vez; entre todos los parciales del establecimiento no puede superar su cantidad requerida). Un disparador la llena con la cantidad programada al pasar a «Entregado»/«Liberado», la limpia al volver a «Por recibir», «En tránsito» o «Rechazado» y la conserva en «Con novedad». Las entregas ya entregadas se rellenan con el SQL.
- Acción por fila **Cantidad entregada** (Administrador asignado): cantidad entre 0 y lo que queda por entregar al establecimiento, observación obligatoria, queda en el historial.
- Columna «Cant. entregada» en Estados de entrega.
- **Descargar reporte (Excel)** en Estados de entrega: hojas Resumen, Por ítem y Entregas con entregas planificadas, confirmadas (ya no «Por recibir»), realizadas (Entregado/Liberado), cantidades y unicódigo del establecimiento.

SQL: `2026_12_15_20j_cantidad_entregada.sql`. Sin verificar: acciones de Filament y la descarga.
