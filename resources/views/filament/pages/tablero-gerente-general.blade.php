<x-filament-panels::page>
    {{-- Cabecera con cifras y barra de avance --}}
    <div style="background:linear-gradient(135deg,#1d4ed8,#0ea5e9); color:#fff; border-radius:0.75rem; padding:1.25rem 1.5rem;">
        <div style="font-size:1.6rem; font-weight:700;">Seguimiento de adquisiciones</div>
        <div style="opacity:0.9; font-size:0.9rem;">Corte de datos: {{ $corte }} · Los estados del proceso se agrupan en 4 columnas</div>

        <div style="display:flex; flex-wrap:wrap; gap:2rem; margin-top:1rem;">
            <div><div style="font-size:1.8rem; font-weight:700;">{{ $datos['total'] }}</div><div style="font-size:0.85rem; opacity:0.9;">ítems</div></div>
            <div><div style="font-size:1.8rem; font-weight:700;">{{ $datos['comprados'] }}</div><div style="font-size:0.85rem; opacity:0.9;">comprados ({{ $datos['columnas']['comprado']['porcentaje'] }} %)</div></div>
            <div><div style="font-size:1.8rem; font-weight:700;">{{ $datos['en_tramite'] }}</div><div style="font-size:0.85rem; opacity:0.9;">en trámite</div></div>
            <div><div style="font-size:1.8rem; font-weight:700;">{{ $datos['devueltos'] }}</div><div style="font-size:0.85rem; opacity:0.9;">devueltos ({{ $datos['columnas']['devuelto']['porcentaje'] }} %)</div></div>
            <div><div style="font-size:1.8rem; font-weight:700;">{{ $datos['alertas'] }}</div><div style="font-size:0.85rem; opacity:0.9;">con alertas</div></div>
        </div>

        <div style="display:flex; height:0.75rem; border-radius:999px; overflow:hidden; background:rgba(255,255,255,0.25); margin-top:1rem;">
            @foreach ($datos['columnas'] as $c)
                @if ($c['total'] > 0)
                    <div title="{{ $c['titulo'] }}: {{ $c['total'] }}" style="width:{{ 100 * $c['total'] / max(1, $datos['total']) }}%; background:{{ $c['color'] }};"></div>
                @endif
            @endforeach
        </div>
        <div style="display:flex; flex-wrap:wrap; gap:1rem; margin-top:0.5rem; font-size:0.85rem;">
            @foreach ($datos['columnas'] as $c)
                <span><span style="display:inline-block; width:0.7rem; height:0.7rem; border-radius:2px; background:{{ $c['color'] }}; margin-right:0.3rem; border:1px solid rgba(255,255,255,0.6);"></span>{{ $c['titulo'] }}: {{ $c['total'] }}</span>
            @endforeach
        </div>
    </div>

    {{-- Filtros --}}
    <x-filament::section>
        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(190px, 1fr)); gap:0.75rem; align-items:center;">
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="ronda">
                    <option value="">Todas las rondas</option>
                    @foreach ($opciones['rondas'] as $id => $nombre) <option value="{{ $id }}">{{ $nombre }}</option> @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input type="text" wire:model.live.debounce.500ms="texto" placeholder="Buscar ítem, responsable o nota" />
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="categoria">
                    <option value="">Medicamentos y dispositivos</option>
                    @foreach ($opciones['categorias'] as $codigo => $nombre) <option value="{{ $codigo }}">{{ $nombre }}</option> @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="tipo">
                    <option value="">Todos los tipos</option>
                    @foreach ($opciones['tipos'] as $id => $nombre) <option value="{{ $id }}">{{ $nombre }}</option> @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="responsable">
                    <option value="">Todos los responsables</option>
                    <option value="sin">Sin analista</option>
                    @foreach ($opciones['responsables'] as $id => $nombre) <option value="{{ $id }}">{{ $nombre }}</option> @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="orden">
                    @foreach ($ordenes as $clave => $nombre) <option value="{{ $clave }}">{{ $nombre }}</option> @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <label style="display:flex; align-items:center; gap:0.4rem; font-size:0.9rem;">
                <input type="checkbox" wire:model.live="soloAlertas"> Solo con alertas
            </label>
            <x-filament::button type="button" color="gray" wire:click="limpiar">Limpiar filtros</x-filament::button>
        </div>
        @if ($datos['sin_iniciar'] > 0)
            <div style="font-size:0.8rem; opacity:0.7; margin-top:0.5rem;">No se muestran {{ $datos['sin_iniciar'] }} ítems de procesos que la Unidad Requirente aún no ha enviado (estado Inicio).</div>
        @endif
    </x-filament::section>

    {{-- Columnas --}}
    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:1rem; align-items:start;">
        @foreach ($datos['columnas'] as $clave => $c)
            <div style="border:1px solid rgba(128,128,128,0.25); border-top:4px solid {{ $c['color'] }}; border-radius:0.75rem; background:rgba(128,128,128,0.06); padding:0.75rem;">
                <div style="display:flex; justify-content:space-between; align-items:baseline;">
                    <div style="font-size:1.1rem; font-weight:700;">{{ $c['titulo'] }}</div>
                    <div style="font-weight:600; opacity:0.8;">{{ $c['total'] }}</div>
                </div>
                <div style="font-size:0.8rem; opacity:0.7; margin-bottom:0.6rem;">{{ $c['subtitulo'] }} · {{ $c['porcentaje'] }} % del total</div>

                <div style="max-height:620px; overflow-y:auto; display:flex; flex-direction:column; gap:0.6rem; padding-right:0.25rem;">
                    @forelse ($c['tarjetas'] as $t)
                        <div style="border:1px solid rgba(128,128,128,0.3); border-radius:0.6rem; padding:0.6rem 0.7rem; background:rgba(255,255,255,0.04);">
                            <div style="display:flex; justify-content:space-between; gap:0.5rem;">
                                <div style="font-weight:600; font-size:0.9rem;">{{ $t['nombre'] }}</div>
                                <div style="font-size:0.75rem; opacity:0.6; white-space:nowrap;">#{{ $t['numero'] }}</div>
                            </div>
                            @if ($t['detalle'] !== '')
                                <div style="font-size:0.78rem; opacity:0.7; margin-top:0.15rem;">{{ $t['detalle'] }}</div>
                            @endif
                            <div style="display:flex; flex-wrap:wrap; gap:0.3rem; margin-top:0.45rem;">
                                @if ($t['ronda'])
                                    <span style="background:#1f2937; color:#fff; border-radius:999px; padding:0.05rem 0.55rem; font-size:0.72rem; font-weight:600;">{{ $t['ronda'] }}</span>
                                @endif
                                @if ($t['categoria'])
                                    <span style="background:rgba(128,128,128,0.18); border-radius:999px; padding:0.05rem 0.55rem; font-size:0.72rem;">{{ $t['categoria'] === 'BES' ? 'Dispositivo' : 'Medicamento' }}</span>
                                @endif
                                <span style="background:rgba(128,128,128,0.18); border-radius:999px; padding:0.05rem 0.55rem; font-size:0.72rem;">{{ $t['estado'] }}</span>
                            </div>
                            <div style="font-size:0.72rem; opacity:0.65; margin-top:0.35rem;">
                                {{ $t['proceso'] ?? 'Sin código' }} · {{ $t['responsable'] ?? 'Sin analista' }} · {{ $t['dias'] }} d en el estado
                            </div>
                            @if ($t['motivo'])
                                <div style="font-size:0.75rem; margin-top:0.35rem; border-left:3px solid {{ $c['color'] }}; padding-left:0.4rem;">{{ \Illuminate\Support\Str::limit($t['motivo'], 110) }}</div>
                            @endif
                            @if ($t['alerta'])
                                <div style="margin-top:0.4rem; background:#f97316; color:#fff; border-radius:0.4rem; padding:0.15rem 0.5rem; font-size:0.75rem; font-weight:600;">{{ $t['alerta'] }}</div>
                            @endif
                        </div>
                    @empty
                        <div style="font-size:0.85rem; opacity:0.6; padding:0.5rem;">Sin ítems con estos filtros.</div>
                    @endforelse
                    @if ($c['visibles'] > count($c['tarjetas']))
                        <div style="font-size:0.78rem; opacity:0.7; text-align:center;">Se muestran {{ count($c['tarjetas']) }} de {{ $c['visibles'] }}. Use los filtros o exporte a CSV.</div>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
</x-filament-panels::page>
