<div class="space-y-2 text-sm">
    @forelse ($historial as $h)
        <div class="rounded border p-2">
            <p>
                <strong>{{ \App\Services\ServicioEstadosEntrega::ESTADOS[$h->estado_anterior] ?? $h->estado_anterior }}</strong>
                →
                <strong>{{ \App\Services\ServicioEstadosEntrega::ESTADOS[$h->estado_nuevo] ?? $h->estado_nuevo }}</strong>
                · {{ \Illuminate\Support\Carbon::parse($h->created_at)->format('d/m/Y H:i') }} · {{ $h->usuario }}
            </p>
            @if (filled($h->observacion))
                <p class="opacity-80">{{ $h->observacion }}</p>
            @endif
        </div>
    @empty
        <p class="opacity-70">Esta entrega todavía no tiene cambios de estado (está «Por recibir»).</p>
    @endforelse
</div>
