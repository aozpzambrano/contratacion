<?php

namespace App\Filament\Resources\Rondas\Pages;

use App\Filament\Resources\Rondas\RondaResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditRonda extends EditRecord
{
    protected static string $resource = RondaResource::class;

    protected function getHeaderActions(): array
    {
        return [ViewAction::make()];
    }
}
