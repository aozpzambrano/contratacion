<?php

namespace App\Filament\Resources\Procesos\Schemas;

use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\DB;
use Filament\Schemas\Schema;

class ProcesoForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Datos del proceso')
                ->columns(2)
                ->schema([
                    Select::make('tipo_proceso_id')
                        ->label('Tipo de proceso')
                        ->relationship('tipoProceso', 'nombre', fn ($query) => $query->where('activo', true))
                        ->default(fn () => \App\Models\TipoProceso::where('activo', true)->orderBy('id')->value('id'))
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => $set('ronda_id', null))
                        ->required(),
                    Select::make('ronda_id')
                        ->label('Ronda')
                        ->helperText('Ronda (convenio) a la que pertenece el proceso. Si Compras ya registró el memorando de solicitud de publicación de la ronda para este tipo de proceso, la ronda ya no se ofrece.')
                        ->required()
                        ->relationship('ronda', 'nombre', fn ($query, Get $get) => $query
                            ->where('activa', true)
                            ->where(fn ($q) => $q
                                ->whereNotExists(fn ($s) => $s->select(DB::raw(1))->from('solicitudes_publicacion_ronda as sr')
                                    ->whereColumn('sr.ronda_id', 'rondas_contratacion.id')
                                    ->where('sr.tipo_proceso_id', (int) $get('tipo_proceso_id')))
                                ->orWhere('rondas_contratacion.id', (int) $get('ronda_id')))
                            ->orderByDesc('anio')->orderBy('nombre'))
                        ->getOptionLabelFromRecordUsing(fn ($record) => $record->nombre.' ('.$record->anio.')')
                        ->searchable()->preload()
                        ->rule(fn (Get $get) => function (string $atributo, $valor, \Closure $fallar) use ($get) {
                            if ($valor && DB::table('solicitudes_publicacion_ronda')->where('ronda_id', $valor)->where('tipo_proceso_id', (int) $get('tipo_proceso_id'))->exists()) {
                                $fallar('Compras ya registró el memorando de solicitud de publicación de esta ronda para este tipo de proceso: no se pueden crear más procesos en ella.');
                            }
                        })
                        ->disabled(fn (?\App\Models\Proceso $record) => $record !== null
                            && DB::table('solicitud_ronda_procesos')->where('proceso_id', $record->id)->exists()),
                    Select::make('categoria_producto')
                        ->label('Medicamentos / Dispositivos (BES)')
                        ->options(\App\Models\Proceso::CATEGORIAS_LARGO)
                        ->required(),
                    Textarea::make('objeto_contratacion')
                        ->label('Objeto de contratación')
                        ->required()
                        ->columnSpanFull(),
                    TextInput::make('codigo_cpc')
                        ->label('Código CPC')
                        ->maxLength(20),
                    Textarea::make('observacion')
                        ->label('Observación')
                        ->columnSpanFull(),
                ]),
            Section::make('Ítems')
                ->description('Medicamentos o bienes del proceso.')
                ->schema([
                    Repeater::make('items')
                        ->label('Ítems')
                        ->relationship('items')
                        ->orderColumn('numero_linea')
                        ->minItems(1)
                        ->columns(3)
                        ->addActionLabel('Agregar ítem')
                        ->schema([
                            TextInput::make('cum')
                                ->label('CUM')
                                ->required()
                                ->maxLength(30),
                            TextInput::make('cantidad')
                                ->label('Cantidad')
                                ->numeric()
                                ->minValue(1)
                                ->required(),
                            Textarea::make('descripcion')
                                ->label('Descripción')
                                ->required()
                                ->rows(2)
                                ->columnSpan(3),
                        ]),
                ]),
        ]);
    }
}
