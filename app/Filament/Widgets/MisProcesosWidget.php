<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Procesos\ProcesoResource;
use App\Services\ServicioEscritorio;
use Filament\Widgets\Widget;

/** Tarjetas del Analista y de la Unidad Requirente: procesos que esperan su accion y procesos en seguimiento. */
class MisProcesosWidget extends Widget
{
    protected static ?int $sort = 0;

    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.mis-procesos';

    protected int|string|array $columnSpan = 'full';

    public static function canView(): bool
    {
        $t = app(ServicioEscritorio::class)->tarjetasPara(auth()->user());

        return $t['actuar'] !== [] || $t['seguimiento'] !== [];
    }

    protected function getViewData(): array
    {
        $servicio = app(ServicioEscritorio::class);
        $usuario = auth()->user();
        $grupos = [];

        foreach ($servicio->tarjetasPara($usuario) as $grupo => $tarjetas) {
            foreach ($tarjetas as $clave => [$titulo, $estados]) {
                $grupos[$grupo][] = [
                    'titulo' => $titulo,
                    'total' => $servicio->contarEnEstados($usuario, $estados),
                    'url' => ProcesoResource::getUrl('index', ['tab' => $clave]),
                ];
            }
        }

        return ['grupos' => $grupos];
    }
}
