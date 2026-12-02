<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    /** Un usuario no puede desactivarse a si mismo (aunque se manipule el formulario). */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        if ($this->record->getKey() === auth()->id()) {
            unset($data['activo']);
        }

        return $data;
    }

    protected function getHeaderActions(): array
    {
        // Sin eliminar: un usuario con historial se desactiva (campo "activo").
        return [];
    }
}
