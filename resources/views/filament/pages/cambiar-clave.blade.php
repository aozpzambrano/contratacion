<x-filament-panels::page>
    @if (auth()->user()?->debe_cambiar_clave)
        <p class="text-sm text-gray-600 dark:text-gray-400">
            Por seguridad, debe cambiar la clave inicial antes de continuar.
        </p>
    @else
        <p class="text-sm text-gray-600 dark:text-gray-400">
            Ingrese la nueva contraseña para su usuario.
        </p>
    @endif

    <form wire:submit="guardar" class="space-y-4">
        {{ $this->form }}

        <div class="flex items-center gap-2">
            <x-filament::button type="submit">Guardar clave</x-filament::button>
            @unless (auth()->user()?->debe_cambiar_clave)
                <x-filament::button tag="a" :href="\Filament\Facades\Filament::getUrl()" color="gray">Volver al Escritorio</x-filament::button>
            @endunless
        </div>
    </form>
</x-filament-panels::page>
