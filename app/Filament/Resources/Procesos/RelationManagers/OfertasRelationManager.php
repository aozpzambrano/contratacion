<?php

namespace App\Filament\Resources\Procesos\RelationManagers;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Models\Oferta;
use App\Services\ServicioCorreccionDatos;
use App\Services\ServicioDocumento;
use App\Services\ServicioOferta;
use App\Services\ServicioProveedor;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Ofertas del proceso: solo el Administrador de datos las registra y corrige aqui (las demas personas, desde el flujo). */
class OfertasRelationManager extends RelationManager
{
    protected static string $relationship = 'ofertas';

    protected static ?string $title = 'Ofertas';

    protected static bool $isLazy = false;

    public function isReadOnly(): bool
    {
        return false;
    }

    public static function canViewForRecord(\Illuminate\Database\Eloquent\Model $ownerRecord, string $pageClass): bool
    {
        $usuario = auth()->user();

        return $usuario !== null && app(ServicioCorreccionDatos::class)->visible($ownerRecord, $usuario, 'ofertas');
    }

    /** Un renglon de precio por cada item del proceso, con los precios ya cargados de la oferta (si hay). */
    private function filasPrecios(array $actuales = []): array
    {
        return $this->getOwnerRecord()->items()->orderBy('numero_linea')->get()->map(fn ($i) => [
            'item_id' => $i->id, 'linea' => $i->numero_linea, 'descripcion' => $i->descripcion, 'cantidad' => (int) $i->cantidad,
            'precio' => $actuales[$i->id] ?? null,
        ])->values()->all();
    }

    private function campos(): array
    {
        $publicaciones = $this->getOwnerRecord()->publicaciones()->get()->mapWithKeys(fn ($p) => [$p->id => 'Publicación '.$p->secuencia.' — '.$p->codigo_nc])->all();

        return [
            Select::make('publicacion_id')->label('Publicación')->options($publicaciones)->required()
                ->helperText($publicaciones === [] ? 'Registre primero la publicación en la pestaña «Publicaciones».' : null),
            TextInput::make('identificacion')->label('RUC / Cédula')->maxLength(13)->required()->live(onBlur: true)
                ->afterStateUpdated(function ($state, Set $set) {
                    if ($p = app(ServicioProveedor::class)->porRuc($state)) {
                        $set('razon_social', $p->razon_social);
                    }
                }),
            TextInput::make('razon_social')->label('Razón Social')->maxLength(250)->required()
                ->readOnly(fn (Get $get): bool => app(ServicioProveedor::class)->porRuc($get('identificacion')) !== null),
            DateTimePicker::make('fecha_entrega')->label('Fecha y hora de entrega de la oferta')->native()->seconds(false),
            Textarea::make('observacion')->label('Observación')->rows(2),
            Repeater::make('precios')->label('Precio unitario por ítem (deje vacío los ítems que el proveedor no ofertó)')
                ->addable(false)->deletable(false)->reorderable(false)->columnSpanFull()->columns(2)
                ->schema([
                    Hidden::make('item_id'), Hidden::make('linea'), Hidden::make('descripcion'), Hidden::make('cantidad'),
                    Text::make(fn (Get $get) => '#'.$get('linea').' — '.$get('descripcion').' (cantidad: '.number_format((int) $get('cantidad')).')'),
                    TextInput::make('precio')->label('Precio unitario')->numeric()->minValue(0)->prefix('$'),
                ]),
            // Archivos de la oferta del proveedor: se agregan a los que ya tenga (una carpeta se arrastra completa o se sube en un ZIP)
            Hidden::make('nombres_archivos'),
            FileUpload::make('archivos')
                ->label('Archivos de la oferta del proveedor (arrastre la carpeta o seleccione los archivos)')
                ->helperText('PDF, Word, Excel o ZIP. Se agregan a los archivos que la oferta ya tenga.')
                ->disk(ServicioDocumento::DISCO)
                ->directory('temporal')
                ->visibility('private')
                ->acceptedFileTypes([
                    'application/pdf', 'application/msword',
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                    'application/vnd.ms-excel', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                    'application/zip', 'application/x-zip-compressed',
                ])
                ->multiple()
                ->maxFiles(ServicioOferta::MAX_ARCHIVOS_POR_OFERTA)
                ->storeFileNamesIn('nombres_archivos')
                ->columnSpanFull(),
        ];
    }

    /** @return array<int, array{0: string, 1: string}> [ruta temporal, nombre original] */
    private function archivosConNombre(array $rutas, array $nombres): array
    {
        $porOrden = array_values($nombres);
        $resultado = [];
        foreach (array_values($rutas) as $i => $valor) {
            $ruta = is_array($valor) ? (string) array_values($valor)[0] : (string) $valor;
            $nombre = $nombres[$ruta] ?? $nombres[$valor] ?? $porOrden[$i] ?? basename($ruta);
            $resultado[] = [$ruta, is_array($nombre) ? (string) array_values($nombre)[0] : (string) $nombre];
        }

        return $resultado;
    }

    private function guardar(array $data, ?int $id): void
    {
        $data['precios'] = collect((array) ($data['precios'] ?? []))->mapWithKeys(fn ($p) => [(int) $p['item_id'] => $p['precio'] ?? null])->all();
        $data['archivos'] = $this->archivosConNombre((array) ($data['archivos'] ?? []), (array) ($data['nombres_archivos'] ?? []));

        try {
            app(ServicioCorreccionDatos::class)->guardarOferta($this->getOwnerRecord(), auth()->user(), $id, $data);
        } catch (DomainException $e) {
            Notification::make()->title('No se pudo guardar')->body($e->getMessage())->danger()->send();

            return;
        }
        Notification::make()->title('Oferta guardada')->success()->send();
        $this->redirect(ViewProceso::getUrl(['record' => $this->getOwnerRecord()]), navigate: false);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->modifyQueryUsing(fn ($query) => $query->with(['proveedor', 'publicacion', 'estadoOferta']))
            ->emptyStateHeading('Aún no hay ofertas registradas')
            ->columns([
                TextColumn::make('publicacion.secuencia')->label('Publicación')->prefix('N.° '),
                TextColumn::make('proveedor.ruc')->label('RUC / Cédula'),
                TextColumn::make('proveedor.razon_social')->label('Proveedor')->wrap(),
                TextColumn::make('estadoOferta.nombre')->label('Estado')->badge(),
                TextColumn::make('fecha_entrega')->label('Entrega')->dateTime('d/m/Y H:i'),
                TextColumn::make('archivos_count')->label('Archivos')->counts('archivos'),
            ])
            ->headerActions([
                Action::make('nueva_oferta')
                    ->label('Registrar oferta')
                    ->icon('heroicon-o-plus')
                    ->modalWidth('4xl')
                    ->fillForm(fn () => ['precios' => $this->filasPrecios()])
                    ->schema($this->campos())
                    ->action(fn (array $data) => $this->guardar($data, null)),
            ])
            ->recordActions([
                Action::make('corregir_oferta')
                    ->label('Editar')
                    ->icon('heroicon-o-pencil-square')
                    ->modalWidth('4xl')
                    ->fillForm(fn (Oferta $record) => [
                        'publicacion_id' => $record->publicacion_id,
                        'identificacion' => $record->proveedor?->ruc,
                        'razon_social' => $record->proveedor?->razon_social,
                        'observacion' => $record->observacion,
                        'fecha_entrega' => $record->fecha_entrega?->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                        'precios' => $this->filasPrecios(app(ServicioCorreccionDatos::class)->preciosDeOferta((int) $record->id)),
                    ])
                    ->schema($this->campos())
                    ->action(fn (array $data, Oferta $record) => $this->guardar($data, (int) $record->id)),
            ]);
    }
}
