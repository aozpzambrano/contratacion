<?php

namespace App\Filament\Resources\Establecimientos\Pages;

use App\Filament\Resources\Establecimientos\EstablecimientoResource;
use App\Models\Establecimiento;
use App\Services\ServicioDocumento;
use App\Services\ServicioEstablecimientos;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Facades\Storage;

class ListEstablecimientos extends ListRecords
{
    protected static string $resource = EstablecimientoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importar')
                ->label('Importar listado')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('gray')
                ->visible(fn () => auth()->user()?->can('create', Establecimiento::class) ?? false)
                ->modalHeading('Importar listado de establecimientos')
                ->modalDescription('Archivo Excel (.xlsx), CSV o TSV con las columnas UNICODIGO, ENTIDAD, PROVINCIA, CANTÓN, PARROQUIA, NIVEL y TIPOLOGIA, y opcionalmente UBICACION (si viene vacía no borra la que ya tiene). Si el código ya existe se actualizan sus datos; si no, se crea. Los que no vienen en el archivo no se modifican. Si alguna fila tiene errores no se importa nada.')
                ->modalSubmitActionLabel('Importar')
                ->schema([
                    FileUpload::make('archivo')
                        ->label('Archivo (.xlsx, .csv o .tsv)')
                        ->disk(ServicioDocumento::DISCO)
                        ->directory('temporal')
                        ->visibility('private')
                        ->acceptedFileTypes([
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            'text/csv', 'text/plain', 'text/tab-separated-values', 'application/csv', 'application/vnd.ms-excel',
                        ])
                        ->storeFileNamesIn('nombre_archivo')
                        ->required(),
                ])
                ->action(function (array $data) {
                    $ruta = is_array($data['archivo'] ?? null) ? (string) reset($data['archivo']) : (string) ($data['archivo'] ?? '');
                    $nombre = (string) ($data['nombre_archivo'] ?? $ruta);
                    $disco = Storage::disk(ServicioDocumento::DISCO);
                    try {
                        $r = app(ServicioEstablecimientos::class)->importar($disco->path($ruta), pathinfo($nombre, PATHINFO_EXTENSION), auth()->user());
                    } catch (DomainException $e) {
                        Notification::make()->title('No se importó el listado')->body(new HtmlString(nl2br(e($e->getMessage()))))->danger()->persistent()->send();

                        return;
                    } finally {
                        $disco->delete($ruta);
                    }

                    Notification::make()->title('Listado importado')
                        ->body("{$r['total']} establecimientos en el archivo: {$r['creados']} creados, {$r['actualizados']} actualizados y {$r['sin_cambios']} sin cambios.")
                        ->success()->send();
                }),
            CreateAction::make(),
        ];
    }
}
