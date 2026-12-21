<?php

namespace App\Filament\Resources\Procesos\RelationManagers;

use App\Models\DistribucionParcial;
use App\Services\ServicioCargaEntregas;
use App\Services\ServicioDocumento;
use App\Services\ServicioReporteEntregas;
use App\Services\ServicioVisitasInSitu;
use App\Services\ServicioEstadosEntrega;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Grouping\Group;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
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
        // solo cuando el proceso ya tiene Administrador de Contrato asignado (y con distribucion); la Unidad Requirente no la ve
        if (auth()->user()?->tieneRol('UNIDAD_REQUIRENTE')) {
            return false;
        }

        return DB::table('distribucion_parciales')->where('proceso_id', $ownerRecord->getKey())->exists()
            && DB::table('asignaciones_proceso as a')->join('roles as r', 'r.id', '=', 'a.rol_id')
                ->where('a.proceso_id', $ownerRecord->getKey())->where('a.activo', true)->where('r.codigo', 'ADMIN_CONTRATO')->exists();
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
        foreach (array_filter([ServicioCargaEntregas::ETAPA_ORDEN, ServicioEstadosEntrega::liberacionHabilitada() ? ServicioCargaEntregas::ETAPA_LIBERACION : null]) as $etapa) {
            $cfg = $servicio->etapa($etapa);
            $r[$etapa] = "{$cfg['nombre']} ({$cfg['estado_desde']} → {$cfg['estado_hacia']})".($etapa === ServicioCargaEntregas::ETAPA_LIBERACION ? ' · Acta de Liberación' : '');
        }

        return $r;
    }

    /** Un solo boton para descargar la plantilla y otro para cargar el archivo: se elige la etapa en el formulario. @return array<int, Action> */
    private function accionesDeCarga(): array
    {
        $servicio = app(ServicioCargaEntregas::class);
        $visible = fn () => $servicio->puedeCargar($this->getOwnerRecord(), auth()->user());
        $ayuda = fn (Get $get) => filled($get('etapa')) ? $servicio->etapa((string) $get('etapa'))['descripcion'] : null;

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
                        ->visible(fn (Get $get) => blank($get('etapa')) || ($servicio->etapa((string) $get('etapa'))['pdf_visible'] ?? true))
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
                    if (($r['visitas'] ?? 0) > 0) {
                        $avisos[] = "Visita in situ: {$r['visitas']} establecimiento(s) registrado(s) o actualizado(s).";
                    }
                    Notification::make()->title("{$cfg['nombre']} cargada: {$r['actualizadas']} entrega(s) {$cfg['resultado']}")
                        ->body(new HtmlString(nl2br(e(implode("\n", $avisos)))))
                        ->success()->persistent($avisos !== [])->send();
                }),
        ];
    }

    /** @return array<int, \Filament\Schemas\Components\Component|\Filament\Forms\Components\Field> */
    private function camposCorreccion(): array
    {
        return [
            DatePicker::make('fecha')->label('Fecha real de entrega')->required()->native(false)->displayFormat('d/m/Y')
                ->maxDate(now(ServicioEstadosEntrega::ZONA_HORARIA)->toDateString()),
            Textarea::make('observacion')->label('Observación (qué ocurrió, p. ej. llegó otro día)')->required()->minLength(5)->maxLength(2000)->rows(3),
        ];
    }

    private function corregirFecha(array $ids, array $data): void
    {
        try {
            $n = app(ServicioEstadosEntrega::class)->corregirFechaReal(
                $this->getOwnerRecord(), auth()->user(), $ids, (string) $data['fecha'], (string) ($data['observacion'] ?? ''),
            );
        } catch (DomainException $e) {
            Notification::make()->title('No se corrigió la fecha real')->body($e->getMessage())->danger()->persistent()->send();

            return;
        }
        Notification::make()->title("Fecha real de entrega corregida en {$n} entrega(s)")->success()->send();
    }

    private function accionCorregirFecha(): Action
    {
        return Action::make('corregir_fecha_real')
            ->label('Corregir fecha real')
            ->icon('heroicon-o-calendar-days')
            ->color('warning')
            ->visible(fn (DistribucionParcial $record) => $record->estado === 'ENTREGADO' && $this->puedeGestionar())
            ->modalHeading('Corregir la fecha real de entrega')
            ->modalDescription('La entrega pasó a «Entregado» sola, con la fecha de entrega programada. Si llegó otro día, indique la fecha real y qué ocurrió.')
            ->fillForm(fn (DistribucionParcial $record) => ['fecha' => $record->fecha_entrega_real?->toDateString() ?? $record->fecha_entrega?->toDateString()])
            ->schema($this->camposCorreccion())
            ->action(fn (DistribucionParcial $record, array $data) => $this->corregirFecha([(int) $record->id], $data));
    }

    private function accionCantidadEntregada(): Action
    {
        return Action::make('cantidad_entregada')
            ->label('Cantidad entregada')
            ->icon('heroicon-o-calculator')
            ->color('warning')
            ->visible(fn (DistribucionParcial $record) => in_array($record->estado, ['ENTREGADO', 'LIBERADO', 'CON_NOVEDAD'], true) && $this->puedeGestionar())
            ->modalHeading('Registrar la cantidad realmente entregada')
            ->modalDescription(fn (DistribucionParcial $record) => 'Por defecto se da por entregada la cantidad programada ('.number_format($record->cantidad, 0, ',', '.').'). Si llegó otra cantidad (menos, o más si se entregó el total del establecimiento de una vez), indique cuánto y qué ocurrió. Entre todos sus parciales no puede superar lo que le corresponde al establecimiento.')
            ->fillForm(fn (DistribucionParcial $record) => ['cantidad_entregada' => $record->cantidad_entregada ?? $record->cantidad])
            ->schema([
                TextInput::make('cantidad_entregada')->label('Cantidad entregada')->numeric()->integer()->minValue(0)->required(),
                Textarea::make('observacion')->label('Observación (qué ocurrió)')->required()->minLength(5)->maxLength(2000)->rows(3),
            ])
            ->action(function (DistribucionParcial $record, array $data) {
                try {
                    app(ServicioEstadosEntrega::class)->corregirCantidadEntregada(
                        $this->getOwnerRecord(), auth()->user(), (int) $record->id, (int) $data['cantidad_entregada'], (string) ($data['observacion'] ?? ''),
                    );
                } catch (DomainException $e) {
                    Notification::make()->title('No se registró la cantidad entregada')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }
                Notification::make()->title('Cantidad entregada registrada')->success()->send();
            });
    }

    /** @var array<int, array<string, mixed>>|null */
    private ?array $visitasCache = null;

    /** Visitas in situ por establecimiento del proceso (se carga una vez por pantalla). */
    private function visitas(): array
    {
        return $this->visitasCache ??= app(ServicioVisitasInSitu::class)->establecimientos((int) $this->getOwnerRecord()->getKey());
    }

    private function puedeVisitas(): bool
    {
        return app(ServicioVisitasInSitu::class)->puedeRegistrar($this->getOwnerRecord(), auth()->user());
    }

    private function accionVisita(): Action
    {
        return Action::make('visita_in_situ')
            ->label('Visita in situ')
            ->icon('heroicon-o-map-pin')
            ->color('info')
            ->visible(fn () => $this->puedeVisitas())
            ->modalHeading(fn (DistribucionParcial $record) => 'Visita in situ: '.$record->linea->establecimiento->codigo.' - '.$record->linea->establecimiento->entidad)
            ->modalDescription('Se registra una sola visita por establecimiento (aplica a todas sus entregas). Puede corregirla después.')
            ->fillForm(fn (DistribucionParcial $record) => [
                'fecha' => $this->visitas()[(int) $record->linea->establecimiento_id]['fecha'] ?? null,
                'observacion' => $this->visitas()[(int) $record->linea->establecimiento_id]['observacion'] ?? null,
            ])
            ->schema([
                DatePicker::make('fecha')->label('Fecha de la visita in situ')->required()->native(false)->displayFormat('d/m/Y'),
                Textarea::make('observacion')->label('Observación (opcional)')->maxLength(ServicioVisitasInSitu::MAX_OBSERVACION)->rows(3),
            ])
            ->action(function (DistribucionParcial $record, array $data) {
                try {
                    $corregida = app(ServicioVisitasInSitu::class)->registrar(
                        $this->getOwnerRecord(), auth()->user(), (int) $record->linea->establecimiento_id,
                        $data['fecha'] ?? null, $data['observacion'] ?? null,
                    );
                } catch (DomainException $e) {
                    Notification::make()->title('No se registró la visita in situ')->body($e->getMessage())->danger()->persistent()->send();

                    return;
                }
                $this->visitasCache = null;
                Notification::make()->title($corregida ? 'Visita in situ actualizada' : 'Visita in situ registrada')->success()->send();
            });
    }

    private function accionReporte(): Action
    {
        return Action::make('reporte_entregas')
            ->label('Descargar reporte (Excel)')
            ->icon('heroicon-o-arrow-down-tray')
            ->color('gray')
            ->action(function () {
                $ruta = app(ServicioReporteEntregas::class)->generar((int) $this->getOwnerRecord()->getKey());

                return response()->download($ruta, 'reporte_entregas_'.($this->getOwnerRecord()->codigo ?? $this->getOwnerRecord()->getKey()).'.xlsx', [
                    'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                ])->deleteFileAfterSend(true);
            });
    }

    private function accionCorregirFechaMasiva(): BulkAction
    {
        return BulkAction::make('corregir_fecha_real_masiva')
            ->label('Corregir fecha real de entrega')
            ->icon('heroicon-o-calendar-days')
            ->visible(fn () => $this->puedeGestionar())
            ->modalHeading('Corregir la fecha real de las entregas seleccionadas')
            ->modalDescription('Solo entregas «Entregado». Se aplica a todas (todo o nada) con la misma fecha y observación.')
            ->deselectRecordsAfterCompletion()
            ->schema($this->camposCorreccion())
            ->action(fn (Collection $records, array $data) => $this->corregirFecha($records->pluck('id')->map(fn ($i) => (int) $i)->all(), $data));
    }

    /** Agrupa las entregas (parciales) por establecimiento: una cabecera por establecimiento con su avance. */
    private function grupoEstablecimiento(): Group
    {
        $procesoId = (int) $this->getOwnerRecord()->getKey();
        $cache = null;
        $conteo = function () use (&$cache, $procesoId) {
            return $cache ??= app(ServicioEstadosEntrega::class)->entregasPorEstablecimiento($procesoId);
        };

        return Group::make('establecimiento')
            ->label('Establecimiento')
            ->collapsible()
            ->getKeyFromRecordUsing(fn (DistribucionParcial $r) => (string) $r->linea->establecimiento_id)
            ->getTitleFromRecordUsing(fn (DistribucionParcial $r) => $r->linea->establecimiento->codigo.' - '.$r->linea->establecimiento->entidad)
            ->getDescriptionFromRecordUsing(function (DistribucionParcial $r) use ($conteo) {
                $c = $conteo()[(int) $r->linea->establecimiento_id] ?? ['total' => 0, 'entregadas' => 0];

                $v = $this->visitas()[(int) $r->linea->establecimiento_id]['fecha'] ?? null;

                return "{$c['total']} entrega(s) (parciales) · {$c['entregadas']} entregada(s) · Visita in situ: ".($v ? date('d/m/Y', strtotime((string) $v)) : 'pendiente');
            })
            ->orderQueryUsing(fn (Builder $query, string $direction) => $query->orderBy(
                DB::raw('(select l.establecimiento_id from distribucion_lineas l where l.id = distribucion_parciales.linea_id)'), $direction))
            ->scopeQueryByKeyUsing(fn (Builder $query, string $key) => $query->whereHas('linea', fn (Builder $l) => $l->where('establecimiento_id', (int) $key)));
    }

    public function table(Table $table): Table
    {
        $items = DB::table('proceso_items')->where('proceso_id', $this->getOwnerRecord()->getKey())->orderBy('numero_linea')->pluck('cum', 'id')->all();
        $maxParcial = (int) DB::table('distribucion_parciales')->where('proceso_id', $this->getOwnerRecord()->getKey())->max('numero_parcial');

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['linea.establecimiento', 'linea.distribucion.item']))
            ->defaultSort('id')
            ->groups([
                $this->grupoEstablecimiento(),
                Group::make('estado')->label('Estado')->collapsible()
                    ->getTitleFromRecordUsing(fn (DistribucionParcial $r) => ServicioEstadosEntrega::ESTADOS[$r->estado] ?? $r->estado),
                Group::make('numero_parcial')->label('Parcial')->collapsible()
                    ->getTitleFromRecordUsing(fn (DistribucionParcial $r) => 'Parcial '.$r->numero_parcial),
            ])
            ->defaultGroup('establecimiento')
            ->groupingDirectionSettingHidden()
            ->description(fn () => app(ServicioEstadosEntrega::class)->textoResumen((int) $this->getOwnerRecord()->getKey()).' · '.app(ServicioVisitasInSitu::class)->textoResumen((int) $this->getOwnerRecord()->getKey()))
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(50)
            ->emptyStateHeading('La distribución todavía no tiene entregas')
            ->columns([
                TextColumn::make('linea.distribucion.item.cum')->label('CUM/CUDIM')->searchable(),
                TextColumn::make('linea.establecimiento.codigo')->label('Código')->searchable(),
                TextColumn::make('linea.establecimiento.entidad')->label('Establecimiento')->wrap()->limit(60)->searchable(),
                TextColumn::make('linea.establecimiento.provincia')->label('Provincia'),
                TextColumn::make('numero_parcial')->label('Parcial')->sortable(),
                TextColumn::make('cantidad')->label('Cantidad')->numeric(thousandsSeparator: '.', decimalSeparator: ',')->sortable(),
                TextColumn::make('cantidad_entregada')->label('Cant. entregada')->numeric(thousandsSeparator: '.', decimalSeparator: ',')->placeholder('-')->sortable(),
                TextColumn::make('estado')->label('Estado')->badge()->sortable()
                    ->formatStateUsing(fn (string $state) => ServicioEstadosEntrega::ESTADOS[$state] ?? $state)
                    ->color(fn (string $state) => ServicioEstadosEntrega::COLORES[$state] ?? 'gray'),
                TextColumn::make('lote')->label('Lote')->placeholder('-')->toggleable(),
                TextColumn::make('fecha_entrega')->label('Entrega programada')->date('d/m/Y')->placeholder('-')->toggleable(),
                TextColumn::make('hora_entrega')->label('Hora de entrega')->time('H:i')->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('bultos')->label('Bultos/cajas')->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('fecha_vencimiento_lote')->label('Vence lote')->date('d/m/Y')->placeholder('-')->toggleable(),
                TextColumn::make('fecha_entrega_real')->label('Entrega real')->date('d/m/Y')->placeholder('-')->toggleable(),
                TextColumn::make('visita_in_situ')->label('Visita in situ')->toggleable()
                    ->state(function (DistribucionParcial $r) {
                        $v = $this->visitas()[(int) $r->linea->establecimiento_id] ?? null;

                        return $v && $v['fecha'] ? date('d/m/Y', strtotime((string) $v['fecha'])) : 'Pendiente';
                    })
                    ->badge()->color(fn (string $state) => $state === 'Pendiente' ? 'gray' : 'success')
                    ->tooltip(fn (DistribucionParcial $r) => $this->visitas()[(int) $r->linea->establecimiento_id]['observacion'] ?? null),
                TextColumn::make('estado_actualizado_at')->label('Actualizado')->dateTime('d/m/Y H:i')->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->headerActions([
                $this->accionReporte(),
                ...$this->accionesDeCarga(),
            ])
            ->filters([
                SelectFilter::make('item')->label('Ítem (CUM)')->options($items)
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('linea.distribucion', fn (Builder $d) => $d->where('proceso_item_id', (int) $data['value']))
                        : $query),
                SelectFilter::make('estado')->label('Estado')->options(ServicioEstadosEntrega::estadosVisibles()),
                SelectFilter::make('establecimiento')->label('Establecimiento')->searchable()
                    ->options(fn () => DB::table('distribucion_lineas as l')->join('establecimientos as e', 'e.id', '=', 'l.establecimiento_id')
                        ->join('distribuciones as d', 'd.id', '=', 'l.distribucion_id')->where('d.proceso_id', $this->getOwnerRecord()->getKey())
                        ->groupBy('e.id', 'e.codigo', 'e.entidad')->orderBy('e.entidad')->selectRaw("e.id, e.codigo || ' - ' || e.entidad as nombre")->pluck('nombre', 'id')->all())
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('linea', fn (Builder $l) => $l->where('establecimiento_id', (int) $data['value']))
                        : $query),
                SelectFilter::make('provincia')->label('Provincia')->searchable()
                    ->options(fn () => DB::table('distribucion_lineas as l')->join('establecimientos as e', 'e.id', '=', 'l.establecimiento_id')
                        ->join('distribuciones as d', 'd.id', '=', 'l.distribucion_id')->where('d.proceso_id', $this->getOwnerRecord()->getKey())
                        ->orderBy('e.provincia')->distinct()->pluck('e.provincia', 'e.provincia')->all())
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereHas('linea.establecimiento', fn (Builder $e) => $e->where('provincia', (string) $data['value']))
                        : $query),
                SelectFilter::make('numero_parcial')->label('Parcial')
                    ->options($maxParcial > 0 ? array_combine(range(1, $maxParcial), array_map(fn ($n) => "Parcial {$n}", range(1, $maxParcial))) : []),
            ])
            ->recordActions([
                $this->accionCorregirFecha(),
                $this->accionCantidadEntregada(),
                $this->accionVisita(),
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
                    $this->accionCorregirFechaMasiva(),
                    BulkAction::make('cambiar_estado')
                        ->label('Cambiar estado')
                        ->icon('heroicon-o-arrow-path')
                        ->visible(fn () => $this->puedeGestionar())
                        ->modalHeading('Cambiar el estado de las entregas seleccionadas')
                        ->modalDescription((ServicioEstadosEntrega::liberacionHabilitada() ? 'Solo «Liberado» (entregas ya «Entregado») y «Con novedad». ' : 'Solo «Con novedad». ').'«En tránsito» y «Entregado» se actualizan con el Excel y con la fecha de entrega. Se aplica a todas las seleccionadas (todo o nada); «Con novedad» exige observación.')
                        ->deselectRecordsAfterCompletion()
                        ->schema([
                            Select::make('estado')->label('Nuevo estado')
                                ->options(array_intersect_key(ServicioEstadosEntrega::ESTADOS, array_flip(ServicioEstadosEntrega::estadosMasivosActivos())))->required(),
                            Textarea::make('observacion')->label('Observación (obligatoria en «Con novedad»)')->rows(3)->maxLength(2000),
                        ])
                        ->action(function (Collection $records, array $data) {
                            if (! in_array((string) $data['estado'], ServicioEstadosEntrega::estadosMasivosActivos(), true)) {
                                Notification::make()->title('Estado no permitido en forma masiva')->danger()->send();

                                return;
                            }
                            $noEntregadas = $records->where('estado', '!=', 'ENTREGADO')->count();
                            if ($data['estado'] === 'LIBERADO' && $noEntregadas > 0) {
                                Notification::make()->title('No se cambió el estado')
                                    ->body("Hay {$noEntregadas} entrega(s) que no están «Entregado». Solo se libera lo ya entregado: quítelas de la selección.")
                                    ->danger()->persistent()->send();

                                return;
                            }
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
