{{-- Colas de trabajos y canal de CPNU: solo conteos y esperas (nunca payloads). --}}
@php($F = \App\Presentacion\FichaCaso::class)
@php($E = \App\Presentacion\EstadoRecolector::class)
<div class="bg-white shadow-sm sm:rounded-lg p-6 text-sm overflow-x-auto">
    <h3 class="font-semibold text-gray-800">Colas</h3>
    <p class="mt-2">Lotes de recolección en cola: <strong>{{ $lotesPendientes }}</strong></p>
    @if ($colas['filas'] === null)
        <p class="mt-2 text-gray-500">La cola no es de base de datos: sin detalle por cola.</p>
    @else
        <table class="mt-2 min-w-full text-left">
            <thead>
                <tr class="border-b">
                    <th class="p-2">Cola</th>
                    <th class="p-2 text-right">Pendientes</th>
                    <th class="p-2 text-right">En curso</th>
                    <th class="p-2 text-right">Espera más antigua</th>
                    <th class="p-2 text-right">Fallidos (24 h)</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($colas['filas'] as $c)
                    <tr class="border-b">
                        <td class="p-2">{{ $c['cola'] }}</td>
                        <td class="p-2 text-right">{{ $c['pendientes'] }}</td>
                        <td class="p-2 text-right">{{ $c['en_curso'] }}</td>
                        <td class="p-2 text-right {{ ($c['espera_s'] ?? 0) >= 1800 ? 'text-amber-800' : '' }}">{{ $c['espera_s'] === null ? '—' : $E::duracion($c['espera_s']) }}</td>
                        <td class="p-2 text-right {{ $c['fallidos_24h'] > 0 ? 'text-red-700' : '' }}">{{ $c['fallidos_24h'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    @if ($colas['canal_desde'] === null)
        <p class="mt-2">Canal de CPNU: libre</p>
    @else
        <p class="mt-2">Canal de CPNU: ocupado desde {{ $F::fechaHora($colas['canal_desde'], $zona) }} ({{ $E::duracion(max(0, (int) $colas['canal_desde']->diffInSeconds(now(), true))) }})</p>
    @endif
</div>
