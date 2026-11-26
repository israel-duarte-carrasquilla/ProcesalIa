{{-- Filas por revisar (caso_publicacion y estado_filas): solo conteos y edad. Indicador de "nada pendiente". --}}
@php($E = \App\Presentacion\EstadoRecolector::class)
@php($ambar = $porRevisar['viejas'] > 0)
@php($vacio = $porRevisar['publicaciones']['total'] + $porRevisar['filas']['total'] === 0)
<div class="shadow-sm sm:rounded-lg p-6 text-sm {{ $ambar ? 'bg-amber-50 border border-amber-300' : 'bg-white' }}" data-por-revisar="{{ $ambar ? 'ambar' : ($vacio ? 'ok' : 'reciente') }}">
    <h3 class="font-semibold text-gray-800">Por revisar</h3>
    @if ($vacio)
        <p class="mt-2 font-semibold text-green-700">Nada por revisar.</p>
    @else
        @foreach (['publicaciones' => 'Publicaciones de casos', 'filas' => 'Filas de estados'] as $k => $nombre)
            @php($p = $porRevisar[$k])
            <p class="mt-1">{{ $nombre }}: <strong>{{ $p['total'] }}</strong>@if ($p['antigua_s'] !== null) (la más antigua: hace {{ $E::duracion($p['antigua_s']) }})@endif</p>
        @endforeach
        @if ($ambar)
            <p class="mt-2 font-semibold text-amber-800">Hay {{ $porRevisar['viejas'] }} filas sin resolver hace más de 24 h; revisa las marcadas «Por revisar» en la ficha de cada caso (o su juzgado en el directorio de abajo).</p>
        @endif
    @endif
</div>
