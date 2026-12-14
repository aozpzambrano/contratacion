# Entrega 19b — Datos de la orden de compra y seguimiento del contrato

## Datos de la orden de compra
- **Grupo** (número entero 1 a 99), **Abogado** (se elige de un listado) y **Compromiso presupuestario** (Sí / No).
- Los registra el rol **Contractual** al suscribir y legalizar la orden de compra (campos obligatorios del formulario).
- El **Administrador de Contrato asignado** puede corregirlos en «Datos de la orden de compra» mientras el proceso esté en Administración de Contrato.
- El listado de abogados sale de los usuarios **activos** con el nuevo rol **Abogado** (se asigna desde Usuarios). El rol no tiene permisos propios.

## Seguimiento del contrato
Botón «Multas, suspensión y pago» del Administrador de Contrato asignado:

| Campo | Estados (el primero es el inicial) |
|---|---|
| Multas | No aplica · En análisis · Aplicada · Pagada |
| Suspensión | No aplica · Suspendido · Reanudado |
| Trámite de pago | Pendiente · En trámite · Pagado |

La **observación es obligatoria** (mínimo 5 caracteres) en cualquier estado distinto del inicial. La regla también la exige la base de datos.
Los datos y los estados se ven en el bloque «Proceso» de la pantalla del proceso. Cada cambio queda en `auditoria` con el valor anterior.

## Órdenes de compra ya existentes
Quedan sin grupo, abogado ni compromiso presupuestario (se muestran con «-»). El Administrador de Contrato los completa con «Datos de la orden de compra».

## Base de datos
Bases existentes: `database/sql/actualizaciones/2026_12_14_19b_datos_orden_compra.sql` (idempotente).
Instalaciones nuevas: ya está en `01_esquema_contratacion.sql`.
