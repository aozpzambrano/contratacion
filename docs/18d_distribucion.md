# Entrega 18d — Distribución desde el distributivo

## Qué hace
Al **remitir documentos legalizados**, cada Excel (.xlsx) de DISTRIBUTIVO (uno por ítem/CUM) se analiza y, si es válido, se genera la distribución del ítem: establecimientos, cantidad requerida y entregas (parciales). Si el archivo tiene cualquier novedad **se rechaza completo** y se listan las novedades fila por fila; no se guarda nada y el proceso no avanza.

## Reglas
- Un solo CUM por archivo; el CUM debe pertenecer al proceso y no estar ya distribuido.
- UNICODIGO debe existir y estar activo en `establecimientos`; sin duplicados en el archivo.
- Suma de PARCIAL n = cantidad requerida de la fila; suma de filas = cantidad del ítem.
- Sin columnas de parcial (o «ENTREGA TOTAL») = una sola entrega igual a la cantidad.
- Se omiten filas de totales (sin CUM ni UNICODIGO) y filas con cantidad 0.
- DISTRIBUTIVO ya no se sube desde «Subir documento» ni admite versiones: solo vía remitir legalizados.
- La BD valida la consistencia con triggers diferidos (`distribuciones`, `distribucion_lineas`, `distribucion_parciales`).

## Dónde verlo
Pestaña **Distribución** del proceso: por ítem «Generada»/«Sin distribución», detalle y descarga en Excel.

## Pendiente / límites
- Los distributivos cargados antes de esta entrega no se importan retroactivamente.
- Los datos de `prueba:documentos` no generan distribución.
- Reemplazo de un distributivo ya cargado: hoy se rechaza (por definir).

## Comandos
```
git apply --check entrega18d_distribucion_distributivo.patch && git apply --index entrega18d_distribucion_distributivo.patch
docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_11_18d_distribucion.sql
docker compose exec app php artisan test
```

## Filas de totales
Una fila sin UNICODIGO se ignora (no es error) cuando contiene la palabra TOTAL/SUBTOTAL en cualquier celda o no tiene nombre de establecimiento, aunque repita el CUM o traiga sumas/fórmulas. Una fila con nombre de establecimiento y sin UNICODIGO sigue siendo error.
