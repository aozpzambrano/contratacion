<?php

namespace App\Filament\Resources\Procesos\RelationManagers;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Models\Publicacion;
use App\Services\ServicioCorreccionDatos;
use App\Services\ServicioDocumento;
use App\Services\ServicioPublicacion;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Storage;

/** Publicaciones del proceso: solo el Administrador de datos las registra y corrige aqui (las demas personas, desde el flujo). */
class PublicacionesRelationManager extends RelationManager
{
    protected static string $relationship = 'publicaciones';

    protected static ?string $title = 'Publicaciones';

    protected static bool $isLazy = false;

    public function isReadOnly(): bool
    {
        return false;
    }

    public static function canViewForRecord(\Illuminate\Database\Eloquent\Model $ownerRecord, string $pageClass): bool
    {
        $usuario = auth()->user();

        return $usuario !== null && app(ServicioCorreccionDatos::class)->visible($ownerRecord, $usuario, 'publicaciones');
    }

    private function campos(): array
    {
        return [
            TextInput::make('necesidad')->label('Necesidad de Contratación Publicación')->maxLength(ServicioPublicacion::MAX_NECESIDAD)->required(),
            TextInput::make('enlace')->label('Link de Publicación')->url()->placeholder('https://'),
            DateTimePicker::make('fecha_publicacion')->label('Fecha de Publicación')->native()->seconds(false)->required(),
            DateTimePicker::make('fecha_limite')->label('Fecha Límite')->native()->seconds(false)->after('fecha_publicacion')->required(),
            Textarea::make('observacion')->label('Observación')->rows(2),
        ];
    }

    private function guardar(array $data, ?int $id): void
    {
        try {
            app(ServicioCorreccionDatos::class)->guardarPublicacion($this->getOwnerRecord(), auth()->user(), $id, $data);
        } catch (DomainException $e) {
            Notification::make()->title('No se pudo guardar')->body($e->getMessage())->danger()->send();

            return;
        }
        Notification::make()->title('Publicación guardada')->success()->send();
        $this->redirect(ViewProceso::getUrl(['record' => $this->getOwnerRecord()]), navigate: false);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('codigo_nc')
            ->emptyStateHeading('Aún no hay publicaciones registradas')
            ->columns([
                TextColumn::make('secuencia')->label('N.°'),
                TextColumn::make('codigo_nc')->label('Necesidad de Contratación'),
                TextColumn::make('enlace')->label('Link')->limit(40)->url(fn (Publicacion $r) => $r->enlace, true),
                TextColumn::make('fecha_publicacion')->label('Publicación')->dateTime('d/m/Y H:i'),
                TextColumn::make('fecha_limite')->label('Fecha límite')->dateTime('d/m/Y H:i'),
                TextColumn::make('necesidad_finalizada')->label('Necesidad finalizada')->badge()
                    ->state(fn (Publicacion $r) => $r->necesidad_finalizada_documento_id ? 'Cargada' : 'Sin cargar')
                    ->color(fn (string $state) => $state === 'Cargada' ? 'success' : 'warning'),
            ])
            ->headerActions([
                Action::make('nueva_publicacion')
                    ->label('Registrar publicación')
                    ->icon('heroicon-o-plus')
                    ->modalWidth('2xl')
                    ->schema($this->campos())
                    ->action(fn (array $data) => $this->guardar($data, null)),
            ])
            ->recordActions([
                Action::make('necesidad_finalizada')
                    ->label(fn (Publicacion $record) => $record->necesidad_finalizada_documento_id ? 'Reemplazar necesidad finalizada' : 'Cargar necesidad finalizada')
                    ->icon('heroicon-o-document-arrow-up')
                    ->modalHeading(fn (Publicacion $record) => "Necesidad de Contratación Finalizada — Publicación N.° {$record->secuencia}")
                    ->modalDescription('PDF de la Necesidad de Contratación Finalizada de esta publicación. Se incluye en el .zip de las ofertas, en la carpeta de la publicación.')
                    ->modalSubmitActionLabel('Cargar')
                    ->schema([
                        FileUpload::make('archivo')
                            ->label('Archivo (PDF)')
                            ->disk(ServicioDocumento::DISCO)
                            ->directory('temporal')
                            ->visibility('private')
                            ->acceptedFileTypes(['application/pdf'])
                            ->storeFileNamesIn('nombre_original')
                            ->required(),
                    ])
                    ->action(function (array $data, Publicacion $record) {
                        $ruta = is_array($data['archivo']) ? (string) array_values($data['archivo'])[0] : (string) $data['archivo'];
                        $nombre = $data['nombre_original'] ?? basename($ruta);
                        $nombre = is_array($nombre) ? (string) array_values($nombre)[0] : (string) $nombre;
                        try {
                            app(ServicioCorreccionDatos::class)->cargarNecesidadFinalizada($this->getOwnerRecord(), auth()->user(), (int) $record->id, [$ruta, $nombre]);
                        } catch (DomainException $e) {
                            Storage::disk(ServicioDocumento::DISCO)->delete($ruta);
                            app(ServicioDocumento::class)->descartarRutasNuevas();
                            Notification::make()->title('No se pudo cargar')->body($e->getMessage())->danger()->send();

                            return;
                        }
                        Notification::make()->title('Necesidad de Contratación Finalizada cargada')->success()->send();
                        $this->redirect(ViewProceso::getUrl(['record' => $this->getOwnerRecord()]), navigate: false);
                    }),
                Action::make('descargar_necesidad')
                    ->label('Descargar necesidad finalizada')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('gray')
                    ->visible(fn (Publicacion $record) => $record->necesidad_finalizada_documento_id !== null)
                    ->url(fn (Publicacion $record) => route('documentos.descargar_legalizado', $record->necesidad_finalizada_documento_id)),
                Action::make('corregir_publicacion')
                    ->label('Editar')
                    ->icon('heroicon-o-pencil-square')
                    ->modalWidth('2xl')
                    ->fillForm(fn (Publicacion $record) => [
                        'necesidad' => $record->codigo_nc, 'enlace' => $record->enlace, 'observacion' => $record->observacion,
                        'fecha_publicacion' => $record->fecha_publicacion?->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                        'fecha_limite' => $record->fecha_limite?->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                    ])
                    ->schema($this->campos())
                    ->action(fn (array $data, Publicacion $record) => $this->guardar($data, (int) $record->id)),
            ]);
    }
}
