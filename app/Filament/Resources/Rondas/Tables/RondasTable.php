<?php

namespace App\Filament\Resources\Rondas\Tables;

use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class RondasTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')->label('Ronda')->searchable()->sortable(),
                TextColumn::make('anio')->label('Año')->sortable(),
                TextColumn::make('descripcion')->label('Convenio u observaciones')->limit(60)->wrap(),
                IconColumn::make('activa')->label('Activa')->boolean(),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()])
            ->defaultSort('anio', 'desc');
    }
}
