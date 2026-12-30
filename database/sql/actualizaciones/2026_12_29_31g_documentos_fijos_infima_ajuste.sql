-- =====================================================================
-- 31g: documentos fijos de Infima Cuantia (idempotente)
--  - Se retira el «Anexo Vinculaciones» (queda inactivo: no va en el expediente ni se descarga, y conserva su historial).
--  - El «Proyecto Orden de Compra» pasa a llamarse «Proyecto de Orden de Compra de Ínfima Cuantía». Su archivo se reemplaza
--    desde «Documentos fijos» (Ínfima Cuantía) con el formato propio de este tipo de proceso.
-- Abastecimiento Centralizado no cambia.
-- Uso: docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < este_archivo.sql
-- =====================================================================
BEGIN;

UPDATE documentos_fijos SET activo = false, updated_at = now()
 WHERE tipo_proceso_id = (SELECT id FROM tipos_proceso WHERE codigo = 'INFIMA_CUANTIA')
   AND codigo = 'ANEXO_VINCULACIONES' AND activo;

UPDATE documentos_fijos SET nombre = 'Proyecto de Orden de Compra de Ínfima Cuantía', updated_at = now()
 WHERE tipo_proceso_id = (SELECT id FROM tipos_proceso WHERE codigo = 'INFIMA_CUANTIA')
   AND codigo = 'PROYECTO_ORDEN_COMPRA' AND nombre <> 'Proyecto de Orden de Compra de Ínfima Cuantía';

COMMIT;
