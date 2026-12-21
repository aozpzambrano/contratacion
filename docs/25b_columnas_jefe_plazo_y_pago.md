# Entrega 25b — Columnas del Jefe, plazo de la orden de compra y pago al cerrar

## Plazo en la orden de compra
Columna nueva `ordenes_compra.plazo_dias` (opcional, 1 a 9999). Se registra con los demás datos de la orden (grupo, abogado, compromiso presupuestario): al suscribir (Contractual), en «Datos de la orden de compra» (Administrador de Contrato) y en la carga de datos (pestaña Orden de compra). Se ve en la ficha del proceso.

## Trámite de pago al cerrar la gestión
Cuando el Administrador de Contrato cierra su gestión y marca **Sí** en «Solicitud de Pago / Envío de expediente», el trámite de pago de la orden pasa de Pendiente o En trámite a **Pagado**, con la observación «Solicitud de pago / envío de expediente: memorando X del dd/mm/aaaa» y auditoría `orden_compra.tramite_pago_pagado`. Con **No** el estado queda como está; si ya estaba Pagado no se toca.

## Matriz de seguimiento
Las columnas del Jefe van primero y en su orden: #, Nro. contrato/OC, Descripción, Plazo, Entrega parcial, Entrega definitiva, Cantidad total, Valor total adjudicado, Administrador, Contratista, Grupo, Abogado, Observación, Compromiso presupuestario, Convenios (ronda). Después siguen las columnas de seguimiento.

- **Plazo**: el registrado; si no hay, días entre la fecha de la orden de compra y la última fecha máxima del plan de entregas.
- **Entrega parcial**: fecha máxima de la primera entrega, solo si el plan tiene más de una. **Definitiva**: la última.
- **Observación**: multas y suspensión (si no son «No aplica») con su observación, y el trámite de pago solo si ya salió de Pendiente.
- **Convenios**: nombre de la ronda del proceso.

SQL: `database/sql/actualizaciones/2026_12_16_25b_plazo_orden_compra.sql` (idempotente).
