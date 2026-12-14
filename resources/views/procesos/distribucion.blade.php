@php
    $limite = 100;
    $lineas = $distribucion->lineas()->with(['establecimiento', 'parciales'])->orderBy('id')->limit($limite)->get();
    $entregas = (int) $distribucion->numero_entregas;
    $totales = \Illuminate\Support\Facades\DB::table('distribucion_parciales as p')
        ->join('distribucion_lineas as l', 'l.id', '=', 'p.linea_id')
        ->where('l.distribucion_id', $distribucion->id)
        ->groupBy('p.numero_parcial')->selectRaw('p.numero_parcial, sum(p.cantidad) as total')->pluck('total', 'numero_parcial');
@endphp
<div class="space-y-3 text-sm">
    <p>
        <strong>{{ number_format($distribucion->total_establecimientos, 0, ',', '.') }}</strong> establecimientos ·
        <strong>{{ number_format($distribucion->total_cantidad, 0, ',', '.') }}</strong> unidades ·
        <strong>{{ $entregas }}</strong> {{ $entregas === 1 ? 'entrega (total)' : 'entregas parciales' }}
        @foreach (range(1, $entregas) as $n)
            @if ($entregas > 1)
                · Parcial {{ $n }}: <strong>{{ number_format((int) ($totales[$n] ?? 0), 0, ',', '.') }}</strong>
            @endif
        @endforeach
    </p>
    <p class="text-xs opacity-70">Archivo: {{ $distribucion->documento?->titulo }}. Se muestran los primeros {{ $limite }} establecimientos; use «Descargar Excel» para ver todos.</p>
    @php($reemplazos = app(\App\Services\ServicioDistribucion::class)->reemplazos((int) $distribucion->proceso_item_id))
    @if ($reemplazos->isNotEmpty())
        <div class="rounded border p-2">
            <p class="font-semibold">Reemplazos de esta distribución ({{ $reemplazos->count() }})</p>
            <ul class="list-disc ps-5">
                @foreach ($reemplazos as $r)
                    <li>
                        {{ \Illuminate\Support\Carbon::parse($r->created_at)->format('d/m/Y H:i') }} · {{ $r->usuario }}:
                        {{ $r->novedad }}
                        <span class="opacity-70">(antes: {{ number_format($r->establecimientos_anterior, 0, ',', '.') }} establecimientos, {{ $r->entregas_anterior }} entrega(s); ahora: {{ number_format($r->establecimientos_nuevo, 0, ',', '.') }} establecimientos, {{ $r->entregas_nueva }} entrega(s))</span>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
    <div class="overflow-x-auto">
        <table class="w-full text-left">
            <thead>
                <tr>
                    <th class="py-1 pe-3">Código</th>
                    <th class="py-1 pe-3">Entidad</th>
                    <th class="py-1 pe-3">Provincia</th>
                    <th class="py-1 pe-3">Cantón</th>
                    <th class="py-1 pe-3">Ubicación</th>
                    <th class="py-1 pe-3 text-right">Cantidad requerida</th>
                    @foreach (range(1, $entregas) as $n)
                        @if ($entregas > 1)
                            <th class="py-1 pe-3 text-right">Parcial {{ $n }}</th>
                        @endif
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($lineas as $linea)
                    @php($porNumero = $linea->parciales->pluck('cantidad', 'numero_parcial'))
                    <tr class="border-t">
                        <td class="py-1 pe-3">{{ $linea->establecimiento->codigo }}</td>
                        <td class="py-1 pe-3">{{ $linea->establecimiento->entidad }}</td>
                        <td class="py-1 pe-3">{{ $linea->establecimiento->provincia }}</td>
                        <td class="py-1 pe-3">{{ $linea->establecimiento->canton }}</td>
                        <td class="py-1 pe-3">{{ $linea->establecimiento->ubicacion ?: '-' }}</td>
                        <td class="py-1 pe-3 text-right">{{ number_format($linea->cantidad_requerida, 0, ',', '.') }}</td>
                        @foreach (range(1, $entregas) as $n)
                            @if ($entregas > 1)
                                <td class="py-1 pe-3 text-right">{{ number_format((int) ($porNumero[$n] ?? 0), 0, ',', '.') }}</td>
                            @endif
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
