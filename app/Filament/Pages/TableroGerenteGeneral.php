<?php

namespace App\Filament\Pages;

use App\Services\ServicioTablero;
use Filament\Actions\Action;
use Filament\Pages\Page;

/** Tablero Gerente General: items por columna (En contratación, Certificación, Devuelto, Comprado). Solo lectura. */
class TableroGerenteGeneral extends Page
{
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

    public string $orden = 'ranking';

    public bool $soloAlertas = false;

    public static function canAccess(): bool
    {
        return app(ServicioTablero::class)->puedeVer(auth()->user());
    }

    public function limpiar(): void
    {
        $this->reset('ronda', 'tipo', 'categoria', 'responsable', 'texto', 'soloAlertas');
        $this->orden = 'ranking';
    }

    private function filtros(): array
    {
        return [
            'ronda' => $this->ronda, 'tipo' => $this->tipo, 'categoria' => $this->categoria, 'responsable' => $this->responsable, 'texto' => $this->texto,
            'orden' => array_key_exists($this->orden, ServicioTablero::ORDENES) ? $this->orden : 'ranking',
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

        return [
            'datos' => $servicio->tablero($usuario, $this->filtros()),
            'opciones' => $servicio->opciones($usuario),
            'ordenes' => ServicioTablero::ORDENES,
            'corte' => now()->format('Y-m-d'),
        ];
    }
}
