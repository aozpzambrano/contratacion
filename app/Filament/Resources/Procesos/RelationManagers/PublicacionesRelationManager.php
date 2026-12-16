<?php

namespace App\Filament\Resources\Procesos\RelationManagers;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Models\Publicacion;
use App\Services\ServicioCorreccionDatos;
use App\Services\ServicioPublicacion;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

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
