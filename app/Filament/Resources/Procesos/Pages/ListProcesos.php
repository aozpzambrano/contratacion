<?php

namespace App\Filament\Resources\Procesos\Pages;

use App\Filament\Resources\Procesos\ProcesoResource;
use App\Models\Proceso;
use App\Services\ServicioEscritorio;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListProcesos extends ListRecords
{
    protected static string $resource = ProcesoResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Nuevo proceso')];
    }

    /**
     * Pestañas con los mismos criterios de las tarjetas del Escritorio: pendientes de analista (quien asigna) y
     * tarjetas de seguimiento del rol (analista, unidad requirente). Sin tarjetas no hay pestañas.
     */
    public function getTabs(): array
    {
        $servicio = app(ServicioEscritorio::class);
        $usuario = auth()->user();
        $tabs = [];

        if ($servicio->veePendientesDeAnalista($usuario)) {
            foreach (ServicioEscritorio::PENDIENTES_ANALISTA as $clave => [$titulo, $estados]) {
                $tabs[$clave] = Tab::make($titulo)
                    ->modifyQueryUsing(fn (Builder $query) => $servicio->sinAnalista($query, $estados))
                    ->badge(fn () => $servicio->contarSinAnalista($usuario, $estados))
                    ->badgeColor('warning');
            }
        }

        foreach ($servicio->tarjetasPara($usuario) as $grupo => $tarjetas) {
            foreach ($tarjetas as $clave => [$titulo, $estados]) {
                $tabs[$clave] = Tab::make($titulo)
                    ->modifyQueryUsing(fn (Builder $query) => $servicio->enEstados($query, $estados))
                    ->badge(fn () => $servicio->contarEnEstados($usuario, $estados))
                    ->badgeColor($grupo === 'actuar' ? 'warning' : 'gray');
            }
        }

        return $tabs === [] ? [] : ['todos' => Tab::make('Todos')] + $tabs;
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return $this->getTabs() === [] ? null : 'todos';
    }
}
