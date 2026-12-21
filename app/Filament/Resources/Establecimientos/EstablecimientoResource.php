<?php

namespace App\Filament\Resources\Establecimientos;

use App\Filament\Resources\Establecimientos\Pages\CreateEstablecimiento;
use App\Filament\Resources\Establecimientos\Pages\EditEstablecimiento;
use App\Filament\Resources\Establecimientos\Pages\ListEstablecimientos;
use App\Filament\Resources\Establecimientos\Schemas\EstablecimientoForm;
use App\Filament\Resources\Establecimientos\Tables\EstablecimientosTable;
use App\Models\Establecimiento;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use UnitEnum;

/** Catalogo de establecimientos de salud (lo administra el Administrador; los demas roles lo consultan: ver EstablecimientoPolicy). */
class EstablecimientoResource extends Resource
{
    protected static ?string $model = Establecimiento::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'Contratación';

    /** La Unidad Requirente, el Analista de Compras y el Jefe de Compras no entran a este modulo (ni por el menu ni por la direccion): solo necesita elegir la ronda al crear el proceso. */
    public static function canViewAny(): bool
    {
        $usuario = auth()->user();

        return parent::canViewAny() && ! (($usuario?->tieneRol('UNIDAD_REQUIRENTE') || $usuario?->tieneRol('COMPRAS_ANALISTA') || $usuario?->tieneRol('COMPRAS_JEFE')) && ! $usuario->tienePermiso('establecimientos.crear'));
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    protected static ?int $navigationSort = 11;

    protected static ?string $slug = 'establecimientos';

    protected static ?string $modelLabel = 'establecimiento';

    protected static ?string $pluralModelLabel = 'establecimientos';

    protected static ?string $recordTitleAttribute = 'entidad';

    public static function form(Schema $schema): Schema
    {
        return EstablecimientoForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return EstablecimientosTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListEstablecimientos::route('/'),
            'create' => CreateEstablecimiento::route('/create'),
            'edit' => EditEstablecimiento::route('/{record}/edit'),
        ];
    }
}
