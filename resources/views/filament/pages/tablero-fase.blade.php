@php
    $contractual = $fase === 'contractual';
    $fmt = fn ($n) => number_format((float) $n, 0, ',', '.');
    $dinero = fn ($n) => '$ '.number_format((float) $n, 2, ',', '.');
@endphp
<x-filament-panels::page>
    <div style="display:flex; flex-wrap:wrap; gap:0.5rem;">
        @foreach ($modos as $clave => [$titulo])
            <x-filament::button type="button" :color="$modo === $clave ? 'primary' : 'gray'" wire:click="cambiarModo('{{ $clave }}')">{{ $titulo }}</x-filament::button>
        @endforeach
    </div>

    @include('filament.pages.partials.tablero-fase-cifras')

    {{-- Filtros --}}
    <x-filament::section heading="Filtros">
        <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(180px, 1fr)); gap:0.75rem; align-items:end;">
            <x-filament::input.wrapper>
                <x-filament::input type="text" wire:model.live.debounce.500ms="texto" placeholder="Objeto, código u orden" />
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="tipo">
                    <option value="">Todos los tipos</option>
                    @foreach ($opciones['tipos'] as $id => $nombre) <option value="{{ $id }}">{{ $nombre }}</option> @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="categoria">
                    <option value="">Medicamentos y Dispositivos (BES)</option>
                    @foreach ($opciones['categorias'] as $codigo => $nombre) <option value="{{ $codigo }}">{{ $nombre }}</option> @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="ronda">
                    <option value="">Todas las rondas</option>
                    @foreach ($opciones['rondas'] as $id => $nombre) <option value="{{ $id }}">{{ $nombre }}</option> @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="estado">
                    <option value="">Todos los estados</option>
                    @foreach ($opciones['estados'] as $id => $nombre) <option value="{{ $id }}">{{ $nombre }}</option> @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            @if (! $sinOrden)
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="anio">
                    <option value="">Todos los años</option>
                    @foreach ($opciones['anios'] as $a) <option value="{{ $a }}">{{ $a }}</option> @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
            @endif
            <x-filament::button type="button" color="gray" wire:click="limpiar">Limpiar filtros</x-filament::button>
        </div>
    </x-filament::section>

    @if ($matriz)
        @include('filament.pages.partials.tablero-matriz')
    @else
        @include('filament.pages.partials.tablero-fase-detalle')
    @endif

    @if ($procesos->total() > 10)
        <x-filament::pagination :paginator="$procesos" :page-options="[10, 25]" current-page-option-property="porPagina" />
    @endif
</x-filament-panels::page>
