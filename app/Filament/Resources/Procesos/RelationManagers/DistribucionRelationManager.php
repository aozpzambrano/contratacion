<?php

namespace App\Filament\Resources\Procesos\RelationManagers;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Models\ProcesoItem;
use App\Models\TipoDocumento;
use App\Services\ServicioDistribucion;
use App\Services\ServicioDocumento;
use App\Services\ServicioEstadosEntrega;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Illuminate\Support\HtmlString;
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

    /** La pestaña aparece cuando ya se cargó el distributivo (Excel) de algún ítem del proceso; la Unidad Requirente no la ve. */
    public static function canViewForRecord(\Illuminate\Database\Eloquent\Model $ownerRecord, string $pageClass): bool
    {
        if (auth()->user()?->tieneRol('UNIDAD_REQUIRENTE')) {
            return false;
        }
        // el Administrador de datos la ve siempre que el proceso tenga ítems: ahí comprueba qué ítems ya tienen distribución y la carga
        if (auth()->user()?->tieneRol(\App\Models\Proceso::ROL_CARGA_DATOS)) {
            return \Illuminate\Support\Facades\DB::table('proceso_items')->where('proceso_id', $ownerRecord->getKey())->exists();
        }

        return \Illuminate\Support\Facades\DB::table('distribuciones')->where('proceso_id', $ownerRecord->getKey())->exists();
    }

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
                TextColumn::make('cum')->label('CUM/CUDIM'),
                TextColumn::make('descripcion')->label('Ítem')->wrap()->limit(80),
                TextColumn::make('cantidad')->label('Cantidad del ítem')->numeric(thousandsSeparator: '.', decimalSeparator: ','),
                TextColumn::make('estado_distribucion')->label('Distribución')->badge()
                    ->visible(fn () => auth()->user()?->tieneRol(\App\Models\Proceso::ROL_CARGA_DATOS) ?? false)
                    ->state(fn (ProcesoItem $record) => $record->distribucion ? 'Registrada' : 'Sin distribución')
                    ->color(fn (string $state) => $state === 'Registrada' ? 'success' : 'warning'),
                TextColumn::make('distribucion.total_establecimientos')->label('Establecimientos')->placeholder('-')->numeric(thousandsSeparator: '.', decimalSeparator: ','),
                TextColumn::make('distribucion.numero_entregas')->label('Entregas (parciales)')->placeholder('-'),
                TextColumn::make('avance')->label('Avance de entregas')
                    ->state(function (ProcesoItem $record) {
                        if (! $record->distribucion) {
                            return '-';
                        }
                        $servicio = app(ServicioEstadosEntrega::class);
                        $r = $servicio->resumenItem((int) $record->id);
                        $a = $servicio->avanceItem((int) $record->id);

                        return "{$a['completos']} de {$a['establecimientos']} establecimientos completos · {$a['entregadas']} de {$a['entregas']} entregas (parciales) entregadas".($r['LIBERADO'] && ServicioEstadosEntrega::liberacionHabilitada() ? ", {$r['LIBERADO']} liberadas" : '')
                            .($r['EN_TRANSITO'] ? ", {$r['EN_TRANSITO']} en tránsito" : '')
                            .($r['CON_NOVEDAD'] ? ", {$r['CON_NOVEDAD']} con novedad" : '').($r['RECHAZADO'] ? ", {$r['RECHAZADO']} rechazadas" : '');
                    })->wrap(),
                TextColumn::make('liberado')->label('Estado del ítem')->badge()->visible(fn () => ServicioEstadosEntrega::liberacionHabilitada())
                    ->state(fn (ProcesoItem $record) => app(ServicioEstadosEntrega::class)->estadoItem((int) $record->id) === 'LIBERADO' ? 'Liberado' : '-')
                    ->color(fn (string $state) => $state === 'Liberado' ? 'success' : 'gray'),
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
                Action::make('cargar_datos')
                    ->label('Cargar distribución')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->visible(fn (ProcesoItem $record) => $record->distribucion === null
                        && app(ServicioDistribucion::class)->puedeCargarDatos(auth()->user()))
                    ->modalHeading(fn (ProcesoItem $record) => "Cargar la distribución del ítem {$record->cum}")
                    ->modalDescription('Suba el Excel (.xlsx) del distributivo de este ítem. Se valida completo, igual que al remitir los documentos; si algo no cuadra no se guarda nada.')
                    ->modalSubmitActionLabel('Cargar')
                    ->schema([
                        FileUpload::make('archivo')
                            ->label('Distributivo (Excel .xlsx)')
                            ->disk(ServicioDocumento::DISCO)
                            ->directory('temporal')
                            ->visibility('private')
                            ->acceptedFileTypes(TipoDocumento::where('codigo', 'DISTRIBUTIVO')->first()?->mimesPermitidos()
                                ?: ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                            ->storeFileNamesIn('nombre_original')
                            ->required(),
                    ])
                    ->action(function (array $data, ProcesoItem $record) {
                        $ruta = is_array($data['archivo']) ? (string) array_values($data['archivo'])[0] : (string) $data['archivo'];
                        $nombre = $data['nombre_original'] ?? basename($ruta);
                        $nombre = is_array($nombre) ? (string) array_values($nombre)[0] : (string) $nombre;
                        try {
                            app(ServicioDistribucion::class)->cargarDatos($this->getOwnerRecord(), $record, auth()->user(), $ruta, $nombre);
                        } catch (DomainException $e) {
                            Notification::make()->title('No se cargó la distribución')
                                ->body(new HtmlString(nl2br(e($e->getMessage()))))->danger()->persistent()->send();

                            return;
                        }
                        Notification::make()->title('Distribución cargada')->success()->send();
                        $this->redirect(ViewProceso::getUrl(['record' => $this->getOwnerRecord()]), navigate: false);
                    }),
                Action::make('reemplazar')
                    ->label('Reemplazar distribución')
                    ->icon('heroicon-o-arrow-path')
                    ->color('warning')
                    ->visible(fn (ProcesoItem $record) => $record->distribucion !== null
                        && app(ServicioDistribucion::class)->puedeReemplazar($this->getOwnerRecord(), auth()->user()))
                    ->modalHeading(fn (ProcesoItem $record) => "Reemplazar la distribución del ítem {$record->cum}")
                    ->modalDescription('Suba el Excel (.xlsx) corregido de este ítem y registre la novedad. Se valida completo; si algo no cuadra no cambia nada. El distributivo anterior queda en el historial.')
                    ->modalSubmitActionLabel('Reemplazar')
                    ->schema([
                        FileUpload::make('archivo')
                            ->label('Distributivo corregido (Excel .xlsx)')
                            ->disk(ServicioDocumento::DISCO)
                            ->directory('temporal')
                            ->visibility('private')
                            ->acceptedFileTypes(TipoDocumento::where('codigo', 'DISTRIBUTIVO')->first()?->mimesPermitidos()
                                ?: ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                            ->storeFileNamesIn('nombre_original')
                            ->required(),
                        Textarea::make('novedad')
                            ->label('Novedad (qué se corrige y por qué)')
                            ->required()->minLength(10)->maxLength(2000)->rows(3),
                    ])
                    ->action(function (array $data, ProcesoItem $record) {
                        $ruta = is_array($data['archivo']) ? (string) array_values($data['archivo'])[0] : (string) $data['archivo'];
                        $nombre = $data['nombre_original'] ?? basename($ruta);
                        $nombre = is_array($nombre) ? (string) array_values($nombre)[0] : (string) $nombre;
                        try {
                            app(ServicioDistribucion::class)->reemplazar($this->getOwnerRecord(), $record, auth()->user(), $ruta, $nombre, (string) $data['novedad']);
                        } catch (DomainException $e) {
                            Notification::make()->title('No se reemplazó la distribución')
                                ->body(new HtmlString(nl2br(e($e->getMessage()))))->danger()->persistent()->send();

                            return;
                        }
                        Notification::make()->title('Distribución reemplazada')->success()->send();
                        $this->redirect(ViewProceso::getUrl(['record' => $this->getOwnerRecord()]), navigate: false);
                    }),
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
