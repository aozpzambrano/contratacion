<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Publicación de necesidad de bienes estratégicos</title>
<style>
    @page { margin: 118pt 70pt 112pt 70pt; }
    body { font-family: Helvetica, Arial, sans-serif; font-size: 8pt; color: #000; }
    #fondo { position: fixed; top: -118pt; left: -70pt; width: 595pt; height: 842pt; z-index: -1; }
    #fondo img { width: 595pt; height: 842pt; }
    h1 { font-size: 11pt; text-align: center; margin: 0; }
    h2 { font-size: 11pt; text-align: center; margin: 14pt 0 14pt 0; }
    table.datos { width: 100%; border-collapse: collapse; table-layout: fixed; }
    table.datos th { background: #1f4e78; color: #fff; font-size: 9pt; text-align: left; padding: 5pt 4pt; border: 0.6pt solid #000; }
    table.datos td { border: 0.6pt solid #000; padding: 5pt 4pt; vertical-align: middle; font-size: 8pt; text-align: center; }
    table.datos tr { page-break-inside: avoid; }
    a { color: #0563c1; text-decoration: underline; font-size: 6.5pt; }
    td.enlace { overflow: hidden; word-wrap: break-word; }
    .nota { margin-top: 30pt; font-size: 8pt; font-weight: bold; }
</style>
</head>
<body>
<div id="fondo"><img src="{{ $fondo }}"></div>

<h1>PUBLICACIÓN DE NECESIDAD DE BIENES ESTRATÉGICOS</h1>
<h2>ABASTECIMIENTO CENTRALIZADO</h2>

<table class="datos">
    <colgroup>
        <col style="width: 14%"><col style="width: 18%"><col style="width: 14%"><col style="width: 32%"><col style="width: 11%"><col style="width: 11%">
    </colgroup>
    <thead>
        <tr>
            <th>Proceso</th>
            <th>Descripción</th>
            <th>NC de publicación</th>
            <th>Link de publicación</th>
            <th>Fecha de inicio</th>
            <th>Fecha límite</th>
        </tr>
    </thead>
    <tbody>
    @foreach ($filas as $f)
        <tr>
            <td>{{ $f['proceso'] }}</td>
            <td>{{ $f['descripcion'] }}</td>
            <td>{{ $f['nc'] }}</td>
            <td class="enlace"><a href="{{ $f['enlace'] }}">{!! implode('<br>', array_map('e', mb_str_split($f['enlace'], 26))) !!}</a></td>
            <td>{{ $f['inicio'] }}</td>
            <td>{{ $f['limite'] }}</td>
        </tr>
    @endforeach
    </tbody>
</table>

<p class="nota">NOTA: FAVOR CONSIDERAR EL NÚMERO DE PROCESO PARA LA DOCUMENTACIÓN QUE SE ENVIE ADJUNTO A LA OFERTA.</p>
</body>
</html>
