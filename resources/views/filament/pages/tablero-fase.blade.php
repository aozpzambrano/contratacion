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

    {{-- Cifras de los procesos filtrados --}}
    <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(200px, 1fr)); gap:1rem;">
        <x-filament::section>
            <div style="font-size:0.85rem; opacity:0.7;">{{ $sinOrden ? ($modo === 'devueltos' ? 'Procesos devueltos' : 'Procesos en trámite') : ($modo === 'orden' ? 'Procesos con orden de compra' : 'Procesos '.mb_strtolower($modos[$modo][0])) }}</div>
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

    {{-- Detalle de cada proceso --}}
    @forelse ($procesos as $p)
        <x-filament::section wire:key="proceso-{{ $fase }}-{{ $modo }}-{{ $p->id }}">
            <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(260px, 1fr)); gap:0.5rem 1.5rem; font-size:0.9rem;">
                <div style="grid-column:1 / -1;"><strong>Objeto de la contratación:</strong> {{ $p->objeto }}</div>
                <div><strong>Código del proceso:</strong> {{ $p->codigo ?? 'Sin código' }}</div>
                <div><strong>Estado:</strong> {{ $p->estado }}</div>

                @if ($sinOrden)
                    <div><strong>Días en el estado:</strong> {{ $p->dias }}</div>
                    <div><strong>Analista:</strong> {{ $p->analista ?? 'Sin analista' }}</div>
                    @if ($modo === 'devueltos')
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
                    <div><strong>Ronda:</strong> {{ $p->ronda ?? '—' }} · {{ $p->categoria === 'BES' ? 'Dispositivos' : 'Medicamentos' }}</div>
                    <div><strong>Número de la orden de compra:</strong> {{ $p->numero_orden }}</div>
                    <div><strong>Fecha de la orden de compra:</strong> {{ \Carbon\Carbon::parse($p->fecha_orden)->format('d/m/Y') }}</div>
                    <div><strong>Proveedor:</strong> {{ $p->proveedor }}</div>
                    <div><strong>Total:</strong> {{ $dinero($p->total) }}</div>

                    @if (! $contractual)
                        <div><strong>Analista:</strong> {{ $p->analista ?? 'Sin analista' }}</div>
                        <div><strong>Publicaciones:</strong> {{ $p->publicaciones }}@if ($p->ciclo > 1) (ciclo {{ $p->ciclo }}, con republicación)@endif</div>
                        <div><strong>Última NC de publicación:</strong> {{ $p->ultima_nc ?? '—' }}</div>
                        <div><strong>Ofertas recibidas:</strong> {{ $p->ofertas }}</div>
                    @else
                        <div><strong>Administrador de contrato:</strong> {{ $p->administrador ?? 'Aún no designado' }}</div>
                        <div><strong>Número de entregas y porcentajes:</strong>
                            @if ($p->plan_entregas > 0) {{ $p->plan_entregas }} ({{ $p->plan_porcentajes }}) @else Aún sin plan de entregas @endif
                        </div>
                        @if ($p->entregas_total > 0)
                            <div><strong>Entregas realizadas:</strong> {{ $p->entregas_realizadas }} de {{ $p->entregas_total }}@if ($p->avance !== null) · {{ $p->avance }} % de las unidades @endif</div>
                            <div><strong>Entregas pendientes:</strong> {{ $p->entregas_pendientes }}</div>
                        @else
                            <div><strong>Entregas realizadas / pendientes:</strong> Sin orden de distribución cargada</div>
                        @endif
                        <div><strong>Multas:</strong> {{ $p->multas }}</div>
                        <div><strong>Trámite de pago:</strong> {{ $p->tramite_pago }}</div>
                        @if ($p->acta_final)
                            <div><strong>Acta entrega recepción final:</strong> {{ $p->acta_final }} del {{ \Carbon\Carbon::parse($p->fecha_acta_final)->format('d/m/Y') }}</div>
                        @endif
                    @endif
                @endif
            </div>

            <table style="width:100%; margin-top:0.75rem; font-size:0.85rem; border-collapse:collapse;">
                <thead>
                    <tr style="text-align:left; opacity:0.7;">
                        <th>CUM/CUDIM</th><th>Descripción</th><th style="text-align:right;">Cantidad</th>
                        @if (! $sinOrden) <th style="text-align:right;">Precio</th><th style="text-align:right;">Total</th> @endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($p->items as $i)
                        <tr>
                            <td style="padding:0.15rem 0.5rem 0.15rem 0;">{{ $i->cum }}</td>
                            <td style="padding-right:0.5rem;">{{ \Illuminate\Support\Str::limit($i->descripcion, 80) }}</td>
                            <td style="text-align:right;">{{ $fmt($i->cantidad) }}</td>
                            @if (! $sinOrden)
                                <td style="text-align:right;">{{ number_format((float) $i->precio, 4, ',', '.') }}</td>
                                <td style="text-align:right;">{{ number_format((float) $i->total, 2, ',', '.') }}</td>
                            @endif
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </x-filament::section>
    @empty
        <x-filament::section><div style="opacity:0.7;">No hay procesos para los filtros indicados.</div></x-filament::section>
    @endforelse

    @if ($procesos->total() > 10)
        <x-filament::pagination :paginator="$procesos" :page-options="[10, 25]" current-page-option-property="porPagina" />
    @endif
</x-filament-panels::page>
