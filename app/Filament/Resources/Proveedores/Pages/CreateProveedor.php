<?php

namespace App\Filament\Resources\Proveedores\Pages;

use App\Filament\Resources\Proveedores\ProveedorResource;
use App\Services\ServicioProveedor;
use DomainException;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateProveedor extends CreateRecord
{
    protected static string $resource = ProveedorResource::class;

    /** Si el RUC ya existe se muestra el aviso de duplicidad (la fusion se hace desde la edicion). */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(ServicioProveedor::class)->crear($data, auth()->user());
        } catch (DomainException $e) {
            Notification::make()->title('No se pudo guardar')->body($e->getMessage())->danger()->persistent()->send();
            $this->halt();
        }
    }
}
