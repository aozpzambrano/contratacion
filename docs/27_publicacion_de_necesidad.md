# Entrega 27 — Publicación de Necesidad (PDF del memorando de la ronda)

En la ficha de la **ronda**, el Jefe de Compras (permiso `rondas.registrar_memorando`) tiene el botón **«Publicación de Necesidad»** (junto a «Registrar solicitud»). Pide el memorando y la publicación (1.ª, 2.ª… las que solicitó el memorando) y descarga el PDF «PUBLICACIÓN DE NECESIDAD DE BIENES ESTRATÉGICOS — ABASTECIMIENTO CENTRALIZADO» con una fila por proceso del memorando: Proceso (código), Descripción, NC de publicación, Link de publicación, Fecha de inicio y Fecha límite, más la nota final sobre el número de proceso.

- Archivo: `{número de memorando}_PUBLICACION_{n}.pdf`.
- Si a algún proceso del memorando le falta la publicación elegida (o su NC o su enlace) **no se genera el PDF** y se muestra un aviso con los procesos pendientes y qué les falta.
- Queda auditado (`ronda.publicacion_necesidad_descargada`).
- Membrete (logo AIL E.P., barra superior, pie con Gobierno del Ecuador) tomado del PDF de ejemplo: `resources/pdf/membrete_pagina.jpg`. Se genera con Dompdf, como el Acta de recepción de proformas.

Archivos: `ServicioPublicacionNecesidad`, `ViewRonda`, `resources/views/pdf/publicacion_necesidad.blade.php`; pruebas en `RondasTest`. Sin cambios de base de datos.
