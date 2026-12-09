<?php

namespace App\Support;

/**
 * Generador minimo de PDF (una o mas paginas de texto, Helvetica) sin dependencias.
 * Solo para documentos de PRUEBA: no sirve para maquetacion real.
 */
class PdfSimple
{
    private const ANCHO = 595;
    private const ALTO = 842;
    private const LINEAS_POR_PAGINA = 46;

    /** @param string[] $lineas  UTF-8; la primera se dibuja como titulo */
    public static function generar(string $titulo, array $lineas): string
    {
        $paginas = array_chunk($lineas ?: [''], self::LINEAS_POR_PAGINA);
        $objetos = [];                       // indice 1-based
        $n = count($paginas);
        // 1 catalogo, 2 paginas, 3 fuente, 4 fuente negrita, luego (pagina, contenido) por pagina
        $objetos[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $kids = [];
        for ($i = 0; $i < $n; $i++) {
            $kids[] = (5 + 2 * $i) . ' 0 R';
        }
        $objetos[2] = '<< /Type /Pages /Kids [' . implode(' ', $kids) . '] /Count ' . $n . ' >>';
        $objetos[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>';
        $objetos[4] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>';

        foreach ($paginas as $i => $lns) {
            $c = '';
            if ($i === 0) {
                $c .= "BT /F2 16 Tf 50 790 Td (" . self::esc($titulo) . ") Tj ET\n";
            }
            $y = $i === 0 ? 760 : 800;
            $c .= "BT /F1 10 Tf 50 {$y} Td 15 TL\n";
            foreach ($lns as $l) {
                $c .= '(' . self::esc($l) . ") Tj T*\n";
            }
            $c .= "ET\n";
            $c .= "BT /F1 8 Tf 50 30 Td (" . self::esc('DOCUMENTO DE PRUEBA - sin validez legal - pagina ' . ($i + 1) . ' de ' . $n) . ") Tj ET\n";
            $pg = 5 + 2 * $i;
            $objetos[$pg] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 ' . self::ANCHO . ' ' . self::ALTO . '] '
                . '/Resources << /Font << /F1 3 0 R /F2 4 0 R >> >> /Contents ' . ($pg + 1) . ' 0 R >>';
            $objetos[$pg + 1] = "<< /Length " . strlen($c) . " >>\nstream\n" . $c . "endstream";
        }

        ksort($objetos);
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objetos as $num => $cuerpo) {
            $offsets[$num] = strlen($pdf);
            $pdf .= "{$num} 0 obj\n{$cuerpo}\nendobj\n";
        }
        $xref = strlen($pdf);
        $total = count($objetos) + 1;
        $pdf .= "xref\n0 {$total}\n0000000000 65535 f \n";
        foreach ($offsets as $off) {
            $pdf .= sprintf("%010d 00000 n \n", $off);
        }
        $pdf .= "trailer\n<< /Size {$total} /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

        return $pdf;
    }

    private static function esc(string $s): string
    {
        $s = @iconv('UTF-8', 'Windows-1252//TRANSLIT//IGNORE', $s);
        $s = $s === false ? '' : $s;

        return str_replace(['\\', '(', ')', "\r", "\n"], ['\\\\', '\\(', '\\)', '', ' '], $s);
    }
}
