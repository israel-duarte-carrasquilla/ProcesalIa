{{-- Verificación 08:00–09:50, confirmación continua, lotes de seguimiento y trabajos fallidos. Solo conteos y horas: nunca payloads ni radicados. --}}
@php($F = \App\Presentacion\FichaCaso::class)
<section class="grid grid-cols-1 sm:grid-cols-3 gap-6">
    <div class="bg-white shadow-sm sm:rounded-lg p-6 text-sm">
        <h3 class="font-semibold text-gray-800">Verificación 08:00–09:50</h3>
        @if ($barrido === null)
            <p class="mt-2 text-gray-500">Sin verificación registrada</p>
        @else
            <p class="mt-2">
                {{ $barrido['fecha'] }}:
                @if ($barrido['a_tiempo'])
                    <strong class="text-green-700">A tiempo</strong>
                @else
                    <strong class="text-red-700">Tarde</strong>
                @endif
            </p>
            <p class="mt-1">Casos cubiertos: {{ $barrido['por_estado'] + $barrido['por_radicado'] }} de {{ $barrido['casos'] }} (por estado: {{ $barrido['por_estado'] }}; por radicado: {{ $barrido['por_radicado'] }})</p>
            <p class="{{ $barrido['sin_revisar'] > 0 ? 'text-red-700' : '' }}">Sin revisar: {{ $barrido['sin_revisar'] }}</p>
            <dl class="mt-2 space-y-0.5">
                @foreach ($barrido['juzgados'] as $j)
                    <div><dt class="inline">{{ $j['nombre'] }}:</dt> <dd class="inline">{{ $j['total'] }}</dd></div>
                @endforeach
            </dl>
        @endif
        <h3 class="mt-4 font-semibold text-gray-800">Confirmación continua</h3>
        @if ($confirmacion === null)
            <p class="mt-2 text-gray-500">Sin confirmación registrada</p>
        @else
            <p class="mt-2">{{ $F::fechaHora($confirmacion['despachado_at'], $zona) }} ({{ $confirmacion['habil'] ? 'día hábil' : 'verificación 1 a 1' }}): {{ $confirmacion['encolados'] }} de {{ $confirmacion['necesarios'] }} casos por hora ({{ $confirmacion['casos'] }} activos; {{ $confirmacion['segundos_por_caso'] }} s por caso).</p>
            @if ($confirmacion['tardias_por_leer'] > 0)
                <p class="mt-1">Actuaciones tardías: {{ $confirmacion['tardias_encoladas'] }} casos leen su página de actuaciones (quedan {{ $confirmacion['tardias_pendientes'] }} de turno esta noche).</p>
            @endif
            @if ($confirmacion['deficit'] > 0)
                <p class="mt-1 text-amber-800">Capacidad insuficiente: faltan {{ $confirmacion['deficit'] }} casos por hora (capacidad: {{ $confirmacion['capacidad'] }}). No todos los casos se confirman cada día.</p>
            @endif
        @endif
        <h3 class="mt-4 font-semibold text-gray-800">Carga inicial</h3>
        <p class="mt-2">Casos con la carga inicial (historial) pendiente: <strong>{{ $cargaInicialPendientes ?? 0 }}</strong></p>
    </div>
    <div class="bg-white shadow-sm sm:rounded-lg p-6 text-sm">
        <h3 class="font-semibold text-gray-800">Lotes de seguimiento pendientes</h3>
        <dl class="mt-2 space-y-0.5">
            @foreach ($seguimientos as $s)
                <div><dt class="inline">{{ $s['nombre'] }}:</dt> <dd class="inline"><strong>{{ $s['lotes'] }}</strong>@if ($s['proximo'] !== null) (próximo: {{ $F::fechaHora($s['proximo'], $zona) }})@endif</dd></div>
            @endforeach
        </dl>
    </div>
    <div class="bg-white shadow-sm sm:rounded-lg p-6 text-sm">
        <h3 class="font-semibold text-gray-800">Trabajos de recolección fallidos</h3>
        <p class="mt-2 {{ $fallidos['total'] > 0 ? 'text-red-700' : '' }}">Total: <strong>{{ $fallidos['total'] }}</strong></p>
        <p>Último fallo: {{ $F::fechaHora($fallidos['ultimo'], $zona) }}</p>
    </div>
</section>
