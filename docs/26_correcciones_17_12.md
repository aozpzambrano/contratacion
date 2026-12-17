# Correcciones del 17/12

1. **Crear proceso**: el combo «Ronda» es de selección simple (sin buscador), igual que «Tipo de proceso» y «Medicamentos y Dispositivos».
2. **Asignar analista**: cada analista muestra su carga agrupada: En revisión (En revisión + En corrección), Para publicar (Para revisión + Para publicar) y Comisión (En designación de comisión + En comisión técnica). El modal explica qué estados entran en cada grupo. Los grupos se definen en `ServicioProceso::GRUPOS_CARGA`.
3. **Menú**: «Rondas» y «Establecimientos» no aparecen para la Unidad Requirente (conserva sus permisos de lectura para elegir la ronda al crear el proceso).
4. **Distribución**: la pestaña del proceso aparece solo cuando ya se cargó el distributivo (Excel) de algún ítem.

Sin cambios de base de datos.

## Segunda tanda (17/12)
- **Código CPC** obligatorio al crear/editar el proceso (formulario; la columna sigue admitiendo nulos para los procesos ya existentes).
- **Asignar analista**: se retiró el texto de ayuda bajo el combo (la carga agrupada se mantiene en cada opción).
- **Rondas y Establecimientos**: la Unidad Requirente ya no entra a los módulos ni por la dirección (403). Conserva el permiso de lectura para elegir la ronda al crear el proceso.
- **Documentos**: se quitó la columna «Actualizado».
- **Nueva versión / Subir documento**: «Qué cambió en esta versión» pasa a «Observaciones».
