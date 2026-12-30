-- =====================================================================
-- 31f: documentos fijos de Infima Cuantia con el archivo vigente de Abastecimiento Centralizado (idempotente)
-- El script 29b creo los documentos fijos de Infima Cuantia sin archivo (archivo_id NULL = «aun no cargado»), por lo que no
-- se descargaban ni iban en el expediente. Aqui se les asigna el mismo archivo vigente que tiene el documento de igual codigo
-- de Abastecimiento Centralizado y se registra como version 1. Solo toca los que aun no tienen archivo; si luego se
-- reemplaza desde «Documentos fijos», se crea una version nueva y el de Abastecimiento no cambia.
-- Uso: docker compose exec -T db sh -c 'psql -v ON_ERROR_STOP=1 -U "$POSTGRES_USER" -d "$POSTGRES_DB"' < este_archivo.sql
-- =====================================================================
BEGIN;

WITH copiados AS (
    UPDATE documentos_fijos ic
       SET archivo_id = ab.archivo_id, updated_at = now()
      FROM documentos_fijos ab
      JOIN tipos_proceso tab ON tab.id = ab.tipo_proceso_id AND tab.codigo = 'ABASTECIMIENTO_CENTRALIZADO'
     WHERE ic.tipo_proceso_id = (SELECT id FROM tipos_proceso WHERE codigo = 'INFIMA_CUANTIA')
       AND ic.codigo = ab.codigo
       AND ic.archivo_id IS NULL
       AND ab.archivo_id IS NOT NULL
 RETURNING ic.id, ic.archivo_id
)
INSERT INTO documentos_fijos_versiones (documento_fijo_id, numero_version, archivo_id, comentario)
SELECT c.id,
       COALESCE((SELECT max(v.numero_version) FROM documentos_fijos_versiones v WHERE v.documento_fijo_id = c.id), 0) + 1,
       c.archivo_id,
       'Archivo vigente copiado de Abastecimiento Centralizado'
  FROM copiados c;

COMMIT;
