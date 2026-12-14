<?php

namespace App\Filament\Resources\Procesos\RelationManagers;

use App\Models\DistribucionParcial;
use App\Services\ServicioCargaEntregas;
use App\Services\ServicioDocumento;
use App\Services\ServicioEstadosEntrega;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

/**
 * Estado de cada entrega (establecimiento + parcial) de la distribucion del proceso. El Administrador de Contrato asignado
 * selecciona entregas (filtrando por item, parcial o estado) y les cambia el estado de una vez; los cambios quedan en un historial.
 */
class EstadosEntregaRelationManager extends RelationManager
{
    protected static string $relationship = 'parcialesEntrega';

    protected static ?string $title = 'Estados de entrega';

    protected static bool $isLazy = false;

    public function isReadOnly(): bool
    {
        return true;
    }

    public static function canViewForRecord(\Illuminate\Database\Eloquent\Model $ownerRecord, string $pageClass): bool
    {
        return DB::table('distribucion_parciales')->where('proceso_id', $ownerRecord->getKey())->exists();
    }

    private function puedeGestionar(): bool
    {
        return app(ServicioEstadosEntrega::class)->puedeGestionar($this->getOwnerRecord(), auth()->user());
    }

    /** @return array<string, string> etapa => nombre para elegir en los formularios */
    private function opcionesDeEtapa(): array
    {
        $servicio = app(ServicioCargaEntregas::class);
        $r = [];
        foreach ([ServicioCargaEntregas::ETAPA_ORDEN, ServicioCargaEntregas::ETAPA_REAL, ServicioCargaEntregas::ETAPA_LIBERACION] as $etapa) {
            $cfg = $servicio->etapa($etapa);
            $r[$etapa] = "{$cfg['nombre']} ({$cfg['estado_desde']} → {$cfg['estado_hacia']})";
        }

        return $r;
    }

    /** Un solo boton para descargar la plantilla y otro para cargar el archivo: se elige la etapa en el formulario. @return array<int, Action> */
    private function accionesDeCarga(): array
    {
        $servicio = app(ServicioCargaEntregas::class);
        $visible = fn () => $servicio->puedeCargar($this->getOwnerRecord(), auth()->user());
        $ayuda = fn (Get $get) => filled($get('etapa')) ? $servicio->etapa((string) $get('etapa'))['descripcion'] : 'Elija la etapa para ver qué hace.';

        return [
            Action::make('descargar_plantilla')
                ->label('Descargar plantilla')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->visible($visible)
                ->modalHeading('Descargar plantilla')
                ->modalDescription('Elija la etapa: la plantilla trae una fila por entrega (parcial, con su cantidad) que está en el estado anterior.')
                ->modalSubmitActionLabel('Descargar')
                ->schema([
                    Select::make('etapa')->label('Etapa')->options(fn () => $this->opcionesDeEtapa())->required(),
                ])
                ->action(function (array $data) {
                    $cfg = app(ServicioCargaEntregas::class)->etapa((string) $data['etapa']);
                    $ruta = app(ServicioCargaEntregas::class)->plantilla($this->getOwnerRecord(), (string) $data['etapa']);

                    return response()->download($ruta, $cfg['archivo_plantilla'], [
                        'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    ])->deleteFileAfterSend(true);
                }),
            Action::make('cargar_datos')
                ->label('Cargar archivo')
                ->icon('heroicon-o-arrow-up-tray')
                ->visible($visible)
                ->modalHeading('Cargar archivo de entregas')
                ->modalSubmitActionLabel('Cargar')
                ->schema([
                    Select::make('etapa')->label('Etapa')->options(fn () => $this->opcionesDeEtapa())->required()->live()
                        ->helperText($ayuda),
                    FileUpload::make('excel')->label('Excel con los datos (.xlsx)')
                        ->disk(ServicioDocumento::DISCO)->directory('temporal')->visibility('private')
                        ->acceptedFileTypes(['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])
                        ->storeFileNamesIn('nombre_excel')->required(),
                    FileUpload::make('pdf')
                        ->label(fn (Get $get) => filled($get('etapa')) ? $servicio->etapa((string) $get('etapa'))['pdf_etiqueta'] : 'Documento de respaldo (PDF)')
                        ->disk(ServicioDocumento::DISCO)->directory('temporal')->visibility('private')
                        ->acceptedFileTypes(['application/pdf'])
                        ->multiple()->maxFiles(20)
                        ->storeFileNamesIn('nombre_pdf')
                        ->required(fn (Get $get) => filled($get('etapa')) && $servicio->etapa((string) $get('etapa'))['pdf_obligatorio']),
                ])
                ->action(function (array $data) {
                    $etapa = (string) $data['etapa'];
                    $cfg = app(ServicioCargaEntregas::class)->etapa($etapa);
                    $un = fn ($v) => is_array($v) ? (string) (array_values($v)[0] ?? '') : (string) $v;
                    $excel = $un($data['excel'] ?? '');
                    $rutasPdf = array_values(array_filter((array) ($data['pdf'] ?? []), fn ($r) => (string) $r !== ''));
                    $nombresPdf = (array) ($data['nombre_pdf'] ?? []);
                    $pdfs = array_map(fn ($r) => [(string) $r, (string) ($nombresPdf[$r] ?? basename((string) $r))], $rutasPdf);
                    try {
                        $r = app(ServicioCargaEntregas::class)->cargar(
                            $this->getOwnerRecord(), auth()->user(), $etapa,
                            [$excel, $un($data['nombre_excel'] ?? basename($excel))], $pdfs,
                        );
                    } catch (DomainException $e) {
                        Notification::make()->title("No se cargó: {$cfg['nombre']}")
                            ->body(new HtmlString(nl2br(e($e->getMessage()))))->danger()->persistent()->send();

                        return;
                    }
                    $avisos = [];
                    if ($r['pendientes'] > 0) {
                        $avisos[] = "Quedan {$r['pendientes']} entrega(s) «".ServicioEstadosEntrega::ESTADOS[$cfg['desde']]."»: faltan otros establecimientos por incluir.";
                    }
                    if ($r['omitidas'] !== []) {
                        $avisos[] = count($r['omitidas']).' fila(s) se saltaron y conservan su estado: '.implode(' | ', array_slice($r['omitidas'], 0, 3)).(count($r['omitidas']) > 3 ? ' …' : '');
                    }
                    if ($r['advertencias'] !== []) {
                        $avisos[] = count($r['advertencias']).' advertencia(s) de datos descriptivos: '.implode(' | ', array_slice($r['advertencias'], 0, ServicioCargaEntregas::MAX_MENSAJES)).(count($r['advertencias']) > ServicioCargaEntregas::MAX_MENSAJES ? ' …' : '');
                    }
                    Notification::make()->title("{$cfg['nombre']} cargada: {$r['actualizadas']} entrega(s) {$cfg['resultado']}")
                        ->body(new HtmlString(nl2br(e(implode("\n", $avisos)))))
                        ->success()->persistent($avisos !== [])->send();
                }),
        ];
    }

    public function table(Table $table): Table
    {
        $items = DB::table('proceso_items')->where('proceso_id', $this->getOwnerRecord()->getKey())->orderBy('numero_linea')->pluck('cum', 'id')->all();
        $maxParcial = (int) DB::table('distribucion_parciales')->where('proceso_id', $this->getOwnerRecord()->getKey())->max('numero_parcial');

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['linea.establecimiento', 'linea.distribucion.item']))
            ->defaultSort('id')
            ->description(fn () => app(ServicioEstadosEntrega::class)->textoResumen((int) $this->getOwnerRecord()->getKey()))
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(50)
            ->emptyStateHeading('La distribución todavía no tiene entregas')
            ->columns([
                TextColumn::make('linea.distribucion.item.cum')->label('CUM')->searchable(),
                TextColumn::make('linea.establecimiento.codigo')->label('Código')->searchable(),
                TextColumn::make('linea.establecimiento.entidad')->label('Establecimiento')->wrap()->limit(60)->searchable(),
                TextColumn::make('linea.establecimiento.provincia')->label('Provincia'),
                TextColumn::make('numero_parcial')->label('Parcial')->sortable(),
                TextColumn::make('cantidad')->label('Cantidad')->numeric(thousandsSeparator: '.', decimalSeparator: ',')->sortable(),
                TextColumn::make('estado')->label('Estado')->badge()->sortable()
                    ->formatStateUsing(fn (string $state) => ServicioEstadosEntrega::ESTADOS[$state] ?? $state)
                    ->color(fn (string $state) => ServicioEstadosEntrega::COLORES[$state] ?? 'gray'),
                TextColumn::make('lote')->label('Lote')->placeholder('-')->toggleable(),
                TextColumn::make('fecha_entrega')->label('Entrega programada')->date('d/m/Y')->placeholder('-')->toggleable(),
                TextColumn::make('fecha_vencimiento_lote')->label('Vence lote')->date('d/m/Y')->placeholder('-')->toggleable(),
                TextColumn::make('fecha_entrega_real')->label('Entrega real')->date('d/m/Y')->placeholder('-')->toggleable(),
                TextColumn::make('estado_actualizado_at')->label('Actualizado')->dateTime('d/m/Y H:i')->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                ...$this->accionesDeCarga(),
            ])
            ->filters([
                SelectFilter::make('item')->label('Ítem (CUM)')->options($items)
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('linea.distribucion', fn (Builder $d) => $d->where('proceso_item_id', (int) $data['value']))
                        : $query),
                SelectFilter::make('estado')->label('Estado')->options(ServicioEstadosEntrega::ESTADOS),
                SelectFilter::make('numero_parcial')->label('Parcial')
                    ->options($maxParcial > 0 ? array_combine(range(1, $maxParcial), array_map(fn ($n) => "Parcial {$n}", range(1, $maxParcial))) : []),
            ])
            ->recordActions([
                Action::make('historial')
                    ->label('Historial')
                    ->icon('heroicon-o-clock')
                    ->color('gray')
                    ->modalHeading(fn (DistribucionParcial $record) => 'Historial de la entrega (parcial '.$record->numero_parcial.')')
                    ->modalContent(fn (DistribucionParcial $record) => view('procesos.estados_historial', [
                        'historial' => app(ServicioEstadosEntrega::class)->historial((int) $record->id),
                    ]))
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar'),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('cambiar_estado')
                        ->label('Cambiar estado')
                        ->icon('heroicon-o-arrow-path')
                        ->visible(fn () => $this->puedeGestionar())
                        ->modalHeading('Cambiar el estado de las entregas seleccionadas')
                        ->modalDescription('Se aplica a todas las entregas seleccionadas (todo o nada). «Con novedad» y «Rechazado» exigen observación.')
                        ->deselectRecordsAfterCompletion()
                        ->schema([
                            Select::make('estado')->label('Nuevo estado')->options(ServicioEstadosEntrega::ESTADOS)->required(),
                            Textarea::make('observacion')->label('Observación (obligatoria en «Con novedad» y «Rechazado»)')->rows(3)->maxLength(2000),
                        ])
                        ->action(function (Collection $records, array $data) {
                            try {
                                $n = app(ServicioEstadosEntrega::class)->cambiarEstado(
                                    $this->getOwnerRecord(), auth()->user(), $records->pluck('id')->all(),
                                    (string) $data['estado'], $data['observacion'] ?? null,
                                );
                            } catch (DomainException $e) {
                                Notification::make()->title('No se cambió el estado')->body($e->getMessage())->danger()->persistent()->send();

                                return;
                            }
                            Notification::make()->title("Estado actualizado en {$n} entrega(s)")->success()->send();
                        }),
                ]),
            ]);
    }
}
