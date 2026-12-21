<?php

namespace App\Filament\Resources\Procesos\RelationManagers;

use App\Filament\Resources\Procesos\Pages\ViewProceso;
use App\Models\OrdenCompra;
use App\Services\ServicioCorreccionDatos;
use App\Services\ServicioDatosOrden;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Orden de compra del proceso (una por proceso): la registra y corrige aqui solo el Administrador de datos, si el proceso ya llego a ese estado. */
class OrdenCompraRelationManager extends RelationManager
{
    protected static string $relationship = 'ordenesCompra';

    protected static ?string $title = 'Orden de compra';

    protected static bool $isLazy = false;

    public function isReadOnly(): bool
    {
        return false;
    }

    public static function canViewForRecord(\Illuminate\Database\Eloquent\Model $ownerRecord, string $pageClass): bool
    {
        $usuario = auth()->user();

        return $usuario !== null && app(ServicioCorreccionDatos::class)->visible($ownerRecord, $usuario, 'orden_compra');
    }

    private function campos(): array
    {
        $ofertas = $this->getOwnerRecord()->ofertas()->with('proveedor')->get()
            ->mapWithKeys(fn ($o) => [$o->id => ($o->proveedor?->ruc ?? '').' — '.($o->proveedor?->razon_social ?? 'Proveedor')])->all();
        $datos = app(ServicioDatosOrden::class);

        $campos = [
            Select::make('oferta_id')->label('Oferta (proveedor)')->options($ofertas)->required()
                ->helperText($ofertas === [] ? 'Registre primero la oferta en la pestaña «Ofertas».' : null),
            TextInput::make('numero')->label('Número de la orden de compra')->maxLength(60)->required(),
            DatePicker::make('fecha_orden')->label('Fecha de la orden de compra')->native()->required(),
            TextInput::make('representante_legal')->label('Representante legal')->maxLength(200),
            TextInput::make('administrador_nombre')->label('Administrador de la orden de compra')->maxLength(200),
            TextInput::make('administrador_correo')->label('Correo del administrador')->email()->maxLength(200),
            TextInput::make('grupo')->label('Grupo')->numeric()->minValue(1)->maxValue(ServicioDatosOrden::MAX_GRUPO),
            TextInput::make('plazo_dias')->label('Plazo (días)')->numeric()->integer()->minValue(1)->maxValue(ServicioDatosOrden::MAX_PLAZO),
            Select::make('abogado_id')->label('Abogado')->options(fn () => $datos->abogados()->all()),
            Radio::make('compromiso_presupuestario')->label('Compromiso presupuestario')->options(['1' => 'Sí', '0' => 'No'])->inline(),
        ];

        foreach (ServicioDatosOrden::SEGUIMIENTO as $campo => [$titulo, $inicial, $estados]) {
            $campos[] = Select::make("{$campo}.estado")->label($titulo)->options($estados)->default($inicial)->required();
            $campos[] = Textarea::make("{$campo}.observacion")->label("Observación de {$titulo}")->rows(2)
                ->helperText('Obligatoria (mínimo '.ServicioDatosOrden::MIN_OBSERVACION.' caracteres) si el estado no es el inicial.');
        }

        return $campos;
    }

    private function guardar(array $data): void
    {
        try {
            app(ServicioCorreccionDatos::class)->guardarOrdenCompra($this->getOwnerRecord(), auth()->user(), $data);
        } catch (DomainException $e) {
            Notification::make()->title('No se pudo guardar')->body($e->getMessage())->danger()->send();

            return;
        }
        Notification::make()->title('Orden de compra guardada')->success()->send();
        $this->redirect(ViewProceso::getUrl(['record' => $this->getOwnerRecord()]), navigate: false);
    }

    public function table(Table $table): Table
    {
        $servicio = app(ServicioCorreccionDatos::class);

        return $table
            ->recordTitleAttribute('numero')
            ->modifyQueryUsing(fn ($query) => $query->with('abogado'))
            ->emptyStateHeading('Aún no hay orden de compra registrada')
            ->columns([
                TextColumn::make('numero')->label('Número'),
                TextColumn::make('fecha_orden')->label('Fecha')->date('d/m/Y'),
                TextColumn::make('proveedor_id')->label('Proveedor')
                    ->formatStateUsing(fn ($state) => \App\Models\Proveedor::withTrashed()->find($state)?->razon_social ?? '—'),
                TextColumn::make('grupo')->label('Grupo'),
                TextColumn::make('abogado.name')->label('Abogado'),
            ])
            ->headerActions([
                Action::make('nueva_orden')->label('Registrar orden de compra')->icon('heroicon-o-plus')
                    ->visible(fn () => $servicio->ordenDeCompra($this->getOwnerRecord()) === null)
                    ->modalWidth('3xl')
                    ->schema($this->campos())
                    ->action(fn (array $data) => $this->guardar($data)),
            ])
            ->recordActions([
                Action::make('corregir_orden')->label('Editar')->icon('heroicon-o-pencil-square')
                    ->modalWidth('3xl')
                    ->fillForm(fn (OrdenCompra $r) => [
                        'oferta_id' => $r->oferta_id, 'numero' => $r->numero, 'fecha_orden' => $r->fecha_orden?->toDateString(),
                        'representante_legal' => $r->representante_legal, 'administrador_nombre' => $r->administrador_nombre,
                        'administrador_correo' => $r->administrador_correo, 'grupo' => $r->grupo, 'plazo_dias' => $r->plazo_dias, 'abogado_id' => $r->abogado_id,
                        'compromiso_presupuestario' => $r->compromiso_presupuestario === null ? null : ($r->compromiso_presupuestario ? '1' : '0'),
                        'multas' => ['estado' => $r->multas_estado, 'observacion' => $r->multas_observacion],
                        'suspension' => ['estado' => $r->suspension_estado, 'observacion' => $r->suspension_observacion],
                        'tramite_pago' => ['estado' => $r->tramite_pago_estado, 'observacion' => $r->tramite_pago_observacion],
                    ])
                    ->schema($this->campos())
                    ->action(fn (array $data) => $this->guardar($data)),
            ]);
    }
}
