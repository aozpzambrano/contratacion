<?php

namespace App\Filament\Resources\Proveedores\Pages;

use App\Filament\Resources\Proveedores\ProveedorResource;
use App\Models\Proveedor;
use App\Services\ServicioProveedor;
use DomainException;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;

class EditProveedor extends EditRecord
{
    protected static string $resource = ProveedorResource::class;

    /** Corrige los datos; si el RUC ya existe en otro proveedor avisa de la duplicidad en lugar de guardar. */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            return app(ServicioProveedor::class)->actualizar($record, $data, auth()->user());
        } catch (DomainException $e) {
            Notification::make()->title('No se pudo guardar')->body($e->getMessage())->danger()->persistent()->send();
            $this->halt();
        }
    }

    protected function getHeaderActions(): array
    {
        /** @var Proveedor $actual */
        $actual = $this->record;
        $servicio = app(ServicioProveedor::class);
        $otro = fn (Get $get): ?Proveedor => $get('otro_id') ? Proveedor::withTrashed()->find($get('otro_id')) : null;

        return [
            Action::make('fusionar')
                ->label('Fusionar proveedor')
                ->icon('heroicon-o-arrows-pointing-in')
                ->color('warning')
                ->modalHeading('Fusionar proveedor duplicado')
                ->modalDescription('Unifica este proveedor con otro registro duplicado: las ofertas pasan al registro más antiguo y el otro queda inactivo.')
                ->modalSubmitActionLabel('Fusionar')
                ->schema([
                    Select::make('otro_id')
                        ->label('Fusionar con (busque por RUC o razón social)')
                        ->searchable()
                        ->getSearchResultsUsing(fn (string $busqueda) => collect($servicio->buscar($busqueda))->except($actual->id)->all())
                        ->getOptionLabelUsing(fn ($value) => ($p = Proveedor::withTrashed()->find($value)) ? $servicio->etiqueta($p) : null)
                        ->live()
                        ->required(),
                    Text::make(fn (Get $get): string => ($p = $otro($get))
                        ? $servicio->textoFusion($actual, $p)
                        : 'Seleccione el otro proveedor para ver qué se fusionará.'),
                    Select::make('ruc')
                        ->label('RUC / Cédula definitivo')
                        ->options(fn (Get $get) => ($p = $otro($get)) ? array_filter([$actual->ruc => $actual->ruc, $p->ruc => $p->ruc]) : [])
                        ->required(),
                    Select::make('razon_social')
                        ->label('Razón social definitiva')
                        ->options(fn (Get $get) => ($p = $otro($get)) ? [$actual->razon_social => $actual->razon_social, $p->razon_social => $p->razon_social] : [])
                        ->required(),
                    Checkbox::make('confirmar')
                        ->label('Entiendo que los datos se fusionarán y el otro registro quedará inactivo.')
                        ->accepted(),
                ])
                ->action(function (array $data) use ($actual, $servicio) {
                    try {
                        $otroProveedor = Proveedor::withTrashed()->findOrFail($data['otro_id']);
                        $conservado = $servicio->fusionar($actual, $otroProveedor, (string) $data['ruc'], (string) $data['razon_social'], auth()->user());
                    } catch (DomainException $e) {
                        Notification::make()->title('No se pudo fusionar')->body($e->getMessage())->danger()->persistent()->send();

                        return;
                    }
                    Notification::make()->title('Proveedores fusionados')->body("Se conservó «{$conservado->razon_social}».")->success()->send();
                    $this->redirect(ProveedorResource::getUrl('edit', ['record' => $conservado]));
                }),
        ];
    }
}
