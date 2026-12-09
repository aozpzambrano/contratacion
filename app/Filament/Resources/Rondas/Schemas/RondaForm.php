<?php

namespace App\Filament\Resources\Rondas\Schemas;

use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Validation\Rules\Unique;

class RondaForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Datos de la ronda')
                ->columns(2)
                ->schema([
                    TextInput::make('nombre')
                        ->label('Nombre de la ronda')
                        ->placeholder('Ronda 1')
                        ->required()
                        ->maxLength(150)
                        ->unique(ignoreRecord: true, modifyRuleUsing: fn (Unique $rule, Get $get) => $rule->where('anio', $get('anio')))
                        ->validationMessages(['unique' => 'Ya existe una ronda con ese nombre en el año indicado.']),
                    TextInput::make('anio')
                        ->label('Año')
                        ->numeric()->integer()
                        ->minValue(2000)->maxValue(2100)
                        ->default(fn () => (int) now(config('app.zona_usuario'))->year)
                        ->required(),
                    Textarea::make('descripcion')
                        ->label('Convenio u observaciones')
                        ->columnSpanFull(),
                    Toggle::make('activa')
                        ->label('Activa')
                        ->helperText('Solo las rondas activas se ofrecen al crear un proceso.')
                        ->default(true),
                ]),
        ]);
    }
}
