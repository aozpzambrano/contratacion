@php
    $contractual = $fase === 'contractual';
    $fmt = fn ($n) => number_format((float) $n, 0, ',', '.');
    $dinero = fn ($n) => '$ '.number_format((float) $n, 2, ',', '.');
@endphp
    {{-- Cifras de los procesos filtrados --}}
    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:1rem;">
        <x-filament::section>
            <div style="font-size:0.85rem; opacity:0.7;">{{ $sinOrden ? (['todos' => 'Todos los procesos', 'devueltos' => 'Procesos devueltos'][$modo] ?? 'Procesos en trámite') : ($modo === 'orden' ? 'Procesos con orden de compra' : ($modo === 'matriz' ? 'Contratos en la matriz' : 'Procesos '.mb_strtolower($modos[$modo][0]))) }}</div>
            <div style="font-size:1.5rem; font-weight:600;">{{ $fmt($cifras['procesos']) }}</div>
        </x-filament::section>
        <x-filament::section>
            <div style="font-size:0.85rem; opacity:0.7;">Ítems</div>
            <div style="font-size:1.5rem; font-weight:600;">{{ $fmt($cifras['items']) }}</div>
        </x-filament::section>
        @if ($sinOrden)
            <x-filament::section>
                <div style="font-size:0.85rem; opacity:0.7;">{{ $modo === 'devueltos' ? 'Sin razón registrada' : 'Con proveedor ya seleccionado' }}</div>
                <div style="font-size:1.5rem; font-weight:600;">{{ $fmt($modo === 'devueltos' ? $cifras['sin_razon'] : $cifras['con_proveedor']) }}</div>
            </x-filament::section>
        @elseif ($contractual)
            <x-filament::section>
                <div style="font-size:0.85rem; opacity:0.7;">Proveedores</div>
                <div style="font-size:1.5rem; font-weight:600;">{{ $fmt($cifras['proveedores']) }}</div>
            </x-filament::section>
            <x-filament::section>
                <div style="font-size:0.85rem; opacity:0.7;">Monto total</div>
                <div style="font-size:1.5rem; font-weight:600;">{{ $dinero($cifras['monto']) }}</div>
            </x-filament::section>
        @endif
    </div>

