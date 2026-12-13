<?php

namespace App\Filament\Resources\Procesos\RelationManagers;

use App\Models\ProcesoItem;
use App\Services\ServicioDistribucion;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Distribucion por establecimiento de cada item del proceso (se genera al cargar el Distributivo en Excel).
 * Sirve para comprobar que el archivo se cargo: muestra por item si tiene distribucion, a cuantos establecimientos
 * llega, en cuantas entregas, y permite ver el detalle y descargarlo.
 */
class DistribucionRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Distribución';

    protected static bool $isLazy = false;

    public function isReadOnly(): bool
    {
        return true;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with('distribucion.documento'))
            ->defaultSort('numero_linea')
            ->paginated(false)
            ->emptyStateHeading('El proceso no tiene ítems')
            ->columns([
                TextColumn::make('numero_linea')->label('Línea'),
                TextColumn::make('cum')->label('CUM'),
                TextColumn::make('descripcion')->label('Ítem')->wrap()->limit(80),
                TextColumn::make('cantidad')->label('Cantidad del ítem')->numeric(thousandsSeparator: '.', decimalSeparator: ','),
                TextColumn::make('estado_distribucion')->label('Distribución')->badge()
                    ->state(fn (ProcesoItem $record) => $record->distribucion ? 'Generada' : 'Sin distribución')
                    ->color(fn (string $state) => $state === 'Generada' ? 'success' : 'gray'),
                TextColumn::make('distribucion.total_establecimientos')->label('Establecimientos')->placeholder('-')->numeric(thousandsSeparator: '.', decimalSeparator: ','),
                TextColumn::make('distribucion.numero_entregas')->label('Entregas')->placeholder('-'),
                TextColumn::make('distribucion.documento.titulo')->label('Archivo')->placeholder('-')->wrap()->limit(40),
            ])
            ->recordActions([
                Action::make('detalle')
                    ->label('Ver distribución')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->visible(fn (ProcesoItem $record) => $record->distribucion !== null)
                    ->modalHeading(fn (ProcesoItem $record) => "Distribución del ítem {$record->cum}")
                    ->modalContent(fn (ProcesoItem $record) => view('procesos.distribucion', ['item' => $record, 'distribucion' => $record->distribucion]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->modalWidth('7xl'),
                Action::make('descargar')
                    ->label('Descargar Excel')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->visible(fn (ProcesoItem $record) => $record->distribucion !== null)
                    ->action(function (ProcesoItem $record) {
                        $ruta = app(ServicioDistribucion::class)->exportar($record->distribucion);

                        return response()->download($ruta, 'distribucion_'.preg_replace('/[^A-Za-z0-9_-]+/', '_', $record->cum).'.xlsx', [
                            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        ])->deleteFileAfterSend(true);
                    }),
            ]);
    }
}
