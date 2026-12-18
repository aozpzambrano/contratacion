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

## Tercera tanda (17/12)
- «Remitir documentos legalizados»: «La documentación pasa al área de compras para su publicación.»
- «Distribución»: se quitaron las columnas «Distribución» (Generada) y «Archivo».
- «Estados de entrega»: solo se ve cuando el proceso tiene Administrador de Contrato asignado.
- «Distribución» y «Estados de entrega» no los ve la Unidad Requirente.

## Cuarta tanda (18/12)
- «Solicitud de publicación» (ficha del proceso): solo N.° de memorando y Publicaciones solicitadas; se quitó el estado de la solicitud.
- «Rondas» y «Establecimientos»: tampoco los ve ni entra el Analista de Compras (403 por la dirección).
