{{-- Barrido matutino, lotes de seguimiento y trabajos fallidos. Solo conteos y horas: nunca payloads ni radicados. --}}
@php($F = \App\Presentacion\FichaCaso::class)
<section class="grid grid-cols-1 sm:grid-cols-3 gap-6">
    <div class="bg-white shadow-sm sm:rounded-lg p-6 text-sm">
        <h3 class="font-semibold text-gray-800">Barrido matutino</h3>
        @if ($barrido === null)
            <p class="mt-2 text-gray-500">Sin barrido registrado</p>
        @elseif (! $barrido['verificado'])
            <p class="mt-2">Encolado el {{ $F::fechaHora(\Illuminate\Support\Carbon::parse($barrido['despacho']['despachado_at']), $zona) }}: {{ $barrido['despacho']['casos'] }} casos en {{ $barrido['despacho']['lotes'] }} lotes. Se verifica a las 09:00.</p>
        @else
            <p class="mt-2">
                {{ $barrido['fecha'] }}:
                @if ($barrido['a_tiempo'])
                    <strong class="text-green-700">A tiempo</strong>
                @else
                    <strong class="text-red-700">Tarde</strong>
                @endif
            </p>
            <dl class="mt-2 space-y-0.5">
                @foreach ($barrido['fuentes'] as $f)
                    <div class="{{ $f['consultados'] < $f['casos'] ? 'text-red-700' : '' }}"><dt class="inline">{{ $f['nombre'] }}:</dt> <dd class="inline">{{ $f['consultados'] }} de {{ $f['casos'] }} casos consultados</dd></div>
                @endforeach
            </dl>
            @if ($barrido['excede_capacidad'])
                <p class="mt-2 text-amber-800">Los casos no caben en una hora con el ritmo actual (capacidad estimada: {{ $barrido['capacidad'] }} casos; se estiman {{ $barrido['minutos_estimados'] }} min).</p>
            @endif
        @endif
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
