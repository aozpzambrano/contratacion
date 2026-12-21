<?php

namespace App\Filament\Resources\Rondas\RelationManagers;

use App\Filament\Resources\Procesos\ProcesoResource;
use App\Models\EstadoProceso;
use App\Models\Proceso;
use App\Models\TipoProceso;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

/** Procesos de la ronda que el usuario puede ver. */
class ProcesosRelationManager extends RelationManager
{
    protected static string $relationship = 'procesos';

    protected static ?string $title = 'Procesos de la ronda';

    public function table(Table $table): Table
    {
        return $table
            ->query(fn () => Proceso::query()
                ->visiblesPara(auth()->user())
                ->where('procesos.ronda_id', $this->getOwnerRecord()->getKey())
                ->with(['tipoProceso:id,nombre', 'estadoProceso:id,nombre']))
            ->recordUrl(fn ($record) => ProcesoResource::getUrl('view', ['record' => $record]))
            ->columns([
                TextColumn::make('id')->label('N.º')->sortable(),
                TextColumn::make('codigo')->label('Código')->placeholder('Sin asignar')->searchable(),
                TextColumn::make('objeto_contratacion')->label('Objeto de contratación')->limit(60)->wrap()->searchable(),
                TextColumn::make('tipoProceso.nombre')->label('Tipo de proceso'),
                TextColumn::make('categoria_producto')->label('Categoría')->badge()
                    ->formatStateUsing(fn ($state) => \App\Models\Proceso::CATEGORIAS[$state] ?? $state)->placeholder('-'),
                TextColumn::make('estadoProceso.nombre')->label('Estado')->badge(),
                TextColumn::make('memorando_ronda')->label('Memorando de la ronda')
                    ->state(fn ($record) => \Illuminate\Support\Facades\DB::table('solicitud_ronda_procesos as sp')
                        ->join('solicitudes_publicacion_ronda as s', 's.id', '=', 'sp.solicitud_id')
                        ->where('sp.proceso_id', $record->id)->value('s.numero_memorando'))
                    ->placeholder('Sin memorando'),
            ])
            ->filters([
                SelectFilter::make('tipo_proceso_id')->label('Tipo de proceso')
                    ->options(fn () => TipoProceso::orderBy('id')->pluck('nombre', 'id')->all()),
                SelectFilter::make('numero_memorando')->label('N.º de memorando')
                    ->options(fn () => \Illuminate\Support\Facades\DB::table('solicitudes_publicacion_ronda')
                        ->where('ronda_id', $this->getOwnerRecord()->getKey())
                        ->orderBy('numero_memorando')->distinct()->pluck('numero_memorando', 'numero_memorando')->all())
                    ->query(fn ($query, array $data) => filled($data['value'] ?? null)
                        ? $query->whereExists(fn ($q) => $q->selectRaw('1')
                            ->from('solicitud_ronda_procesos as sp')
                            ->join('solicitudes_publicacion_ronda as s', 's.id', '=', 'sp.solicitud_id')
                            ->whereColumn('sp.proceso_id', 'procesos.id')
                            ->where('s.numero_memorando', $data['value']))
                        : $query),
                SelectFilter::make('estado_proceso_id')->label('Estado')
                    ->options(fn () => EstadoProceso::orderBy('orden')->pluck('nombre', 'id')->all()),
            ])
            ->defaultSort('id');
    }
}
