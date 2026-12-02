<?php

namespace App\Filament\Resources\Proveedores\Schemas;

use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ProveedorForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Proveedor')
                ->columns(2)
                ->schema([
                    TextInput::make('ruc')
                        ->label('RUC / Cédula')
                        ->helperText('13 dígitos para RUC o 10 para cédula (solo números).')
                        ->required()
                        ->regex('/^[0-9]{10}([0-9]{3})?$/')
                        ->maxLength(13),
                    TextInput::make('razon_social')->label('Razón Social')->required()->maxLength(250),
                    Toggle::make('activo')->label('Activo')->default(true),
                ]),
        ]);
    }
}
