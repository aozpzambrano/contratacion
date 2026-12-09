<?php

namespace App\Filament\Resources\Rondas\Pages;

use App\Filament\Resources\Rondas\RondaResource;
use App\Models\Ronda;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateRonda extends CreateRecord
{
    protected static string $resource = RondaResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $ronda = new Ronda($data);
        $ronda->forceFill(['creada_por' => auth()->id()])->save();

        return $ronda;
    }
}
