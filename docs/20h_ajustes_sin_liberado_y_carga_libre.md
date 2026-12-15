# Entrega 20h — Sin «Liberado» por ahora, carga libre de documentos y paginación

## Archivo de distribución del usuario
La carga de la orden de distribución reconoce ahora los encabezados `CUM`, `ENTIDAD` (= establecimiento) y `TIPOLOGÍA` (= tipo de entidad); `MED/DM` deja de ser obligatoria (informativa). Las columnas `PARCIAL 1`, `PARCIAL 2`, `UBICACIÓN`, `MODELO...` y `OBSERVACIONES` se ignoran. La «CANTIDAD A ENTREGAR» debe coincidir con la cantidad de un parcial existente del establecimiento.

## «Liberado» oculto
`config/entregas.php` → `liberacion_habilitada` (variable `ENTREGAS_LIBERACION_HABILITADA`, por defecto falsa). Con ella desactivada se ocultan: la carga del acta (etapa «Acta de entrega-recepción en establecimiento»), la acción masiva «Liberado», el estado en filtros y resúmenes y la columna «Estado del ítem». El código y los datos se conservan. Para activarlo: `ENTREGAS_LIBERACION_HABILITADA=true` en `.env` y `php artisan config:clear`.

## Registrar documento de la gestión
Ya no pide tipo: se cargan libremente uno o varios PDF; cada uno queda como «Otros documentos de la gestión del contrato» con el nombre del archivo como título (o el título que se escriba). Sigue exigiendo el plan de entregas y ser el Administrador asignado.

## Paginación
`AppServiceProvider` fija en todas las tablas la paginación completa (`PaginationMode::Default`) con selector 10/25/50/100.
