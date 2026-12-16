<?php

namespace App\Filament\Resources\Procesos\Schemas;

use App\Services\ServicioEjecucion;
use App\Services\ServicioInformeComision;
use App\Services\ServicioOferta;
use App\Services\ServicioRemisionOfertas;
use App\Models\User;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Infolists\Components\ViewEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ProcesoInfolist
{
    /** La Comision Tecnica solo ve Proceso, Items, Ofertas y Documentos. */
    private static function esComision(): bool
    {
        $u = auth()->user();

        return $u !== null && $u->tieneRol('COMISION_TECNICA') && ! $u->tieneRol('COMPRAS_JEFE') && ! $u->tieneRol('COMPRAS_ANALISTA') && ! $u->tieneRol('ADMIN');
    }

    /**
     * El Administrador de Contrato ve Proceso, Items, Solicitud de publicacion y Publicaciones (mas Documentos e Historial),
     * pero no la seccion de ofertas ni el aviso de la oferta seleccionada. Su expediente (zip) si es completo.
     */
    public static function esAdministradorContrato(?User $usuario): bool
    {
        return $usuario !== null
            && $usuario->tieneRol('ADMIN_CONTRATO')
            && ! $usuario->tieneRol('ADMIN')
            && ! $usuario->tieneRol('COMPRAS_JEFE')
            && ! $usuario->tieneRol('COMPRAS_ANALISTA')
            && ! $usuario->tieneRol('COMISION_TECNICA');
    }

    /** «Aplicada - observacion» del seguimiento del contrato (multas, suspension o tramite de pago). */
    private static function estadoConObservacion(string $campo, $proceso): string
    {
        $orden = $proceso->ordenCompra;
        if ($orden === null) {
            return '-';
        }
        $nombre = app(\App\Services\ServicioDatosOrden::class)->nombreEstado($campo, $orden->{"{$campo}_estado"});
        $observacion = trim((string) $orden->{"{$campo}_observacion"});

        return $observacion === '' ? $nombre : "{$nombre} — {$observacion}";
    }

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            // Aviso informativo para Compras: designacion segun el mayor monto total de las ofertas recibidas.
            Section::make('Designación sugerida')
                ->columnSpanFull()
                ->icon('heroicon-o-information-circle')
                ->iconColor('info')
                ->visible(fn ($record) => auth()->user() && app(ServicioRemisionOfertas::class)->puedeVerAviso($record, auth()->user())
                    && app(ServicioRemisionOfertas::class)->designacionSugerida($record) !== null)
                ->schema([
                    TextEntry::make('aviso_designacion')
                        ->hiddenLabel()
                        ->state(function ($record) {
                            $d = app(ServicioRemisionOfertas::class)->designacionSugerida($record);

                            return 'Según el mayor monto total entre las ofertas recibidas (USD '
                                .number_format($d['monto'], 2, ',', '.').') se deberá conformar: '.$d['nombre'].'.';
                        }),
                ]),
            // Declaratoria de la oferta seleccionada (informe de seleccion): solo Compras, comision y administracion
            Section::make('Oferta seleccionada')
                ->columnSpanFull()
                ->icon('heroicon-o-trophy')
                ->iconColor('success')
                ->visible(fn ($record) => ! ServicioOferta::esSoloUnidad(auth()->user())
                    && ! self::esAdministradorContrato(auth()->user())
                    && app(ServicioInformeComision::class)->ofertaGanadora($record) !== null)
                ->schema([
                    TextEntry::make('aviso_ganadora')
                        ->hiddenLabel()
                        ->state(function ($record) {
                            $informes = app(ServicioInformeComision::class);

                            return 'La Comisión Técnica declaró como oferta seleccionada: '.$informes->textoOferta($informes->ofertaGanadora($record)).'.';
                        }),
                ]),
            Grid::make(['default' => 1, 'lg' => 2])
                ->columnSpanFull()
                ->schema([
                Section::make('Proceso')
                    ->columns(2)
                    ->schema([
                        TextEntry::make('codigo')->label('Código')->placeholder('Sin asignar'),
                        TextEntry::make('estadoMacro.nombre')->label('Fase')->badge(),
                        TextEntry::make('estadoProceso.nombre')->label('Estado')->badge(),
                        TextEntry::make('tipoProceso.nombre')->label('Tipo'),
                        TextEntry::make('ronda.nombre')->label('Ronda')->placeholder('-'),
                        TextEntry::make('ciclo')->label('Ciclo'),
                        TextEntry::make('ordenCompra.numero')->label('N.º de la orden de compra')
                            ->visible(fn ($record) => $record->ordenCompra !== null),
                        TextEntry::make('ordenCompra.fecha_orden')->label('Fecha de la orden de compra')->date('d/m/Y')
                            ->visible(fn ($record) => $record->ordenCompra !== null),
                        TextEntry::make('ordenCompra.grupo')->label('Grupo')->placeholder('-')
                            ->visible(fn ($record) => $record->ordenCompra !== null),
                        TextEntry::make('ordenCompra.abogado.name')->label('Abogado')->placeholder('-')
                            ->visible(fn ($record) => $record->ordenCompra !== null),
                        TextEntry::make('ordenCompra.compromiso_presupuestario')->label('Compromiso presupuestario')
                            ->formatStateUsing(fn ($state) => $state === null ? '-' : ($state ? 'Sí' : 'No'))
                            ->visible(fn ($record) => $record->ordenCompra !== null),
                        TextEntry::make('ordenCompra.multas_estado')->label('Multas')
                            ->formatStateUsing(fn ($state, $record) => self::estadoConObservacion('multas', $record))
                            ->visible(fn ($record) => $record->ordenCompra !== null),
                        TextEntry::make('ordenCompra.suspension_estado')->label('Suspensión')
                            ->formatStateUsing(fn ($state, $record) => self::estadoConObservacion('suspension', $record))
                            ->visible(fn ($record) => $record->ordenCompra !== null),
                        TextEntry::make('ordenCompra.tramite_pago_estado')->label('Trámite de pago')
                            ->formatStateUsing(fn ($state, $record) => self::estadoConObservacion('tramite_pago', $record))
                            ->visible(fn ($record) => $record->ordenCompra !== null),
                        TextEntry::make('categoria_producto')->label(\App\Models\Proceso::ETIQUETA_CATEGORIA)->badge()
                            ->formatStateUsing(fn ($state) => \App\Models\Proceso::CATEGORIAS_LARGO[$state] ?? $state)->placeholder('-'),
                        TextEntry::make('codigo_cpc')->label('Código CPC')->placeholder('-'),
                        TextEntry::make('creador.name')->label('Creado por'),
                        TextEntry::make('objeto_contratacion')->label('Objeto de contratación')->columnSpanFull(),
                        TextEntry::make('observacion')->label('Observación')->placeholder('-')->columnSpanFull(),
                    ]),
                Section::make('Ítems')
                    ->collapsible()
                    ->schema([
                        RepeatableEntry::make('items')
                            ->hiddenLabel()
                            ->columns(2)
                            ->schema([
                                TextEntry::make('numero_linea')->label('Línea'),
                                TextEntry::make('cum')->label('CUM/CUDIM'),
                                TextEntry::make('cantidad')->label('Cantidad')->numeric(),
                                TextEntry::make('descripcion')->label('Descripción'),
                            ]),
                    ]),
                ]),
            // Entregas del contrato (las registra el Administrador de Contrato al iniciar la gestion)
            Section::make('Entregas del contrato')
                ->columnSpanFull()
                ->icon('heroicon-o-truck')
                ->visible(fn ($record) => $record->entregas()->exists() || $record->estadoProceso?->codigo === ServicioEjecucion::ESTADO)
                ->schema([
                    TextEntry::make('aviso_entregas')
                        ->hiddenLabel()
                        ->state('El Administrador de Contrato aún no registra las entregas del contrato.')
                        ->visible(fn ($record) => ! $record->entregas()->exists()),
                    RepeatableEntry::make('entregas')
                        ->hiddenLabel()
                        ->columns(4)
                        ->visible(fn ($record) => $record->entregas()->exists())
                        ->schema([
                            TextEntry::make('numero_entrega')->label('Entrega'),
                            TextEntry::make('porcentaje')->label('Porcentaje')->suffix(' %'),
                            TextEntry::make('fecha_maxima')->label('Fecha máxima de entrega')->date('d/m/Y'),
                            TextEntry::make('fecha_entrega')->label('Fecha real de entrega')->date('d/m/Y')->placeholder('Pendiente'),
                        ]),
                ]),
            Section::make('Solicitud de publicación')
                ->columnSpanFull()
                ->columns(2)
                ->visible(fn ($record) => ! self::esComision() && $record->solicitudesPublicacion()->exists())
                ->schema([
                    TextEntry::make('solicitud_memorando')
                        ->label('N.° de memorando')
                        ->state(fn ($record) => $record->solicitudesPublicacion()->first()?->numero_memorando),
                    TextEntry::make('solicitud_estado')
                        ->label('Estado de la solicitud')
                        ->badge()
                        ->state(function ($record) {
                            $s = $record->solicitudesPublicacion()->first();

                            return $s?->estado === 'remitida'
                                ? 'Remitida el '.$s->fecha_remision->setTimezone('America/Guayaquil')->format('d/m/Y H:i')
                                : 'Devuelta a la unidad requirente';
                        }),
                    TextEntry::make('solicitud_publicaciones')
                        ->label('Publicaciones solicitadas (duración en horas)')
                        ->state(fn ($record) => ($s = $record->solicitudesPublicacion()->with('detalle')->first())
                            ? $s->detalle->count().' publicación(es) — '.$s->resumenPublicaciones() : null)
                        ->columnSpanFull(),
                    TextEntry::make('solicitud_motivo')
                        ->label('Motivo de la devolución')
                        ->state(fn ($record) => $record->solicitudesPublicacion()->first()?->motivo_devolucion)
                        ->visible(fn ($record) => $record->solicitudesPublicacion()->first()?->estado === 'devuelta')
                        ->columnSpanFull(),
                ]),
            Section::make('Publicaciones')
                ->columnSpanFull()
                ->collapsible()
                ->visible(fn ($record) => ! self::esComision() && $record->publicaciones()->exists())
                ->schema([
                    ViewEntry::make('publicaciones_tabla')
                        ->hiddenLabel()
                        ->state(fn ($record) => $record->publicaciones()->get()->map(fn ($p) => [
                            'secuencia' => $p->secuencia,
                            'codigo_nc' => $p->codigo_nc,
                            'fecha_publicacion' => $p->fecha_publicacion,
                            'fecha_limite' => $p->fecha_limite,
                            'enlace' => $p->enlace,
                        ])->all())
                        ->view('filament.infolists.publicaciones-tabla')
                        ->columnSpanFull(),
                ]),
            Section::make('Ofertas')
                ->columnSpanFull()
                ->collapsible()
                // aparece al registrar las ofertas de una publicacion, incluso si fueron 0
                ->visible(fn ($record) => ! self::esAdministradorContrato(auth()->user())
                    && ($record->ofertas()->exists() || $record->publicaciones()->whereNotNull('ofertas_registradas_en')->exists()))
                ->schema([
                    // las ofertas se agrupan por numero de publicacion; una publicacion sin ofertas muestra "0 ofertas"
                    RepeatableEntry::make('ofertas_por_publicacion')
                        ->hiddenLabel()
                        ->state(function ($record) {
                            $porPublicacion = app(ServicioOferta::class)->resumen($record)
                                ->map(fn ($o) => $o + [
                                    'total_texto' => '$ '.number_format($o['total'], 2, '.', ','),
                                    'entrega_texto' => $o['fecha_entrega']?->copy()->setTimezone(config('app.zona_usuario'))->format('d/m/Y H:i') ?? '-',
                                    'detalle_tabla' => $o['items'],
                                    'zip' => $o['archivos'] === [] ? null : ['url' => route('ofertas.descargar_zip', $o['id']), 'archivos' => count($o['archivos'])],
                                ])
                                ->groupBy('publicacion');

                            // publicaciones con ofertas registradas (aunque sean 0) o con alguna oferta
                            return $record->publicaciones()->get()
                                ->filter(fn ($p) => $p->ofertas_registradas_en !== null || $porPublicacion->has((int) $p->secuencia))
                                ->map(function ($p) use ($porPublicacion) {
                                    $ofertas = $porPublicacion->get((int) $p->secuencia, collect());

                                    return [
                                        'titulo' => 'Publicación N.° '.$p->secuencia.' — '.$ofertas->count().($ofertas->count() === 1 ? ' oferta' : ' ofertas'),
                                        'ofertas' => $ofertas->values()->all(),
                                    ];
                                })->values()->all();
                        })
                        ->schema([
                            TextEntry::make('titulo')->hiddenLabel()->weight('bold'),
                            RepeatableEntry::make('ofertas')
                                ->hiddenLabel()
                                ->columns(2)
                                ->schema([
                                    TextEntry::make('identificacion')->label('RUC / Cédula'),
                                    TextEntry::make('razon_social')->label('Razón Social'),
                                    TextEntry::make('entrega_texto')->label('Fecha y hora de entrega de ofertas'),
                                    // la unidad requirente solo ve RUC/Cedula, razon social y fecha de entrega
                                    ViewEntry::make('detalle_tabla')->hiddenLabel()->view('filament.infolists.oferta-detalle')->columnSpanFull()
                                        ->visible(fn () => ! ServicioOferta::esSoloUnidad(auth()->user())),
                                    TextEntry::make('total_texto')->label('Total del proceso')->columnSpanFull()
                                        ->visible(fn () => ! ServicioOferta::esSoloUnidad(auth()->user())),
                                    ViewEntry::make('zip')->hiddenLabel()->view('filament.infolists.oferta-zip')->columnSpanFull()
                                        ->visible(fn () => ! ServicioOferta::esSoloUnidad(auth()->user())),
                                ]),
                        ]),
                ]),
        ]);
    }
}
