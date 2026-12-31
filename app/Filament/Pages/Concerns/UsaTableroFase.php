<?php

namespace App\Filament\Pages\Concerns;

use App\Services\ServicioTableroFase;
use Filament\Actions\Action;
use Livewire\WithPagination;

/** Filtros y datos comunes de los tableros Precontractual y Contractual. La pagina define FASE. */
trait UsaTableroFase
{
    use WithPagination;

    public string $modo = 'orden';

    public ?string $tipo = null;

    public ?string $categoria = null;

    public ?string $ronda = null;

    public ?string $estado = null;

    public ?string $anio = null;

    public ?string $texto = null;

    public int $porPagina = 10;

    /** @var array<int, int> procesos de la Matriz de seguimiento con el detalle por establecimiento desplegado */
    public array $abiertos = [];

    public static function canAccess(): bool
    {
        return app(ServicioTableroFase::class)->puedeVer(auth()->user(), static::FASE);
    }

    public function updated($propiedad): void
    {
        $this->resetPage();
    }

    public function cambiarModo(string $modo): void
    {
        $this->modo = ServicioTableroFase::modoValido($modo, static::FASE);
        $this->reset('estado', 'anio', 'abiertos');   // los estados que se ofrecen dependen del boton elegido
        $this->resetPage();
    }

    /** Despliega o recoge el detalle por establecimiento de un contrato de la matriz. */
    public function alternar(int $procesoId): void
    {
        $this->abiertos = in_array($procesoId, $this->abiertos, true)
            ? array_values(array_diff($this->abiertos, [$procesoId]))
            : [...$this->abiertos, $procesoId];
    }

    public function limpiar(): void
    {
        $this->reset('tipo', 'categoria', 'ronda', 'estado', 'anio', 'texto');
        $this->resetPage();
    }

    private function filtros(): array
    {
        return ['modo' => $this->modo, 'tipo' => $this->tipo, 'categoria' => $this->categoria, 'ronda' => $this->ronda, 'estado' => $this->estado, 'anio' => $this->anio, 'texto' => $this->texto];
    }

    protected function getHeaderActions(): array
    {
        $descargar = function (string $formato) {
            $filas = app(ServicioTableroFase::class)->filasExportacion(auth()->user(), static::FASE, $this->filtros());
            $nombre = 'tablero_'.static::FASE.'_'.$this->modo.'_'.now()->format('Ymd_His');
            if ($formato === 'xlsx') {
                $ruta = ServicioTableroFase::esMatriz(static::FASE, $this->modo)
                    ? app(ServicioTableroFase::class)->generarExcelMatriz(auth()->user(), $this->filtros())
                    : app(ServicioTableroFase::class)->generarExcel($filas, 'Tablero '.static::FASE);

                return response()->download($ruta, $nombre.'.xlsx', ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(true);
            }

            return response()->streamDownload(function () use ($filas) {
                $salida = fopen('php://output', 'w');
                fwrite($salida, "\xEF\xBB\xBF"); // BOM: Excel abre bien las tildes
                foreach ($filas as $fila) {
                    fputcsv($salida, $fila, ';');
                }
                fclose($salida);
            }, $nombre.'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
        };

        return [
            Action::make('exportarExcel')->label('Exportar a Excel')->icon('heroicon-m-table-cells')->action(fn () => $descargar('xlsx')),
            Action::make('exportar')->label('Exportar a CSV')->icon('heroicon-m-arrow-down-tray')->action(fn () => $descargar('csv')),
        ];
    }

    protected function getViewData(): array
    {
        $servicio = app(ServicioTableroFase::class);
        $usuario = auth()->user();

        $procesos = $servicio->procesos($usuario, static::FASE, $this->filtros(), in_array($this->porPagina, [10, 25], true) ? $this->porPagina : 10);
        $matriz = ServicioTableroFase::esMatriz(static::FASE, $this->modo);
        $detalles = [];
        if ($matriz) {
            foreach ($procesos as $p) {
                if (in_array((int) $p->id, $this->abiertos, true)) {
                    $detalles[(int) $p->id] = $servicio->detalleEstablecimientos($usuario, (int) $p->id);
                }
            }
        }

        return [
            'matriz' => $matriz,
            'detalles' => $detalles,
            'fase' => static::FASE,
            'modo' => $this->modo,
            'modos' => ServicioTableroFase::modos(static::FASE),
            'sinOrden' => ServicioTableroFase::sinOrden(static::FASE, $this->modo),
            'procesos' => $procesos,
            'cifras' => $servicio->cifras($usuario, static::FASE, $this->filtros()),
            'opciones' => $servicio->opciones($usuario, static::FASE, $this->modo),
            'puedeAbrir' => $usuario->tienePermiso('procesos.ver'),
        ];
    }
}
