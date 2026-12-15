# Entrega 20i — Cierre en el sistema SOCE

## Flujo
1. Administrador de Contrato (asignado) carga documentos de su gestión (carga libre, sin tipo).
2. Pulsa **Cerrar en el sistema SOCE** (observación opcional). Requiere plan de entregas y al menos un documento de la gestión. Estado: **Pendiente cierre en SOCE** (macro sigue en Ejecución contractual). Se bloquean sus botones.
3. Analista de Compras asignado pulsa **Cierre en el sistema SOCE**: observación editable con valor por defecto «Cerrado en el sistema informático SOCE.» (obligatoria, 5–500 caracteres). Estado: **Cerrado en SOCE** (macro Finalizado).

## Cambios
- Se retiran los botones «Finalizar con Acta Definitiva», «Terminar contrato» y «Registrar entrega realizada». Las transiciones en BD y los métodos del servicio se conservan (procesos existentes y pruebas). Se mantiene «Modificar entregas».
- Nueva regla `requiere_documento_gestion` en `fn_validar_proceso`.
- Nuevo permiso `ejecucion.cierre_soce` (COMPRAS_ANALISTA y ADMIN).

## Aplicar
```
docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_15_20i_cierre_soce.sql
docker compose exec app php artisan test
```

## Sin verificar
Modales de Filament, visibilidad del proceso para el analista asignado (la asignación en las pruebas usa la fase PREPARATORIA), tarjeta del escritorio del analista para cierres pendientes (no agregada).
