# Entrega 24c — Lo que sube el Administrador de datos queda legalizado + reposición de PDF en blanco

## Legalizado automático
- Todo documento nuevo, o versión nueva, que sube el rol «Administrador de datos» (CARGA_DATOS) pasa a **LEGALIZADO** y su archivo se registra como el PDF legalizado de esa versión. «Descargar legalizado» y «Generar Expediente» usan ese archivo.
- BD: permiso `documentos.legalizar_datos` (solo CARGA_DATOS), transiciones `legalizar_datos` (cualquier estado vivo → LEGALIZADO) y `anular_datos` (LEGALIZADO → ANULADO, con motivo). El Administrador de datos puede anular los documentos legalizados que cargó.
- El SQL de actualización regulariza los documentos que ese rol ya había cargado.

## PDF en blanco (solo pruebas)
`docker compose exec app php artisan prueba:reponer-archivos` crea un PDF en blanco para cada archivo registrado en la base que no exista en el disco (por ejemplo, tras clonar el proyecto en otro equipo), con el nombre del proceso y del documento; también repone los memorandos de ronda. `--simular` solo cuenta. No actúa en producción. Los archivos que no son PDF (Excel de distributivo, fijos) deben cargarse de nuevo (los fijos, con el seeder).
