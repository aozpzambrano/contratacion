# Entrega 18b: catálogo de establecimientos

## Qué es
Catálogo de los establecimientos de salud que reciben las entregas (destinos de la distribución de cada distributivo).
Es la base para la entrega 18c (carga del distributivo desde Excel) y para la matriz de seguimiento de la administración del contrato.

## Tabla `establecimientos`
| Columna | Detalle |
|---|---|
| `id` | llave primaria |
| `codigo` | UNICODIGO: código ya mapeado en la otra unidad. **Único, no es la llave primaria.** Solo letras, números y guion |
| `entidad` | nombre del establecimiento |
| `nivel` | 1, 2 o 3 (entero positivo) |
| `tipologia`, `provincia`, `canton`, `parroquia` | texto |
| `activo` | los establecimientos no se eliminan: se desactivan |

## Quién puede qué
- **Administrador**: ver, crear, editar, desactivar e importar (permisos `establecimientos.ver/crear/editar`).
- **Jefe de Compras, Analista de Compras, Unidad Requirente y Consulta**: solo consultan (`establecimientos.ver`). Se pueden cambiar desde Roles y permisos.
- Cada alta, corrección e importación queda en `auditoria`.

## Carga y actualización
- Menú **Contratación → Establecimientos → Importar listado** (solo Administrador): acepta .xlsx, .csv o .tsv con las columnas
  UNICODIGO, ENTIDAD, PROVINCIA, CANTÓN, PARROQUIA, NIVEL y TIPOLOGIA (también acepta ESTABLECIMIENTO y +TIPO_ENTIDAD, como el distributivo).
- Si el código existe se actualizan sus datos; si no, se crea. Los que no vienen en el archivo no se modifican ni se desactivan, y `activo` no cambia.
- **Todo o nada**: si alguna fila tiene errores (campo vacío, nivel no numérico, código repetido en el archivo) no se importa nada y se muestran las filas con problemas.
- Un código numérico de Excel (101) se completa a 6 dígitos (000101).
- Carga inicial por consola: `docker compose exec app php artisan establecimientos:importar` (usa `database/datos/establecimientos_iniciales.tsv`, 2.106 establecimientos). Con otra ruta: `... establecimientos:importar /ruta/archivo.xlsx`.

## Nota
- El listado inicial trae 2.106 establecimientos. Se eliminó del listado una fila duplicada con el código erróneo `0001008`; el código correcto del Hospital General San Vicente de Paúl (Imbabura) es `001008`.
