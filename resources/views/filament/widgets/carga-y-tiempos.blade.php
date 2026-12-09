<x-filament-widgets::widget>
    <x-filament::section heading="Carga de trabajo y tiempos" description="Procesos en curso (no incluye Inicio ni finalizados).">
        <div style="display:flex; flex-wrap:wrap; align-items:center; gap:0.5rem; margin-bottom:1rem;">
            <span style="font-size:0.9rem;">Se considera detenido el proceso sin movimiento hace más de:</span>
            @foreach ([5, 10, 15, 30] as $d)
                <x-filament::button type="button" size="sm" :color="$dias === $d ? 'primary' : 'gray'" wire:click="cambiarDias({{ $d }})">
                    {{ $d }} días
                </x-filament::button>
            @endforeach
        </div>

        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(320px, 1fr)); gap:1.5rem;">
            <div>
                <div style="font-weight:600; margin-bottom:0.5rem;">Carga por analista</div>
                @if (empty($carga))
                    <div style="opacity:0.7;">No hay procesos en curso asignados a analistas.</div>
                @else
                    <table style="width:100%; font-size:0.9rem; border-collapse:collapse;">
                        <thead><tr style="text-align:left; opacity:0.7;"><th>Analista</th><th style="text-align:right;">En curso</th><th style="text-align:right;">Detenidos</th></tr></thead>
                        <tbody>
                            @foreach ($carga as $f)
                                <tr>
                                    <td style="padding:0.2rem 0;">{{ $f['analista'] }}</td>
                                    <td style="text-align:right;">{{ $f['total'] }}</td>
                                    <td style="text-align:right; {{ $f['detenidos'] > 0 ? 'color:#d97706; font-weight:600;' : '' }}">{{ $f['detenidos'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>

            <div>
                <div style="font-weight:600; margin-bottom:0.5rem;">Tiempo promedio por etapa</div>
                <table style="width:100%; font-size:0.9rem; border-collapse:collapse;">
                    <thead><tr style="text-align:left; opacity:0.7;"><th>Etapa</th><th style="text-align:right;">Días</th><th style="text-align:right;">Periodos</th></tr></thead>
                    <tbody>
                        @foreach ($tiempos as $etapa => $t)
                            <tr>
                                <td style="padding:0.2rem 0;">{{ $etapa }}</td>
                                <td style="text-align:right;">{{ $t['promedio'] !== null ? number_format($t['promedio'], 1) : '—' }}</td>
                                <td style="text-align:right; opacity:0.7;">{{ $t['periodos'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <div style="margin-top:1.5rem;">
            <div style="font-weight:600; margin-bottom:0.5rem;">Procesos detenidos (más de {{ $dias }} días)</div>
            @if (empty($detenidos))
                <div style="opacity:0.7;">No hay procesos detenidos.</div>
            @else
                <table style="width:100%; font-size:0.9rem; border-collapse:collapse;">
                    <thead><tr style="text-align:left; opacity:0.7;"><th>Código</th><th>Objeto</th><th>Estado</th><th>Analista</th><th style="text-align:right;">Días</th></tr></thead>
                    <tbody>
                        @foreach ($detenidos as $f)
                            <tr>
                                <td style="padding:0.2rem 0.5rem 0.2rem 0;">
                                    <a href="{{ \App\Filament\Resources\Procesos\ProcesoResource::getUrl('view', ['record' => $f['id']]) }}" style="text-decoration:underline;">{{ $f['codigo'] ?? 'Sin código' }}</a>
                                </td>
                                <td style="padding-right:0.5rem;">{{ \Illuminate\Support\Str::limit($f['objeto'], 60) }}</td>
                                <td style="padding-right:0.5rem;">{{ $f['estado'] }}</td>
                                <td style="padding-right:0.5rem;">{{ $f['analista'] ?? 'Sin analista' }}</td>
                                <td style="text-align:right; font-weight:600;">{{ $f['dias'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
