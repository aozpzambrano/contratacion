# Entrega 25 — Matriz de seguimiento

Cuarto botón del **Tablero de Compras Estratégicas** (fase contractual), junto a «Con orden de compra», «En ejecución» y «Finalizados», que no cambian.

## Qué muestra
Una fila por contrato (proceso con orden de compra): objeto/proceso, CUM/CUDIM, orden de compra (número y fecha), proveedor, administrador, cantidad, precio, total, entregas planificadas y realizadas, entregas por estado, % de unidades entregadas, multas, suspensión, visita in situ («x de y» establecimientos), expediente completo (con los documentos que faltan) y cierre SOCE.

- **Expediente completo**: contrato u orden de compra legalizada, designación del administrador, orden de distribución y acta entrega-recepción definitiva, todos en estado LEGALIZADO. Se ajusta en `ServicioTableroFase::DOCUMENTOS_CONTRACTUALES`.
- **Precio**: solo si el contrato tiene un único item; con varios se muestra el total.
- **Trámite de pago**: no se incluye (se descartó el control de pago).
- Botón **Detalle** por fila: despliega los establecimientos con entregas, unidades y fecha/observación de la visita in situ.
- Mismos filtros y visibilidad del tablero. Exporta a Excel (hojas «Matriz de seguimiento» y «Por establecimiento») y a CSV.

## Archivos
`ServicioTableroFase`, `UsaTableroFase`, `tablero-fase.blade.php`, `partials/tablero-matriz.blade.php`, `partials/tablero-fase-cifras.blade.php`; pruebas en `DashboardTest` y `MatrizSeguimientoTest`. Sin cambios de base de datos.
