-- Actualizacion de una base EXISTENTE para la entrega 16p: categoria del proceso (Medicamentos / Dispositivos BES).
-- Idempotente. Los procesos que aun no tienen categoria la reciben por heuristica sobre el CUM de sus items:
-- CUM con formato NN-NNN-NNN (ej. 16-649-008) => BES; cualquier otro => MEDICAMENTO. Se puede corregir luego desde el formulario.
-- Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_09_16p_categoria_producto.sql
BEGIN;

ALTER TABLE procesos ADD COLUMN IF NOT EXISTS categoria_producto varchar(20);

DO $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = 'procesos_categoria_producto_check') THEN
        ALTER TABLE procesos ADD CONSTRAINT procesos_categoria_producto_check
            CHECK (categoria_producto IN ('MEDICAMENTO','BES'));
    END IF;
END $$;

-- La columna no es protegida por la maquina de estados; se usa UPDATE directo solo sobre filas sin categoria.
UPDATE procesos p
   SET categoria_producto = CASE WHEN EXISTS (
            SELECT 1 FROM proceso_items i WHERE i.proceso_id = p.id AND i.cum ~ '^[0-9]{2}-[0-9]{3}-[0-9]{3}')
        THEN 'BES' ELSE 'MEDICAMENTO' END
 WHERE p.categoria_producto IS NULL;

COMMIT;
