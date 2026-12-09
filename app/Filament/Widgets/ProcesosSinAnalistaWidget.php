<?php

namespace App\Filament\Widgets;

use App\Filament\Resources\Procesos\ProcesoResource;
use App\Services\ServicioEscritorio;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** Escritorio del Jefe de Compras: procesos que esperan que se les asigne un analista. */
class ProcesosSinAnalistaWidget extends BaseWidget
{
    protected static ?int $sort = -10;

    // Los numeros se calculan al abrir el Escritorio (sin carga diferida)
    protected static bool $isLazy = false;

    protected ?string $heading = 'Pendientes de asignación de analista';

    protected ?string $description = 'Haga clic en un recuadro para ver la lista de procesos.';

    public static function canView(): bool
    {
        return app(ServicioEscritorio::class)->veePendientesDeAnalista(auth()->user());
    }

    protected function getStats(): array
    {
        $servicio = app(ServicioEscritorio::class);
        $usuario = auth()->user();
        $stats = [];

        foreach (ServicioEscritorio::PENDIENTES_ANALISTA as $pestana => [$titulo, $estados]) {
            $total = $servicio->contarSinAnalista($usuario, $estados);

            $stats[] = Stat::make($titulo, $total)
                ->description($total === 0 ? 'Sin pendientes' : 'Ver lista')
                ->descriptionIcon($total === 0 ? 'heroicon-m-check-circle' : 'heroicon-m-arrow-right-circle')
                ->color($total === 0 ? 'success' : 'warning')
                ->url(ProcesoResource::getUrl('index', ['tab' => $pestana]));
        }

        return $stats;
    }
}
