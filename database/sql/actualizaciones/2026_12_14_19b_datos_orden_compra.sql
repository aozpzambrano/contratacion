-- Actualizacion de una base EXISTENTE para la entrega 19b:
--  * rol ABOGADO
--  * datos de la orden de compra: grupo, abogado, compromiso presupuestario
--  * seguimiento del contrato: estados de Multas, Suspension y Tramite de pago (con observacion)
-- Idempotente.
-- Uso (desde la carpeta del proyecto):
--   docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < database/sql/actualizaciones/2026_12_14_19b_datos_orden_compra.sql
BEGIN;

INSERT INTO roles (codigo, nombre, descripcion, es_sistema) VALUES
 ('ABOGADO', 'Abogado', 'Se asigna a cada orden de compra o contrato (listado de abogados)', false)
ON CONFLICT (codigo) DO NOTHING;

ALTER TABLE ordenes_compra
    ADD COLUMN IF NOT EXISTS grupo                     smallint,
    ADD COLUMN IF NOT EXISTS abogado_id                bigint REFERENCES users(id),
    ADD COLUMN IF NOT EXISTS compromiso_presupuestario boolean,
    ADD COLUMN IF NOT EXISTS multas_estado             varchar(20) NOT NULL DEFAULT 'NO_APLICA',
    ADD COLUMN IF NOT EXISTS multas_observacion        text,
    ADD COLUMN IF NOT EXISTS suspension_estado         varchar(20) NOT NULL DEFAULT 'NO_APLICA',
    ADD COLUMN IF NOT EXISTS suspension_observacion    text,
    ADD COLUMN IF NOT EXISTS tramite_pago_estado       varchar(20) NOT NULL DEFAULT 'PENDIENTE',
    ADD COLUMN IF NOT EXISTS tramite_pago_observacion  text;

DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT * FROM (VALUES
        ('ordenes_compra_grupo_ck', 'CHECK (grupo >= 1)'),
        ('ordenes_compra_multas_ck', 'CHECK (multas_estado IN (''NO_APLICA'',''EN_ANALISIS'',''APLICADA'',''PAGADA''))'),
        ('ordenes_compra_suspension_ck', 'CHECK (suspension_estado IN (''NO_APLICA'',''SUSPENDIDO'',''REANUDADO''))'),
        ('ordenes_compra_tramite_pago_ck', 'CHECK (tramite_pago_estado IN (''PENDIENTE'',''EN_TRAMITE'',''PAGADO''))'),
        ('ordenes_compra_multas_obs_ck', 'CHECK (multas_estado = ''NO_APLICA'' OR char_length(btrim(COALESCE(multas_observacion, ''''))) >= 5)'),
        ('ordenes_compra_suspension_obs_ck', 'CHECK (suspension_estado = ''NO_APLICA'' OR char_length(btrim(COALESCE(suspension_observacion, ''''))) >= 5)'),
        ('ordenes_compra_tramite_pago_obs_ck', 'CHECK (tramite_pago_estado = ''PENDIENTE'' OR char_length(btrim(COALESCE(tramite_pago_observacion, ''''))) >= 5)')
    ) AS c(nombre, definicion)
    LOOP
        IF NOT EXISTS (SELECT 1 FROM pg_constraint WHERE conname = r.nombre AND conrelid = 'ordenes_compra'::regclass) THEN
            EXECUTE format('ALTER TABLE ordenes_compra ADD CONSTRAINT %I %s', r.nombre, r.definicion);
        END IF;
    END LOOP;
END $$;

COMMIT;
