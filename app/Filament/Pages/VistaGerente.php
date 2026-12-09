<?php

namespace App\Filament\Pages;

use App\Services\ServicioGerente;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Livewire\WithPagination;

/** Tablero Compras Estratégicas (antes Reporte Gerencial y Vista del Gerente) (rol Consulta y los que ven todos los procesos): solo lectura, con filtros y exportacion. */
class VistaGerente extends Page
{
    use WithPagination;

    protected static ?string $slug = 'tablero-compras-estrategicas';

    protected static ?string $title = 'Tablero Compras Estratégicas';

    protected static ?string $navigationLabel = 'Tablero Compras Estratégicas';

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-presentation-chart-bar';

    protected string $view = 'filament.pages.vista-gerente';

    /** 'orden' (con orden de compra) o 'tramite' (aun sin orden de compra). */
    public string $modo = 'orden';

    public ?string $tipo = null;

    public ?string $categoria = null;

    public ?string $ronda = null;

    public ?string $estado = null;

    public ?string $proveedor = null;

    public ?string $anio = null;

    public ?string $texto = null;

    public static function canAccess(): bool
    {
        return app(ServicioGerente::class)->puedeVer(auth()->user());
    }

    public function updated($propiedad): void
    {
        $this->resetPage();
    }

    public function cambiarModo(string $modo): void
    {
        $this->modo = $modo === 'tramite' ? 'tramite' : 'orden';
        $this->reset('proveedor', 'anio');
        $this->resetPage();
    }

    public function limpiar(): void
    {
        $this->reset('tipo', 'categoria', 'ronda', 'estado', 'proveedor', 'anio', 'texto');
        $this->resetPage();
    }

    private function filtros(): array
    {
        return ['modo' => $this->modo, 'tipo' => $this->tipo, 'categoria' => $this->categoria, 'ronda' => $this->ronda, 'estado' => $this->estado, 'proveedor' => $this->proveedor, 'anio' => $this->anio, 'texto' => $this->texto];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportar')
                ->label('Exportar a CSV')
                ->icon('heroicon-m-arrow-down-tray')
                ->action(function () {
                    $filas = app(ServicioGerente::class)->filasExportacion(auth()->user(), $this->filtros());

                    return response()->streamDownload(function () use ($filas) {
                        $salida = fopen('php://output', 'w');
                        fwrite($salida, "\xEF\xBB\xBF"); // BOM: Excel abre bien las tildes
                        foreach ($filas as $fila) {
                            fputcsv($salida, $fila, ';');
                        }
                        fclose($salida);
                    }, ($this->modo === 'tramite' ? 'procesos_en_tramite_' : 'ordenes_de_compra_').now()->format('Ymd_His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
                }),
        ];
    }

    protected function getViewData(): array
    {
        $servicio = app(ServicioGerente::class);
        $usuario = auth()->user();

        return [
            'modo' => $this->modo,
            'procesos' => $servicio->procesos($usuario, $this->filtros()),
            'cifras' => $servicio->cifras($usuario, $this->filtros()),
            'opciones' => $servicio->opciones($usuario),
        ];
    }
}
