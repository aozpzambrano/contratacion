<x-filament-panels::page>
    {{-- Selector: con orden de compra / en trámite / devueltos --}}
    <div style="display:flex; flex-wrap:wrap; gap:0.5rem;">
        <x-filament::button type="button" :color="$modo === 'todos' ? 'primary' : 'gray'" wire:click="cambiarModo('todos')">Todos</x-filament::button>
        <x-filament::button type="button" :color="$modo === 'orden' ? 'primary' : 'gray'" wire:click="cambiarModo('orden')">Con orden de compra</x-filament::button>
        <x-filament::button type="button" :color="$modo === 'tramite' ? 'primary' : 'gray'" wire:click="cambiarModo('tramite')">En trámite</x-filament::button>
        <x-filament::button type="button" :color="$modo === 'devueltos' ? 'primary' : 'gray'" wire:click="cambiarModo('devueltos')">Devueltos</x-filament::button>
        <x-filament::button type="button" :color="$modo === 'ejecucion' ? 'primary' : 'gray'" wire:click="cambiarModo('ejecucion')">En ejecución</x-filament::button>
        <x-filament::button type="button" :color="$modo === 'finalizados' ? 'primary' : 'gray'" wire:click="cambiarModo('finalizados')">Finalizados</x-filament::button>
    </div>

    @if ($delega)
        @include('filament.pages.partials.tablero-fase-cifras', ['fase' => 'contractual', 'sinOrden' => false, 'modos' => \App\Services\ServicioTableroFase::MODOS_CONTRACTUAL])
    @else
    {{-- Cifras globales (de los procesos filtrados) --}}
    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:1rem;">
        @if (in_array($modo, ['todos', 'tramite', 'devueltos'], true))
            <x-filament::section>
                <div style="font-size:0.85rem; opacity:0.7;">{{ ['todos' => 'Todos los procesos', 'devueltos' => 'Procesos devueltos'][$modo] ?? 'Procesos en trámite' }}</div>
                <div style="font-size:1.5rem; font-weight:600;">{{ $cifras['procesos'] }}</div>
            </x-filament::section>
            <x-filament::section>
                <div style="font-size:0.85rem; opacity:0.7;">Ítems</div>
                <div style="font-size:1.5rem; font-weight:600;">{{ $cifras['items'] }}</div>
            </x-filament::section>
            @if ($modo === 'devueltos')
                <x-filament::section>
                    <div style="font-size:0.85rem; opacity:0.7;">Sin razón registrada</div>
                    <div style="font-size:1.5rem; font-weight:600;">{{ $cifras['sin_razon'] }}</div>
                </x-filament::section>
            @else
                <x-filament::section>
                    <div style="font-size:0.85rem; opacity:0.7;">Con proveedor ya seleccionado</div>
                    <div style="font-size:1.5rem; font-weight:600;">{{ $cifras['con_proveedor'] }}</div>
                </x-filament::section>
            @endif
        @else
            <x-filament::section>
                <div style="font-size:0.85rem; opacity:0.7;">{{ ['ejecucion' => 'Procesos en ejecución', 'finalizados' => 'Procesos finalizados'][$modo] ?? 'Procesos con orden de compra' }}</div>
                <div style="font-size:1.5rem; font-weight:600;">{{ $cifras['procesos'] }}</div>
            </x-filament::section>
            <x-filament::section>
                <div style="font-size:0.85rem; opacity:0.7;">Ítems</div>
                <div style="font-size:1.5rem; font-weight:600;">{{ $cifras['items'] }}</div>
            </x-filament::section>
            <x-filament::section>
                <div style="font-size:0.85rem; opacity:0.7;">Proveedores</div>
                <div style="font-size:1.5rem; font-weight:600;">{{ $cifras['proveedores'] }}</div>
            </x-filament::section>
            <x-filament::section>
                <div style="font-size:0.85rem; opacity:0.7;">Monto total</div>
                <div style="font-size:1.5rem; font-weight:600;">$ {{ number_format($cifras['monto'], 2) }}</div>
            </x-filament::section>
        @endif
    </div>
    @endif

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
            @if (! in_array($modo, ['todos', 'tramite', 'devueltos'], true))
            <x-filament::input.wrapper>
                <x-filament::input.select wire:model.live="proveedor">
                    <option value="">Todos los proveedores</option>
                    @foreach ($opciones['proveedores'] as $id => $nombre) <option value="{{ $id }}">{{ $nombre }}</option> @endforeach
                </x-filament::input.select>
            </x-filament::input.wrapper>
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

    @if ($delega)
        @include('filament.pages.partials.tablero-fase-detalle', ['fase' => 'contractual', 'sinOrden' => false])
    @else
    {{-- Una tarjeta por proceso --}}
    @forelse ($procesos as $p)
        <x-filament::section wire:key="proceso-{{ $modo }}-{{ $p->id }}">
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:0.5rem 1.5rem; font-size:0.9rem;">
                <div style="grid-column:1 / -1;"><strong>Objeto de la contratación:</strong> {{ $p->objeto }}</div>
                @if (in_array($modo, ['todos', 'tramite', 'devueltos'], true))
                    <div><strong>Código del proceso:</strong> {{ $p->codigo ?? 'Sin código' }}</div>
                    <div><strong>Estado:</strong> {{ $p->estado }}</div>
                    <div><strong>Días en el estado:</strong> {{ $p->dias }}</div>
                    <div><strong>Analista:</strong> {{ $p->analista ?? 'Sin analista' }}</div>
                    <div><strong>Publicaciones:</strong> {{ $p->publicaciones }}</div>
                    @if ($modo === 'todos')
                        <div><strong>Ronda:</strong> {{ $p->ronda ?? '—' }} · {{ $p->categoria === 'BES' ? 'Dispositivos' : 'Medicamentos' }}</div>
                        @if ($p->numero_orden)
                            <div><strong>Orden de compra:</strong> {{ $p->numero_orden }} del {{ \Carbon\Carbon::parse($p->fecha_orden)->format('d/m/Y') }}</div>
                        @endif
                        @if (filled($p->razon_devolucion))
                            <div style="grid-column:1 / -1;"><strong>Última devolución:</strong> {{ $p->fecha_devolucion ? \Carbon\Carbon::parse($p->fecha_devolucion)->format('d/m/Y').' · ' : '' }}{{ $p->razon_devolucion }}</div>
                        @endif
                        <div><strong>Proveedor seleccionado:</strong> {{ $p->proveedor ?? 'Aún no seleccionado' }}</div>
                    @elseif ($modo === 'devueltos')
                        @if ($p->fecha_devolucion)
                            <div><strong>Fecha de la devolución:</strong> {{ \Carbon\Carbon::parse($p->fecha_devolucion)->format('d/m/Y H:i') }}</div>
                        @endif
                        <div style="grid-column:1 / -1; background:color-mix(in srgb, var(--primary-500, #f59e0b) 22%, transparent); border-left:4px solid var(--primary-500, #f59e0b); border-radius:0.4rem; padding:0.5rem 0.75rem;"><strong>Razón de la devolución:</strong>
                            @if (filled($p->razon_devolucion))
                                <span style="font-weight:600;">{{ $p->razon_devolucion }}</span>
                            @else
                                <span style="font-weight:600;">Sin razón registrada</span>
                            @endif
                        </div>
                    @else
                        <div><strong>Proveedor seleccionado:</strong> {{ $p->proveedor ?? 'Aún no seleccionado' }}</div>
                    @endif
                @else
                    <div><strong>Número de la orden de compra:</strong> {{ $p->numero_orden }}</div>
                    <div><strong>Fecha de la orden de compra:</strong> {{ \Carbon\Carbon::parse($p->fecha_orden)->format('d/m/Y') }}</div>
                    <div><strong>Proveedor:</strong> {{ $p->proveedor }}</div>
                    <div><strong>Publicaciones:</strong> {{ $p->publicaciones }}</div>
                    <div><strong>Administrador de contrato:</strong> {{ $p->administrador ?? 'Aún no designado' }}</div>
                    <div><strong>Estado:</strong> {{ $p->estado }}</div>
                    <div><strong>Total:</strong> $ {{ number_format((float) $p->total, 2) }}</div>
                @endif
                @if ($puedeAbrir)
                    <div style="grid-column:1 / -1; text-align:right;">
                        <x-filament::link :href="\App\Filament\Resources\Procesos\ProcesoResource::getUrl('view', ['record' => $p->id])" icon="heroicon-m-arrow-top-right-on-square" size="sm">Ver proceso completo</x-filament::link>
                    </div>
                @endif
            </div>

            <table style="width:100%; margin-top:0.75rem; font-size:0.85rem; border-collapse:collapse;">
                <thead>
                    <tr style="text-align:left; opacity:0.7;">
                        <th>CUM/CUDIM</th><th>Descripción</th><th style="text-align:right;">Cantidad</th>
                        @if (! in_array($modo, ['todos', 'tramite', 'devueltos'], true)) <th style="text-align:right;">Precio</th><th style="text-align:right;">Total</th> @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($p->items as $i)
                        <tr>
                            <td style="padding:0.15rem 0.5rem 0.15rem 0;">{{ $i->cum }}</td>
                            <td style="padding-right:0.5rem;">{{ \Illuminate\Support\Str::limit($i->descripcion, 80) }}</td>
                            <td style="text-align:right;">{{ number_format((float) $i->cantidad, 0) }}</td>
                            @if (! in_array($modo, ['todos', 'tramite', 'devueltos'], true))
                                <td style="text-align:right;">{{ number_format((float) $i->precio, 4) }}</td>
                                <td style="text-align:right;">{{ number_format((float) $i->total, 2) }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    @empty
        <x-filament::section><div style="opacity:0.7;">{{ ['todos' => 'No hay procesos para los filtros indicados.', 'tramite' => 'No hay procesos en trámite para los filtros indicados.', 'devueltos' => 'No hay procesos devueltos para los filtros indicados.', 'ejecucion' => 'No hay procesos en ejecución para los filtros indicados.', 'finalizados' => 'No hay procesos finalizados para los filtros indicados.'][$modo] ?? 'No hay procesos con orden de compra para los filtros indicados.' }}</div></x-filament::section>
    @endforelse
    @endif

    @if ($procesos->total() > 10)
        <x-filament::pagination :paginator="$procesos" :page-options="[10, 25]" current-page-option-property="porPagina" />
    @endif
</x-filament-panels::page>
