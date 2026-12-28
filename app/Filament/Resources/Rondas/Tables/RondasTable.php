<?php

namespace App\Filament\Resources\Rondas\Tables;

use App\Models\Ronda;
use App\Services\ServicioRonda;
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
                // «Abastecimiento Centralizado: 69 · Ínfima Cuantía: 1», solo con los procesos que ve el usuario
                TextColumn::make('procesos_por_tipo')->label('Procesos por tipo')
                    ->state(fn (Ronda $r) => collect(app(ServicioRonda::class)->resumen($r, auth()->user()))
                        ->map(fn (array $t) => "{$t['tipo']}: {$t['total']}")->all() ?: ['-'])
                    ->listWithLineBreaks(),
                TextColumn::make('descripcion')->label('Convenio u observaciones')->limit(60)->wrap(),
                IconColumn::make('activa')->label('Activa')->boolean(),
            ])
            ->recordActions([ViewAction::make(), EditAction::make()])
            ->defaultSort('anio', 'desc');
    }
}
