<?php

namespace App\Filament\Resources\Proveedores\Tables;

use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ProveedoresTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('ofertas'))
            ->columns([
                TextColumn::make('ruc')->label('RUC / Cédula')->searchable()->sortable(),
                TextColumn::make('razon_social')->label('Razón Social')->searchable()->sortable()->wrap(),
                TextColumn::make('ofertas_count')->label('Ofertas')->sortable(),
                IconColumn::make('activo')->label('Activo')->boolean(),
            ])
            ->recordActions([EditAction::make()])
            ->defaultSort('razon_social');
    }
}
