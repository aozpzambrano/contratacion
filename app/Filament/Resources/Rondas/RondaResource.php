<?php

namespace App\Filament\Resources\Rondas;

use App\Filament\Resources\Rondas\Pages\CreateRonda;
use App\Filament\Resources\Rondas\Pages\EditRonda;
use App\Filament\Resources\Rondas\Pages\ListRondas;
use App\Filament\Resources\Rondas\Pages\ViewRonda;
use App\Filament\Resources\Rondas\RelationManagers\ProcesosRelationManager;
use App\Filament\Resources\Rondas\Schemas\RondaForm;
use App\Filament\Resources\Rondas\Schemas\RondaInfolist;
use App\Filament\Resources\Rondas\Tables\RondasTable;
use App\Models\Ronda;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/** Rondas de contratacion (antes "grupos"): ver RondaPolicy y ServicioRonda. */
class RondaResource extends Resource
{
    protected static ?string $model = Ronda::class;

    protected static ?string $slug = 'rondas';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Contratación';

    /** La Unidad Requirente y el Analista de Compras no entran a este modulo (ni por el menu ni por la direccion): solo necesita elegir la ronda al crear el proceso. */
    public static function canViewAny(): bool
    {
        $usuario = auth()->user();

        return parent::canViewAny() && ! (($usuario?->tieneRol('UNIDAD_REQUIRENTE') || $usuario?->tieneRol('COMPRAS_ANALISTA')) && ! $usuario->tienePermiso('rondas.crear'));
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    protected static ?int $navigationSort = 2;

    protected static ?string $modelLabel = 'ronda';

    protected static ?string $pluralModelLabel = 'rondas';

    protected static ?string $recordTitleAttribute = 'nombre';

    public static function form(Schema $schema): Schema
    {
        return RondaForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return RondaInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return RondasTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [ProcesosRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRondas::route('/'),
            'create' => CreateRonda::route('/create'),
            'view' => ViewRonda::route('/{record}'),
            'edit' => EditRonda::route('/{record}/edit'),
        ];
    }
}
