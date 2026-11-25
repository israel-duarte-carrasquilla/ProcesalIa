{{-- Estado actual de cada fuente (estado_fuentes + incidente abierto). --}}
@php($F = \App\Presentacion\FichaCaso::class)
<section class="grid grid-cols-1 sm:grid-cols-2 gap-6">
    @foreach ($fuentes as $f)
        <div class="bg-white shadow-sm sm:rounded-lg p-6 text-sm">
            <h3 class="font-semibold text-gray-800">{{ $f['nombre'] }}</h3>
            @if ($f['caida_desde'] !== null)
                <p class="mt-2 font-semibold text-red-700">Caída desde {{ $F::fechaHora($f['caida_desde'], $zona) }}</p>
            @elseif ($f['sin_datos'])
                <p class="mt-2 text-gray-500">Sin verificaciones aún</p>
            @else
                <p class="mt-2 font-semibold text-green-700">Disponible</p>
            @endif
            <dl class="mt-2 space-y-0.5">
                <div><dt class="inline">Última verificación:</dt> <dd class="inline">{{ $F::fechaHora($f['ultima_verificacion'], $zona) }}</dd></div>
                <div><dt class="inline">Fallos seguidos:</dt> <dd class="inline">{{ $f['fallos'] }}</dd></div>
                <div><dt class="inline">Éxitos seguidos:</dt> <dd class="inline">{{ $f['exitos'] }}</dd></div>
                <div class="{{ $f['errores_internos'] > 0 ? 'text-amber-800' : '' }}"><dt class="inline">Errores internos seguidos:</dt> <dd class="inline">{{ $f['errores_internos'] }}</dd></div>
            </dl>
        </div>
    @endforeach
</section>
