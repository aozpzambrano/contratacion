-- Entrega 31a (todos los tipos de proceso):
-- - Distributivo en dos documentos: el Excel (genera la distribucion) y el PDF legalizado (nuevo tipo «Distributivo legalizado»,
--   requisito de remitir legalizados, corregir y re-publicar).
-- - Validacion de firmas: PDF o Word, varios archivos.
-- Idempotente.
BEGIN;

INSERT INTO tipos_documento (codigo, nombre, fase_id, etapa_id, rol_generador_id, rol_revisor_id, requiere_revision, requiere_aprobacion,
                             requiere_legalizacion, extensiones_permitidas, permite_multiples, editable_tras_devolucion)
SELECT 'DISTRIBUTIVO_LEGALIZADO', 'Distributivo legalizado', fase_id, etapa_id, rol_generador_id, rol_revisor_id, requiere_revision, requiere_aprobacion,
       requiere_legalizacion, 'pdf', true, true
  FROM tipos_documento
 WHERE codigo = 'DISTRIBUTIVO'
   AND NOT EXISTS (SELECT 1 FROM tipos_documento WHERE codigo = 'DISTRIBUTIVO_LEGALIZADO');

UPDATE tipos_documento SET extensiones_permitidas = 'pdf,doc,docx', permite_multiples = true
 WHERE codigo = 'VALIDACION_FIRMAS_ELECTRONICAS';

INSERT INTO transicion_proceso_requisitos (transicion_id, tipo_documento_id, estado_documento_minimo_id)
SELECT t.id, td.id, (SELECT id FROM estados_documento WHERE codigo = 'APROBADO')
  FROM transiciones_proceso t
  CROSS JOIN tipos_documento td
 WHERE t.codigo IN ('remitir_legalizados', 'remitir_correccion', 'remitir_republicacion')
   AND td.codigo = 'DISTRIBUTIVO_LEGALIZADO'
   AND NOT EXISTS (SELECT 1 FROM transicion_proceso_requisitos x WHERE x.transicion_id = t.id AND x.tipo_documento_id = td.id);

COMMIT;
