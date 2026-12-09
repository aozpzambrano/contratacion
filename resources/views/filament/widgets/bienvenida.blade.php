<x-filament-widgets::widget>
    <x-filament::section>
        {{-- Una sola tarjeta: nombre del usuario, actualizar contraseña y salir (estilos en linea: no dependen del CSS del tema) --}}
        <div style="display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:1rem;">
            <div>
                <div style="font-size:0.85rem; opacity:0.7;">Bienvenida/o</div>
                <div style="font-size:1.25rem; font-weight:600;">{{ $nombre }}</div>
            </div>

            <div style="display:flex; flex-wrap:wrap; align-items:center; gap:0.75rem;">
                <x-filament::button tag="a" :href="$urlClave" color="gray" icon="heroicon-m-key">
                    Actualizar contraseña
                </x-filament::button>

                <x-filament::button type="button" wire:click="salir" color="gray" icon="heroicon-m-arrow-left-on-rectangle">
                    Salir
                </x-filament::button>
            </div>
        </div>
    </x-filament::section>
</x-filament-widgets::widget>
