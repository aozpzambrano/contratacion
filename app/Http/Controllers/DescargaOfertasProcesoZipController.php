<?php

namespace App\Http\Controllers;

use App\Models\Proceso;
use App\Services\ServicioOferta;
use Illuminate\Http\Request;

class DescargaOfertasProcesoZipController
{
    public function __invoke(Request $request, int $proceso, ServicioOferta $servicio)
    {
        $usuario = $request->user();

        if ($usuario === null) {
            return redirect('/admin/login');
        }

        return $servicio->descargarTodasZip(Proceso::findOrFail($proceso), $usuario);
    }
}
