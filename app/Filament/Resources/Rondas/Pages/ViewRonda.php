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
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

class ViewRonda extends ViewRecord
{
    protected static string $resource = RondaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->accionRegistrarSolicitud(),
            $this->accionPublicacionNecesidad(),
            EditAction::make(),
        ];
    }

    /** Descarga el PDF «Publicación de Necesidad» de un memorando: los procesos con NC, enlace y fechas de la publicación elegida. */
    private function accionPublicacionNecesidad(): Action
    {
        /** @var Ronda $ronda */
        $ronda = $this->getRecord();
        $servicio = app(\App\Services\ServicioPublicacionNecesidad::class);
        $usuario = auth()->user();
        $memorandos = $servicio->memorandos($ronda);

        return Action::make('publicacion_necesidad')
            ->label('Publicación de Necesidad')
            ->icon('heroicon-o-document-arrow-down')
            ->visible(fn () => $servicio->puedeDescargar($ronda, $usuario))
            ->modalHeading('Publicación de Necesidad')
            ->modalDescription('Descarga el PDF con los procesos del memorando: proceso, descripción, NC, enlace, fecha de inicio y fecha límite de la publicación elegida.')
            ->modalSubmitActionLabel('Descargar')
            ->schema([
                Select::make('solicitud_id')
                    ->label('Memorando')
                    ->options($memorandos)
                    ->default(array_key_first($memorandos))
                    ->live()
                    ->required(),
                Select::make('publicacion')
                    ->label('Publicación')
                    ->options(fn (Get $get) => $get('solicitud_id')
                        ? $servicio->publicaciones($ronda->solicitudes()->with('detalle')->findOrFail((int) $get('solicitud_id')))
                        : [])
                    ->default(1)
                    ->required(),
            ])
            ->action(function (array $data) use ($ronda, $servicio, $usuario) {
                $solicitud = $ronda->solicitudes()->with('detalle')->findOrFail((int) $data['solicitud_id']);
                try {
                    $pdf = $servicio->generar($solicitud, (int) $data['publicacion'], $usuario);
                } catch (DomainException $e) {
                    Notification::make()->title('No se puede descargar la publicación de necesidad')->body($e->getMessage())->danger()->persistent()->send();

                    return null;
                }

                return response()->streamDownload(function () use ($pdf) {
                    echo $pdf;
                }, $servicio->nombreArchivo($solicitud, (int) $data['publicacion']), ['Content-Type' => 'application/pdf']);
            });
    }

    /** El jefe de la unidad requirente registra UNA vez el memorando de un tipo de proceso para varios procesos de la ronda. */
    private function accionRegistrarSolicitud(): Action
    {
        /** @var Ronda $ronda */
        $ronda = $this->getRecord();
        $servicio = app(ServicioRonda::class);
        $usuario = auth()->user();

        // Aviso de los procesos de la ronda y el tipo que quedan fuera del memorando (null si no queda ninguno)
        $avisoPendientes = fn (Get $get): ?string => $get('tipo_proceso_id')
            ? $servicio->mensajePendientes($ronda, $usuario, (int) $get('tipo_proceso_id'), (array) ($get('procesos') ?? []))
            : null;

        // El Administrador de datos incluye procesos en cualquier estado y los marca uno a uno (no vienen marcados)
        $datos = $servicio->esCargaDatos($usuario);

        $campos = [
            Select::make('tipo_proceso_id')
                ->label('Tipo de proceso')
                ->options(fn () => $servicio->tiposElegibles($ronda, $usuario))
                // con un tipo ya elegido al abrir el formulario, sus procesos salen marcados desde el inicio
                ->default(fn () => array_key_first($servicio->tiposElegibles($ronda, $usuario)))
                ->live()
                ->afterStateUpdated(fn (Set $set, $state) => $set('procesos', $state && ! $datos
                    ? $servicio->elegibles($ronda, $usuario, (int) $state)->pluck('id')->map(fn ($id) => (string) $id)->all()
                    : []))
                ->required(),
            CheckboxList::make('procesos')
                ->label('Procesos que incluye el memorando')
                ->helperText($datos
                    ? 'Marque los procesos que corresponden a este memorando, en cualquier estado en que estén. Aparecen los de la ronda y el tipo que aún no tienen memorando.'
                    : 'Marque los procesos que corresponden a este memorando. Solo aparecen los que la unidad ya remitió con sus documentos legalizados.')
                ->live()
                ->searchable($datos)
                ->bulkToggleable($datos)
                ->options(fn (Get $get) => $get('tipo_proceso_id')
                    ? $servicio->elegibles($ronda, $usuario, (int) $get('tipo_proceso_id'))
                        ->mapWithKeys(fn ($p) => [$p->id => $datos
                            ? ($p->codigo ?: 'Sin código').' — '.\Illuminate\Support\Str::limit((string) $p->objeto_contratacion, 90).' ('.$p->estadoProceso?->nombre.')'
                            : \Illuminate\Support\Str::limit((string) $p->objeto_contratacion, 120)])->all()
                    : [])
                ->default(fn () => ! $datos && ($tipo = array_key_first($servicio->tiposElegibles($ronda, $usuario)))
                    ? $servicio->elegibles($ronda, $usuario, (int) $tipo)->pluck('id')->map(fn ($id) => (string) $id)->all()
                    : [])
                ->required(),
            Text::make(fn (Get $get): string => 'Atención: '.$avisoPendientes($get))
                ->visible(fn (Get $get) => $avisoPendientes($get) !== null),
            Checkbox::make('confirmo_pendientes')
                ->label('Confirmo que quedan procesos pendientes y registro el memorando solo para los procesos marcados')
                ->visible(fn (Get $get) => $avisoPendientes($get) !== null)
                ->accepted()
                ->validationMessages(['accepted' => 'Confirme que desea registrar el memorando con procesos pendientes.']),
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
            if ($n > 1) {
                $campos[] = Checkbox::make("solo_sin_ofertas_{$n}")
                    ->label("Publicación {$n}: solo si las publicaciones anteriores no reciben ofertas")
                    ->helperText(ServicioLegalizacion::textoCondicion($n).' Si hay al menos una oferta, el proceso pasa a comisión sin esta publicación.')
                    ->default(true)
                    ->visible(fn (Get $get) => (int) $get('numero_publicaciones') >= $n);
            }
        }

        return Action::make('registrar_solicitud')
            ->label('Registrar memorando de la ronda')
            ->icon('heroicon-o-document-text')
            ->visible(fn () => $servicio->puedeRegistrar($this->getRecord(), auth()->user()))
            ->modalHeading('Registrar memorando de solicitud de publicación')
            ->modalDescription('Elija los procesos que corresponden al memorando de solicitud de publicación: cada proceso registra memorando, número y sus publicaciones.')
            ->modalSubmitActionLabel('Registrar')
            ->schema($campos)
            ->action(function (array $data) {
                $ronda = $this->getRecord();
                $archivo = [$this->rutaSubida($data['memorando'] ?? null), $this->rutaSubida($data['nombre_memorando'] ?? ($data['memorando'] ?? null))];
                $horas = [];
                for ($n = 1; $n <= (int) ($data['numero_publicaciones'] ?? 0); $n++) {
                    $horas[] = $data["horas_{$n}"] ?? null;
                }
                $soloSinOfertas = [];
                for ($n = 1; $n <= (int) ($data['numero_publicaciones'] ?? 0); $n++) {
                    $soloSinOfertas[] = $n > 1 && (bool) ($data["solo_sin_ofertas_{$n}"] ?? false);
                }

                try {
                    $solicitud = app(ServicioRonda::class)->registrarSolicitud(
                        $ronda, (int) $data['tipo_proceso_id'], auth()->user(), (array) ($data['procesos'] ?? []),
                        $archivo, (string) ($data['numero_memorando'] ?? ''), $horas, (bool) ($data['confirmo_pendientes'] ?? false), $soloSinOfertas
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
