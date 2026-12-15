# Entrega 20f — Entrega automática y corrección de la fecha real

## Qué cambia
- **Ya no se carga un Excel de «fechas reales».** «En tránsito» → «Entregado» lo hace el sistema solo: el día de la **fecha de entrega** (la del Excel de la orden de distribución), **a las 12:00 hora de Ecuador**. Si por cualquier motivo no corrió ese día, la siguiente corrida pone al día las fechas ya vencidas.
- La **fecha real de entrega** queda igual a la fecha de entrega programada; el lote y el vencimiento no se tocan. El historial dice «Sistema (automático)».
- **Corregir fecha real** (acción por fila y acción masiva, solo Administrador de Contrato asignado, solo entregas «Entregado»): fecha real (no futura) + observación obligatoria («llegó otro día…»). El estado no cambia; el historial guarda la fecha anterior y la nueva.

## Cómo corre
- Comando: `php artisan entregas:actualizar-entregadas` (programado cada día a las 12:00, zona America/Guayaquil, en `routes/console.php`).
- `docker-compose.yml`: nuevo servicio `scheduler` (`php artisan schedule:work`) que usa la misma imagen y volúmenes que `app`. Levantarlo: `docker compose up -d --build scheduler`.
- Sin ese servicio las entregas NO cambian solas; mientras tanto se puede correr el comando a mano.

## Base de datos
`database/sql/actualizaciones/2026_12_15_20f_entrega_automatica.sql`: `distribucion_estados_historial.user_id` admite NULL (cambio hecho por el sistema). Idempotente.
