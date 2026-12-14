<?php

namespace App\Filament\Resources\Establecimientos\Schemas;

use App\Models\Establecimiento;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class EstablecimientoForm
{
    public static function configure(Schema $schema): Schema
    {
        $sugerencias = fn (string $columna): array => Establecimiento::query()->distinct()->orderBy($columna)->pluck($columna)->all();

        return $schema->components([
            Section::make('Establecimiento')
                ->columns(2)
                ->schema([
                    TextInput::make('codigo')
                        ->label('Código (UNICODIGO)')
                        ->helperText('Código que ya tienen mapeado en la otra unidad (por ejemplo 000101). No es la llave primaria. Solo letras, números y guion.')
                        ->required()
                        ->regex('/^[A-Za-z0-9-]+$/')
                        ->maxLength(20)
                        ->unique(ignoreRecord: true),
                    TextInput::make('entidad')->label('Entidad (nombre del establecimiento)')->required()->maxLength(250),
                    TextInput::make('nivel')->label('Nivel')->required()->numeric()->integer()->minValue(1)->maxValue(9),
                    TextInput::make('tipologia')->label('Tipología')->required()->maxLength(120)->datalist(fn () => $sugerencias('tipologia')),
                    TextInput::make('provincia')->label('Provincia')->required()->maxLength(80)->datalist(fn () => $sugerencias('provincia')),
                    TextInput::make('canton')->label('Cantón')->required()->maxLength(120),
                    TextInput::make('parroquia')->label('Parroquia')->required()->maxLength(150),
                    Textarea::make('ubicacion')->label('Ubicación')
                        ->helperText('Ubicación exacta del establecimiento (dirección o referencia) para la entrega.')
                        ->rows(2)->maxLength(500)->columnSpanFull(),
                    Toggle::make('activo')->label('Activo')->default(true)
                        ->helperText('Los establecimientos no se eliminan: se desactivan.'),
                ]),
        ]);
    }
}
