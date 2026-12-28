<?php

namespace App\Filament\Resources\Procesos\Tables;

use App\Models\EstadoMacro;
use App\Models\EstadoProceso;
use App\Services\ServicioAsignacionUnidad;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ProcesosTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->label('N.º')->sortable(),
                TextColumn::make('codigo')->label('Código')->searchable()->placeholder('Sin asignar'),
                TextColumn::make('tipoProceso.nombre')->label('Tipo de procedimiento')->badge()->color('info')->sortable(),
                TextColumn::make('objeto_contratacion')->label('Objeto de contratación')->limit(60)->searchable()->wrap(),
                TextColumn::make('categoria_producto')->label('Categoría')->badge()
                    ->formatStateUsing(fn ($state) => \App\Models\Proceso::CATEGORIAS[$state] ?? $state)->placeholder('-')->toggleable(),
                TextColumn::make('estadoMacro.nombre')->label('Fase')->badge(),
                TextColumn::make('estadoProceso.nombre')->label('Estado')->badge(),
                TextColumn::make('ronda.nombre')->label('Ronda')->placeholder('-')->toggleable(),
                TextColumn::make('ciclo')->label('Ciclo')->toggleable(),
                TextColumn::make('creador.name')->label('Creado por')->toggleable(),
                TextColumn::make('created_at')->label('Creado')->dateTime('d/m/Y H:i')->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('tipo_proceso_id')->label('Tipo de procedimiento')
                    ->options(fn () => \App\Models\TipoProceso::orderBy('id')->pluck('nombre', 'id')->all()),
                SelectFilter::make('categoria_producto')->label(\App\Models\Proceso::ETIQUETA_CATEGORIA)
                    ->options(\App\Models\Proceso::CATEGORIAS),
                SelectFilter::make('estado_macro_id')->label('Fase')
                    ->options(fn () => EstadoMacro::orderBy('orden')->pluck('nombre', 'id')->all()),
                SelectFilter::make('estado_proceso_id')->label('Estado')
                    ->options(fn () => EstadoProceso::orderBy('orden')->pluck('nombre', 'id')->all()),
            ])
            ->recordActions([
                ViewAction::make(),
                EditAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([self::accionAsignarUnidad(true)]),
            ])
            ->defaultSort('id', 'desc');
    }

    /**
     * «Asignar unidad requirente»: masiva en la lista (varios procesos a la vez) y individual en la vista del proceso.
     * Solo la ven quienes tienen el permiso (Administrador de datos y Administrador del sistema).
     */
    public static function accionAsignarUnidad(bool $masiva): Action|BulkAction
    {
        $servicio = fn () => app(ServicioAsignacionUnidad::class);
        $campos = [
            Select::make('unidad_id')->label('Usuario de la unidad requirente')
                ->options(fn () => $servicio()->unidades())->searchable()->required()
                ->helperText('Solo aparecen los usuarios activos con el rol Unidad requirente. Un usuario puede tener varios procesos.'),
            Toggle::make('reemplazar')->label('Reemplazar a la unidad ya asignada')
                ->helperText('Si se activa, se cierran las demás asignaciones de unidad requirente de estos procesos; si no, se suma esta persona a las existentes.'),
        ];
        $ejecutar = function (array $ids, array $data) use ($servicio) {
            try {
                $unidad = \App\Models\User::findOrFail($data['unidad_id']);
                $resultado = $servicio()->asignar($ids, $unidad, auth()->user(), (bool) ($data['reemplazar'] ?? false));
            } catch (DomainException $e) {
                Notification::make()->title('No se pudo asignar la unidad')->body($e->getMessage())->danger()->send();

                return;
            }
            Notification::make()->title('Unidad requirente asignada')->body(ServicioAsignacionUnidad::mensaje($resultado, $unidad->name))->success()->send();
        };

        $accion = $masiva ? BulkAction::make('asignar_unidad_requirente') : Action::make('asignar_unidad_requirente');

        $accion->label('Asignar unidad requirente')->icon('heroicon-o-user-plus')
            ->visible(fn () => $servicio()->puedeAsignar(auth()->user()))
            ->modalHeading('Asignar unidad requirente')
            ->modalDescription($masiva
                ? 'Se asigna la persona elegida a todos los procesos seleccionados (todo o nada). Con ello los ve y puede dar seguimiento.'
                : 'La persona elegida verá este proceso y podrá darle seguimiento.')
            ->schema($campos);

        return $masiva
            ? $accion->deselectRecordsAfterCompletion()
                ->action(fn (Collection $records, array $data) => $ejecutar($records->pluck('id')->all(), $data))
            : $accion->action(fn (array $data, $livewire) => $ejecutar([$livewire->getRecord()->id], $data));
    }
}
