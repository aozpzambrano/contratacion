<?php

namespace Tests\Unit;

use App\Support\PdfSimple;
use PHPUnit\Framework\TestCase;

class PdfSimpleTest extends TestCase
{
    public function test_genera_un_pdf_valido_de_una_pagina(): void
    {
        $pdf = PdfSimple::generar('Titulo (de) prueba', ['Linea con ñ y paréntesis ()']);

        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith("%%EOF\n", $pdf);
        $this->assertStringContainsString('/Count 1', $pdf);
        $this->assertStringContainsString('startxref', $pdf);
    }

    public function test_pagina_cuando_hay_muchas_lineas(): void
    {
        $pdf = PdfSimple::generar('Largo', array_fill(0, 100, 'linea'));

        $this->assertStringContainsString('/Count 3', $pdf);
    }

    public function test_el_xref_apunta_a_los_objetos(): void
    {
        $pdf = PdfSimple::generar('X', ['a']);
        preg_match('/startxref\n(\d+)/', $pdf, $m);

        $this->assertSame('xref', substr($pdf, (int) $m[1], 4));
        preg_match_all('/^(\d{10}) 00000 n /m', $pdf, $offs);
        foreach ($offs[1] as $i => $off) {
            $this->assertStringStartsWith(($i + 1) . ' 0 obj', substr($pdf, (int) $off, 8));
        }
    }
}
