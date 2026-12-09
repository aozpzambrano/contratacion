<x-filament-widgets::widget>
    @foreach (['actuar' => ['Para actuar', 'Procesos que esperan una acción suya.'], 'seguimiento' => ['En seguimiento', 'Procesos que ya siguen su curso en otra área.']] as $grupo => [$titulo, $descripcion])
        @if (! empty($grupos[$grupo]))
            <x-filament::section :heading="$titulo" :description="$descripcion" style="margin-bottom:1rem;">
                <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:1rem;">
                    @foreach ($grupos[$grupo] as $t)
                        <a href="{{ $t['url'] }}" style="display:block; padding:1rem; border-radius:0.5rem; text-decoration:none; color:inherit;
                            border:1px solid {{ $grupo === 'actuar' && $t['total'] > 0 ? '#d97706' : 'rgba(128,128,128,0.35)' }};">
                            <div style="font-size:0.85rem; opacity:0.75;">{{ $t['titulo'] }}</div>
                            <div style="font-size:1.75rem; font-weight:600; {{ $grupo === 'actuar' && $t['total'] > 0 ? 'color:#d97706;' : '' }}">{{ $t['total'] }}</div>
                            <div style="font-size:0.8rem; opacity:0.7;">{{ $t['total'] === 0 ? 'Sin procesos' : 'Ver lista' }}</div>
                        </a>
                    @endforeach
                </div>
            </x-filament::section>
        @endif
    @endforeach
</x-filament-widgets::widget>
