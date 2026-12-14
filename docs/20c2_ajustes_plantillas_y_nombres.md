# Ajustes 20b/20c — botones únicos, parciales con cantidad y nombre de la categoría

## Un solo botón de plantilla y uno de carga
En la pestaña «Estados de entrega»: **Descargar plantilla** y **Cargar archivo**. En cada uno se elige la etapa (Orden de distribución: Por recibir → En tránsito; Fechas reales de entrega: En tránsito → Entregado). El formulario explica qué hace la etapa elegida; el PDF solo es obligatorio en la orden de distribución.

## Parciales con su cantidad
La plantilla trae, por cada entrega: PARCIAL («PARCIAL 1», «PARCIAL 2»…) y **CANTIDAD DEL PARCIAL**, además de la cantidad requerida del establecimiento.
En la carga, cada fila puede referirse a:
- **Un parcial:** columna PARCIAL con «PARCIAL 1», «2»… (una fila por parcial, cada una con su lote y fechas).
- **La entrega total:** columna PARCIAL con «TOTAL» (o «ENTREGA TOTAL»): el mismo lote y fechas se aplican a todos los parciales del establecimiento. Si el archivo no trae la columna PARCIAL, todas las filas se toman como entrega total.
- Una celda PARCIAL vacía en un establecimiento con varios parciales se rechaza (para evitar errores): use TOTAL o el número.
- CANTIDAD DEL PARCIAL es opcional al cargar; si viene, debe coincidir con el distributivo (en una fila TOTAL, con la cantidad requerida del establecimiento).
- Una fila TOTAL y una fila de parcial del mismo establecimiento no pueden convivir (se reportan como repetidas).

## Nombre de la categoría del proceso
El campo se llama **«Medicamentos y Dispositivos (BES)»** en el formulario, el filtro del listado, la ficha del proceso y los tableros. Sus opciones son «Medicamentos» y «Dispositivos (BES)» en todas partes (antes el desplegable decía «Bienes estratégicos de salud (Dispositivos)»).

Sin cambios en la base de datos.
