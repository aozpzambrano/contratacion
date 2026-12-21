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

## Quinta tanda (18/12)
- Entrega automática: el comando `entregas:actualizar-entregadas` corre a las **23:59** (America/Guayaquil) y pasa a «Entregado» las entregas «En tránsito» cuya fecha de entrega es hoy o anterior (antes: 12:00).
- «Solicitar designación de comisión»: la descripción queda «Cargue el Memorando de Solicitud de la Designación de la Comisión.»
- «Acta de constancia de recepción de proformas»: usa el mismo membrete de página completa (`resources/pdf/membrete_pagina.jpg`) que «Publicación de Necesidad»; las imágenes `acta_encabezado.jpg` y `acta_pie.jpg` ya no se usan.

## Sexta tanda (18/12)
- «Remitir ofertas»: descripción «Cargue el Memorando de Designación de la Comisión y el Acta de Constancia de Recepción de Proformas legalizada.»
- Rondas → «Procesos de la ronda»: filtro «N.º de memorando» (lista los memorandos registrados en esa ronda).
- Establecimientos: bloqueado también para el Jefe de Compras (sin menú, 403 por URL); solo lo ven roles con `establecimientos.crear` y los demás roles que no son Unidad/Analista/Jefe.

## Séptima tanda (18/12)
- «Agregar documentos»: descripción «Cargue los documentos por cada ítem.»
- «Suscribir y legalizar el contrato / orden de compra»: descripción «Cargue el contrato u orden de compra legalizada y registre los demás datos.»; el campo «Plazo (días)» (entero, 1 a 9999, opcional) va justo después de la fecha de la orden de compra. En «Datos de la orden de compra» (Administrador de Contrato) sigue como primer campo.
- Rol Contractual: nuevo permiso `expedientes.descargar` → botón «Generar Expediente» (sección Documentos) en los procesos que ve, con el expediente completo (ofertas y documentos fijos incluidos). SQL: `database/sql/actualizaciones/2026_12_18_27f_contractual_expediente.sql`.

## Octava tanda (18/12)
- «Generar Expediente»: la opción de ofertas se llama «Ofertas recibidas».
- «Suscribir y legalizar el contrato / orden de compra»: «Plazo (días)» es obligatorio (entero) y sin texto de ayuda. En «Datos de la orden de compra» (corrección del Administrador de Contrato) sigue opcional.

## Novena tanda (18/12)
- «Generar Expediente»: «Documentos de la fase (raíz)» → «Documentos de la fase».
- «Suscribir y legalizar el contrato / orden de compra»: se retira «Usuarios con el rol Abogado.»; **Grupo, Abogado y Compromiso presupuestario son opcionales** (Plazo sigue obligatorio). Si se registran, se validan igual (grupo entero ≥ 1, abogado activo con rol Abogado, Sí/No).
- Dónde se completan después: (1) el **Administrador de Contrato asignado**, acción «Datos de la orden de compra» (proceso en «Administración de contrato»); (2) el **Administrador de datos**, en la pestaña «Orden de compra» del proceso (en cualquier estado).

## Décima tanda (19/12)
- Grupo, abogado, compromiso presupuestario y plazo de la orden de compra también los edita el **Contractual** y el **Jefe de Administradores de Contrato** mientras el proceso está en «Asignación de administrador» (acción «Datos de la orden de compra»). En «Administración de contrato» sigue siendo solo el Administrador de Contrato asignado, y el seguimiento (multas, suspensión, trámite de pago) es solo suyo.

## Undécima tanda (27k): textos del Administrador de Contrato

- «Datos de la orden de compra»: la descripción nombra también el plazo.
- «Cerrar en el sistema SOCE» y «Modificar las entregas del contrato»: solo queda el texto indicado (sin la frase sobre el cierre del analista ni la de la suma de porcentajes).
- «Cargar archivo de entregas»: se retira la ayuda «Elija la etapa para ver qué hace.»; la descripción de la orden de distribución queda con el texto acordado y ya no se pide el PDF «Orden de distribución legalizada» (la etapa de liberación sigue pidiendo sus actas PDF).
