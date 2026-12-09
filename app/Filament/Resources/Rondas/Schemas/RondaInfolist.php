<?php

namespace App\Filament\Resources\Rondas\Schemas;

use App\Models\Ronda;
use App\Services\ServicioRonda;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class RondaInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Ronda')
                ->columnSpanFull()
                ->columns(3)
                ->schema([
                    TextEntry::make('nombre')->label('Nombre'),
                    TextEntry::make('anio')->label('Año'),
                    TextEntry::make('activa')->label('Estado')->badge()
                        ->state(fn (Ronda $record) => $record->activa ? 'Activa' : 'Inactiva')
                        ->color(fn (string $state) => $state === 'Activa' ? 'success' : 'gray'),
                    TextEntry::make('descripcion')->label('Convenio u observaciones')->placeholder('-')->columnSpanFull(),
                ]),
            Section::make('Avance por Tipo de Abastecimiento')
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('avance')
                        ->hiddenLabel()
                        ->state(fn (Ronda $record) => explode("\n", app(ServicioRonda::class)->resumenTexto($record, auth()->user())))
                        ->listWithLineBreaks(),
                ]),
            Section::make('Memorandos de solicitud de publicación de la ronda')
                ->columnSpanFull()
                ->visible(fn (Ronda $record) => self::solicitudes($record) !== [])
                ->schema([
                    RepeatableEntry::make('solicitudes_registradas')
                        ->hiddenLabel()
                        ->state(fn (Ronda $record) => self::solicitudes($record))
                        ->columns(4)
                        ->schema([
                            TextEntry::make('tipo')->label('Tipo de proceso'),
                            TextEntry::make('numero')->label('N.° de memorando'),
                            TextEntry::make('procesos')->label('Procesos incluidos'),
                            TextEntry::make('registrada')->label('Registrada'),
                            TextEntry::make('publicaciones')->label('Publicaciones solicitadas')->columnSpanFull(),
                        ]),
                ]),
        ]);
    }

    /**
     * Memorandos de la ronda que el usuario puede ver: todos para quien ve todos los procesos; para la unidad,
     * los que incluyen alguno de sus procesos.
     *
     * @return array<int, array<string, string|int>>
     */
    private static function solicitudes(Ronda $ronda): array
    {
        $usuario = auth()->user();
        $veTodo = $usuario->roles()->where('roles.activo', true)->pluck('roles.codigo')->intersect(\App\Models\Proceso::ROLES_VEN_TODOS)->isNotEmpty();

        return $ronda->solicitudes()->with(['tipoProceso:id,nombre', 'detalle', 'registradaPor:id,name'])->withCount('procesos')
            // quien no ve todos los procesos solo ve los memorandos que incluyen alguno de sus procesos
            ->when(! $veTodo, fn ($q) => $q->whereHas('procesos', fn ($p) => $p->whereIn('procesos.id', \App\Models\Proceso::query()->visiblesPara($usuario)->select('procesos.id'))))
            ->get()
            ->map(fn ($s) => [
                'tipo' => $s->tipoProceso->nombre,
                'numero' => $s->numero_memorando,
                'procesos' => $s->procesos_count,
                'registrada' => $s->registradaPor->name.' — '.$s->fecha_registro->setTimezone(config('app.zona_usuario'))->format('d/m/Y H:i'),
                'publicaciones' => $s->detalle->count().' publicación(es) — '.$s->resumenPublicaciones(),
            ])->all();
    }
}
