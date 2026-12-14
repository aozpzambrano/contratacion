# Distribuciones de prueba (comando `prueba:distribuciones`)

Solo para entornos de prueba (no corre en producción). Usa los mismos servicios que la aplicación, así que el Excel se valida igual que uno real.

```bash
# Genera un distributivo para cada ítem sin distribución de los procesos en Administración de Contrato
docker compose exec app php artisan prueba:distribuciones

# Cantidad de establecimientos (por defecto 30; siempre los mismos para un proceso/ítem)
docker compose exec app php artisan prueba:distribuciones --establecimientos=15

# Un proceso concreto, o un Distributivo real (el CUM del archivo debe ser el de un ítem del proceso)
docker compose exec app php artisan prueba:distribuciones --proceso=185
docker compose exec app php artisan prueba:distribuciones --proceso=185 --archivo=MI_DISTRIBUTIVO.xlsx
```

- Cada ítem se reparte entre los establecimientos activos del catálogo (suma exacta de la cantidad del ítem), en dos parciales (40 % / 60 %). Las entregas quedan «Por recibir».
- No repite ítems que ya tienen distribución.
- El documento lo registra el Analista de compras asignado (o cualquier analista activo).
- `--archivo` acepta ruta absoluta o relativa a la raíz del proyecto. No lo use en procesos que aún no han remitido sus documentos legalizados (se generaría la distribución antes de tiempo).
