<?php

namespace App\Filament\Resources\Establecimientos\Tables;

use App\Models\Establecimiento;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class EstablecimientosTable
{
    public static function configure(Table $table): Table
    {
        $opciones = fn (string $columna): array => Establecimiento::query()->distinct()->orderBy($columna)->pluck($columna, $columna)->all();

        return $table
            ->columns([
                TextColumn::make('codigo')->label('Código')->searchable()->sortable(),
                TextColumn::make('entidad')->label('Entidad')->searchable()->sortable()->wrap(),
                TextColumn::make('nivel')->label('Nivel')->sortable(),
                TextColumn::make('tipologia')->label('Tipología')->searchable()->sortable()->wrap(),
                TextColumn::make('provincia')->label('Provincia')->searchable()->sortable(),
                TextColumn::make('canton')->label('Cantón')->searchable()->sortable(),
                TextColumn::make('parroquia')->label('Parroquia')->searchable()->wrap(),
                TextColumn::make('ubicacion')->label('Ubicación')->searchable()->wrap()->limit(60)->placeholder('-'),
                IconColumn::make('activo')->label('Activo')->boolean(),
            ])
            ->filters([
                SelectFilter::make('provincia')->label('Provincia')->options(fn () => $opciones('provincia'))->searchable(),
                SelectFilter::make('nivel')->label('Nivel')->options(fn () => $opciones('nivel')),
                SelectFilter::make('tipologia')->label('Tipología')->options(fn () => $opciones('tipologia'))->searchable(),
                TernaryFilter::make('activo')->label('Activo'),
            ])
            ->recordActions([EditAction::make()])
            ->paginated([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->defaultSort('codigo');
    }
}
