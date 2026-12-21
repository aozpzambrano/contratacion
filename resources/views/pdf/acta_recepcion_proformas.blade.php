<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Acta de constancia de recepción de proformas</title>
<style>
    @page { margin: 118pt 40pt 112pt 40pt; }
    #fondo { position: fixed; top: -118pt; left: -40pt; width: 595pt; height: 842pt; z-index: -1; }
    #fondo img { width: 595pt; height: 842pt; }
    body { font-family: Helvetica, Arial, sans-serif; font-size: 8.5pt; color: #000; }
    h1 { font-size: 11pt; text-align: center; margin: 6px 0 0 0; }
    h2 { font-size: 9pt; text-align: center; margin: 2px 0 12px 0; }
    table { border-collapse: collapse; }
    .meta td { padding: 4px 0; font-size: 9pt; vertical-align: top; }
    .tabla { width: 100%; margin-top: 6px; table-layout: fixed; }
    .tabla th, .tabla td { border: 0.6pt solid #000; padding: 4px 3px; text-align: center; vertical-align: middle; font-size: 7.5pt; }
    .tabla th { font-size: 7pt; }
    .izq { text-align: left !important; }
    .sin { font-style: italic; }
    .firma { width: 75%; margin-top: 4px; page-break-inside: avoid; }
    .firma td { border: 0.6pt solid #000; text-align: center; font-size: 9pt; padding: 4px; }
</style>
</head>
<body>
<div id="fondo"><img src="{{ $fondo }}"></div>

<h1>ACTA DE CONSTANCIA DE RECEPCIÓN DE PROFORMAS</h1>
<h2>PROCEDIMIENTO DE ADQUISICIÓN POR ABASTECIMIENTO CENTRALIZADO (ART. 128.1 Y 128.2 DEL RGLOSNCP)</h2>

<table class="meta">
    <tr><td style="width: 120px;"><b>NÚMERO DE PROCESO:</b></td><td>{{ $codigo }}</td></tr>
    <tr><td><b>OBJETO:</b></td><td>{{ $objeto }}</td></tr>
</table>

<table class="tabla">
    <colgroup>
        <col style="width: 7%"><col style="width: 12%"><col style="width: 10%"><col style="width: 10%"><col style="width: 8%">
        <col style="width: 17%"><col style="width: 12%"><col style="width: 11%"><col style="width: 13%">
    </colgroup>
    <tr>
        <th>PUBLICACIÓN N°</th>
        <th>CÓDIGO NECESIDAD DE CONTRATACIÓN</th>
        <th>FECHA / HORA DE PUBLICACIÓN</th>
        <th>FECHA / HORA LÍMITE DE ENTREGA DE PROFORMAS</th>
        <th>ASIGNACIÓN DE NÚMERO DE PROVEEDOR</th>
        <th>NOMBRE DEL PROVEEDOR / RAZÓN SOCIAL</th>
        <th>RUC</th>
        <th>FECHA / HORA RECEPCIÓN DE PROFORMA</th>
        <th>DOCUMENTOS RECIBIDOS POR MEDIO DEL SISTEMA OFICIAL DE CONTRATACIÓN SOCE</th>
    </tr>
    @foreach ($publicaciones as $p)
        @php($filas = max(1, count($p['ofertas'])))
        @for ($i = 0; $i < $filas; $i++)
            <tr>
                @if ($i === 0)
                    <td rowspan="{{ $filas }}"><b>{{ $p['numero'] }}</b></td>
                    <td rowspan="{{ $filas }}">{{ $p['codigo_nc'] }}</td>
                    <td rowspan="{{ $filas }}">{{ $p['fecha_publicacion'] }}</td>
                    <td rowspan="{{ $filas }}">{{ $p['fecha_limite'] }}</td>
                @endif
                @if ($p['ofertas'])
                    @php($o = $p['ofertas'][$i])
                    <td><b>{{ $o['numero'] }}</b></td>
                    <td>{{ $o['razon_social'] }}</td>
                    <td>{{ $o['identificacion'] }}</td>
                    <td>{{ $o['fecha_entrega'] }}</td>
                    <td>{{ $o['archivos'] === 1 ? 'Se recibe 1 archivo.' : 'Se reciben '.$o['archivos'].' archivos.' }}</td>
                @else
                    <td><b>—</b></td>
                    <td colspan="4" class="sin">Sin ofertas</td>
                @endif
            </tr>
        @endfor
    @endforeach
    <tr>
        <td class="izq"><b>Razón:</b></td>
        <td colspan="8" class="izq">La Subgerencia de Gestión Precontractual procede a sentar razón de la(s) proforma(s) recibida(s) a través de la herramienta de "Necesidades de Contratación y Recepción de Proformas" del SERCOP, hasta la fecha límite establecida en la publicación. La información será entregada al servidor designado para su revisión y análisis.</td>
    </tr>
    <tr>
        <td class="izq"><b>Fecha:</b></td>
        <td colspan="8" class="izq">{{ $fecha }}</td>
    </tr>
</table>

<p style="margin: 10px 0 3px 0; font-size: 9pt;">Información conforme consta en los documentos adjuntos. - Lo certifico. -</p>
<table class="firma">
    <tr><td style="width: 60%;"><b>NOMBRE Y CARGO:</b></td><td><b>FIRMA</b></td></tr>
    <tr>
        <td style="height: 70px;">
            {{ $nombre }}<br>
            <b>{{ $cargo }}</b><br>
            <b>Empresa Pública de Abastecimiento, Infraestructura y Logística en Salud</b><br>
            <b>CÓDIGO CERTIFICACIÓN SERCOP: {{ $no_sercop }}</b>
        </td>
        <td></td>
    </tr>
</table>

</body>
</html>
