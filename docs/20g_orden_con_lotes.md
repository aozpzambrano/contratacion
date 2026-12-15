# Entrega 20g — Orden de distribución con el formato real

El Excel de la orden se sube **tal como lo preparan** (ejemplo: «CARBOPLATINO_DISTRIBUTIVO.xlsx»); no hay que cambiar sus columnas.

## Qué entiende
- **Parcial:** sin columna PARCIAL, la columna «CANTIDAD A ENTREGAR (UNIDADES)» identifica el parcial del establecimiento cuya cantidad coincide (si dos filas traen la misma cantidad, toman un parcial distinto cada vez, empezando por los «Por recibir»). Si ningún parcial tiene esa cantidad se rechaza el archivo y el mensaje lista los parciales que sí existen. **Para entregar 1.200 de 2.473, primero la distribución debe tener un parcial de 1.200.** Con columna PARCIAL se sigue usando como antes.
- **Varios lotes en una celda** (uno por línea): Lote, FECHA ELABORACION y FECHA EXPIRACIÓN deben traer la misma cantidad de valores. Cada lote queda en la tabla `distribucion_parcial_lotes` con sus fechas; en la entrega se guarda el resumen (lotes unidos con « / » y el vencimiento más próximo).
- **Fechas** como texto (`1/4/2026`, `31/3/2028`), número de serie de Excel o fecha. **Hora de entrega** como hora o texto (`11:00`, `14.00`).
- **Opcionales, solo si la columna trae dato:** bultos/cajas, valor unitario, valor total, fecha de despacho y hora de entrega.
- La fila «TOTAL» se ignora.

## Reglas que se mantienen
Todo o nada; CUM, UNICODIGO y CANTIDAD REQUERIDA exactos; columnas descriptivas solo advierten; el vencimiento debe ser posterior a la fecha de entrega y la elaboración anterior al vencimiento de cada lote; solo se actualizan entregas «Por recibir».

## Análisis de los archivos de ejemplo (carboplatino L01XA02LPR219V9)
- Los establecimientos 001781 y 000912 existen en el catálogo (el nombre del 000912 difiere: solo advertencia).
- El ítem debe existir en un proceso en «Administración de contrato» con su distributivo (2.473 y 1.355 = 3.828).
- Las cantidades a entregar (1.200 y 800) requieren parciales de ese tamaño.

## Base de datos
`2026_12_15_20g_orden_con_lotes.sql`: columnas `bultos`, `valor_unitario`, `valor_total`, `fecha_despacho`, `hora_entrega` en `distribucion_parciales` y la tabla `distribucion_parcial_lotes` (migra los lotes ya cargados). Idempotente.
