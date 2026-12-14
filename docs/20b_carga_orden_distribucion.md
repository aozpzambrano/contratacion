# Entrega 20b — Carga masiva de la orden de distribución

Pestaña «Estados de entrega» del proceso (solo el Administrador de Contrato asignado, con las entregas del contrato ya registradas):

- **Descargar plantilla de la orden:** Excel con las columnas fijas y una fila por entrega (ítem + establecimiento + parcial) que está «Por recibir», con LOTE, FECHA DE ENTREGA y FECHA DE VENCIMIENTO DEL LOTE en blanco.
- **Cargar orden de distribución:** Excel (.xlsx) + PDF de la orden legalizada.
  - El Excel actualiza lote, fecha de entrega y fecha de vencimiento del lote y deja las entregas **En tránsito**.
  - El PDF queda como respaldo en el expediente (tipo «Orden de distribución»). El Excel no se guarda como documento: se registra en auditoría el nombre del archivo, el documento PDF y los totales.
  - Cada fila actualizada queda en el historial con los datos anteriores y nuevos y la referencia al PDF.

## Reglas
- Columnas obligatorias: CUM/CUDIM, DESCRIPCIÓN, MED/DM, UNICODIGO, ESTABLECIMIENTO, PROVINCIA, CANTON, PARROQUIA, NIVEL, TIPO_ENTIDAD, CANTIDAD REQUERIDA, LOTE, FECHA DE ENTREGA y FECHA DE VENCIMIENTO DEL LOTE. PARCIAL se exige solo si el establecimiento tiene más de una entrega para el ítem (una fila por parcial).
- El encabezado puede estar en las primeras 15 filas; se ignoran filas de totales.
- **Se rechaza todo el archivo** (con la lista de filas) si: el CUM/UNICODIGO no está en el distributivo del proceso; la CANTIDAD REQUERIDA no coincide exactamente; el parcial no existe o se repite; una fecha no es válida (dd/mm/aaaa, aaaa-mm-dd, dd-mm-aaaa o fecha de Excel); el lote supera 100 caracteres; la fecha de vencimiento no es posterior a la de entrega; una fila trae solo parte de los datos.
- **Se advierte, sin rechazar:** diferencias en DESCRIPCIÓN, ESTABLECIMIENTO, PROVINCIA, CANTON, PARROQUIA, NIVEL o TIPO_ENTIDAD frente al distributivo/catálogo (MED/DM no se compara).
- **Se saltan sin error** (conservan su estado, con aviso): filas sin lote ni fechas, y filas cuya entrega no está «Por recibir». Se avisa cuántas entregas siguen «Por recibir» (otros establecimientos pendientes).
- Si ninguna fila se puede actualizar, se rechaza el archivo.

## Pendiente
Cargas de fechas reales de entrega (En tránsito → Entregado) y de liberación (Entregado → Liberado). Se ajustarán las columnas cuando existan los Excel reales.

No hay cambios en la base de datos.
