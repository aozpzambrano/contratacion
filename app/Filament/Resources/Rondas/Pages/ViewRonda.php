<?php

namespace App\Filament\Resources\Rondas\Pages;

use App\Filament\Resources\Rondas\RondaResource;
use App\Models\Ronda;
use App\Services\ServicioDocumento;
use App\Services\ServicioLegalizacion;
use App\Services\ServicioRonda;
use DomainException;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

class ViewRonda extends ViewRecord
{
    protected static string $resource = RondaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->accionRegistrarSolicitud(),
            EditAction::make(),
        ];
    }

    /** El jefe de la unidad requirente registra UNA vez el memorando de un tipo de proceso para varios procesos de la ronda. */
    private function accionRegistrarSolicitud(): Action
    {
        /** @var Ronda $ronda */
        $ronda = $this->getRecord();
        $servicio = app(ServicioRonda::class);
        $usuario = auth()->user();

        $campos = [
            Select::make('tipo_proceso_id')
                ->label('Tipo de proceso')
                ->options(fn () => $servicio->tiposElegibles($ronda, $usuario))
                // con un tipo ya elegido al abrir el formulario, sus procesos salen marcados desde el inicio
                ->default(fn () => array_key_first($servicio->tiposElegibles($ronda, $usuario)))
                ->helperText(fn (Get $get) => $get('tipo_proceso_id') ? $servicio->mensajePendientes($ronda, $usuario, (int) $get('tipo_proceso_id')) : null)
                ->live()
                ->afterStateUpdated(fn (Set $set, $state) => $set('procesos', $state
                    ? $servicio->elegibles($ronda, $usuario, (int) $state)->pluck('id')->map(fn ($id) => (string) $id)->all()
                    : []))
                // sin esta regla no se puede continuar mientras haya procesos del tipo que no estan Legalizados
                ->rule(fn () => function (string $atributo, $valor, \Closure $fallar) use ($servicio, $ronda, $usuario) {
                    if ($valor && ($mensaje = $servicio->mensajePendientes($ronda, $usuario, (int) $valor)) !== null) {
                        $fallar($mensaje);
                    }
                })
                ->required(),
            CheckboxList::make('procesos')
                ->label('Procesos que incluye el memorando')
                ->helperText('Solo aparecen los procesos de esta ronda que la unidad ya remitió con sus documentos legalizados («Legalizado»).')
                ->options(fn (Get $get) => $get('tipo_proceso_id')
                    ? $servicio->elegibles($ronda, $usuario, (int) $get('tipo_proceso_id'))
                        ->mapWithKeys(fn ($p) => [$p->id => 'N.° '.$p->id.' — '.($p->codigo ?: 'sin código').' — '.\Illuminate\Support\Str::limit((string) $p->objeto_contratacion, 80)])->all()
                    : [])
                ->default(fn () => ($tipo = array_key_first($servicio->tiposElegibles($ronda, $usuario)))
                    ? $servicio->elegibles($ronda, $usuario, (int) $tipo)->pluck('id')->map(fn ($id) => (string) $id)->all()
                    : [])
                ->required(),
            FileUpload::make('memorando')
                ->label('Memorando de solicitud de publicación (PDF)')
                ->disk(ServicioDocumento::DISCO)
                ->directory('temporal')
                ->visibility('private')
                ->acceptedFileTypes(['application/pdf'])
                ->storeFileNamesIn('nombre_memorando')
                ->required(),
            TextInput::make('numero_memorando')
                ->label('Número del memorando')
                ->helperText('Ingresar como consta en el Memorando')
                ->maxLength(60)
                ->required(),
            Select::make('numero_publicaciones')
                ->label('Número de publicaciones solicitadas')
                ->helperText('Cada publicación puede durar un tiempo distinto. Se indica en horas, en múltiplos de 24: 24 horas = 1 día, 48 horas = 2 días')
                ->options(array_combine(range(1, ServicioLegalizacion::MAX_PUBLICACIONES), range(1, ServicioLegalizacion::MAX_PUBLICACIONES)))
                ->default(1)
                ->live()
                ->required(),
        ];
        for ($n = 1; $n <= ServicioLegalizacion::MAX_PUBLICACIONES; $n++) {
            $campos[] = TextInput::make("horas_{$n}")
                ->label("Publicación {$n}: duración")
                ->numeric()->integer()
                ->minValue(24)->maxValue(ServicioLegalizacion::MAX_HORAS)->step(24)
                ->suffix('horas')
                ->visible(fn (Get $get) => (int) $get('numero_publicaciones') >= $n)
                ->required(fn (Get $get) => (int) $get('numero_publicaciones') >= $n);
        }

        return Action::make('registrar_solicitud')
            ->label('Registrar memorando de la ronda')
            ->icon('heroicon-o-document-text')
            ->visible(fn () => $servicio->puedeRegistrar($this->getRecord(), auth()->user()))
            ->modalHeading('Registrar memorando de solicitud de publicación')
            ->modalDescription('Se registra una sola vez para los procesos que elija: cada uno queda con su memorando, su número y sus publicaciones. La unidad requirente no los carga.')
            ->modalSubmitActionLabel('Registrar')
            ->schema($campos)
            ->action(function (array $data) {
                $ronda = $this->getRecord();
                $archivo = [$this->rutaSubida($data['memorando'] ?? null), $this->rutaSubida($data['nombre_memorando'] ?? ($data['memorando'] ?? null))];
                $horas = [];
                for ($n = 1; $n <= (int) ($data['numero_publicaciones'] ?? 0); $n++) {
                    $horas[] = $data["horas_{$n}"] ?? null;
                }

                try {
                    $solicitud = app(ServicioRonda::class)->registrarSolicitud(
                        $ronda, (int) $data['tipo_proceso_id'], auth()->user(), (array) ($data['procesos'] ?? []),
                        $archivo, (string) ($data['numero_memorando'] ?? ''), $horas
                    );
                } catch (DomainException $e) {
                    Notification::make()->title('No se pudo registrar el memorando')->body($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title('Memorando registrado')
                    ->body('Memorando N.° '.$solicitud->numero_memorando.' registrado para '.$solicitud->procesos()->count().' proceso(s).'
                        .($solicitud->publicados > 0 ? ' '.$solicitud->publicados.' proceso(s) con analista ya asignado pasaron a «Para publicar» y recibieron su número.' : ''))
                    ->success()->send();
            });
    }

    private function rutaSubida(mixed $valor): string
    {
        return is_array($valor) ? (string) array_values($valor)[0] : (string) $valor;
    }
}
