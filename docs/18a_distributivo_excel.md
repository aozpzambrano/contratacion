# Entrega 18a: el Distributivo solo admite Excel (.xlsx)

## Regla
- El tipo de documento `DISTRIBUTIVO` admite únicamente **.xlsx** (`tipos_documento.extensiones_permitidas = 'xlsx'`); no se aceptan .xls, PDF, Word ni otros.
- Se carga **un archivo Excel por ítem (CUM)**; el campo admite varios archivos.
- Lo cargan la Unidad Requirente en *Remitir documentos legalizados* (también en Para Re-publicar) y, mientras el proceso lo permita, desde *Documentos*.
- Lo valida la base de datos y el servidor (`ServicioDocumento::validarArchivo`): un PDF, Word u otro formato se rechaza con
  «Tipo de archivo no permitido. Formatos aceptados: XLSX.». El selector de archivos del formulario también se limita a Excel.
- Los distributivos ya cargados (PDF o Word) no se tocan; la regla rige para los nuevos.

## Formato esperado (se importará en la entrega 18c)
CUM/CUDIM, DESCRIPCIÓN, MED/DM, UNICODIGO, ESTABLECIMIENTO, PROVINCIA, CANTON, PARROQUIA, NIVEL, +TIPO_ENTIDAD, CANTIDAD REQUERIDA,
PARCIAL 1, PARCIAL 2, MODELO DE COMPRA, MODELO LOGÍSTICO, OBSERVACIONES (CPL). Los distributivos de entrega total traen una sola columna de entrega.

## Datos de prueba
`php artisan prueba:documentos` genera ahora el Distributivo como Excel (tres establecimientos por ítem, con PARCIAL 1 + PARCIAL 2 = cantidad).
Para reemplazar los PDF de prueba ya cargados: `prueba:documentos --limpiar` y luego `prueba:documentos`.
