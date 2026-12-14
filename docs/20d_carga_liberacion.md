# Entrega 20d — Carga de liberación (Entregado → Liberado)

Misma pantalla y mismo botón «Cargar archivo» / «Descargar plantilla» (pestaña «Estados de entrega», solo el Administrador de Contrato asignado); se elige la etapa **Acta de liberación (Entregado → Liberado)**.

## Qué hace
- Las entregas listadas en el Excel pasan de «Entregado» a **Liberado**. No cambia lote, fechas, cantidades ni establecimientos.
- El acta de liberación en **PDF es obligatoria**; se pueden adjuntar **varias** (hasta 20). Cada una queda en el expediente como «Acta de liberación» y los ids quedan en el historial de cada entrega.
- Un ítem se muestra «Liberado» (verde) cuando todas sus entregas están liberadas.

## Plantilla
Columnas fijas + PARCIAL + CANTIDAD DEL PARCIAL + **ESTADO** (con «Entregado»). Una fila por entrega «Entregado».

## Reglas
- Si el Excel trae la columna ESTADO, solo se liberan las filas que digan «Liberado»; las demás (en blanco o con otro valor) conservan su estado y se avisa.
- Si el Excel no trae la columna ESTADO, se liberan todas las entregas listadas.
- Las entregas que no estén «Entregado» se saltan sin error.
- Mismas validaciones de la 20b (CUM, UNICODIGO y cantidad exactos, parcial/TOTAL, todo o nada).

## Supuestos a confirmar
1. No se piden datos propios del acta (número, fecha): el Excel de liberación solo identifica las entregas.
2. La columna ESTADO funciona como se describe arriba.

Sin cambios en la base de datos.
