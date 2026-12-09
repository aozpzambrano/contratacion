<?php

namespace App\Filament\Widgets;

use App\Services\ServicioEscritorio;
use Filament\Widgets\Widget;

/** Carga por analista, procesos detenidos y tiempo promedio por etapa. */
class CargaYTiemposWidget extends Widget
{
    protected static ?int $sort = 20;

    protected static bool $isLazy = false;

    protected string $view = 'filament.widgets.carga-y-tiempos';

    protected int|string|array $columnSpan = 'full';

    /** Dias sin movimiento para considerar detenido un proceso. */
    public int $dias = ServicioEscritorio::DIAS_DETENIDO;

    public static function canView(): bool
    {
        return app(ServicioEscritorio::class)->veePendientesDeAnalista(auth()->user());
    }

    public function cambiarDias(int $dias): void
    {
        if (in_array($dias, [5, 10, 15, 30], true)) {
            $this->dias = $dias;
        }
    }

    protected function getViewData(): array
    {
        $servicio = app(ServicioEscritorio::class);
        $usuario = auth()->user();

        return [
            'carga' => $servicio->cargaPorAnalista($usuario, $this->dias),
            'detenidos' => $servicio->detenidos($usuario, $this->dias),
            'tiempos' => $servicio->tiemposPorEtapa($usuario),
        ];
    }
}
