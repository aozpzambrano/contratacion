<?php

namespace App\Filament\Resources\Procesos\Pages;

use App\Filament\Resources\Procesos\ProcesoResource;
use App\Models\Proceso;
use App\Models\Proveedor;
use App\Models\TransicionProceso;
use App\Models\User;
use App\Services\ServicioActaProformas;
use App\Services\ServicioCheckList;
use App\Services\ServicioContrato;
use App\Services\ServicioDatosOrden;
use App\Services\ServicioDevolucionSinOfertas;
use App\Services\ServicioDocumento;
use App\Services\ServicioDocumentoFijo;
use App\Services\ServicioEjecucion;
use App\Services\ServicioEntregas;
use App\Services\ServicioLegalizacion;
use App\Services\ServicioOferta;
use App\Services\ServicioPublicacion;
use App\Services\ServicioProceso;
use App\Services\ServicioProveedor;
use App\Services\ServicioEnvioRevision;
use App\Services\ServicioInformeComision;
use App\Services\ServicioRemisionCertificaciones;
use App\Services\ServicioRemisionOfertas;
use DomainException;
use Filament\Actions\Action;
use Illuminate\Support\Arr;
use Filament\Actions\ActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Livewire\Attributes\On;

class ViewProceso extends ViewRecord
{
    protected static string $resource = ProcesoResource::class;

    /** Tipo de procedimiento (Abastecimiento Centralizado, Ínfima Cuantía...) y ronda, bajo el título del proceso. */
    public function getSubheading(): ?string
    {
        $proceso = $this->getRecord();
        $partes = array_filter([$proceso->tipoProceso?->nombre, $proceso->ronda ? 'Ronda: '.$proceso->ronda->nombre : null]);

        return $partes === [] ? null : implode(' · ', $partes);
    }

    /**
     * Tras la primera descarga del acta la pagina se vuelve a pedir sola: los botones del encabezado se calculan al
     * cargar el componente, asi que sin esta nueva peticion "Solicitar designacion de comision" no aparecia hasta recargar.
     */
    #[On('acta-descargada')]
    #[On('checklist-descargado')]
    public function actaDescargada(): void
    {
        // la sola peticion de Livewire vuelve a evaluar getHeaderActions()
    }

    protected function getHeaderActions(): array
    {
        $servicio = app(ServicioProceso::class);
        $usuario = auth()->user();
        $proceso = $this->getRecord();
        $acciones = [];
        $finalizaciones = []; // acciones finales de la ejecucion contractual, al final de la fila
        $devoluciones = []; // "Devolver a la unidad requirente" va al final de la fila para no pulsarlo por error

        // Transiciones del flujo disponibles para este usuario en el estado actual
        foreach ($servicio->transicionesDisponibles($proceso, $usuario) as $transicion) {
            // "Remitir documentos legalizados" tiene su propio formulario (PDF firmados, memorando y publicaciones)
            if (in_array($transicion->codigo, ServicioLegalizacion::TRANSICIONES, true)) {
                $acciones[] = $this->accionRemitirLegalizados($proceso, $usuario, $transicion->codigo === ServicioLegalizacion::REABRIR);

                continue;
            }

            // "Reabrir" del analista solo lo usa internamente la devolucion sin ofertas: en Para reapertura reabre la unidad
            if ($transicion->codigo === 'reabrir') {
                continue;
            }

            // Decisiones del flujo, solo despues de registrar las ofertas de la ultima publicacion (las calcula la BD):
            // "Remitir ofertas", "Publicar" de nuevo o devolver el expediente (formulario propio, ver mas abajo).
            if ($transicion->codigo === ServicioRemisionOfertas::TRANSICION_SOLICITUD) {
                // Primero se descarga el Acta de Recepcion de Proformas (color del tema, sola); despues se habilita
                // "Solicitar designacion de comision" al inicio y la descarga queda a su derecha, transparente.
                if (app(ServicioRemisionOfertas::class)->puedeSolicitarDesignacion($proceso, $usuario)) {
                    $descargada = app(ServicioActaProformas::class)->descargadaEnCiclo($proceso);
                    if ($descargada) {
                        // infima cuantia: no hay comision, pasa directo a estudio de mercado
                        $acciones[] = $proceso->esInfimaCuantia()
                            ? $this->accionRemitirEstudioMercado($proceso, $usuario)
                            : $this->accionSolicitarDesignacion($proceso, $usuario);
                    }
                    $acciones[] = $this->accionDescargarActaProformas($proceso, $usuario, $descargada);
                }

                continue;
            }
            if ($transicion->codigo === 'remitir_ofertas') {
                // Remitir ofertas pide el Memorando de designacion y el Acta de recepcion de proformas legalizada
                // (el acta se descargo antes de solicitar la designacion; se puede volver a descargar).
                if (app(ServicioRemisionOfertas::class)->puedeRemitir($proceso, $usuario)) {
                    $acciones[] = $this->accionRemitirOfertas($proceso, $usuario);
                    $acciones[] = $this->accionDescargarActaProformas($proceso, $usuario, true);
                }

                continue;
            }

            // La devolucion sin ofertas (desde Publicado) incluye la reapertura y sus dos PDF: tiene su propia accion.
            if ($transicion->codigo === 'devolver_expediente' && $proceso->estadoProceso?->codigo === 'PUBLICADO') {
                continue;
            }

            // "Enviar a revision" / "Reenviar": la unidad carga los documentos en el propio formulario del boton
            if (in_array($transicion->codigo, ServicioEnvioRevision::TRANSICIONES, true)) {
                $acciones[] = $this->accionEnviarARevision($transicion, $proceso, $usuario);

                continue;
            }

            // Aprobado: el analista descarga el Check List y despues agrega los documentos del proceso
            if ($transicion->codigo === ServicioCheckList::TRANSICION) {
                $checklist = app(ServicioCheckList::class);
                if ($checklist->puedeDescargar($proceso, $usuario)) {
                    $descargado = $checklist->descargado($proceso);
                    if ($descargado) {
                        $acciones[] = $this->accionAgregarDocumentos($proceso, $usuario);
                    }
                    $acciones[] = $this->accionDescargarCheckList($proceso, $usuario, $descargado);
                }

                continue;
            }

            // La unidad registra Stock de Bodega y las cuatro certificaciones (formulario propio)
            if ($transicion->codigo === ServicioRemisionCertificaciones::TRANSICION) {
                $acciones[] = $this->accionRemitirCertificaciones($proceso, $usuario);

                continue;
            }

            // Fase Contractual: cada paso carga su PDF en el propio formulario
            if ($transicion->codigo === ServicioContrato::TRANSICION_LEGALIZAR) {
                $acciones[] = $this->accionLegalizarContrato($proceso, $usuario);

                continue;
            }
            if ($transicion->codigo === ServicioContrato::TRANSICION_DESIGNAR) {
                $acciones[] = $this->accionDesignarAdministrador($proceso, $usuario);

                continue;
            }

            // Ejecucion contractual: el administrador finaliza con el acta definitiva o termina el contrato (formularios propios)
            // (solo despues de registrar las entregas del contrato)
            // «Finalizar con Acta Definitiva» y «Terminar contrato» ya no tienen boton: toda ejecucion se cierra en SOCE
            if (in_array($transicion->codigo, [ServicioEjecucion::TRANSICION_ACTA_DEFINITIVA, ServicioEjecucion::TRANSICION_TERMINAR], true)) {
                continue;
            }

            // La Comision Tecnica remite su informe (formulario propio)
            if (in_array($transicion->codigo, ServicioInformeComision::TRANSICIONES, true)) {
                continue;
            }

            // "Publicar" pide los datos de la publicacion (necesidad, link y fechas)

            if (in_array($transicion->codigo, ['publicar', 'republicar'], true)) {
                if (! app(ServicioPublicacion::class)->puedePublicar($proceso, $usuario)) {
                    continue;
                }
                $acciones[] = $this->accionPublicar($proceso, $usuario);

                continue;
            }

            $accion = Action::make('transicion_'.$transicion->codigo)
                ->label($transicion->nombre)
                ->color($transicion->requiere_comentario ? 'warning' : 'primary')
                ->modalHeading($transicion->nombre)
                ->modalSubmitActionLabel('Confirmar')
                ->schema($this->camposDeTransicion($transicion, $proceso))
                ->action(function (array $data) use ($servicio, $proceso, $transicion, $usuario) {
                    $this->ejecutar(fn () => $servicio->aplicarTransicion(
                        $proceso, $transicion, $usuario, $data['comentario'] ?? null, ['documentos' => $data['documentos'] ?? null, 'cierre' => Arr::only($data, ['numero_acta_final', 'fecha_acta_final', 'solicita_pago', 'fecha_solicitud_pago', 'numero_memorando_pago'])]
                    ),
                        'Estado actualizado: '.$transicion->estadoDestino->nombre);
                });

            if ($transicion->codigo === ServicioEjecucion::TRANSICION_CERRAR_EN_SOCE) {
                $accion->color('success')->icon('heroicon-o-lock-closed')
                    ->modalDescription('Al cerrar su gestión en el sistema SOCE ya no podrá registrar más documentos ni modificar la ejecución.');
            }
            if ($transicion->codigo === ServicioEjecucion::TRANSICION_CIERRE_SOCE) {
                $accion->color('success')->icon('heroicon-o-check-badge')
                    ->modalDescription('Confirme el cierre del proceso en el sistema SOCE. Con esto finaliza todo el proceso de contratación. '.app(ServicioEjecucion::class)->textoDatosCierre($proceso));
            }

            if (in_array($transicion->codigo, ['devolver_legalizacion', 'devolver_publicacion'], true)) {
                $devoluciones[] = $accion;
            } else {
                $acciones[] = $accion;
            }
        }

        // El Administrador de Contrato asignado primero registra las entregas del contrato; sin ellas no se habilita lo demas
        $entregas = app(ServicioEntregas::class);
        if ($entregas->puedeRegistrarPlan($proceso, $usuario)) {
            $acciones[] = $this->accionRegistrarEntregas($proceso, $usuario, $entregas->tienePlan($proceso));
        }
        // «Registrar entrega realizada» ya no existe: las entregas se actualizan con los Excel y la fecha de entrega
        if (app(ServicioDatosOrden::class)->puedeEditarDatos($proceso, $usuario)) {
            $acciones[] = $this->accionDatosOrden($proceso, $usuario);
        }
        if (app(ServicioDatosOrden::class)->puedeEditar($proceso, $usuario)) {
            $acciones[] = $this->accionSeguimientoContrato($proceso, $usuario);
        }

        // ...y luego los documentos de su gestion (actas provisionales, entregas, pagos...)
        if (app(ServicioEjecucion::class)->puedeRegistrar($proceso, $usuario)) {
            $acciones[] = $this->accionRegistrarDocumentoEjecucion($proceso, $usuario);
        }
        array_push($acciones, ...$finalizaciones);

        // Compras genera el codigo antes de publicar
        if ($servicio->puedeGenerarCodigo($proceso, $usuario)) {
            $acciones[] = Action::make('generar_codigo')
                ->label('Generar código del proceso')
                ->color('success')
                ->requiresConfirmation()
                ->modalDescription('Se asignará el siguiente número disponible. El código no podrá modificarse.')
                ->action(function () use ($servicio, $proceso, $usuario) {
                    $this->ejecutar(fn () => $servicio->generarCodigo($proceso, $usuario), 'Código del proceso generado');
                });
        }

        // El jefe de Compras asigna al analista responsable
        if ($servicio->puedeAsignarAnalista($proceso, $usuario)) {
            $acciones[] = Action::make('asignar_analista')
                ->label('Asignar analista')
                ->schema([
                    Select::make('analista_id')
                        ->label('Analista de Compras')
                        ->options(fn () => $servicio->analistasConCarga())
                        ->searchable()
                        ->required(),
                ])
                ->action(function (array $data) use ($servicio, $proceso, $usuario) {
                    $this->ejecutar(fn () => $servicio->asignarAnalista(
                        $proceso, User::findOrFail($data['analista_id']), $usuario
                    ), 'Analista asignado');

                    // Legalizado sin memorando de la ronda: aun no pasa a Para publicar ni recibe su numero
                    $actual = $proceso->fresh(['estadoProceso']);
                    if ($actual->estadoProceso?->codigo === 'LEGALIZADO' && $actual->solicitudRemitida() === null && $servicio->tieneAsignacionDesdeEstado($actual, 'COMPRAS_ANALISTA')) {
                        Notification::make()->title('El proceso aún no pasa a publicación')
                            ->body('Compras todavía no registra el memorando de solicitud de publicación de la ronda. Cuando se registre, el proceso pasará a «Para publicar» y recibirá su número automáticamente.')
                            ->warning()->send();
                    }
                });
        }

        // El Administrador de datos y el Administrador del sistema asignan la unidad requirente (p. ej. en procesos de la carga inicial)
        if (app(\App\Services\ServicioAsignacionUnidad::class)->puedeAsignar($usuario)) {
            $acciones[] = \App\Filament\Resources\Procesos\Tables\ProcesosTable::accionAsignarUnidad(false);
        }

        if (app(ServicioOferta::class)->puedeRegistrar($proceso, $usuario)) {
            $acciones[] = $this->accionOfertas($proceso, $usuario);
        }

        // ZIP general: una carpeta por publicacion con su Necesidad finalizada y las ofertas de cada proveedor
        // "Remitir Informe" (Comision Tecnica) va primero y, a su derecha, la descarga de ofertas
        if (app(ServicioInformeComision::class)->puedeRemitir($proceso, $usuario)) {
            $acciones[] = $this->accionRemitirInforme($proceso, $usuario);
        }

        if (app(ServicioOferta::class)->puedeDescargarTodas($proceso, $usuario)) {
            $acciones[] = Action::make('descargar_ofertas')
                ->label('Descargar ofertas (ZIP)')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->url(route('procesos.ofertas_zip', $proceso->id), shouldOpenInNewTab: true);
        }

        if (app(ServicioDevolucionSinOfertas::class)->puedeDevolver($proceso, $usuario)) {
            $acciones[] = $this->accionDevolverSinOfertas($proceso, $usuario);
        }

        // Documentos para publicar (fijos) del tipo de proceso (reglamento, orden de compra, anexos) para Compras
        $fijos = app(ServicioDocumentoFijo::class);
        if ($fijos->puedeVer($proceso, $usuario)) {
            $descargas = [];
            foreach ($fijos->disponibles($proceso) as $fijo) {
                $descargas[] = Action::make('fijo_'.$fijo->id)
                    ->label($fijo->nombre.($fijo->es_plantilla ? ' (Word, completado)' : ''))
                    ->icon('heroicon-o-arrow-down-tray')
                    ->action(fn () => $fijos->descargar($fijo, $proceso, $usuario));
            }
            if ($descargas !== []) {
                $acciones[] = ActionGroup::make($descargas)
                    ->label('Documentos para publicar')
                    ->icon('heroicon-o-folder-open')
                    ->button()
                    ->color('gray');
            }
        }

        $acciones[] = EditAction::make();

        return array_merge($acciones, $devoluciones);
    }

    /** Leyenda con el rango permitido: desde la fecha de publicacion hasta la fecha limite. */
    private function rangoEntrega(Proceso $proceso): ?string
    {
        $p = app(ServicioOferta::class)->publicacionActual($proceso);
        if ($p === null) {
            return null;
        }
        $zona = config('app.zona_usuario');
        $formato = fn ($f) => \Illuminate\Support\Carbon::parse($f)->setTimezone($zona)->format('d/m/Y H:i');

        return 'Entre la publicación ('.$formato($p->fecha_publicacion).') y la fecha límite ('.$formato($p->fecha_limite).'), inclusive.';
    }

    private function filaOferta(Proceso $proceso): array
    {
        return [
            'identificacion' => null,
            'razon_social' => null,
            'precios' => $proceso->items->map(fn ($i) => [
                'item_id' => $i->id, 'linea' => $i->numero_linea, 'descripcion' => $i->descripcion, 'cantidad' => (int) $i->cantidad, 'precio' => null,
            ])->values()->all(),
        ];
    }

    private static function dinero(float $valor): string
    {
        return '$ '.number_format($valor, 2, '.', ',');
    }

    /** Ofertas de la ultima publicacion: numero, proveedor y precio unitario por cada item (el total se calcula). */
    private function accionOfertas(Proceso $proceso, User $usuario): Action
    {
        $proceso->loadMissing('items');
        $max = ServicioOferta::MAX_OFERTAS;

        return Action::make('ofertas')
            ->label('Ofertas')
            ->icon('heroicon-o-currency-dollar')
            ->color('success')
            ->modalHeading('Registrar ofertas')
            ->modalDescription('Registrar las ofertas recibidas en el sistema SOCE.')
            ->modalSubmitActionLabel('Registrar ofertas')
            ->modalWidth('5xl')
            ->fillForm(fn () => ['numero_ofertas' => 1, 'ofertas' => [$this->filaOferta($proceso)]])
            ->schema([
                Select::make('numero_ofertas')
                    ->label('Número de ofertas recibidas')
                    ->options(array_combine(range(0, $max), range(0, $max)))
                    ->live()
                    ->afterStateUpdated(function ($state, Get $get, Set $set) use ($proceso) {
                        $actuales = array_values((array) $get('ofertas'));
                        $filas = [];
                        for ($i = 0; $i < (int) $state; $i++) {
                            $filas[] = $actuales[$i] ?? $this->filaOferta($proceso);
                        }
                        $set('ofertas', $filas);
                    })
                    ->required(),
                Repeater::make('ofertas')
                    ->hiddenLabel()
                    ->addable(false)->deletable(false)->reorderable(false)
                    ->itemLabel(fn (array $state) => filled($state['razon_social'] ?? null) ? $state['razon_social'] : 'Oferta')
                    ->columns(2)
                    ->schema([
                        // Al completar el RUC/cedula de un proveedor registrado se completa la razon social
                        TextInput::make('identificacion')
                            ->label('RUC / Cédula')
                            ->maxLength(13)
                            ->required()
                            ->live(onBlur: true)
                            ->afterStateUpdated(function ($state, Set $set) {
                                if ($p = app(ServicioProveedor::class)->porRuc($state)) {
                                    $set('razon_social', $p->razon_social);
                                }
                            }),
                        TextInput::make('razon_social')
                            ->label('Razón Social')
                            ->maxLength(250)
                            ->required()
                            // si el proveedor ya esta registrado su razon social no se digita: se corrige en el modulo Proveedores
                            ->readOnly(fn (Get $get): bool => app(ServicioProveedor::class)->porRuc($get('identificacion')) !== null)
                            ->helperText(fn (Get $get): ?string => app(ServicioProveedor::class)->porRuc($get('identificacion')) !== null
                                ? 'Proveedor registrado. Para corregir sus datos solicite al Jefe de Compras.' : null),
                        DateTimePicker::make('fecha_entrega')
                            ->label('Fecha y hora de entrega de ofertas')
                            ->helperText($this->rangoEntrega($proceso))
                            ->native()
                            ->seconds(false)
                            ->required()
                            // se valida en el mismo modal, al salir del campo y al enviar
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn ($livewire, DateTimePicker $component) => $livewire->validateOnly($component->getStatePath()))
                            ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail) use ($proceso) {
                                if (blank($value)) {
                                    return;
                                }
                                // el valor digitado esta en la zona del usuario; el servicio compara en la zona de la aplicacion
                                try {
                                    $enApp = \Illuminate\Support\Carbon::parse((string) $value, config('app.zona_usuario'))
                                        ->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
                                } catch (\Throwable) {
                                    $fail('Ingrese la fecha y hora de entrega de la oferta.');

                                    return;
                                }
                                if ($mensaje = app(ServicioOferta::class)->errorFechaEntrega($proceso, $enApp)) {
                                    $fail($mensaje);
                                }
                            }),
                        Repeater::make('precios')
                            ->label('Precio unitario por ítem')
                            ->addable(false)->deletable(false)->reorderable(false)
                            ->columnSpanFull()
                            ->columns(3)
                            ->schema([
                                Hidden::make('item_id'), Hidden::make('linea'), Hidden::make('descripcion'), Hidden::make('cantidad'),
                                Text::make(fn (Get $get) => '#'.$get('linea').' — '.$get('descripcion').' (cantidad: '.number_format((int) $get('cantidad')).')')->columnSpan(1),
                                TextInput::make('precio')->label('Precio unitario')->numeric()->minValue(0)->prefix('$')->live(onBlur: true)->required(),
                                Text::make(fn (Get $get) => 'Total del ítem: '.self::dinero((float) $get('cantidad') * (float) $get('precio'))),
                            ]),
                        Text::make(fn (Get $get) => 'Total del proceso: '.self::dinero(
                            collect((array) $get('precios'))->sum(fn ($p) => (float) ($p['cantidad'] ?? 0) * (float) ($p['precio'] ?? 0))
                        ))->columnSpanFull(),
                        // Al final de cada oferta: los archivos del proveedor. Una carpeta se arrastra completa (cada archivo
                        // queda cargado) o se sube comprimida en un ZIP.
                        Hidden::make('nombres_archivos'),
                        FileUpload::make('archivos')
                            ->label('Oferta del proveedor')
                            ->helperText('Puede cargar varios archivos (PDF, Word, Excel o ZIP).')
                            ->disk(ServicioDocumento::DISCO)
                            ->directory('temporal')
                            ->visibility('private')
                            ->acceptedFileTypes([
                                'application/pdf',
                                'application/msword',
                                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                                'application/vnd.ms-excel',
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/zip', 'application/x-zip-compressed',
                            ])
                            ->multiple()
                            ->maxFiles(ServicioOferta::MAX_ARCHIVOS_POR_OFERTA)
                            ->storeFileNamesIn('nombres_archivos')
                            ->columnSpanFull()
                            ->required(),
                    ]),
                // Al final del registro, tambien cuando la publicacion no recibio ofertas
                $this->campoPdf('necesidad', 'Necesidad de Contratación Finalizada de esta publicación (PDF)'),
            ])
            ->action(function (array $data) use ($proceso, $usuario) {
                $ofertas = collect(array_values((array) $data['ofertas']))->map(fn ($o) => [
                    'identificacion' => (string) ($o['identificacion'] ?? ''),
                    'razon_social' => (string) ($o['razon_social'] ?? ''),
                    'fecha_entrega' => (string) ($o['fecha_entrega'] ?? ''),
                    'precios' => collect((array) ($o['precios'] ?? []))->mapWithKeys(fn ($p) => [(int) $p['item_id'] => $p['precio'] ?? null])->all(),
                    'archivos' => $this->archivosConNombre((array) ($o['archivos'] ?? []), (array) ($o['nombres_archivos'] ?? [])),
                ])->all();

                $necesidad = [$this->rutaSubida($data['necesidad'] ?? null), $this->rutaSubida($data['nombre_necesidad'] ?? null)];

                $this->ejecutar(fn () => app(ServicioOferta::class)->registrar($proceso, $usuario, $ofertas, $necesidad), 'Ofertas registradas');
            });
    }

    /** Datos de la publicacion: necesidad de contratacion (texto), link y fechas (solo fecha, sin hora). */
    private function accionPublicar(Proceso $proceso, User $usuario): Action
    {
        $servicio = app(ServicioPublicacion::class);
        $hechas = $proceso->publicaciones()->count();
        $pedidas = $servicio->publicacionesSolicitadas($proceso);

        return Action::make('transicion_publicar')
            ->label('Publicar')
            ->icon('heroicon-o-megaphone')
            ->modalHeading('Publicar')
            ->modalDescription('Publicación '.($hechas + 1).($pedidas > 0 ? " de {$pedidas} solicitada(s) por la unidad requirente." : '.'))
            ->modalSubmitActionLabel('Registrar publicación')
            ->modalWidth('2xl')
            ->schema([
                TextInput::make('necesidad')
                    ->label('Necesidad de Contratación Publicación')
                    ->maxLength(ServicioPublicacion::MAX_NECESIDAD)
                    ->required(),
                TextInput::make('enlace')
                    ->label('Link de Publicación')
                    ->url()
                    ->placeholder('https://')
                    ->required(),
                DateTimePicker::make('fecha_publicacion')
                    ->label('Fecha de Publicación')
                    ->native()
                    ->seconds(false)
                    ->live()
                    ->required(),
                DateTimePicker::make('fecha_limite')
                    ->label('Fecha Límite')
                    ->helperText('Debe ser posterior a la Fecha de Publicación.')
                    ->native()
                    ->seconds(false)
                    ->after('fecha_publicacion')
                    ->required(),
            ])
            ->action(function (array $data) use ($servicio, $proceso, $usuario) {
                $this->ejecutar(fn () => $servicio->registrar(
                    $proceso, $usuario, (string) $data['necesidad'], (string) $data['enlace'],
                    (string) $data['fecha_publicacion'], (string) $data['fecha_limite'],
                ), 'Publicación registrada');
            });
    }

    /**
     * Un solo formulario: PDF legalizados (firmados electronicamente) de los documentos que lo exigen,
     * memorando de solicitud de publicacion, su numero y las horas de cada publicacion.
     */
    private function accionRemitirLegalizados(Proceso $proceso, User $usuario, bool $reapertura = false): Action
    {
        $pendientes = app(ServicioDocumento::class)->documentosPorLegalizar($proceso)->load('tipoDocumento:id,nombre');

        $pdf = fn (string $nombre, string $etiqueta, ?string $guardaNombre = null) => FileUpload::make($nombre)
            ->label($etiqueta)
            ->disk(ServicioDocumento::DISCO)
            ->directory('temporal')
            ->visibility('private')
            ->acceptedFileTypes(['application/pdf'])
            ->storeFileNamesIn($guardaNombre ?? 'nombre_'.$nombre)
            ->required();

        $campos = [];
        foreach ($pendientes as $documento) {
            // la etiqueta es el nombre del tipo (Informe de Necesidad, Especificaciones Técnicas), no el nombre del archivo
            $campos[] = $pdf("legalizado_{$documento->id}", "{$documento->tipoDocumento->nombre} legalizado (PDF firmado electrónicamente)");
        }
        // Orden: legalizados (Informe, Especificaciones), Distributivo, Fichas, Certificado, Validacion, Autorizacion y Memorando
        $adicionales = app(ServicioLegalizacion::class)->tiposAdicionalesPendientes($proceso);
        $distributivoPendiente = $adicionales->contains('codigo', ServicioLegalizacion::TIPO_DISTRIBUTIVO)
            || $adicionales->contains('codigo', ServicioLegalizacion::TIPO_DISTRIBUTIVO_LEGALIZADO);

        // Distributivo: uno o varios archivos Excel (.xlsx), uno por item (obligatorio mientras el proceso no tenga uno)
        // un solo campo: el Excel genera la distribucion y el PDF es el Distributivo legalizado (se separan por la extension)
        $mimesDistributivo = array_values(array_unique(array_merge(
            \App\Models\TipoDocumento::where('codigo', ServicioLegalizacion::TIPO_DISTRIBUTIVO)->first()?->mimesPermitidos()
                ?: ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            ['application/pdf'],
        )));
        $campos[] = FileUpload::make('distributivo')
            ->label('Distributivo: Excel (.xlsx, genera la distribución; uno por ítem) y PDF legalizado. Adjunte todos los archivos')
            ->visible(! $reapertura || $distributivoPendiente)
            ->disk(ServicioDocumento::DISCO)
            ->directory('temporal')
            ->visibility('private')
            ->acceptedFileTypes($mimesDistributivo)
            ->multiple()
            ->storeFileNamesIn('nombre_distributivo')
            ->required($distributivoPendiente);

        // Personal para Designacion: un solo archivo PDF, Word o Excel; obligatorio en cada remision y en cada reapertura
        $campoPersonal = FileUpload::make('personal_designacion')
            ->label('Personal para Designación (PDF, Word o Excel; un solo archivo)')
            ->disk(ServicioDocumento::DISCO)
            ->directory('temporal')
            ->visibility('private')
            ->acceptedFileTypes([
                'application/pdf',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-excel',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            ])
            ->storeFileNamesIn('nombre_personal_designacion')
            ->required();

        // Fichas tecnicas, certificados, etc. (varios archivos por tipo); solo los que aun no se han cargado
        foreach ($adicionales->whereNotIn('codigo', [ServicioLegalizacion::TIPO_DISTRIBUTIVO, ServicioLegalizacion::TIPO_DISTRIBUTIVO_LEGALIZADO]) as $tipo) {
            $campos[] = FileUpload::make("adicional_{$tipo->id}")
                ->label($tipo->nombre.' ('.$tipo->formatosLegibles().', puede adjuntar varios)')
                ->disk(ServicioDocumento::DISCO)
                ->directory('temporal')
                ->visibility('private')
                ->acceptedFileTypes($tipo->mimesPermitidos())
                ->multiple()
                ->storeFileNamesIn("nombre_adicional_{$tipo->id}")
                ->required();
        }
        // Va justo antes del Memorando de solicitud de publicacion (tambien al reabrir)
        // Al reabrir, el formulario empieza por el Memorando y despues pide los documentos (incluido el Distributivo)
        $bloqueDocumentos = $campos;
        $campos = [];
        // Primera remision (Para legalizar): la unidad NO carga el memorando, su numero ni las publicaciones: los registra el
        // Jefe de Compras una sola vez por ronda y tipo. Reapertura y re-publicacion siguen siendo individuales.
        $primeraRemision = ! $reapertura && $proceso->estadoProceso?->codigo === 'PARA_LEGALIZAR';
        if (! $primeraRemision) {
            $campos[] = $pdf('memorando', 'Memorando de solicitud de publicación (PDF)');
            $campos[] = TextInput::make('numero_memorando')
                ->label('Número del memorando')
                ->helperText('Ingresar como consta en el Memorando')
                ->maxLength(60)
                ->required();
            $campos[] = Select::make('numero_publicaciones')
                ->label('Número de publicaciones solicitadas')
                ->helperText('Cada publicación puede durar un tiempo distinto. Se indica en horas, en múltiplos de 24: 24 horas = 1 día, 48 horas = 2 días')
                ->options(array_combine(range(1, ServicioLegalizacion::MAX_PUBLICACIONES), range(1, ServicioLegalizacion::MAX_PUBLICACIONES)))
                ->default(1)
                ->live()
                ->required();
            for ($n = 1; $n <= ServicioLegalizacion::MAX_PUBLICACIONES; $n++) {
                $campos[] = TextInput::make("horas_{$n}")
                    ->label("Publicación {$n}: duración")
                    ->numeric()->integer()
                    ->minValue(24)->maxValue(ServicioLegalizacion::MAX_HORAS)->step(24)
                    ->rule(fn () => function (string $atributo, $valor, \Closure $fallar) {
                        if ($valor !== null && $valor !== '' && (int) $valor % 24 !== 0) {
                            $fallar('Las horas deben ser 24 o un múltiplo de 24.');
                        }
                    })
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
        }

        $campos = $reapertura ? array_merge([$campoPersonal], $campos, $bloqueDocumentos) : array_merge($bloqueDocumentos, [$campoPersonal], $campos);

        return Action::make($reapertura ? 'transicion_reabrir_unidad' : 'transicion_remitir_legalizados')
            ->label($reapertura ? 'Reabrir proceso' : 'Remitir documentos legalizados')
            ->icon($reapertura ? 'heroicon-o-arrow-path' : 'heroicon-o-paper-airplane')
            ->modalHeading($reapertura ? 'Reabrir proceso' : 'Remitir documentos legalizados')
            ->modalDescription($reapertura
                ? 'Se abre un nuevo ciclo: los datos del ciclo anterior quedan en el historial y el nuevo memorando se guarda en Documentos. Se piden solo los documentos que el proceso aún no tiene.'
                : 'La documentación pasa al área de compras para su publicación.')
            ->modalSubmitActionLabel($reapertura ? 'Reabrir' : 'Remitir')
            ->modalWidth('3xl')
            ->schema($campos)
            ->action(function (array $data) use ($proceso, $usuario, $pendientes, $adicionales, $reapertura, $primeraRemision) {
                $archivo = fn (string $campo): array => [$this->rutaSubida($data[$campo]), $this->rutaSubida($data['nombre_'.$campo] ?? $data[$campo])];

                $legalizados = [];
                foreach ($pendientes as $documento) {
                    $legalizados[$documento->id] = $archivo("legalizado_{$documento->id}");
                }
                $extras = [];
                foreach ($adicionales as $tipo) {
                    $nombres = (array) ($data["nombre_adicional_{$tipo->id}"] ?? []);
                    foreach ((array) ($data["adicional_{$tipo->id}"] ?? []) as $ruta) {
                        $extras[$tipo->id][] = [(string) $ruta, (string) ($nombres[$ruta] ?? basename((string) $ruta))];
                    }
                }
                $distributivos = [];
                $nombresDistributivo = (array) ($data['nombre_distributivo'] ?? []);
                foreach ((array) ($data['distributivo'] ?? []) as $ruta) {
                    $distributivos[] = [(string) $ruta, (string) ($nombresDistributivo[$ruta] ?? basename((string) $ruta))];
                }

                $personal = $archivo('personal_designacion');

                $horas = [];
                for ($n = 1; $n <= (int) ($data['numero_publicaciones'] ?? 0); $n++) {
                    $horas[] = $data["horas_{$n}"] ?? null;
                }
                $soloSinOfertas = [];
                for ($n = 1; $n <= (int) ($data['numero_publicaciones'] ?? 0); $n++) {
                    $soloSinOfertas[] = $n > 1 && (bool) ($data["solo_sin_ofertas_{$n}"] ?? false);
                }
                // primera remision: sin memorando (lo registra el Jefe de Compras por ronda)
                $memorando = $primeraRemision ? ['', ''] : $archivo('memorando');
                $numeroMemorando = $primeraRemision ? '' : (string) $data['numero_memorando'];

                $this->ejecutar(fn () => app(ServicioLegalizacion::class)->remitir(
                    $proceso, $usuario, $legalizados, $memorando, $numeroMemorando, $horas, $extras, $distributivos, $personal, $soloSinOfertas
                ), $reapertura ? 'Proceso reabierto: nuevo ciclo remitido a Compras' : 'Documentos legalizados remitidos a Compras');
            });
    }

    private function campoPdf(string $nombre, string $etiqueta): FileUpload
    {
        return FileUpload::make($nombre)
            ->label($etiqueta)
            ->disk(ServicioDocumento::DISCO)
            ->directory('temporal')
            ->visibility('private')
            ->acceptedFileTypes(['application/pdf'])
            ->storeFileNamesIn('nombre_'.$nombre)
            ->required();
    }

    /** Infima cuantia: el analista registra el Acta de Recepcion de Proformas legalizada y remite el proceso a estudio de mercado. */
    private function accionRemitirEstudioMercado(Proceso $proceso, User $usuario): Action
    {
        return Action::make('transicion_remitir_estudio_mercado')
            ->label('Remitir a estudio de mercado')
            ->icon('heroicon-o-paper-airplane')
            ->modalHeading('Remitir a estudio de mercado')
            ->modalDescription('Cargue el Acta de Constancia de Recepción de Proformas legalizada. En ínfima cuantía no hay comisión: el estudio de mercado lo registra el analista asignado.')
            ->modalSubmitActionLabel('Remitir')
            ->schema([
                $this->campoPdf('acta_proformas', 'Acta de Constancia de Recepción de Proformas (PDF legalizado)'),
            ])
            ->action(function (array $data) use ($proceso, $usuario) {
                $acta = [$this->rutaSubida($data['acta_proformas']), $this->rutaSubida($data['nombre_acta_proformas'] ?? $data['acta_proformas'])];

                $this->ejecutar(fn () => app(ServicioRemisionOfertas::class)->remitirAEstudioMercado($proceso, $usuario, $acta), 'Proceso remitido a estudio de mercado');
            });
    }

    /** Paso 1 del analista: registra solo el Memorando de solicitud de la designacion de la comision (pasa a "En designacion de comision"). */
    private function accionSolicitarDesignacion(Proceso $proceso, User $usuario): Action
    {
        return Action::make('transicion_solicitar_designacion_comision')
            ->label('Solicitar designación de comisión')
            ->icon('heroicon-o-document-text')
            ->modalHeading('Solicitar designación de comisión')
            ->modalDescription('Cargue el Memorando de Solicitud de la Designación de la Comisión.')
            ->modalSubmitActionLabel('Registrar')
            ->schema([
                $this->campoPdf('memo_solicitud', 'Memorando de Solicitud de la Designación de la Comisión (PDF)'),
            ])
            ->action(function (array $data) use ($proceso, $usuario) {
                $archivo = [$this->rutaSubida($data['memo_solicitud']), $this->rutaSubida($data['nombre_memo_solicitud'] ?? $data['memo_solicitud'])];

                $this->ejecutar(fn () => app(ServicioRemisionOfertas::class)->solicitarDesignacion($proceso, $usuario, $archivo), 'Designación de comisión solicitada');
            });
    }

    /**
     * Paso 2 del analista: registra el Memorando de designacion de la comision y remite a la comision. Solo cuando la
     * designacion sugerida es Comision + Financiero + Juridico se pueden adjuntar varios memorandos.
     */
    /** Descarga el PDF "Acta de Constancia de Recepcion de Proformas"; se bloquea con aviso si faltan cargo o No. SERCOP del usuario. */
    private function accionDescargarActaProformas(Proceso $proceso, User $usuario, bool $descargada = false): Action
    {
        $accion = Action::make('descargar_acta_proformas')
            ->label('Descargar Acta de Recepción de Proformas')
            ->icon('heroicon-o-document-arrow-down')
            ->action(function () use ($proceso, $usuario) {
                $servicio = app(ServicioActaProformas::class);
                $yaDescargada = $servicio->descargadaEnCiclo($proceso);
                try {
                    $pdf = $servicio->generar($proceso, $usuario);
                } catch (DomainException $e) {
                    Notification::make()->title('No se puede descargar el acta')->body($e->getMessage())->danger()->send();

                    return null;
                }

                // Primera descarga del ciclo: refresca la pantalla para mostrar el boton que se habilita
                if (! $yaDescargada) {
                    $this->dispatch('acta-descargada');
                }

                return response()->streamDownload(function () use ($pdf) {
                    echo $pdf;
                }, $servicio->nombreArchivo($proceso), ['Content-Type' => 'application/pdf']);
            });

        // Ya descargada: pasa a ser secundaria (transparente, solo borde)
        return $descargada ? $accion->color('gray')->outlined() : $accion;
    }

    private function accionRemitirOfertas(Proceso $proceso, User $usuario): Action
    {
        $varios = app(ServicioRemisionOfertas::class)->admiteVariosMemorandosDesignacion($proceso);

        $campo = FileUpload::make('memo_designacion')
            ->label($varios ? 'Memorando de Designación de la Comisión (PDF; puede adjuntar varios)' : 'Memorando de Designación de la Comisión (PDF)')
            ->disk(ServicioDocumento::DISCO)
            ->directory('temporal')
            ->visibility('private')
            ->acceptedFileTypes(['application/pdf'])
            ->storeFileNamesIn('nombre_memo_designacion')
            ->required();
        if ($varios) {
            $campo->multiple();
        }

        return Action::make('transicion_remitir_ofertas')
            ->label('Remitir ofertas')
            ->icon('heroicon-o-paper-airplane')
            ->modalHeading('Remitir ofertas')
            ->modalDescription('Cargue el Memorando de Designación de la Comisión y el Acta de Constancia de Recepción de Proformas legalizada.')
            ->modalSubmitActionLabel('Remitir ofertas')
            ->schema([
                $campo,
                $this->campoPdf('acta_proformas', 'Acta de Constancia de Recepción de Proformas (PDF legalizado)'),
            ])
            ->action(function (array $data) use ($proceso, $usuario, $varios) {
                $acta = [$this->rutaSubida($data['acta_proformas']), $this->rutaSubida($data['nombre_acta_proformas'] ?? $data['acta_proformas'])];

                if ($varios) {
                    $nombres = (array) ($data['nombre_memo_designacion'] ?? []);
                    $memorandos = [];
                    foreach ((array) ($data['memo_designacion'] ?? []) as $ruta) {
                        $memorandos[] = [(string) $ruta, (string) ($nombres[$ruta] ?? basename((string) $ruta))];
                    }
                } else {
                    $memorandos = [$this->rutaSubida($data['memo_designacion']), $this->rutaSubida($data['nombre_memo_designacion'] ?? $data['memo_designacion'])];
                }

                $this->ejecutar(function () use ($proceso, $usuario, $memorandos, $acta) {
                    $c = app(ServicioRemisionOfertas::class)->remitir($proceso, $usuario, $memorandos, $acta);
                    // Credenciales iniciales de la comision (la clave es igual al usuario)
                    Notification::make()
                        ->title('Usuario de la Comisión Técnica creado')
                        ->body("Usuario: {$c['usuario']} — Clave inicial: {$c['clave']}. Entréguelas a la comisión.")
                        ->success()->persistent()->send();
                }, 'Ofertas remitidas a la Comisión Técnica');
            });
    }

    /** La unidad envia el proceso a revision cargando alli sus documentos (primer envio) o las versiones corregidas (reenvio). */
    private function accionEnviarARevision(TransicionProceso $transicion, Proceso $proceso, User $usuario): Action
    {
        $campos = app(ServicioEnvioRevision::class)->campos($proceso);
        $reenvio = $proceso->estadoProceso?->codigo === 'EN_CORRECCION';

        return Action::make('transicion_'.$transicion->codigo)
            ->label($transicion->nombre)
            ->modalHeading($transicion->nombre)
            ->modalDescription($reenvio
                ? 'Cargue una nueva versión de cada documento con observaciones.'
                : 'Cargue los documentos del proceso, ambos son obligatorios para la revisión.')
            ->modalSubmitActionLabel('Enviar')
            ->schema(collect($campos)->map(fn (array $c) => FileUpload::make($c['clave'])
                ->label($c['etiqueta'].' ('.$c['tipo']->formatosLegibles().')')
                ->helperText($c['documento'] !== null && ! $c['obligatorio'] ? 'Ya está cargado: adjunte un archivo solo si desea reemplazarlo con una versión nueva.' : null)
                ->disk(ServicioDocumento::DISCO)
                ->directory('temporal')
                ->visibility('private')
                ->acceptedFileTypes($c['tipo']->mimesPermitidos())
                ->storeFileNamesIn('nombre_'.$c['clave'])
                ->required($c['obligatorio']))->all())
            ->action(function (array $data) use ($proceso, $usuario, $campos, $reenvio) {
                $archivos = [];
                foreach ($campos as $c) {
                    $clave = $c['clave'];
                    $ruta = $this->rutaSubida($data[$clave] ?? null);
                    $archivos[$clave] = [$ruta !== '' ? $ruta : null, $this->rutaSubida($data['nombre_'.$clave] ?? null) ?: null];
                }

                $this->ejecutar(fn () => app(ServicioEnvioRevision::class)->enviar($proceso, $usuario, $archivos),
                    $reenvio ? 'Documentos corregidos: proceso enviado de nuevo a revisión' : 'Proceso enviado a revisión');
            });
    }

    /** La unidad requirente registra Stock de Bodega, Certificacion POA, PAC, Presupuestaria y Autorizacion de gasto (PDF legalizados). */
    private function accionRemitirCertificaciones(Proceso $proceso, User $usuario): Action
    {
        return Action::make('transicion_remitir_certificaciones')
            ->label('Remitir certificaciones')
            ->icon('heroicon-o-paper-airplane')
            ->modalHeading('Remitir certificaciones')
            ->modalDescription('Cargue los documentos PDF legalizados por cada ítem.')
            ->modalSubmitActionLabel('Remitir')
            ->schema(collect(ServicioRemisionCertificaciones::DOCUMENTOS)
                ->map(fn (array $d, string $campo) => FileUpload::make($campo)
                    ->label($d[1].' (PDF legalizado; puede adjuntar varios)')
                    ->disk(ServicioDocumento::DISCO)
                    ->directory('temporal')
                    ->visibility('private')
                    ->acceptedFileTypes(['application/pdf'])
                    ->multiple()
                    ->storeFileNamesIn('nombre_'.$campo)
                    ->required())
                ->values()->all())
            ->action(function (array $data) use ($proceso, $usuario) {
                $archivos = [];
                foreach (array_keys(ServicioRemisionCertificaciones::DOCUMENTOS) as $campo) {
                    $archivos[$campo] = $this->archivosConNombre((array) ($data[$campo] ?? []), (array) ($data['nombre_'.$campo] ?? []));
                }

                $this->ejecutar(fn () => app(ServicioRemisionCertificaciones::class)->remitir($proceso, $usuario, $archivos), 'Certificaciones remitidas');
            });
    }

    /**
     * Administrador de Contrato: registra (o corrige) las entregas del contrato. Indica cuantas son; con una sola es el 100 %.
     * Con varias, cada una lleva su porcentaje (suman 100) y su fecha maxima de entrega.
     */
    private function accionRegistrarEntregas(Proceso $proceso, User $usuario, bool $hayPlan): Action
    {
        $servicio = app(ServicioEntregas::class);

        return Action::make('registrar_entregas')
            ->label($hayPlan ? 'Modificar entregas' : 'Registrar entregas')
            ->icon('heroicon-o-truck')
            ->color($hayPlan ? 'gray' : 'warning')
            ->modalHeading($hayPlan ? 'Modificar las entregas del contrato' : 'Registrar las entregas del contrato')
            ->modalDescription('Indique cuántas entregas son. Con una sola entrega es el 100 %; con varias, registre el porcentaje y la fecha máxima de cada una.'
                .($hayPlan ? '' : ' Mientras no se registren no se habilitan los demás botones de la gestión del contrato.'))
            ->modalSubmitActionLabel('Guardar entregas')
            ->modalWidth('2xl')
            ->fillForm(fn () => $servicio->datosFormulario($proceso))
            ->schema([
                Select::make('cantidad')
                    ->label('Número de entregas')
                    ->options(array_combine(range(1, ServicioEntregas::MAX_ENTREGAS), range(1, ServicioEntregas::MAX_ENTREGAS)))
                    ->required()
                    ->live()
                    ->afterStateUpdated(function ($state, Get $get, Set $set) {
                        $n = max(1, min(ServicioEntregas::MAX_ENTREGAS, (int) $state));
                        $actuales = array_values((array) ($get('entregas') ?? []));
                        $filas = [];
                        for ($i = 0; $i < $n; $i++) {
                            $filas[] = $actuales[$i] ?? ['porcentaje' => null, 'fecha_maxima' => null];
                        }
                        // una sola entrega: es el 100 %
                        if ($n === 1) {
                            $filas[0]['porcentaje'] = 100;
                        }
                        $set('entregas', $filas);
                    }),
                Repeater::make('entregas')
                    ->label('Entregas')
                    ->schema([
                        TextInput::make('porcentaje')
                            ->label('Porcentaje')
                            ->numeric()
                            ->suffix('%')
                            ->minValue(0.01)
                            ->maxValue(100)
                            ->required(),
                        DatePicker::make('fecha_maxima')
                            ->label('Fecha máxima de entrega')
                            ->native()
                            ->required(),
                    ])
                    ->columns(2)
                    ->addable(false)
                    ->deletable(false)
                    ->reorderable(false)
                    ->minItems(1),
            ])
            ->action(function (array $data) use ($servicio, $proceso, $usuario) {
                $this->ejecutar(fn () => $servicio->guardarPlan($proceso, $usuario, (array) ($data['entregas'] ?? [])), 'Entregas registradas');
            });
    }

    /** Administrador de Contrato: registra PDF legalizados de su gestion (acta provisional, entrega, solicitud de pago u otro). */
    private function accionRegistrarDocumentoEjecucion(Proceso $proceso, User $usuario): Action
    {
        $servicio = app(ServicioEjecucion::class);

        return Action::make('registrar_documento_ejecucion')
            ->label('Registrar documento de la gestión')
            ->icon('heroicon-o-document-plus')
            ->modalHeading('Registrar documento de la gestión del contrato')
            ->modalDescription('Cargue libremente los documentos PDF de la gestión del contrato (uno o varios), sin elegir tipo; cada uno queda con el nombre de su archivo.  Al terminar, use «Cerrar en el sistema SOCE».')
            ->modalSubmitActionLabel('Registrar')
            ->schema([
                FileUpload::make('archivos')
                    ->label('Documentos (PDF legalizados; puede adjuntar varios)')
                    ->disk(ServicioDocumento::DISCO)
                    ->directory('temporal')
                    ->visibility('private')
                    ->acceptedFileTypes(['application/pdf'])
                    ->multiple()
                    ->storeFileNamesIn('nombre_archivos')
                    ->required(),
            ])
            ->action(function (array $data) use ($servicio, $proceso, $usuario) {
                $archivos = $this->archivosConNombre((array) ($data['archivos'] ?? []), (array) ($data['nombre_archivos'] ?? []));
                $this->ejecutar(function () use ($servicio, $proceso, $usuario, $data, $archivos) {
                    $servicio->registrar($proceso, $usuario, null, null, $archivos);
                }, 'Documentos registrados');
            });
    }

    /** Rol Contractual: carga el contrato u orden de compra legalizada y remite al Jefe de Administradores. */
    private function accionLegalizarContrato(Proceso $proceso, User $usuario): Action
    {
        return Action::make('transicion_remitir_designacion_administrador')
            ->label('Suscribir y legalizar contrato')
            ->icon('heroicon-o-paper-airplane')
            ->modalHeading('Suscribir y legalizar el contrato / orden de compra')
            ->modalDescription('Cargue el contrato u orden de compra legalizada y registre los demás datos.')
            ->modalSubmitActionLabel('Remitir')
            ->schema([
                FileUpload::make('contrato')
                    ->label('Contrato u orden de compra legalizada (PDF)')
                    ->disk(ServicioDocumento::DISCO)
                    ->directory('temporal')
                    ->visibility('private')
                    ->acceptedFileTypes(['application/pdf'])
                    ->storeFileNamesIn('nombre_contrato')
                    ->required(),
                TextInput::make('numero_orden_compra')
                    ->label('Número de la orden de compra')
                    ->maxLength(60)
                    ->default($proceso->ordenCompra?->numero)
                    ->required(),
                DatePicker::make('fecha_orden_compra')
                    ->label('Fecha de la orden de compra')
                    ->native() // campo de fecha del navegador: se escribe o se elige, como en las fechas de publicacion
                    ->maxDate(now(config('app.zona_usuario'))->toDateString())
                    ->default($proceso->ordenCompra?->fecha_orden?->toDateString())
                    ->required(),
                $this->campoPlazo($proceso)->required(),
                ...$this->camposDatosOrden($proceso, false),
            ])
            ->action(function (array $data) use ($proceso, $usuario) {
                $archivo = $this->archivosConNombre((array) ($data['contrato'] ?? []), (array) ($data['nombre_contrato'] ?? []))[0] ?? ['', ''];
                $this->ejecutar(fn () => app(ServicioContrato::class)->legalizar(
                    $proceso, $usuario, $archivo,
                    isset($data['numero_orden_compra']) ? (string) $data['numero_orden_compra'] : null,
                    isset($data['fecha_orden_compra']) ? (string) $data['fecha_orden_compra'] : null,
                    $this->datosOrdenDelFormulario($data),
                ), 'Contrato legalizado y remitido para la designación del administrador');
            });
    }

    /** Grupo, abogado y compromiso presupuestario de la orden de compra (los registra Contractual y corrige el Administrador de Contrato). */
    private function campoPlazo(Proceso $proceso): TextInput
    {
        return TextInput::make('plazo_dias')
            ->label('Plazo (días)')
            ->numeric()->integer()->minValue(1)->maxValue(ServicioDatosOrden::MAX_PLAZO)
            ->default($proceso->ordenCompra?->plazo_dias);
    }

    private function camposDatosOrden(Proceso $proceso, bool $conPlazo = true): array
    {
        $orden = $proceso->ordenCompra;

        $campos = [
            TextInput::make('grupo')
                ->label('Grupo')
                ->numeric()->integer()->minValue(1)->maxValue(ServicioDatosOrden::MAX_GRUPO)
                ->default($orden?->grupo),
            Select::make('abogado_id')
                ->label('Abogado')
                ->options(fn () => app(ServicioDatosOrden::class)->abogados()->all())
                ->searchable()
                ->default($orden?->abogado_id),
            Select::make('compromiso_presupuestario')
                ->label('Compromiso presupuestario')
                ->options(['SI' => 'Sí', 'NO' => 'No'])
                ->default($orden === null || $orden->compromiso_presupuestario === null ? null : ($orden->compromiso_presupuestario ? 'SI' : 'NO')),
        ];

        return $conPlazo ? array_merge([$this->campoPlazo($proceso)], $campos) : $campos;
    }

    private function datosOrdenDelFormulario(array $data): array
    {
        return [
            'grupo' => $data['grupo'] ?? null,
            'plazo_dias' => $data['plazo_dias'] ?? null,
            'abogado_id' => $data['abogado_id'] ?? null,
            'compromiso_presupuestario' => $data['compromiso_presupuestario'] ?? null,
        ];
    }

    /** Registra o corrige grupo, abogado, compromiso presupuestario y plazo (Administrador de Contrato; Contractual y Jefe de Administradores mientras se asigna el administrador). */
    private function accionDatosOrden(Proceso $proceso, User $usuario): Action
    {
        $servicio = app(ServicioDatosOrden::class);

        return Action::make('datos_orden_compra')
            ->label('Datos de la orden de compra')
            ->icon('heroicon-o-clipboard-document-list')
            ->color('gray')
            ->modalHeading('Datos de la orden de compra')
            ->modalDescription('Registre o corrija el plazo, grupo, el abogado y el compromiso presupuestario de la orden de compra.')
            ->modalSubmitActionLabel('Guardar')
            ->schema($this->camposDatosOrden($proceso))
            ->action(function (array $data) use ($servicio, $proceso, $usuario) {
                $this->ejecutar(fn () => $servicio->guardarDatos($proceso, $usuario, $this->datosOrdenDelFormulario($data)), 'Datos de la orden de compra actualizados');
            });
    }

    /** Administrador de Contrato: estado de Multas, Suspension y Tramite de pago con su observacion. */
    private function accionSeguimientoContrato(Proceso $proceso, User $usuario): Action
    {
        $servicio = app(ServicioDatosOrden::class);
        $secciones = [];
        foreach (ServicioDatosOrden::SEGUIMIENTO as $campo => [$titulo, $inicial, $estados]) {
            $secciones[] = Section::make($titulo)
                ->statePath($campo)
                ->columns(2)
                ->schema([
                    Select::make('estado')->label('Estado')->options($estados)->live()->required(),
                    Textarea::make('observacion')
                        ->label('Observación')
                        ->rows(2)
                        ->maxLength(2000)
                        ->required(fn (Get $get) => filled($get('estado')) && $get('estado') !== $inicial)
                        ->helperText('Obligatoria salvo en «'.$estados[$inicial].'».'),
                ]);
        }

        return Action::make('seguimiento_contrato')
            ->label('Multas, suspensión y pago')
            ->icon('heroicon-o-scale')
            ->color('gray')
            ->modalHeading('Seguimiento del contrato')
            ->modalDescription('Registre el estado de las multas, de la suspensión y del trámite de pago, con su observación.')
            ->modalSubmitActionLabel('Guardar')
            ->modalWidth('3xl')
            ->fillForm(fn () => $servicio->datosSeguimiento($proceso))
            ->schema($secciones)
            ->action(function (array $data) use ($servicio, $proceso, $usuario) {
                $this->ejecutar(fn () => $servicio->guardarSeguimiento($proceso, $usuario, $data), 'Seguimiento del contrato actualizado');
            });
    }

    /** Jefe de Administradores de Contrato: elige al administrador y carga la designacion. */
    private function accionDesignarAdministrador(Proceso $proceso, User $usuario): Action
    {
        $servicio = app(ServicioContrato::class);

        return Action::make('transicion_asignar_administrador')
            ->label('Designar administrador de contrato')
            ->icon('heroicon-o-user-plus')
            ->modalHeading('Designar al Administrador de Contrato')
            ->modalDescription('Elija al administrador y cargue el documento de designación (PDF). Solo él verá este proceso.')
            ->modalSubmitActionLabel('Designar')
            ->schema([
                Select::make('administrador_id')
                    ->label('Administrador de Contrato')
                    ->options(fn () => $servicio->administradoresConCarga())
                    ->searchable()
                    ->required(),
                FileUpload::make('designacion')
                    ->label('Designación del administrador (PDF)')
                    ->disk(ServicioDocumento::DISCO)
                    ->directory('temporal')
                    ->visibility('private')
                    ->acceptedFileTypes(['application/pdf'])
                    ->storeFileNamesIn('nombre_designacion')
                    ->required(),
            ])
            ->action(function (array $data) use ($servicio, $proceso, $usuario) {
                $archivo = $this->archivosConNombre((array) ($data['designacion'] ?? []), (array) ($data['nombre_designacion'] ?? []))[0] ?? ['', ''];
                $this->ejecutar(function () use ($servicio, $proceso, $usuario, $data, $archivo) {
                    $administrador = User::find($data['administrador_id'] ?? null) ?? throw new DomainException('Seleccione al administrador.');
                    $servicio->designar($proceso, $administrador, $usuario, $archivo);
                }, 'Administrador designado: el proceso pasa a Administración de Contrato');
            });
    }

    /** Descarga el Check List (Word); se bloquea con aviso si el analista no tiene cargo registrado. La primera descarga refresca la pantalla. */
    private function accionDescargarCheckList(Proceso $proceso, User $usuario, bool $descargado): Action
    {
        $accion = Action::make('descargar_checklist')
            ->label('Descargar Check List')
            ->icon('heroicon-o-document-arrow-down')
            ->action(function () use ($proceso, $usuario, $descargado) {
                $servicio = app(ServicioCheckList::class);
                try {
                    $contenido = $servicio->generar($proceso, $usuario);
                } catch (DomainException $e) {
                    Notification::make()->title('No se puede descargar el Check List')->body($e->getMessage())->danger()->send();

                    return null;
                }

                if (! $descargado) {
                    $this->dispatch('checklist-descargado');
                }

                return response()->streamDownload(function () use ($contenido) {
                    echo $contenido;
                }, $servicio->nombreArchivo($proceso), ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document']);
            });

        return $descargado ? $accion->color('gray')->outlined() : $accion;
    }

    /** Agregar documentos: Check List legalizado (uno solo) y los documentos de la publicacion y del informe (uno o varios PDF). */
    private function accionAgregarDocumentos(Proceso $proceso, User $usuario): Action
    {
        $campos = collect(ServicioCheckList::DOCUMENTOS)->map(fn (array $d, string $campo) => FileUpload::make($campo)
            ->label($d[1].' (PDF; puede adjuntar varios)'.($d[2] ? '' : ' — opcional'))
            ->disk(ServicioDocumento::DISCO)
            ->directory('temporal')
            ->visibility('private')
            ->acceptedFileTypes(['application/pdf'])
            ->multiple()
            ->storeFileNamesIn('nombre_'.$campo)
            ->required($d[2]))
            ->values()->all();

        return Action::make('transicion_agregar_documentos')
            ->label('Agregar documentos')
            ->icon('heroicon-o-document-plus')
            ->modalHeading('Agregar documentos')
            ->modalDescription('Cargue los documentos por cada ítem.')
            ->modalSubmitActionLabel('Agregar documentos')
            ->modalWidth('2xl')
            ->schema(array_merge([
                $this->campoPdf('checklist', 'Check List del proceso (PDF legalizado; un solo documento)'),
            ], $campos))
            ->action(function (array $data) use ($proceso, $usuario) {
                $archivos = [];
                foreach (array_keys(ServicioCheckList::DOCUMENTOS) as $campo) {
                    $archivos[$campo] = array_map(
                        fn (array $a) => [$a[0], $this->conExtensionPdf($a[1])],
                        $this->archivosConNombre((array) ($data[$campo] ?? []), (array) ($data['nombre_'.$campo] ?? []))
                    );
                }
                $checklist = [$this->rutaSubida($data['checklist']), $this->rutaSubida($data['nombre_checklist'] ?? $data['checklist'])];

                $this->ejecutar(fn () => app(ServicioCheckList::class)->agregar($proceso, $usuario, $archivos, $checklist), 'Documentos agregados: el proceso pasa a Generación del Expediente');
            });
    }

    /** La Comision Tecnica remite su informe: devolucion de expediente o seleccion de proveedor (un PDF por documento). */
    private function accionRemitirInforme(Proceso $proceso, User $usuario): Action
    {        $infima = $proceso->esInfimaCuantia();

        $esSeleccion = fn (Get $get): bool => $get('tipo_informe') === ServicioInformeComision::SELECCION;
        $esDevolucion = fn (Get $get): bool => $get('tipo_informe') === ServicioInformeComision::DEVOLUCION;
        $hayTipo = fn (Get $get): bool => in_array($get('tipo_informe'), [ServicioInformeComision::DEVOLUCION, ServicioInformeComision::SELECCION], true);

        return Action::make('remitir_informe')
            ->label($infima ? 'Remitir Estudio de Mercado' : 'Remitir Informe')
            ->icon('heroicon-o-paper-airplane')
            ->modalHeading($infima ? 'Remitir Estudio de Mercado' : 'Remitir Informe')
            ->modalDescription($infima
                ? 'Seleccione el resultado del estudio de mercado y cargue un PDF por cada documento.'
                : 'Seleccione el tipo de informe y cargue un PDF por cada documento.')
            ->modalSubmitActionLabel($infima ? 'Remitir Estudio de Mercado' : 'Remitir Informe')
            ->schema([
                Select::make('tipo_informe')
                    ->label('Tipo de Documento')
                    ->options($infima ? [
                        ServicioInformeComision::DEVOLUCION => 'Estudio de Mercado: devolución de expediente',
                        ServicioInformeComision::SELECCION => 'Estudio de Mercado: selección de proveedor',
                    ] : [
                        ServicioInformeComision::DEVOLUCION => 'Informe de Recomendación de Devolución de Expediente',
                        ServicioInformeComision::SELECCION => 'Informe de Recomendación de Selección de Proveedor',
                    ])
                    ->live()
                    ->required(),
                $this->campoPdf('memorando', 'Memorando de remisión de informe (PDF)')->visible($hayTipo),
                $this->campoPdf('informe_devolucion', $infima ? 'Estudio de Mercado: informe de devolución de expediente (PDF)' : 'Informe de Recomendación de Devolución de Expediente (PDF)')
                    ->visible(fn (Get $get) => $get('tipo_informe') === ServicioInformeComision::DEVOLUCION),
                $this->campoPdf('informe_seleccion', $infima ? 'Estudio de Mercado: informe de selección de proveedor (PDF)' : 'Informe de Recomendación de Selección de Proveedor (PDF)')->visible($esSeleccion),
                Select::make('oferta_ganadora_id')
                    ->label('Oferta seleccionada')
                    ->helperText('Se elige una sola oferta. Una vez remitido el informe no podrá cambiarse.')
                    ->options(fn () => app(ServicioInformeComision::class)->opcionesOfertaGanadora($proceso))
                    ->searchable()
                    ->placeholder('Elija la oferta seleccionada')
                    ->live()
                    ->visible($esSeleccion)
                    ->required($esSeleccion)
                    ->dehydrated(),
                Checkbox::make('confirmar_ganadora')
                    ->label(fn (Get $get) => 'Confirmo que la oferta seleccionada es: '
                        .(app(ServicioInformeComision::class)->opcionesOfertaGanadora($proceso)[(int) $get('oferta_ganadora_id')] ?? '—'))
                    ->accepted()
                    ->validationMessages(['accepted' => 'Confirme la oferta seleccionada.'])
                    ->visible(fn (Get $get) => $get('tipo_informe') === ServicioInformeComision::SELECCION && filled($get('oferta_ganadora_id')))
                    ->dehydrated(false),
                $this->campoPdf('firmas', 'Validación de firmas (PDF)')->visible($hayTipo),
                FileUpload::make('otros')
                    ->label('Otros documentos (PDF, opcional; puede adjuntar varios)')
                    ->disk(ServicioDocumento::DISCO)
                    ->directory('temporal')
                    ->visibility('private')
                    ->acceptedFileTypes(['application/pdf'])
                    ->multiple()
                    ->storeFileNamesIn('nombre_otros')
                    ->visible($hayTipo),
                Textarea::make('razon_devolucion')
                    ->label('Razón de la devolución del expediente')
                    ->helperText($infima
                        ? 'Detalle por qué el estudio de mercado recomienda devolver el expediente, además de la documentación cargada.'
                        : 'Detalle por qué la Comisión Técnica recomienda devolver el expediente, además de la documentación cargada.')
                    ->rows(4)
                    ->maxLength(2000)
                    ->visible($esDevolucion)
                    ->required($esDevolucion),
            ])
            ->action(function (array $data) use ($proceso, $usuario, $infima) {
                $archivo = fn (string $campo): array => [$this->rutaSubida($data[$campo] ?? null), $this->rutaSubida($data['nombre_'.$campo] ?? ($data[$campo] ?? null))];
                $tipo = $data['tipo_informe'];
                $archivos = ['memorando' => $archivo('memorando')];
                if ($tipo === ServicioInformeComision::DEVOLUCION) {
                    $archivos += ['informe' => $archivo('informe_devolucion'), 'firmas' => $archivo('firmas')];
                } else {
                    $archivos += ['informe' => $archivo('informe_seleccion'), 'firmas' => $archivo('firmas')];
                }

                $nombresOtros = (array) ($data['nombre_otros'] ?? []);
                $otros = [];
                foreach ((array) ($data['otros'] ?? []) as $ruta) {
                    $otros[] = [(string) $ruta, (string) ($nombresOtros[$ruta] ?? basename((string) $ruta))];
                }

                $this->ejecutar(fn () => app(ServicioInformeComision::class)->remitir($proceso, $usuario, $tipo, $archivos, $otros, isset($data['oferta_ganadora_id']) ? (int) $data['oferta_ganadora_id'] : null, $data['razon_devolucion'] ?? null), $infima ? 'Estudio de mercado remitido' : 'Informe remitido');
            });
    }

    /** Publicaciones agotadas y 0 ofertas: memorando e informe de devolucion; el proceso queda en Para Re-publicar. */
    private function accionDevolverSinOfertas(Proceso $proceso, User $usuario): Action
    {
        return Action::make('devolver_sin_ofertas')
            ->label('Devolver expediente (sin ofertas)')
            ->icon('heroicon-o-arrow-uturn-left')
            ->color('warning')
            ->modalHeading('Devolver el expediente por falta de ofertas')
            ->modalDescription('Cargue los PDF legalizados. Se cierra el ciclo actual y la unidad requirente deberá remitir nuevamente memorando, horas y número de publicaciones.')
            ->modalSubmitActionLabel('Devolver')
            ->schema([
                $this->campoPdf('memorando', 'Memorando de devolución del expediente (PDF legalizado)'),
                $this->campoPdf('informe', 'Informe de devolución por falta de ofertas (PDF legalizado)'),
            ])
            ->action(function (array $data) use ($proceso, $usuario) {
                $archivo = fn (string $campo): array => [$this->rutaSubida($data[$campo]), $this->rutaSubida($data['nombre_'.$campo] ?? $data[$campo])];

                $this->ejecutar(fn () => app(ServicioDevolucionSinOfertas::class)->devolver(
                    $proceso, $usuario, $archivo('memorando'), $archivo('informe')
                ), 'Expediente devuelto: el proceso queda en Para Re-publicar');
            });
    }

    /**
     * Une cada ruta temporal con su nombre original: por la ruta, por el orden o, si no hay nombre, el de la ruta.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    private function archivosConNombre(array $rutas, array $nombres): array
    {
        $porOrden = array_values($nombres);
        $resultado = [];
        foreach (array_values($rutas) as $i => $valor) {
            $ruta = $this->rutaSubida($valor);
            $nombre = $nombres[$ruta] ?? $nombres[$valor] ?? $porOrden[$i] ?? basename($ruta);
            $resultado[] = [$ruta, is_array($nombre) ? (string) array_values($nombre)[0] : (string) $nombre];
        }

        return $resultado;
    }

    /** Solo se aceptan PDF en estas cargas (el servicio valida ademas el contenido): si no se conoce el nombre original, se completa la extension. */
    private function conExtensionPdf(string $nombre): string
    {
        return strtolower(pathinfo($nombre, PATHINFO_EXTENSION)) === 'pdf' ? $nombre : $nombre.'.pdf';
    }

    private function rutaSubida(mixed $valor): string
    {
        return is_array($valor) ? (string) array_values($valor)[0] : (string) $valor;
    }

    /** Campos del formulario de una transicion: comentario y, al remitir observaciones, los documentos a corregir. */
    private function camposDeTransicion($transicion, $proceso): array
    {
        $campos = [
            Textarea::make('comentario')
                ->label($transicion->requiere_comentario ? 'Comentario (obligatorio)' : 'Comentario')
                ->required($transicion->requiere_comentario),
        ];

        if ($transicion->codigo === ServicioEjecucion::TRANSICION_CIERRE_SOCE) {
            $campos[0]->label('Observación')->default('Cerrado en el sistema informático SOCE.')->minLength(5)->maxLength(500);
        }
        if ($transicion->codigo === ServicioEjecucion::TRANSICION_CERRAR_EN_SOCE) {
            $campos[0]->label('Observación (opcional)');
            array_unshift(
                $campos,
                TextInput::make('numero_acta_final')->label('Número de Acta Entrega Recepción Final')->required()->maxLength(100),
                DatePicker::make('fecha_acta_final')->label('Fecha de Acta Entrega Recepción Final')->required()->maxDate(now()),
                Radio::make('solicita_pago')->label('Solicitud de Pago / Envío de expediente')->options(['1' => 'Sí', '0' => 'No'])->inline()->required()->live(),
                DatePicker::make('fecha_solicitud_pago')->label('Fecha de Solicitud de Pago / Envío de expediente')->maxDate(now())
                    ->visible(fn (Get $get) => (string) $get('solicita_pago') === '1')->required(fn (Get $get) => (string) $get('solicita_pago') === '1'),
                TextInput::make('numero_memorando_pago')->label('Número del Memorando Solicitud de Pago / Envío de expediente')->maxLength(100)
                    ->visible(fn (Get $get) => (string) $get('solicita_pago') === '1')->required(fn (Get $get) => (string) $get('solicita_pago') === '1'),
            );
        }

        if ($transicion->codigo === 'solicitar_correcciones') {
            $servicioDoc = app(ServicioDocumento::class);
            $enRevision = $servicioDoc->documentosEnRevision($proceso);
            // con una version nueva del analista el documento viene marcado: se debe corregir (no se bloquea la casilla porque
            // Filament la sacaria de las opciones validas y fallaria validation.in; el servicio la incluye aunque se desmarque)
            $bloqueados = $enRevision->filter(fn ($d) => $servicioDoc->tieneVersionDelAnalista($d))->pluck('id')->all();
            $documentos = $enRevision->mapWithKeys(fn ($d) => [$d->id => $d->titulo.(in_array($d->id, $bloqueados, true) ? ' (nueva versión, se debe corregir)' : '')]);
            array_unshift($campos, CheckboxList::make('documentos')
                ->label('Documentos que la unidad debe corregir')
                ->helperText('Marque solo los que tienen observaciones: el usuario deberá cargar una nueva versión de cada uno.')
                ->options($documentos)
                ->default($bloqueados)
                // los bloqueados siempre se remiten (lo garantiza el servicio aunque el formulario no los envie)
                ->required($bloqueados === []));
        }

        return $campos;
    }

    /** Ejecuta una accion del servicio y avisa del resultado; el error de negocio se muestra tal cual. */
    private function ejecutar(callable $accion, string $mensajeExito): void
    {
        try {
            $accion();
        } catch (DomainException $e) {
            Notification::make()->title('No se pudo completar la acción')->body(new \Illuminate\Support\HtmlString(nl2br(e($e->getMessage()))))->danger()->persistent()->send();

            return;
        }

        Notification::make()->title($mensajeExito)->success()->send();

        // Si la accion hizo que el usuario pierda el proceso (p. ej. el analista al validar la documentacion),
        // se vuelve al listado: abrir el proceso daria "no encontrado".
        $proceso = $this->getRecord()->fresh();
        $this->redirect($proceso !== null && auth()->user()?->can('view', $proceso)
            ? ProcesoResource::getUrl('view', ['record' => $proceso])
            : ProcesoResource::getUrl('index'));
    }
}
