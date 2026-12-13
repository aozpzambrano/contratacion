# Tablero Gerente General y Tablero Compras Estratégicas (Entrega 16n)

## Nombres
- «Reporte Gerencial» pasa a llamarse **Tablero Compras Estratégicas** (clase `VistaGerente`, nueva ruta `tablero-compras-estrategicas`).
- Nueva página **Tablero Gerente General** (`TableroGerenteGeneral`, `ServicioTablero`, ruta `tablero-gerente-general`), solo lectura, para los roles que ven todos los procesos.

## Qué muestra
Cada **ítem** (`proceso_items`) se ubica en una columna según el estado de su proceso. La asignación está en `ServicioTablero::COLUMNAS` (único lugar a cambiar):

| Columna | Estados |
|---|---|
| En contratación | EN_REVISION, EN_CORRECCION, PARA_LEGALIZAR, LEGALIZADO, PARA_REVISION, PARA_PUBLICAR, PUBLICADO, EN_DESIGNACION_COMISION, EN_COMISION, **APROBADO, GENERACION_EXPEDIENTE** |
| Certificación | PARA_CERTIFICACIONES |
| Devuelto | PARA_REAPERTURA, PARA_REPUBLICAR, CIERRE (procesos sin ofertas tras publicarse, devueltos a la Unidad) |
| Comprado | GENERACION_ORDEN_COMPRA, ASIGNACION_ADMINISTRADOR, ADMINISTRACION_CONTRATO, FINALIZADO_ACTA_DEFINITIVA, TERMINADO |

Decisiones tomadas (pendientes de confirmar por Gerencia): APROBADO y GENERACION_EXPEDIENTE no estaban en la definición y se incluyen en «En contratación»; INICIO no entra (se informa cuántos ítems quedan fuera); PARA_REPUBLICAR y PARA_REAPERTURA cuentan como «Devuelto».

## Cabecera, filtros y tarjetas
- Cifras: ítems, comprados (%), en trámite (contratación + certificación), devueltos (%), con alertas; barra apilada por columna.
- Filtros: ronda, texto (ítem, CUM, código de proceso, responsable, motivo de devolución), tipo de proceso, responsable (analista de Compras vigente o «Sin analista»), orden y «Solo con alertas».
- Tarjeta: nombre y detalle del ítem, n.º de línea, ronda, estado, código del proceso, responsable, días en el estado; en Devuelto, el motivo registrado.
- **Alertas:** Devuelto con motivo en blanco («Falta describir el nudo crítico») y cualquier ítem que espera una acción (no Comprado ni CIERRE) con `DIAS_DETENIDO` (10) o más días sin movimiento.
- Máximo 150 tarjetas por columna (los totales cuentan todas). Exporta a CSV lo filtrado.

## Categoría del proceso: Medicamentos / Dispositivos (BES) (Entrega 16p)
- `procesos.categoria_producto` (`MEDICAMENTO` | `BES`, nullable en BD; obligatorio en el formulario de creación). Etiquetas: `Proceso::CATEGORIAS` («Medicamentos», «Dispositivos (BES)») y `CATEGORIAS_LARGO` (formulario: «Bienes estratégicos de salud (Dispositivos)»).
- Equivale a las hojas del Excel de precios: MED → Medicamentos, BES → Dispositivos (BES).
- Filtro «Medicamentos y dispositivos / Medicamentos / Dispositivos (BES)» en: listado de procesos, Tablero Gerente General y Tablero Compras Estratégicas. Los CSV de ambos tableros llevan la columna «Categoría» (en Compras Estratégicas, al final).
- Bases existentes: `database/sql/actualizaciones/2026_12_09_16p_categoria_producto.sql` agrega la columna y asigna categoría a los procesos sin ella por el formato del CUM (NN-NNN-NNN → BES; otro → MEDICAMENTO); es una suposición revisable desde el formulario.

## Razón de la devolución en «Remitir Informe» (Entrega 16r)
- Al elegir «Informe de Recomendación de Devolución de Expediente», el formulario de la Comisión Técnica muestra, después de «Otros documentos», el campo obligatorio **Razón de la devolución del expediente** (máx. 2000 caracteres).
- `ServicioInformeComision::remitir(..., $ofertaGanadoraId, $razonDevolucion)`: sin razón lanza `DomainException` (el proceso no cambia y los temporales se limpian). La razón se guarda como `devoluciones.motivo`, como motivo de la transición `remitir_informe_devolucion` (historial) y en la auditoría. Ya no se usa el texto fijo anterior.
- Sin cambios de base de datos. El motivo alimenta la alerta «Falta describir el nudo crítico» del Tablero Gerente General y la columna «Motivo de devolución» del Excel.
