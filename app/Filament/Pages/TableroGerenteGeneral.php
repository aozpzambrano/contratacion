<?php

namespace App\Filament\Pages;

use App\Services\ServicioTablero;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Illuminate\Pagination\LengthAwarePaginator;
use Livewire\WithPagination;

/** Tablero Gerente General: items por columna (En contratación, Certificación, Devuelto, Comprado). Solo lectura. */
class TableroGerenteGeneral extends Page
{
    use WithPagination;

    protected static ?string $slug = 'tablero-gerente-general';

    protected static ?string $title = 'Tablero Gerente General';

    protected static ?string $navigationLabel = 'Tablero Gerente General';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-view-columns';

    protected string $view = 'filament.pages.tablero-gerente-general';

    public ?string $ronda = null;

    public ?string $tipo = null;

    public ?string $categoria = null;

    public ?string $responsable = null;

    public ?string $texto = null;

    /** Tarjetas por página en cada columna (10 o 25). */
    public int $porPagina = 10;

    public bool $soloAlertas = false;

    public static function canAccess(): bool
    {
        return app(ServicioTablero::class)->puedeVer(auth()->user());
    }

    public function updated($propiedad): void
    {
        if (! str_starts_with((string) $propiedad, 'paginators')) {
            $this->volverALaPrimeraPagina();
        }
    }

    public function limpiar(): void
    {
        $this->reset('ronda', 'tipo', 'categoria', 'responsable', 'texto', 'soloAlertas');
        $this->volverALaPrimeraPagina();
    }

    private function volverALaPrimeraPagina(): void
    {
        foreach (array_keys(ServicioTablero::COLUMNAS) as $clave) {
            $this->resetPage('pagina_'.$clave);
        }
    }

    private function filtros(): array
    {
        return [
            'ronda' => $this->ronda, 'tipo' => $this->tipo, 'categoria' => $this->categoria, 'responsable' => $this->responsable, 'texto' => $this->texto,
            'solo_alertas' => $this->soloAlertas,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportar')
                ->label('Exportar a CSV')
                ->icon('heroicon-m-arrow-down-tray')
                ->action(function () {
                    $filas = app(ServicioTablero::class)->filasExportacion(auth()->user(), $this->filtros());

                    return response()->streamDownload(function () use ($filas) {
                        $salida = fopen('php://output', 'w');
                        fwrite($salida, "\xEF\xBB\xBF");
                        foreach ($filas as $fila) {
                            fputcsv($salida, $fila, ';');
                        }
                        fclose($salida);
                    }, 'tablero_gerente_general_'.now()->format('Ymd_His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
                }),
        ];
    }

    protected function getViewData(): array
    {
        $servicio = app(ServicioTablero::class);
        $usuario = auth()->user();

        $datos = $servicio->tablero($usuario, $this->filtros());
        $porPagina = in_array($this->porPagina, [10, 25], true) ? $this->porPagina : 10;

        // Cada columna se pagina por separado (parámetro de página «pagina_<columna>»)
        foreach ($datos['columnas'] as $clave => &$columna) {
            $nombre = 'pagina_'.$clave;
            $total = count($columna['tarjetas']);
            $pagina = max(1, min($this->getPage($nombre), (int) ceil($total / $porPagina)));
            $columna['paginador'] = new LengthAwarePaginator(
                array_slice($columna['tarjetas'], ($pagina - 1) * $porPagina, $porPagina), $total, $porPagina, $pagina, ['pageName' => $nombre]
            );
            $columna['tarjetas'] = $columna['paginador']->items();
        }
        unset($columna);

        return [
            'datos' => $datos,
            'opciones' => $servicio->opciones($usuario),
            'corte' => now()->format('Y-m-d'),
        ];
    }
}
