<?php

namespace App\Filament\Resources\Rondas\Pages;

use App\Filament\Resources\Rondas\RondaResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListRondas extends ListRecords
{
    protected static string $resource = RondaResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Nueva ronda')];
    }
}
