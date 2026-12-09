<x-filament-widgets::widget>
    <x-filament::section heading="Procesos por tipo y etapa" description="Cantidad de procesos en cada etapa (no incluye procesos en Inicio).">
        @if (empty($embudo))
            <div style="opacity:0.7;">No hay tipos de proceso para mostrar.</div>
        @else
            <div style="display:flex; flex-wrap:wrap; gap:0.5rem; margin-bottom:1rem;">
                @foreach ($embudo as $id => $datos)
                    <x-filament::button type="button" size="sm"
                        :color="(string) $id === $actual ? 'primary' : 'gray'"
                        wire:click="seleccionar('{{ $id }}')">
                        {{ $datos['nombre'] }} ({{ $datos['total'] }})
                    </x-filament::button>
                @endforeach
            </div>

            <div style="display:flex; flex-direction:column; gap:0.6rem;">
                @foreach ($embudo[$actual]['etapas'] as $etapa => $cantidad)
                    <div style="display:flex; align-items:center; gap:0.75rem;">
                        <div style="width:9rem; flex-shrink:0; font-size:0.9rem;">{{ $etapa }}</div>
                        <div style="flex:1; background:rgba(128,128,128,0.15); border-radius:0.25rem; height:1.25rem; overflow:hidden;">
                            <div style="width:{{ round($cantidad / $maximo * 100) }}%; height:100%; background:#d97706; border-radius:0.25rem;"></div>
                        </div>
                        <div style="width:3rem; text-align:right; font-weight:600;">{{ $cantidad }}</div>
                    </div>
                @endforeach
            </div>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
