# Entrega 20i2 — Datos del cierre, tarjeta del analista y agrupaciones

- **Registrar documento de la gestión:** sin campo de título (el título es el nombre del archivo).
- **Cerrar en el sistema SOCE** (Administrador) registra: número y fecha del Acta Entrega Recepción Final; Solicitud de Pago / Envío de expediente (Sí/No); si es Sí, fecha y número de memorando. Tabla nueva `cierres_contrato` (una fila por proceso). El analista ve el resumen al confirmar el cierre.
- **Habilitación del cierre:** el botón aparece cuando el proceso está en Administración de Contrato y el administrador asignado ya registró el plan de entregas (la opción «Modificar entregas»); al pulsarlo se exige además al menos un documento cargado en «Registrar documento de la gestión». Sin eso se rechaza con un mensaje y no se guarda nada.
- **Escritorio del analista:** tarjeta «Pendientes de cierre en SOCE» (procesos asignados a él en ese estado). El Jefe de Compras debe asignarle el proceso («Asignar analista»).
- **Estados de entrega:** agrupar por Establecimiento, Estado o Parcial; se oculta la dirección ascendente/descendente.

SQL: `database/sql/actualizaciones/2026_12_15_20i2_datos_cierre.sql`.
Sin verificar: opciones `groupingDirectionSettingHidden()` y agrupación de Filament en tu versión.
