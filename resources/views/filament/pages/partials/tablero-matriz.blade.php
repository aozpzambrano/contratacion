@php
    $fmt = fn ($n) => number_format((float) $n, 0, ',', '.');
    $dinero = fn ($n) => '$ '.number_format((float) $n, 2, ',', '.');
    $liberacion = \App\Services\ServicioEstadosEntrega::liberacionHabilitada();
    $celda = 'padding:0.3rem 0.5rem; vertical-align:top; border-bottom:1px solid rgba(128,128,128,0.25);';
@endphp
    {{-- Matriz de seguimiento: una fila por contrato; el detalle por establecimiento se despliega --}}
    <x-filament::section heading="Matriz de seguimiento" description="Una fila por contrato. Use «Detalle» para ver cada establecimiento (entregas y visita in situ).">
        <div style="overflow-x:auto;">
            <table style="width:100%; font-size:0.8rem; border-collapse:collapse; min-width:2400px;">
                <thead>
                    <tr style="text-align:left; opacity:0.75;">
                        <th style="{{ $celda }}">#</th>
                        <th style="{{ $celda }}">Nro. contrato / OC</th>
                        <th style="{{ $celda }}">Descripción</th>
                        <th style="{{ $celda }} text-align:right;">Plazo (días)</th>
                        <th style="{{ $celda }}">Entrega parcial</th>
                        <th style="{{ $celda }}">Entrega definitiva</th>
                        <th style="{{ $celda }} text-align:right;">Cantidad total</th>
                        <th style="{{ $celda }} text-align:right;">Valor total adjudicado</th>
                        <th style="{{ $celda }}">Administrador del contrato</th>
                        <th style="{{ $celda }}">Contratista</th>
                        <th style="{{ $celda }}">Grupo</th>
                        <th style="{{ $celda }}">Abogado</th>
                        <th style="{{ $celda }}">Observación</th>
                        <th style="{{ $celda }}">Compromiso presupuestario</th>
                        <th style="{{ $celda }}">Convenios (ronda)</th>
                        <th style="{{ $celda }}">CUM/CUDIM</th>
                        <th style="{{ $celda }} text-align:right;">Precio</th>
                        <th style="{{ $celda }}">Entregas (realizadas / planificadas)</th>
                        <th style="{{ $celda }}">Por estado</th>
                        <th style="{{ $celda }} text-align:right;">% entregado</th>
                        <th style="{{ $celda }}">Multas</th>
                        <th style="{{ $celda }}">Suspensión</th>
                        <th style="{{ $celda }}">Visita in situ</th>
                        <th style="{{ $celda }}">Expediente completo</th>
                        <th style="{{ $celda }}">Cierre SOCE</th>
                        <th style="{{ $celda }}"></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($procesos as $p)
                        <tr wire:key="matriz-{{ $p->id }}">
                            <td style="{{ $celda }}">{{ $procesos->firstItem() + $loop->index }}</td>
                            <td style="{{ $celda }}">{{ $p->numero_orden }}<br><span style="opacity:0.7;">{{ \Carbon\Carbon::parse($p->fecha_orden)->format('d/m/Y') }}</span></td>
                            <td style="{{ $celda }} min-width:260px;">
                                {{ \Illuminate\Support\Str::limit($p->objeto, 90) }}<br>
                                <span style="opacity:0.7;">{{ $p->codigo ?? 'Sin código' }} · {{ $p->estado }}</span>
                            </td>
                            <td style="{{ $celda }} text-align:right;">{{ $p->plazo ?? '—' }}</td>
                            <td style="{{ $celda }}">{{ $p->entrega_parcial ? \Carbon\Carbon::parse($p->entrega_parcial)->format('d/m/Y') : '—' }}</td>
                            <td style="{{ $celda }}">{{ $p->entrega_definitiva ? \Carbon\Carbon::parse($p->entrega_definitiva)->format('d/m/Y') : '—' }}</td>
                            <td style="{{ $celda }} text-align:right;">{{ $fmt($p->cantidad) }}</td>
                            <td style="{{ $celda }} text-align:right;">{{ $dinero($p->total) }}</td>
                            <td style="{{ $celda }}">{{ $p->administrador ?? 'Sin designar' }}</td>
                            <td style="{{ $celda }}">{{ $p->proveedor }}</td>
                            <td style="{{ $celda }}">{{ $p->grupo ?? '—' }}</td>
                            <td style="{{ $celda }}">{{ $p->abogado ?? '—' }}</td>
                            <td style="{{ $celda }} min-width:180px;">{{ $p->observacion !== '' ? $p->observacion : '—' }}</td>
                            <td style="{{ $celda }}">{{ $p->compromiso }}</td>
                            <td style="{{ $celda }}">{{ $p->ronda ?? '—' }}</td>
                            <td style="{{ $celda }}">{{ \Illuminate\Support\Str::limit($p->cums, 40) }}</td>
                            <td style="{{ $celda }} text-align:right;">{{ $p->precio !== null ? number_format($p->precio, 4, ',', '.') : 'Varios ('.$p->items->count().')' }}</td>
                            <td style="{{ $celda }}">
                                @if ($p->entregas_total > 0) {{ $p->entregas_realizadas }} / {{ $p->entregas_total }}
                                @else Sin orden de distribución @endif
                                @if ($p->plan_entregas > 0)<br><span style="opacity:0.7;">Plan: {{ $p->plan_entregas }} entrega(s)</span>@endif
                            </td>
                            <td style="{{ $celda }}">
                                @if ($p->entregas_total > 0)
                                    @if ($liberacion) Liberadas: {{ $p->entregas_liberadas }}<br> @endif
                                    Entregadas: {{ $p->entregas_entregadas }}<br>
                                    En tránsito: {{ $p->entregas_en_transito }}<br>
                                    Por recibir: {{ $p->entregas_por_recibir }}
                                    @if ($p->entregas_novedad > 0)<br>Con novedad: {{ $p->entregas_novedad }}@endif
                                @else — @endif
                            </td>
                            <td style="{{ $celda }} text-align:right;">{{ $p->avance !== null ? $p->avance.' %' : '—' }}</td>
                            <td style="{{ $celda }}">{{ $p->multas }}</td>
                            <td style="{{ $celda }}">{{ $p->suspension }}</td>
                            <td style="{{ $celda }}">{{ $p->establecimientos > 0 ? $p->visitados.' de '.$p->establecimientos : '—' }}</td>
                            <td style="{{ $celda }}">
                                @if ($p->expediente_completo) <x-filament::badge color="success">Sí</x-filament::badge>
                                @else <x-filament::badge color="warning" title="Falta: {{ implode('; ', $p->documentos_faltantes) }}">No</x-filament::badge>
                                    <br><span style="opacity:0.7;">Falta: {{ implode('; ', $p->documentos_faltantes) }}</span>
                                @endif
                            </td>
                            <td style="{{ $celda }}">{{ $p->cierre_soce }}</td>
                            <td style="{{ $celda }}">
                                @if ($p->establecimientos > 0)
                                    <x-filament::button type="button" size="xs" color="gray" wire:click="alternar({{ $p->id }})">{{ in_array($p->id, $abiertos, true) ? 'Ocultar' : 'Detalle' }}</x-filament::button>
                                @endif
                            </td>
                        </tr>
                        @if (isset($detalles[$p->id]))
                            <tr wire:key="matriz-detalle-{{ $p->id }}">
                                <td colspan="26" style="padding:0.5rem 0.5rem 1rem 2rem; background:rgba(128,128,128,0.06);">
                                    <table style="width:100%; font-size:0.78rem; border-collapse:collapse;">
                                        <thead>
                                            <tr style="text-align:left; opacity:0.75;">
                                                <th>Unicódigo</th><th>Establecimiento</th><th>Provincia</th>
                                                <th style="text-align:right;">Entregas realizadas / planificadas</th><th style="text-align:right;">Unidades entregadas / planificadas</th>
                                                <th>Visita in situ</th><th>Observación de la visita</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($detalles[$p->id] as $e)
                                                <tr>
                                                    <td style="padding:0.15rem 0.5rem 0.15rem 0;">{{ $e->codigo }}</td>
                                                    <td>{{ \Illuminate\Support\Str::limit($e->entidad, 60) }}</td>
                                                    <td>{{ $e->provincia }}</td>
                                                    <td style="text-align:right;">{{ $e->realizadas }} / {{ $e->entregas }}</td>
                                                    <td style="text-align:right;">{{ $fmt($e->entregadas) }} / {{ $fmt($e->planificadas) }}</td>
                                                    <td>{{ $e->fecha_visita ? \Carbon\Carbon::parse($e->fecha_visita)->format('d/m/Y') : 'Pendiente' }}</td>
                                                    <td>{{ $e->observacion_visita ?? '' }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </td>
                            </tr>
                        @endif
                    @empty
                        <tr><td colspan="26" style="padding:1rem; opacity:0.7;">No hay contratos para los filtros indicados.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-filament::section>
