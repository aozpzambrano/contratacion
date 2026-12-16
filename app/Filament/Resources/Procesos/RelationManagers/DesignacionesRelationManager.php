<?php

namespace App\Filament\Resources\Procesos\RelationManagers;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Models\Designacion;
use App\Services\ServicioCorreccionDatos;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\DB;

/** Designacion de la comision: solo el Administrador de datos la registra y corrige aqui, y solo si el proceso ya llego a ese estado. */
class DesignacionesRelationManager extends RelationManager
{
    protected static string $relationship = 'designaciones';

    protected static ?string $title = 'Designaciones';

    protected static bool $isLazy = false;

    public function isReadOnly(): bool
    {
        return false;
    }

    public static function canViewForRecord(\Illuminate\Database\Eloquent\Model $ownerRecord, string $pageClass): bool
    {
        $usuario = auth()->user();

        return $usuario !== null && app(ServicioCorreccionDatos::class)->visible($ownerRecord, $usuario, 'designaciones');
    }

    private function campos(): array
    {
        return [
            Select::make('tipo_designacion_id')->label('Tipo de designación')->required()
                ->options(fn () => DB::table('tipos_designacion')->orderBy('id')->pluck('nombre', 'id')->all()),
            TextInput::make('monto_referencia')->label('Monto de referencia')->numeric()->minValue(0)->prefix('$'),
            DateTimePicker::make('fecha')->label('Fecha de la designación')->native()->seconds(false),
            Textarea::make('observacion')->label('Observación')->rows(2),
        ];
    }

    private function guardar(array $data, ?int $id): void
    {
        try {
            app(ServicioCorreccionDatos::class)->guardarDesignacion($this->getOwnerRecord(), auth()->user(), $id, $data);
        } catch (DomainException $e) {
            Notification::make()->title('No se pudo guardar')->body($e->getMessage())->danger()->send();

            return;
        }
        Notification::make()->title('Designación guardada')->success()->send();
        $this->redirect(ViewProceso::getUrl(['record' => $this->getOwnerRecord()]), navigate: false);
    }

    public function table(Table $table): Table
    {
        $tipos = DB::table('tipos_designacion')->pluck('nombre', 'id')->all();

        return $table
            ->recordTitleAttribute('id')
            ->emptyStateHeading('Aún no hay designaciones registradas')
            ->columns([
                TextColumn::make('tipo_designacion_id')->label('Tipo')->formatStateUsing(fn ($state) => $tipos[$state] ?? '—'),
                TextColumn::make('monto_referencia')->label('Monto de referencia')->money('USD'),
                TextColumn::make('fecha')->label('Fecha')->dateTime('d/m/Y H:i'),
                TextColumn::make('observacion')->label('Observación')->limit(50),
            ])
            ->headerActions([
                Action::make('nueva_designacion')->label('Registrar designación')->icon('heroicon-o-plus')
                    ->schema($this->campos())
                    ->action(fn (array $data) => $this->guardar($data, null)),
            ])
            ->recordActions([
                Action::make('corregir_designacion')->label('Editar')->icon('heroicon-o-pencil-square')
                    ->fillForm(fn (Designacion $record) => [
                        'tipo_designacion_id' => $record->tipo_designacion_id,
                        'monto_referencia' => $record->monto_referencia,
                        'observacion' => $record->observacion,
                        'fecha' => $record->fecha?->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                    ])
                    ->schema($this->campos())
                    ->action(fn (array $data, Designacion $record) => $this->guardar($data, (int) $record->id)),
            ]);
    }
}
