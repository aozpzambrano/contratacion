# Razón de la devolución en «Remitir Informe» (Entrega 16r)
- Al elegir «Informe de Recomendación de Devolución de Expediente», el formulario de la Comisión Técnica muestra, después de «Otros documentos», el campo obligatorio **Razón de la devolución del expediente** (máx. 2000 caracteres).
- `ServicioInformeComision::remitir(..., $ofertaGanadoraId, $razonDevolucion)`: sin razón lanza `DomainException`. La razón se guarda como `devoluciones.motivo`, como motivo de la transición `remitir_informe_devolucion` y en la auditoría.
- Sin cambios de base de datos.
