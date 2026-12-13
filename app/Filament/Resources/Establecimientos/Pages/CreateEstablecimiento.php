<?php

namespace App\Filament\Resources\Establecimientos\Pages;

use App\Filament\Resources\Establecimientos\EstablecimientoResource;
use App\Services\ServicioEstablecimientos;
use DomainException;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateEstablecimiento extends CreateRecord
{
    protected static string $resource = EstablecimientoResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(ServicioEstablecimientos::class)->crear($data, auth()->user());
        } catch (DomainException $e) {
            Notification::make()->title('No se pudo guardar')->body($e->getMessage())->danger()->persistent()->send();
            $this->halt();
        }
    }
}
