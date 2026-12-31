<?php

namespace App\Filament\Pages;

use App\Services\ServicioGerente;
use App\Services\ServicioReporteExcel;
use App\Services\ServicioTableroFase;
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

    /** 'orden' (con orden de compra), 'todos', 'tramite' (en curso, sin orden), 'devueltos', 'ejecucion' o 'finalizados'. */
    public string $modo = 'orden';

    public ?string $tipo = null;

    public ?string $categoria = null;

    public ?string $ronda = null;

    public ?string $estado = null;

    public ?string $proveedor = null;

    public ?string $anio = null;

    public ?string $texto = null;

    /** Procesos por página (10 o 25). */
    public int $porPagina = 10;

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
        $this->modo = in_array($modo, ['todos', 'tramite', 'devueltos', 'ejecucion', 'finalizados'], true) ? $modo : 'orden';
        $this->reset('proveedor', 'anio', 'estado');   // el filtro de estado depende del botón elegido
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
            Action::make('exportarExcel')
                ->label('Exportar a Excel')
                ->icon('heroicon-m-table-cells')
                ->action(function () {
                    if ($this->delegaEnContractual()) {
                        $t = app(ServicioTableroFase::class);
                        $ruta = $t->generarExcel($t->filasExportacion(auth()->user(), ServicioTableroFase::CONTRACTUAL, $this->filtros()), 'Tablero contractual');

                        return response()->download($ruta, 'tablero_'.$this->modo.'_'.now()->format('Ymd_His').'.xlsx', [
                            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        ])->deleteFileAfterSend(true);
                    }
                    $ids = app(ServicioGerente::class)->idsProcesos(auth()->user(), $this->filtros());
                    $ruta = app(ServicioReporteExcel::class)->generar($ids);
                    $nombre = (['todos' => 'reporte_todos_', 'tramite' => 'reporte_en_tramite_', 'devueltos' => 'reporte_devueltos_', 'ejecucion' => 'reporte_en_ejecucion_', 'finalizados' => 'reporte_finalizados_'][$this->modo] ?? 'reporte_ordenes_de_compra_').now()->format('Ymd_His').'.xlsx';

                    return response()->download($ruta, $nombre, [
                        'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    ])->deleteFileAfterSend(true);
                }),
            Action::make('exportar')
                ->label('Exportar a CSV')
                ->icon('heroicon-m-arrow-down-tray')
                ->action(function () {
                    $filas = $this->delegaEnContractual()
                        ? app(ServicioTableroFase::class)->filasExportacion(auth()->user(), ServicioTableroFase::CONTRACTUAL, $this->filtros())
                        : app(ServicioGerente::class)->filasExportacion(auth()->user(), $this->filtros());

                    return response()->streamDownload(function () use ($filas) {
                        $salida = fopen('php://output', 'w');
                        fwrite($salida, "\xEF\xBB\xBF"); // BOM: Excel abre bien las tildes
                        foreach ($filas as $fila) {
                            fputcsv($salida, $fila, ';');
                        }
                        fclose($salida);
                    }, (['todos' => 'procesos_todos_', 'tramite' => 'procesos_en_tramite_', 'devueltos' => 'procesos_devueltos_', 'ejecucion' => 'procesos_en_ejecucion_', 'finalizados' => 'procesos_finalizados_'][$this->modo] ?? 'ordenes_de_compra_').now()->format('Ymd_His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
                }),
        ];
    }

    /** «En ejecución» y «Finalizados» muestran lo mismo que el Tablero Contractual. */
    private function delegaEnContractual(): bool
    {
        return in_array($this->modo, ['ejecucion', 'finalizados'], true);
    }

    protected function getViewData(): array
    {
        $servicio = app(ServicioGerente::class);
        $usuario = auth()->user();
        $porPagina = in_array($this->porPagina, [10, 25], true) ? $this->porPagina : 10;
        $delega = $this->delegaEnContractual();
        $contractual = app(ServicioTableroFase::class);

        return [
            'modo' => $this->modo,
            'delega' => $delega,
            'procesos' => $delega
                ? $contractual->procesos($usuario, ServicioTableroFase::CONTRACTUAL, $this->filtros(), $porPagina)
                : $servicio->procesos($usuario, $this->filtros(), $porPagina),
            'cifras' => $delega
                ? $contractual->cifras($usuario, ServicioTableroFase::CONTRACTUAL, $this->filtros())
                : $servicio->cifras($usuario, $this->filtros()),
            'opciones' => $servicio->opciones($usuario, $this->modo),
            'puedeAbrir' => $usuario->tienePermiso('procesos.ver'),
        ];
    }
}
